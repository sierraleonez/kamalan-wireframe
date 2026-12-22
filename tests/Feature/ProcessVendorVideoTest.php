<?php

namespace Tests\Feature;

use App\Jobs\ProcessVendorVideo;
use App\Models\Vendor;
use App\Models\VendorVideo;
use App\Support\VideoFfmpeg;
use App\Support\VideoProcessingException;
use App\Support\VideoTemp;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\VideoSamples;
use Tests\TestCase;
use Throwable;

/**
 * Tes V3: App\Jobs\ProcessVendorVideo dengan disk r2_private palsu (Storage::fake) dan sampel
 * video kecil sungguhan dari ffmpeg (dibuat saat tes, tests/Support/VideoSamples.php).
 * Video yang butuh ffmpeg sungguhan di-skip dengan pesan jelas kalau ffmpeg tidak terpasang.
 */
class ProcessVendorVideoTest extends TestCase
{
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        // Tes ini menguji job ffmpeg V3: nyalakan konversi server-side (default mati).
        config(['media.video.processing' => true]);
        Storage::fake('r2_private');
        $this->vendor = Vendor::firstOrFail();
    }

    protected function tearDown(): void
    {
        // Folder kerja sementara milik video (storage/app/tmp/video-*) — rapikan sisa tes yang
        // gagal. Berkas lain di storage/app/tmp (mis. milik unggahan/fitur lain) tidak disentuh.
        $base = VideoTemp::base();
        foreach (is_dir($base) ? (glob($base.'/video-*') ?: []) : [] as $dir) {
            VideoTemp::removeDir($dir);
        }
        Mockery::close();
        parent::tearDown();
    }

    private function job(VendorVideo $video): ProcessVendorVideo
    {
        return new ProcessVendorVideo($video);
    }

    /** Jalankan job seperti sync queue: handle(), lalu failed($e) kalau exception. */
    private function runJob(ProcessVendorVideo $job): void
    {
        try {
            $job->handle();
        } catch (Throwable $e) {
            $job->failed($e);
        }
    }

    /** @return list<string> semua kunci objek di r2_private palsu */
    private function allObjects(): array
    {
        return Storage::disk('r2_private')->allFiles();
    }

    // ---- metadata job --------------------------------------------------------------

    public function test_job_is_configured_for_the_video_queue_timeouts_and_retries(): void
    {
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $job = $this->job($video);

        $this->assertSame('video', $job->queue);
        $this->assertSame(1200, $job->timeout, 'timeout job < worker --timeout 1500 < retry_after 1800');
        $this->assertSame(3, $job->tries);
        $this->assertSame([30, 120], $job->backoff);
        $this->assertLessThan(1500, $job->timeout);
        $this->assertLessThan(1800, $job->timeout);
    }

    // ---- jalur utama ---------------------------------------------------------------

    public function test_hevc_mov_is_transcoded_to_720p_h264_mp4_with_webp_poster(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::hevc_mov_1080p());
        $tmpKey = $video->tmp_key;

        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::READY, $row->status);
        $this->assertNull($row->error);
        $this->assertSame('videos/'.$this->vendor->id, dirname($row->key));
        $this->assertMatchesRegularExpression('#^videos/\d+/[0-9a-f-]{36}\.mp4$#', $row->key);
        $this->assertMatchesRegularExpression('#^videos/\d+/[0-9a-f-]{36}\.webp$#', $row->poster_key);

        // Objek sumber dihapus, hasil ada di r2_private.
        $disk = Storage::disk('r2_private');
        $disk->assertMissing($tmpKey);
        $disk->assertExists($row->key);
        $disk->assertExists($row->poster_key);

        $mp4 = $this->localCopy($row->key);
        $probe = VideoSamples::tags($mp4);
        $streams = $probe['streams'] ?? [];
        $v = collect($streams)->firstWhere('codec_type', 'video');
        $a = collect($streams)->firstWhere('codec_type', 'audio');
        $this->assertSame('h264', $v['codec_name']);
        $this->assertSame(1280, (int) $v['width']);
        $this->assertSame(720, (int) $v['height']);
        $this->assertSame('yuv420p', $v['pix_fmt']);
        $this->assertNotNull($a, 'audio dipertahankan');
        $this->assertSame('aac', $a['codec_name']);
        $this->assertTrue(VideoSamples::isFaststart($mp4), 'moov harus sebelum mdat (+faststart)');

        // Baris: dimensi & durasi hasil akhir, bytes = ukuran mp4 final.
        $this->assertSame(1280, $row->width);
        $this->assertSame(720, $row->height);
        $this->assertSame(2, $row->duration_s);
        $this->assertSame(filesize($mp4), $row->bytes);

        $webp = $this->localCopy($row->poster_key);
        $this->assertSame('RIFF', substr((string) file_get_contents($webp, false, null, 0, 4), 0, 4));
        $this->assertSame('WEBP', substr((string) file_get_contents($webp, false, null, 8, 4), 0, 4));
        $pp = VideoSamples::tags($webp);
        $pv = $pp['streams'][0] ?? [];
        $this->assertSame('webp', $pv['codec_name'] ?? null);
        $this->assertSame(1280, (int) ($pv['width'] ?? 0));
        $this->assertSame(720, (int) ($pv['height'] ?? 0));
    }

    public function test_h264_under_720p_with_aac_is_remuxed_not_transcoded(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_720p());

        // Perekam argumen: ffmpeg tidak dijalankan; kita periksa jalur yang dipilih (remux -c copy).
        $ff = VideoFfmpeg::fake();
        $this->app->instance(VideoFfmpeg::class, $ff);
        $this->runJob($this->job($video));

        $calls = $ff->recorded();
        $this->assertCount(2, $calls, 'satu remux + satu sampul (tidak ada transcode)');
        $remux = $calls[0];
        $this->assertSame('copy', $remux[array_search('-c', $remux, true) + 1]);
        $this->assertNotContains('libx264', $remux);
        $this->assertNotContains('-vf', $remux);
        $this->assertContains('+faststart', $remux);
        $this->assertContains('0:a:0', $remux, 'audio AAC ikut di-copy');
        $this->assertContains('-map_metadata', $remux);
        $this->assertContains('webp', $calls[1], 'panggilan kedua: sampul WebP');
        // ffmpeg palsu tidak menulis berkas: job berhenti dengan pesan isi yang jelas + membersihkan objek.
        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Video gagal dikonversi ke 720p. Coba unggah ulang.', $row->error);
        $this->assertSame([], $this->allObjects());
    }

    public function test_remux_path_with_real_ffmpeg_keeps_streams_and_strips_location(): void
    {
        VideoSamples::requireFfmpeg();
        $source = VideoSamples::h264_720p();
        $this->assertTrue(VideoSamples::hasTag(VideoSamples::tags($source), 'location'), 'prasyarat: sumber punya tag lokasi');

        $video = VideoSamples::queuedVideo($this->vendor->id, $source);
        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::READY, $row->status);
        $mp4 = $this->localCopy($row->key);
        $probe = VideoSamples::tags($mp4);

        $v = collect($probe['streams'] ?? [])->firstWhere('codec_type', 'video');
        $a = collect($probe['streams'] ?? [])->firstWhere('codec_type', 'audio');
        $this->assertSame('h264', $v['codec_name']);
        $this->assertSame(1280, (int) $v['width']);
        $this->assertSame(720, (int) $v['height']);
        $this->assertSame('aac', $a['codec_name']);
        $this->assertTrue(VideoSamples::isFaststart($mp4));

        // Metadata dibuang: location, title, handler_name kustom, encoder lama.
        $this->assertFalse(VideoSamples::hasTag($probe, 'location'), 'tag location harus hilang');
        $this->assertFalse(VideoSamples::hasTag($probe, 'Rahasia'));
        $this->assertStringNotContainsString('+06.2000', (string) file_get_contents($mp4));
        foreach ($probe['streams'] ?? [] as $s) {
            $this->assertNotSame('Handler X', $s['tags']['handler_name'] ?? null);
        }
    }

    public function test_silent_h264_is_remuxed_without_audio_track(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_360p_silent());
        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::READY, $row->status);
        $mp4 = $this->localCopy($row->key);
        $probe = VideoSamples::tags($mp4);
        $this->assertNull(collect($probe['streams'] ?? [])->firstWhere('codec_type', 'audio'), 'tetap tanpa audio');
        $this->assertSame('h264', collect($probe['streams'])->firstWhere('codec_type', 'video')['codec_name']);
        $this->assertSame(640, $row->width);
        $this->assertSame(360, $row->height);
        $this->assertFalse(VideoSamples::hasTag($probe, 'location'));
    }

    public function test_portrait_source_is_transcoded_to_720x1280(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_portrait_1080x1920());
        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::READY, $row->status);
        $this->assertSame(720, $row->width, '1080×1920 → 720×1280 (sisi terpendek 720)');
        $this->assertSame(1280, $row->height);
        $this->assertSame(0, $row->width % 2);
        $this->assertSame(0, $row->height % 2);
        $probe = VideoSamples::tags($this->localCopy($row->key));
        $v = collect($probe['streams'])->firstWhere('codec_type', 'video');
        $this->assertSame('h264', $v['codec_name']);
        $this->assertSame(720, (int) $v['width']);
        $this->assertSame(1280, (int) $v['height']);
        // Sampul potret: sisi terpanjang juga dibatasi 1280 → 720×1280.
        $poster = VideoSamples::tags($this->localCopy($row->poster_key));
        $pv = $poster['streams'][0] ?? [];
        $this->assertSame('webp', $pv['codec_name'] ?? null);
        $this->assertSame(720, (int) ($pv['width'] ?? 0));
        $this->assertSame(1280, (int) ($pv['height'] ?? 0));
    }

    public function test_short_video_poster_uses_first_frame(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_short_half_second());
        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::READY, $row->status);
        $this->assertSame(1, $row->duration_s);
        $pp = VideoSamples::tags($this->localCopy($row->poster_key));
        $this->assertSame('webp', $pp['streams'][0]['codec_name'] ?? null);
        $this->assertSame(640, (int) ($pp['streams'][0]['width'] ?? 0));
        $this->assertSame(360, (int) ($pp['streams'][0]['height'] ?? 0));
    }

    // ---- penolakan isi video ---------------------------------------------------------

    public function test_video_longer_than_max_seconds_fails_with_indonesian_reason_and_deletes_objects(): void
    {
        VideoSamples::requireFfmpeg();
        config(['media.video.max_seconds' => 3]);   // sampel 4 dtk
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_4s());
        $tmpKey = $video->tmp_key;

        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Durasi video lebih dari 3 detik. Potong videonya, lalu unggah ulang.', $row->error);
        $this->assertNull($row->tmp_key);
        $this->assertNull($row->key);
        $this->assertNull($row->poster_key);
        $this->assertSame([], $this->allObjects(), 'objek tmp dan hasil dihapus');
        Storage::disk('r2_private')->assertMissing($tmpKey);
        $this->assertSame(0, $this->tempVideoDirs(), 'folder kerja sementara dibersihkan');
    }

    public function test_video_over_the_default_three_minute_limit_is_rejected(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_720p());
        // ffprobe palsu: durasi 181 dtk (tidak membuat video 3 menit sungguhan di tes).
        $this->app->instance(VideoFfmpeg::class, VideoFfmpeg::fakeWithProbe([
            'video' => ['codec' => 'h264', 'width' => 1280, 'height' => 720, 'pix_fmt' => 'yuv420p'],
            'audio' => ['codec' => 'aac', 'channels' => 2],
            'duration' => 181.2,
        ]));

        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Durasi video lebih dari 180 detik. Potong videonya, lalu unggah ulang.', $row->error);
        $this->assertSame([], $this->allObjects());
    }

    public function test_non_video_file_fails_with_indonesian_reason(): void
    {
        // ffprobe sungguhan; skip dengan pesan jelas kalau ffprobe tidak terpasang.
        if (! is_executable((string) config('media.video.ffprobe'))) {
            $this->markTestSkipped('ffprobe tidak ditemukan di '.(string) config('media.video.ffprobe').' (pasang ffmpeg di container tes: apk add ffmpeg).');
        }
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $tmpKey = $video->tmp_key;

        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('File bukan video yang bisa diproses. Unggah file MP4, MOV, atau WebM.', $row->error);
        $this->assertNull($row->tmp_key);
        Storage::disk('r2_private')->assertMissing($tmpKey);
        $this->assertSame([], $this->allObjects());
        $this->assertSame(0, $this->tempVideoDirs());
    }

    // ---- baris dihapus / status berubah di tengah job -------------------------------

    public function test_row_deleted_while_job_runs_is_not_resurrected_and_uploaded_objects_are_deleted(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_720p());
        $id = $video->id;
        $tmpKey = $video->tmp_key;

        // Tiru admin menghapus baris tepat saat ffmpeg selesai: hapus baris (dan objeknya, model
        // event) dari dalam perekam argumen setelah pemanggilan ffmpeg pertama.
        $video->delete();
        $this->assertNull(VendorVideo::find($id));
        Storage::disk('r2_private')->assertMissing($tmpKey);

        // Sisipkan: unggahan hasil tetap ditulis ke disk palsu, lalu commit tidak menemukan baris.
        $job = $this->job($video);
        $job->handle();   // baris sudah hilang sejak awal → selesai tanpa efek

        $this->assertNull(VendorVideo::find($id));
        $this->assertSame([], $this->allObjects());
    }

    public function test_row_deleted_mid_transcode_after_uploads_cleans_everything(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_720p());
        $id = $video->id;
        $tmpKey = $video->tmp_key;

        // Disk palsu yang menghapus baris (lewat model, seperti admin) saat MP4 pertama selesai
        // diunggah — tepat di tengah proses: setelah MP4, sebelum sampul + commit.
        $real = Storage::disk('r2_private');
        $deleted = false;
        $writes = [];
        $watched = Mockery::mock(Filesystem::class);
        $watched->shouldReceive('readStream')->andReturnUsing(fn ($k) => $real->readStream($k));
        $watched->shouldReceive('writeStream')->andReturnUsing(function ($key, $resource, $options = []) use ($real, &$deleted, $id, $tmpKey, &$writes) {
            $writes[] = $key;
            $ok = $real->writeStream($key, $resource, $options);
            if (! $deleted) {
                $deleted = true;
                // Admin menghapus video tepat setelah MP4 pertama terunggah (sebelum sampul + commit).
                VendorVideo::find($id)?->delete();
                $real->delete($tmpKey);   // file unggahan asli ikut dihapus saat baris dihapus (jika masih ada)
            }

            return $ok;
        });
        $watched->shouldReceive('delete')->andReturnUsing(fn ($keys) => $real->delete($keys));

        Storage::set('r2_private', $watched);

        $this->runJob($this->job($video));

        $this->assertTrue($deleted);
        $this->assertNull(VendorVideo::find($id), 'baris tidak boleh di-resurrect');
        $this->assertNotEmpty($writes, 'job sempat mengunggah MP4');
        $this->assertSame([], $real->allFiles(), 'semua yang sempat diunggah (MP4, sampul) + tmp_key dihapus');
        $this->assertSame(0, $this->tempVideoDirs());
    }

    public function test_row_deleted_mid_job_then_failed_hook_cleans_stale_objects(): void
    {
        // Job di-bunuh/timeout setelah mengunggah: failed() dipanggil dengan baris yang sudah dihapus.
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $id = $video->id;
        $tmpKey = $video->tmp_key;
        $video->delete();

        // failed() memakai objectKeys() dari model (kunci lama) → bersihkan sisa objek baris itu.
        Storage::disk('r2_private')->put($tmpKey, 'sisa');
        $job = $this->job($video);
        $job->failed(new RuntimeException('boom'));

        $this->assertNull(VendorVideo::find($id));
        Storage::disk('r2_private')->assertMissing($tmpKey);
        $this->assertSame([], $this->allObjects());
    }

    public function test_row_not_processing_is_skipped_and_objects_untouched(): void
    {
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo(), ['status' => VendorVideo::UPLOADING]);
        $tmpKey = $video->tmp_key;

        $this->runJob($this->job($video));

        $this->assertSame(VendorVideo::UPLOADING, $video->fresh()->status, 'bukan processing: tidak diproses');
        $this->assertNull($video->fresh()->key);
        Storage::disk('r2_private')->assertExists($tmpKey);
    }

    public function test_stale_job_for_a_deleted_row_removes_objects_recorded_on_the_model_and_stops(): void
    {
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $tmpKey = $video->tmp_key;
        $video->forceFill(['key' => 'videos/'.$this->vendor->id.'/lama.mp4', 'poster_key' => 'videos/'.$this->vendor->id.'/lama.webp'])->save();
        Storage::disk('r2_private')->put($video->key, 'mp4');
        Storage::disk('r2_private')->put($video->poster_key, 'webp');
        $stale = $this->job($video);
        $video->delete();
        Storage::disk('r2_private')->put($tmpKey, 'sisa');

        $stale->handle();

        $this->assertSame([], $this->allObjects());
        $this->assertSame(0, $this->tempVideoDirs());
    }

    // ---- galat sistem, retry, failed() ----------------------------------------------

    public function test_system_error_on_upload_keeps_tmp_for_retry_and_failed_marks_row_failed(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_720p());
        $tmpKey = $video->tmp_key;

        $real = Storage::disk('r2_private');
        $writes = 0;
        $r2 = Mockery::mock(Filesystem::class);
        $r2->shouldReceive('readStream')->andReturnUsing(fn ($k) => $real->readStream($k));
        $r2->shouldReceive('writeStream')->andReturnUsing(function ($key, $resource, $options = []) use ($real, &$writes) {
            $writes++;
            if ($writes === 2) {
                throw new RuntimeException('R2 privat tidak bisa dijangkau');
            }

            return $real->writeStream($key, $resource, $options);
        });
        $r2->shouldReceive('delete')->andReturnUsing(fn ($keys) => $real->delete($keys));
        $r2->shouldReceive('exists')->andReturnUsing(fn ($k) => $real->exists($k));
        Storage::set('r2_private', $r2);

        Log::spy();
        $job = $this->job($video);

        // Percobaan 1: galat sistem dilempar (queue akan mengulang), objek yang terunggah dirapikan,
        // tmp_key tetap; baris masih processing.
        $caught = null;
        try {
            $job->handle();
        } catch (Throwable $e) {
            $caught = $e;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame(VendorVideo::PROCESSING, $video->fresh()->status);
        $this->assertSame($tmpKey, $video->fresh()->tmp_key);
        $this->assertSame([$tmpKey], $real->allFiles(), 'MP4 yang terlanjur terunggah dihapus; tmp_key dipertahankan');
        $this->assertSame(0, $this->tempVideoDirs(), 'berkas temp tetap dibersihkan saat galat');

        // Percobaan terakhir gagal: queue memanggil failed().
        $job->failed($caught);
        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Pemrosesan video gagal karena gangguan sistem. Coba unggah ulang videonya.', $row->error);
        $this->assertSame($tmpKey, $row->tmp_key, 'tmp_key dipertahankan untuk staf');
        $this->assertSame([$tmpKey], $real->allFiles());
        Log::shouldHaveReceived('error')->withArgs(fn ($msg, $ctx = []) => $msg === 'ProcessVendorVideo gagal' && ($ctx['video_id'] ?? null) === $video->id && str_contains((string) ($ctx['error'] ?? ''), 'R2 privat'))->once();
    }

    public function test_failed_hook_with_processing_exception_marks_failed_and_deletes_objects(): void
    {
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $job = $this->job($video);

        $job->failed(new VideoProcessingException('Durasi video lebih dari 180 detik. Potong videonya, lalu unggah ulang.'));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Durasi video lebih dari 180 detik. Potong videonya, lalu unggah ulang.', $row->error);
        $this->assertNull($row->tmp_key);
        $this->assertSame([], $this->allObjects());
    }

    public function test_failed_hook_ignores_rows_that_are_already_ready_or_failed(): void
    {
        $ready = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $ready->forceFill(['status' => VendorVideo::READY, 'key' => 'videos/'.$this->vendor->id.'/done.mp4'])->save();
        $job = $this->job($ready);
        $job->failed(new RuntimeException('telat'));
        $this->assertSame(VendorVideo::READY, $ready->fresh()->status);
        $this->assertNull($ready->fresh()->error);
        Storage::disk('r2_private')->assertExists($ready->tmp_key);
    }

    public function test_failed_hook_after_timeout_with_uploaded_keys_removes_orphan_uploads_and_keeps_tmp(): void
    {
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $tmpKey = $video->tmp_key;
        $other = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo(), ['status' => VendorVideo::READY]);
        Storage::disk('r2_private')->put($other->tmp_key, 'video lain');

        $job = $this->job($video);
        // Tiru: job dibunuh (timeout) setelah mengunggah MP4 + sampul, sebelum commit.
        $ref = new \ReflectionProperty(ProcessVendorVideo::class, 'uploaded');
        $ref->setValue($job, ['videos/'.$this->vendor->id.'/'.Str::uuid().'.mp4', 'videos/'.$this->vendor->id.'/'.Str::uuid().'.webp']);
        foreach ($ref->getValue($job) as $k) {
            Storage::disk('r2_private')->put($k, 'yatim');
        }

        $job->failed(null);

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Pemrosesan video gagal atau melewati batas waktu. Coba unggah ulang videonya.', $row->error);
        Storage::disk('r2_private')->assertExists($tmpKey);          // tmp_key dipertahankan
        Storage::disk('r2_private')->assertExists($other->tmp_key);  // video lain tidak disentuh
        foreach ($ref->getValue($job) as $k) {
            Storage::disk('r2_private')->assertMissing($k);          // unggahan yatim dibersihkan
        }
    }

    public function test_ffmpeg_timeout_is_a_system_error_not_a_content_rejection(): void
    {
        VideoSamples::requireFfmpeg();
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::h264_720p());
        // Wrapper yang tidur 5 dtk; batas waktu ffmpeg dipaksa 1 dtk → proses dibunuh.
        // (Instance dibuat setelah config diubah karena ffmpegPath() dibaca dari config saat jalan.)
        config(['media.video.ffmpeg' => $this->sleepingFfmpeg(), 'media.video.nice' => '']);
        $this->app->instance(VideoFfmpeg::class, new VideoFfmpeg(null, null, null, 1));

        $job = $this->job($video);
        $caught = null;
        try {
            $job->handle();
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught, 'timeout ffmpeg = galat sistem (diulang), bukan ditolak');
        $this->assertNotInstanceOf(VideoProcessingException::class, $caught);
        $this->assertStringContainsString('melebihi batas waktu', $caught->getMessage());
        $this->assertSame(VendorVideo::PROCESSING, $video->fresh()->status, 'belum failed: masih ada percobaan');
        $this->assertSame(0, $this->tempVideoDirs());
    }

    public function test_missing_tmp_key_fails_with_indonesian_reason_without_retry(): void
    {
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        Storage::disk('r2_private')->delete($video->tmp_key);

        $this->runJob($this->job($video));

        // Objek sumber hilang di R2 = galat sistem (bukan isi video): pesan sistem, tmp_key dicatat
        // tetap di baris (untuk diperiksa staf), tanpa objek tersisa.
        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Pemrosesan video gagal karena gangguan sistem. Coba unggah ulang videonya.', $row->error);
        $this->assertSame($video->tmp_key, $row->tmp_key, 'tmp_key tetap tercatat di baris');
        $this->assertSame([], $this->allObjects());
        $this->assertSame(0, $this->tempVideoDirs());
    }

    public function test_ffmpeg_content_rejection_marks_failed_deletes_objects_and_does_not_retry(): void
    {
        // ffmpeg sungguhan yang menolak isi (berkas "video" berisi teks): probe tetap palsu supaya
        // lolos cek awal LALU ffmpeg sungguhan gagal saat membaca berkas → pesan Indonesia + stderr.
        VideoSamples::requireFfmpeg();
        $this->app->instance(VideoFfmpeg::class, VideoFfmpeg::realWithProbe([
            'video' => ['codec' => 'hevc', 'width' => 1920, 'height' => 1080, 'pix_fmt' => 'yuv420p'],
            'audio' => ['codec' => 'aac', 'channels' => 2],
            'duration' => 10.0,
        ]));
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());

        $job = $this->job($video);
        $job->handle();   // tidak melempar: penolakan isi tidak diulang

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertStringStartsWith('Video gagal dikonversi ke 720p (', $row->error);
        $this->assertStringEndsWith('Coba unggah ulang dengan format MP4, MOV, atau WebM.', $row->error);
        $this->assertStringContainsString('Invalid data found', $row->error, 'baris pertama stderr ffmpeg disertakan');
        $this->assertSame([], $this->allObjects());
        $this->assertSame(0, $this->tempVideoDirs());
    }

    public function test_ffmpeg_without_output_file_is_a_content_failure(): void
    {
        VideoSamples::requireFfmpeg();
        $this->app->instance(VideoFfmpeg::class, VideoFfmpeg::fakeWithProbe([
            'video' => ['codec' => 'hevc', 'width' => 1920, 'height' => 1080, 'pix_fmt' => 'yuv420p'],
            'audio' => null,
            'duration' => 10.0,
        ], null, ['empty' => ['mp4']]));
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());

        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Video gagal dikonversi ke 720p. Coba unggah ulang.', $row->error);
        $this->assertSame([], $this->allObjects());
    }

    public function test_duration_tolerance_allows_half_a_second_over_the_limit(): void
    {
        // 180,4 dtk masih dianggap 180 dtk (pembulatan kontainer); 180,6 dtk ditolak.
        VideoSamples::requireFfmpeg();
        config(['media.video.ffmpeg' => $this->sleepingFfmpeg(), 'media.video.nice' => '']);
        $this->app->instance(VideoFfmpeg::class, new VideoFfmpeg(null, [
            'video' => ['codec' => 'h264', 'width' => 1280, 'height' => 720, 'pix_fmt' => 'yuv420p'],
            'audio' => null,
            'duration' => 180.4,
        ], null, 1));

        $ok = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $job = $this->job($ok);
        try {
            $job->handle();
            $this->fail('ffmpeg palsu yang tidur seharusnya kena batas waktu');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('melebihi batas waktu', $e->getMessage(), '180,4 dtk lolos cek durasi → lanjut ke ffmpeg (timeout = galat sistem)');
        }
        $this->assertSame(VendorVideo::PROCESSING, $ok->fresh()->status, 'tidak ditolak sebagai durasi lebih');
        $this->assertSame(0, $this->tempVideoDirs());

        Storage::fake('r2_private');
        $this->app->instance(VideoFfmpeg::class, VideoFfmpeg::fakeWithProbe([
            'video' => ['codec' => 'h264', 'width' => 1280, 'height' => 720, 'pix_fmt' => 'yuv420p'],
            'audio' => null,
            'duration' => 180.6,
        ]));
        $tooLong = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());
        $this->runJob($this->job($tooLong));
        $row = $tooLong->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('Durasi video lebih dari 180 detik. Potong videonya, lalu unggah ulang.', $row->error);
    }

    public function test_file_with_only_embedded_cover_art_is_not_a_video(): void
    {
        // ffprobe mengembalikan satu-satunya stream video bertanda attached_pic (sampul tertanam,
        // mis. MP3/MP4 audio) → tidak ada stream video sungguhan → bukan video.
        $this->app->instance(VideoFfmpeg::class, VideoFfmpeg::realWithRawProbe([
            'streams' => [[
                'codec_type' => 'video',
                'codec_name' => 'mjpeg',
                'width' => 500,
                'height' => 500,
                'pix_fmt' => 'yuvj420p',
                'disposition' => ['attached_pic' => 1],
            ]],
            'format' => ['format_name' => 'mp3', 'duration' => '12.0'],
        ]));
        $ff = VideoFfmpeg::realWithRawProbe([
            'streams' => [[
                'codec_type' => 'video',
                'codec_name' => 'mjpeg',
                'width' => 500,
                'height' => 500,
                'pix_fmt' => 'yuvj420p',
                'disposition' => ['attached_pic' => 1],
            ]],
            'format' => ['format_name' => 'mp3', 'duration' => '12.0'],
        ]);
        $this->app->instance(VideoFfmpeg::class, $ff);
        $video = VideoSamples::queuedVideo($this->vendor->id, VideoSamples::notAVideo());

        $this->runJob($this->job($video));

        $row = $video->fresh();
        $this->assertSame(VendorVideo::FAILED, $row->status);
        $this->assertSame('File bukan video yang bisa diproses. Unggah file MP4, MOV, atau WebM.', $row->error);
        $this->assertSame([], $this->allObjects());
        $this->assertSame(0, $this->tempVideoDirs());
    }

    public function test_ffprobe_json_is_parsed_for_streams_duration_and_container_metadata(): void
    {
        $ff = VideoFfmpeg::realWithRawProbe([
            'streams' => [
                ['codec_type' => 'audio', 'codec_name' => 'AAC', 'channels' => 1],
                ['codec_type' => 'video', 'codec_name' => 'HEVC', 'width' => '1920', 'height' => '1080', 'pix_fmt' => 'YUV420P', 'sample_aspect_ratio' => '1:1'],
                ['codec_type' => 'video', 'codec_name' => 'h264', 'width' => 640, 'height' => 360],
            ],
            'format' => ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => '12.345', 'tags' => ['Location' => '+6.2+106.8/', 'title' => 'X']],
        ]);

        $info = $ff->probe('/tidak/ada.mp4');

        $this->assertSame(['codec' => 'hevc', 'width' => 1920, 'height' => 1080, 'pix_fmt' => 'yuv420p', 'sar' => '1:1'], $info['video']);
        $this->assertSame(['codec' => 'aac', 'channels' => 1], $info['audio']);
        $this->assertSame(12.345, $info['duration']);
        $this->assertSame('mov,mp4,m4a,3gp,3g2,mj2', $info['container']);
        $this->assertSame('+6.2+106.8/', $info['tags']['location']);
    }

    // ---- bantuan -------------------------------------------------------------------

    /** Salin objek r2_private palsu ke berkas temp lokal untuk diperiksa ffprobe. */
    private function localCopy(string $key): string
    {
        $bytes = Storage::disk('r2_private')->get($key);
        $this->assertNotEmpty($bytes);
        $path = VideoSamples::dir().'/'.Str::uuid().'.'.pathinfo($key, PATHINFO_EXTENSION);
        file_put_contents($path, $bytes);

        return $path;
    }

    private function tempVideoDirs(): int
    {
        $base = VideoTemp::base();

        return is_dir($base) ? count(glob($base.'/video-*') ?: []) : 0;
    }

    /** Skrip ffmpeg palsu yang tidur (untuk menguji batas waktu proses). */
    private function sleepingFfmpeg(): string
    {
        return base_path('tests/Support/bin/sleep-ffmpeg.sh');
    }
}
