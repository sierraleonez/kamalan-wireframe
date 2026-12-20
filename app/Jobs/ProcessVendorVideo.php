<?php

namespace App\Jobs;

use App\Models\VendorVideo;
use App\Support\VideoFfmpeg;
use App\Support\VideoProcessingException;
use App\Support\VideoTemp;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Memproses video vendor yang sudah selesai diunggah ke r2_private (V3): unduh tmp_key secara
 * streaming ke storage/app/tmp, periksa dengan ffprobe (harus ada stream video, durasi ≤
 * media.video.max_seconds), sesuaikan ke H.264 720p (remux kalau sudah H.264 ≤ 720p + AAC/tanpa
 * audio, selain itu transcode libx264 veryfast crf 23 + AAC 128k; metadata + lokasi dibuang),
 * buat sampul WebP (~1 dtk, lebar ≤ 1280), unggah keduanya ke videos/{vendor_id}/{uuid}.mp4|.webp
 * di r2_private, lalu hapus tmp_key dan status ready. Dijalankan di antrean 'video' (database
 * queue, worker kamalan-queue.service, satu job dalam satu waktu).
 *
 * Urutan timeout: timeout job ($timeout = 1200) < worker --timeout (1500) < retry_after (1800).
 * Tiga percobaan dengan backoff [30, 120] detik untuk galat sistem (R2/jaringan/ffmpeg gagal).
 * Video yang isinya tidak memenuhi syarat (bukan video, durasi lebih, ffmpeg menolak) langsung
 * 'failed' dengan pesan Indonesia, objeknya dihapus, tanpa mengulang job.
 */
class ProcessVendorVideo implements ShouldQueue
{
    use Queueable;

    /** Batas waktu satu percobaan (dtk); di bawah worker --timeout 1500 dan retry_after 1800. */
    public int $timeout = 1200;

    /** Jumlah percobaan. */
    public int $tries = 3;

    /** Jeda antar percobaan (dtk): setelah percobaan ke-1 → 30 dtk, ke-2 → 120 dtk. */
    public array $backoff = [30, 120];

    /** Kunci hasil yang sudah terunggah oleh percobaan ini (dibersihkan di catch/failed). */
    private array $uploaded = [];

    public function __construct(public VendorVideo $video)
    {
        // Antrean terpisah dari job lain supaya unggahan ffmpeg tidak menahan job cepat.
        $this->onQueue('video');
        $this->timeout = (int) config('media.video.job_timeout', 1200);
        $this->tries = (int) config('media.video.job_tries', 3);
        $this->backoff = (array) config('media.video.job_backoff', [30, 120]);
    }

    /** Satu video tidak boleh diproses dua job sekaligus (mis. Complete dipanggil dua kali). */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('vendor-video-'.$this->video->id))->dontRelease()];
    }

    /**
     * Dipanggil worker setelah job gagal (termasuk kena timeout: worker membunuh proses di
     * --timeout 1500, lalu queue:work memanggil failed() di job yang gagal).
     *  - baris sudah dihapus: rapikan objek yang mungkin sudah terlanjur diunggah; jangan
     *    resurrect baris.
     *  - VideoProcessingException (ditolak isi/durasi/ffmpeg): baris failed + pesan, semua objek
     *    (termasuk tmp_key) dihapus — mengulang tidak akan mengubah hasil.
     *  - galat sistem pada percobaan terakhir: baris failed dengan pesan yang terlihat admin,
     *    tmp_key DIPERTAHANKAN (staf bisa memeriksa/menghapusnya); detail dicatat di log.
     */
    public function failed(?Throwable $e): void
    {
        $id = $this->video->id;
        $row = VendorVideo::find($id);

        if ($row === null) {
            // Baris dihapus selama job berjalan: hapus semua objek baris lama yang mungkin tersisa.
            $this->deleteKeysQuietly($this->video->objectKeys());

            return;
        }
        if ($row->status !== VendorVideo::PROCESSING) {
            return;
        }

        // Job mati di tengah jalan (timeout dibunuh worker / OOM): objek hasil yang sudah terunggah
        // tidak tercatat di baris (kunci lama = tmp_key). Sisa objek di bawah videos/{vendor_id}/ yang
        // bukan milik baris lain dibersihkan di sini; tmp_key tetap dipertahankan.
        if ($this->uploaded !== []) {
            $this->deleteKeysQuietly($this->uploaded, except: $this->otherRowKeys($row));
            $this->uploaded = [];
        }

        if ($e instanceof VideoProcessingException) {
            $this->markRejected($row, $e->getMessage() !== '' ? $e->getMessage() : self::genericContentMessage());

            return;
        }

        $message = $e !== null
            ? 'Pemrosesan video gagal karena gangguan sistem. Coba unggah ulang videonya.'
            : 'Pemrosesan video gagal atau melewati batas waktu. Coba unggah ulang videonya.';

        Log::error('ProcessVendorVideo gagal', [
            'video_id' => $row->id,
            'vendor_id' => $row->vendor_id,
            'tmp_key' => $row->tmp_key,
            'class' => $e !== null ? $e::class : null,
            'error' => $e?->getMessage(),
            'timeout' => $this->timeout,
        ]);

        $row->forceFill(['status' => VendorVideo::FAILED, 'error' => $message])->save();
    }

    public function handle(): void
    {
        $id = $this->video->id;
        $workDir = null;
        $this->uploaded = [];   // kunci yang sudah terunggah ke r2_private oleh percobaan ini

        try {
            // 1. Muat ulang baris: dihapus atau bukan 'processing' → bersihkan objek, berhenti.
            $video = VendorVideo::find($id);
            if ($video === null) {
                $this->deleteKeysQuietly($this->video->objectKeys());

                return;
            }
            if ($video->status !== VendorVideo::PROCESSING) {
                // Status lain (ready/failed/uploading): objeknya milik status itu, jangan disentuh.
                Log::info('ProcessVendorVideo dilewati: status bukan processing', ['video_id' => $id, 'status' => $video->status]);

                return;
            }
            $this->video = $video;

            // Kunci tujuan selalu dipilih server di sini, bukan dari klien atau nilai lama di baris.
            $sourceKey = (string) $video->tmp_key;
            if ($sourceKey === '') {
                throw new VideoProcessingException('Unggahan video tidak ditemukan. Coba unggah ulang.');
            }
            $dir = 'videos/'.$video->vendor_id;
            $outKey = $dir.'/'.Str::uuid().'.mp4';
            $posterKey = $dir.'/'.Str::uuid().'.webp';

            $disk = VendorVideo::disk();
            $workDir = VideoTemp::makeDir();
            $inputPath = $workDir.'/input';
            $outputPath = $workDir.'/output.mp4';
            $posterPath = $workDir.'/poster.webp';

            // 2. Unduh tmp_key secara streaming ke berkas temp (tidak pernah dimuat ke memori).
            $this->download($disk, $sourceKey, $inputPath);

            // 3. Periksa dengan ffprobe: harus ada stream video, durasi ≤ batas.
            $ffmpeg = $this->ffmpeg();
            $info = $ffmpeg->probe($inputPath);
            $this->assertAcceptable($info);

            $duration = $info['duration'];
            $videoInfo = $info['video'];
            $audio = $info['audio'];

            // 4. ffmpeg: remux (H.264 ≤ 720p + AAC/tanpa audio) atau transcode; lalu sampul WebP.
            $args = VideoFfmpeg::needsTranscode($videoInfo, $audio)
                ? $ffmpeg->transcodeArgs($inputPath, $outputPath, $videoInfo, $audio)
                : $ffmpeg->remuxArgs($inputPath, $outputPath, $audio !== null);
            $ffmpeg->runFfmpeg($args);

            $ffmpeg->runFfmpeg($ffmpeg->posterArgs($inputPath, $posterPath, $duration, $videoInfo));

            if (! is_file($outputPath) || filesize($outputPath) === 0) {
                throw new VideoProcessingException('Video gagal dikonversi ke 720p. Coba unggah ulang.');
            }
            if (! is_file($posterPath) || filesize($posterPath) === 0) {
                throw new VideoProcessingException('Sampul video gagal dibuat. Coba unggah ulang.');
            }

            // Dimensi & durasi hasil akhir dicatat di baris (bukan dimensi sumber).
            $final = $ffmpeg->probeFinal($outputPath);
            $finalVideo = $final['video'];
            $bytes = (int) filesize($outputPath);

            // 5. Unggah MP4 + sampul (streaming dari cakram).
            $this->uploadStream($disk, $outputPath, $outKey, 'video/mp4');
            $this->uploaded[] = $outKey;
            $this->uploadStream($disk, $posterPath, $posterKey, 'image/webp');
            $this->uploaded[] = $posterKey;

            // 6. Setelah KEDUA unggahan berhasil: (baris masih processing & ada) → hapus tmp_key →
            //    status ready. Kunci baris + muat ulang: kalau baris dihapus/diubah selama job
            //    berjalan, jangan resurrect baris; objek yang sudah terunggah dihapus di bawah.
            $committed = DB::transaction(function () use ($id, $outKey, $posterKey, $duration, $finalVideo, $bytes) {
                $row = VendorVideo::query()->whereKey($id)->lockForUpdate()->first();
                if ($row === null || $row->status !== VendorVideo::PROCESSING) {
                    return false;
                }
                $row->forceFill([
                    'key' => $outKey,
                    'poster_key' => $posterKey,
                    'tmp_key' => null,
                    'status' => VendorVideo::READY,
                    'error' => null,
                    'duration_s' => max(1, (int) round($duration)),
                    'width' => (int) $finalVideo['width'],
                    'height' => (int) $finalVideo['height'],
                    'bytes' => $bytes,
                ])->save();

                return true;
            });

            if (! $committed) {
                // Baris dihapus/berubah selama proses: buang objek yang kita unggah.
                // (Kalau baris hilang, hapus juga tmp_key-nya: tidak ada lagi yang akan memprosesnya.)
                $keys = $this->uploaded;
                if (VendorVideo::find($id) === null) {
                    $keys[] = $sourceKey;
                }
                $this->deleteKeys($disk, $keys);
                $this->uploaded = [];
                Log::info('ProcessVendorVideo dibatalkan: baris dihapus selama job berjalan', ['video_id' => $id, 'deleted_keys' => $keys]);

                return;
            }
            $this->uploaded = [];

            // Hapus tmp_key setelah baris committed ready (kalau gagal, dicatat; video tetap ready).
            try {
                $disk->delete($sourceKey);
            } catch (Throwable $e) {
                Log::warning('ProcessVendorVideo: tmp_key gagal dihapus', ['video_id' => $id, 'tmp_key' => $sourceKey, 'error' => $e->getMessage()]);
            }
        } catch (VideoProcessingException $e) {
            // Ditolak karena isi video: failed + pesan, hapus semua objek (termasuk tmp_key), tanpa mengulang.
            $this->deleteKeysQuietly([...$this->uploaded, (string) $this->video->tmp_key]);
            $this->uploaded = [];
            $row = VendorVideo::find($id);
            if ($row !== null) {
                $this->markRejected($row, $e->getMessage() !== '' ? $e->getMessage() : self::genericContentMessage());
            }
        } catch (Throwable $e) {
            // Galat sistem: rapikan objek yang sudah terunggah (tmp_key dipertahankan untuk percobaan
            // berikutnya), lalu lempar supaya queue mengulang / memanggil failed().
            if ($this->uploaded !== []) {
                try {
                    $this->deleteKeys(VendorVideo::disk(), $this->uploaded);
                } catch (Throwable $cleanupError) {
                    Log::warning('ProcessVendorVideo: pembersihan objek gagal', ['video_id' => $id, 'error' => $cleanupError->getMessage()]);
                }
            }
            throw $e;
        } finally {
            // 7. Selalu hapus berkas temp di storage/app/tmp.
            VideoTemp::removeDir($workDir);
        }
    }

    /**
     * Pembungkus ffmpeg. Kontainer Laravel memakai instance VideoFfmpeg yang sama (tes menyuntik
     * lewat $this->app->instance(VideoFfmpeg::class, VideoFfmpeg::fake())); default yang asli.
     */
    private function ffmpeg(): VideoFfmpeg
    {
        return app()->bound(VideoFfmpeg::class) ? app(VideoFfmpeg::class) : new VideoFfmpeg;
    }

    /**
     * @param  array{video: array{codec:string, width:int, height:int, pix_fmt:string, sar:string}, audio: array{codec:string, channels:int}|null, duration: float, container: string, tags: array<string, string>}  $info
     *
     * @throws VideoProcessingException
     */
    private function assertAcceptable(array $info): void
    {
        // Harus ada stream video sungguhan (bukan hanya sampul tertanam) dengan dimensi terbaca.
        $video = $info['video'];
        if ($video['codec'] === '' || $video['width'] < 1 || $video['height'] < 1) {
            throw new VideoProcessingException(VideoFfmpeg::probeFailureMessage());
        }
        $max = (int) config('media.video.max_seconds', 180);
        // Toleransi pembulatan kontainer (mis. 180,02 dtk untuk video 180 dtk): lebih dari 0,5 dtk dianggap lebih.
        if ($info['duration'] > $max + 0.5) {
            throw new VideoProcessingException("Durasi video lebih dari {$max} detik. Potong videonya, lalu unggah ulang.");
        }
    }

    /** Unduh objek r2_private ke berkas lokal secara streaming (baca potongan 1 MB, tulis dengan fwrite). */
    private function download(Filesystem $disk, string $key, string $path): void
    {
        $in = $disk->readStream($key);
        if (! is_resource($in)) {
            throw new RuntimeException("Objek video sementara tidak ditemukan: {$key}");
        }
        $out = @fopen($path, 'wb');
        if ($out === false) {
            fclose($in);
            throw new RuntimeException("Tidak bisa menulis file sementara: {$path}");
        }
        try {
            while (! feof($in)) {
                $chunk = fread($in, 1024 * 1024);
                if ($chunk === false) {
                    throw new RuntimeException('Gagal membaca objek video sementara.');
                }
                if ($chunk !== '' && fwrite($out, $chunk) === false) {
                    throw new RuntimeException('Gagal menulis file sementara.');
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /** Unggah berkas lokal ke r2_private secara streaming (resource handle, bukan isi berkas di memori). */
    private function uploadStream(Filesystem $disk, string $path, string $key, string $mime): void
    {
        $in = @fopen($path, 'rb');
        if ($in === false) {
            throw new RuntimeException("Berkas lokal tidak bisa dibaca: {$path}");
        }
        try {
            $ok = $disk->writeStream($key, $in, ['ContentType' => $mime, 'visibility' => 'private']);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }
        if ($ok === false) {
            throw new RuntimeException("Gagal mengunggah hasil video ke penyimpanan: {$key}");
        }
    }

    /** Baris failed dengan pesan Indonesia + hapus semua objek baris (tmp_key, key, poster_key). */
    private function markRejected(VendorVideo $row, string $reason): void
    {
        try {
            $row->deleteObjects();
        } catch (Throwable $e) {
            Log::warning('ProcessVendorVideo: objek gagal dihapus untuk video yang ditolak', ['video_id' => $row->id, 'error' => $e->getMessage()]);
        }
        $row->forceFill([
            'status' => VendorVideo::FAILED,
            'error' => $reason,
            'tmp_key' => null,
            'key' => null,
            'poster_key' => null,
        ])->save();
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $except  kunci yang tidak boleh dihapus (milik baris lain)
     */
    private function deleteKeys(Filesystem $disk, array $keys, array $except = []): void
    {
        $keys = array_values(array_unique(array_filter($keys, fn ($k) => filled($k) && ! in_array($k, $except, true))));
        if ($keys !== []) {
            $disk->delete($keys);
        }
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $except
     */
    private function deleteKeysQuietly(array $keys, array $except = []): void
    {
        if ($keys === []) {
            return;
        }
        try {
            $this->deleteKeys(VendorVideo::disk(), $keys, $except);
        } catch (Throwable $e) {
            Log::warning('ProcessVendorVideo: objek gagal dihapus', ['keys' => $keys, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Semua kunci objek milik baris video LAIN di vendor yang sama (supaya pembersihan sisa job
     * yang mati tidak menyentuh video lain).
     *
     * @return list<string>
     */
    private function otherRowKeys(VendorVideo $row): array
    {
        $keys = [];
        $others = VendorVideo::query()
            ->where('vendor_id', $row->vendor_id)
            ->whereKeyNot($row->id)
            ->get(['tmp_key', 'key', 'poster_key']);
        foreach ($others as $other) {
            array_push($keys, ...$other->objectKeys());
        }

        return array_values(array_unique($keys));
    }

    private static function genericContentMessage(): string
    {
        return 'Video tidak bisa diproses. Unggah ulang video dengan format MP4, MOV, atau WebM.';
    }
}
