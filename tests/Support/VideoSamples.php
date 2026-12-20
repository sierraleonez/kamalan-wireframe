<?php

namespace Tests\Support;

use App\Models\VendorVideo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\SkippedWithMessageException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Sampel video kecil untuk tes V3 (ProcessVendorVideo). Dibuat saat tes dengan ffmpeg dari
 * container (testsrc 1–2 dtk), tidak pernah di-commit. Semua ffmpeg di sini lewat Symfony Process
 * dengan daftar argumen.
 */
final class VideoSamples
{
    private static ?string $dir = null;

    /** Apakah ffmpeg & ffprobe ada di jalur config media.video (default /usr/bin)? */
    public static function available(): bool
    {
        $ffmpeg = (string) config('media.video.ffmpeg', '/usr/bin/ffmpeg');
        $ffprobe = (string) config('media.video.ffprobe', '/usr/bin/ffprobe');

        return is_executable($ffmpeg) && is_executable($ffprobe);
    }

    /**
     * Lewati tes dengan pesan jelas kalau ffmpeg/ffprobe tidak terpasang di jalur config.
     *
     * @throws SkippedWithMessageException selalu saat ffmpeg/ffprobe tidak ditemukan
     */
    public static function requireFfmpeg(): void
    {
        if (! self::available()) {
            throw new SkippedWithMessageException(sprintf(
                'Tes video dilewati: ffmpeg/ffprobe tidak ditemukan di %s / %s (pasang ffmpeg di container tes: apk add ffmpeg).',
                (string) config('media.video.ffmpeg', '/usr/bin/ffmpeg'),
                (string) config('media.video.ffprobe', '/usr/bin/ffprobe'),
            ));
        }
    }

    /** Folder sampel untuk satu proses tes (dihapus di tearDownClass pemanggil / register_shutdown_function). */
    public static function dir(): string
    {
        if (self::$dir === null) {
            $dir = sys_get_temp_dir().'/kamalan-video-samples-'.getmypid();
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true)) {
                throw new RuntimeException("Tidak bisa membuat folder sampel: {$dir}");
            }
            self::$dir = $dir;
            register_shutdown_function(function () use ($dir) {
                foreach (glob($dir.'/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir);
            });
        }

        return self::$dir;
    }

    /**
     * Jalankan ffmpeg untuk membuat sampel. Melempar RuntimeException dengan stderr kalau gagal.
     *
     * @param  list<string>  $args
     */
    public static function ffmpeg(array $args): void
    {
        self::requireFfmpeg();
        $bin = (string) config('media.video.ffmpeg', '/usr/bin/ffmpeg');
        $process = new Process([$bin, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', ...$args], null, null, null, 120);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException("Gagal membuat sampel video: ".$process->getErrorOutput());
        }
    }

    /**
     * Sampel H.264 kecil (1280×720) + AAC, 2 dtk, dengan metadata lokasi + judul + chapter.
     * Ditulis dengan atom metadata di ujung (bukan faststart) dan tag lokasi.
     */
    public static function h264_720p(): string
    {
        $path = self::dir().'/h264-720p.mp4';
        if (is_file($path)) {
            return $path;
        }
        self::ffmpeg([
            ...self::sourceArgs('1280x720', 2),
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '64k',
            '-metadata', 'location=+6.2000+106.8000/',
            '-metadata', 'title=Rahasia Tes',
            $path,
        ]);

        return $path;
    }

    /** H.264 kecil 640×360 tanpa audio (remux path, tanpa trek audio), dengan tag lokasi. */
    public static function h264_360p_silent(): string
    {
        $path = self::dir().'/h264-360p-silent.mp4';
        if (is_file($path)) {
            return $path;
        }
        self::ffmpeg([
            ...self::videoOnlyArgs('640x360', 2),
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            '-metadata', 'location=+6.2000+106.8000/',
            '-metadata', 'title=Rahasia Tes',
            $path,
        ]);

        return $path;
    }

    /** HEVC di kontainer MOV (1080p, + AAC), seperti rekaman iPhone: perlu transcode. */
    public static function hevc_mov_1080p(): string
    {
        $path = self::dir().'/hevc-1080p.mov';
        if (is_file($path)) {
            return $path;
        }
        self::ffmpeg([
            ...self::sourceArgs('1920x1080', 1.5),
            '-c:v', 'libx265', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-tag:v', 'hvc1',
            '-x265-params', 'log-level=error',
            '-c:a', 'aac', '-b:a', '64k',
            '-metadata', 'location=+6.2000+106.8000/',
            '-metadata', 'title=Rahasia Tes',
            $path,
        ]);

        return $path;
    }

    /** Video potret 1080×1920 H.264 (perlu transcode karena > 720). */
    public static function h264_portrait_1080x1920(): string
    {
        $path = self::dir().'/h264-portrait.mp4';
        if (is_file($path)) {
            return $path;
        }
        self::ffmpeg([
            ...self::videoOnlyArgs('1080x1920', 1),
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            $path,
        ]);

        return $path;
    }

    /** H.264 pendek 0,5 dtk: sampul harus dari bingkai pertama (detik 0), bukan detik 1. */
    public static function h264_short_half_second(): string
    {
        $path = self::dir().'/h264-short.mp4';
        if (is_file($path)) {
            return $path;
        }
        self::ffmpeg([
            ...self::videoOnlyArgs('640x360', 0.5),
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            $path,
        ]);

        return $path;
    }

    /** Video 4 dtk (untuk batas durasi di tes yang menurunkan media.video.max_seconds). */
    public static function h264_4s(): string
    {
        $path = self::dir().'/h264-4s.mp4';
        if (is_file($path)) {
            return $path;
        }
        self::ffmpeg([
            ...self::videoOnlyArgs('320x240', 4),
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            $path,
        ]);

        return $path;
    }

    /** Bukan video: berkas teks yang diberi ekstensi .mp4. */
    public static function notAVideo(): string
    {
        $path = self::dir().'/bukan-video.mp4';
        if (! is_file($path)) {
            file_put_contents($path, "ini bukan video, cuma teks biasa\n");
        }

        return $path;
    }

    /** Tag metadata kontainer berkas (format.tags + tags stream) lewat ffprobe. @return array<string, mixed> */
    public static function tags(string $path): array
    {
        $ffprobe = (string) config('media.video.ffprobe', '/usr/bin/ffprobe');
        $process = new Process([$ffprobe, '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $path], null, null, null, 60);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('ffprobe gagal: '.$process->getErrorOutput());
        }
        $data = json_decode($process->getOutput(), true) ?: [];

        return $data;
    }

    /** Apakah salah satu tag (format atau stream) mengandung $needle (nama tag atau nilainya)? */
    public static function hasTag(array $probe, string $needle): bool
    {
        $needle = strtolower($needle);
        $haystacks = [(array) ($probe['format']['tags'] ?? [])];
        foreach ((array) ($probe['streams'] ?? []) as $s) {
            $haystacks[] = (array) ($s['tags'] ?? []);
        }
        foreach ($haystacks as $tags) {
            foreach ($tags as $k => $v) {
                if (str_contains(strtolower((string) $k), $needle) || str_contains(strtolower((string) $v), $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Byte 'moov' muncul sebelum 'mdat' (faststart)? */
    public static function isFaststart(string $path): bool
    {
        $bytes = (string) file_get_contents($path);
        $moov = strpos($bytes, 'moov');
        $mdat = strpos($bytes, 'mdat');

        return $moov !== false && $mdat !== false && $moov < $mdat;
    }

    /**
     * Buat baris vendor_videos status processing + unggah sumber ke r2_private palsu.
     *
     * @param  array<string, mixed>  $attrs
     */
    public static function queuedVideo(int $vendorId, string $sourcePath, array $attrs = []): VendorVideo
    {
        $key = 'videos/tmp/'.Str::uuid().'.mp4';
        $stream = fopen($sourcePath, 'rb');
        try {
            Storage::disk('r2_private')->writeStream($key, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return VendorVideo::create(array_merge([
            'vendor_id' => $vendorId,
            'tmp_key' => $key,
            'status' => VendorVideo::PROCESSING,
            'sort' => 0,
        ], $attrs));
    }

    /** @return list<string> */
    private static function sourceArgs(string $size, float $seconds): array
    {
        return [
            '-f', 'lavfi', '-i', "testsrc=size={$size}:rate=25",
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
            '-t', (string) $seconds,
        ];
    }

    /** @return list<string> */
    private static function videoOnlyArgs(string $size, float $seconds): array
    {
        return [
            '-f', 'lavfi', '-i', "testsrc=size={$size}:rate=25",
            '-t', (string) $seconds,
        ];
    }
}
