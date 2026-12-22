<?php

namespace Tests\Feature;

use App\Support\VideoFfmpeg;
use Tests\TestCase;

/**
 * Tes murni untuk App\Support\VideoFfmpeg: aturan ukuran/transcode, urutan argumen ffmpeg
 * (remux, transcode, sampul), pembuangan metadata, dan jalur biner dari config. Tidak butuh
 * ffmpeg sungguhan.
 */
class VideoFfmpegTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Tes ini menguji jalur konversi ffmpeg V3: nyalakan konversi server-side (default mati).
        config(['media.video.processing' => true]);
    }

    private function video(int $w = 1280, int $h = 720, string $codec = 'h264', string $pix = 'yuv420p'): array
    {
        return ['codec' => $codec, 'width' => $w, 'height' => $h, 'pix_fmt' => $pix, 'sar' => '1:1'];
    }

    private function audio(string $codec = 'aac', int $channels = 2): array
    {
        return ['codec' => $codec, 'channels' => $channels];
    }

    /** Ambil nilai opsi setelah flag pertama, mulai dari indeks $from. */
    private function valueAfter(array $args, string $flag, int $from = 0): ?string
    {
        for ($i = $from; $i < count($args) - 1; $i++) {
            if ($args[$i] === $flag) {
                return $args[$i + 1];
            }
        }

        return null;
    }

    private function indexOf(array $args, string $needle): ?int
    {
        $i = array_search($needle, $args, true);

        return $i === false ? null : (int) $i;
    }

    public function test_ffmpeg_and_ffprobe_paths_are_configurable_with_server_defaults(): void
    {
        $this->assertSame('/usr/bin/ffmpeg', config('media.video.ffmpeg'));
        $this->assertSame('/usr/bin/ffprobe', config('media.video.ffprobe'));
        $this->assertSame(1200, config('media.video.job_timeout'));
        $this->assertSame(3, config('media.video.job_tries'));

        $savedFfmpeg = $_ENV['VIDEO_FFMPEG'] ?? null;
        $savedProbe = $_ENV['VIDEO_FFPROBE'] ?? null;
        try {
            putenv('VIDEO_FFMPEG=/opt/custom/ffmpeg');
            putenv('VIDEO_FFPROBE=/opt/custom/ffprobe');
            $_ENV['VIDEO_FFMPEG'] = $_SERVER['VIDEO_FFMPEG'] = '/opt/custom/ffmpeg';
            $_ENV['VIDEO_FFPROBE'] = $_SERVER['VIDEO_FFPROBE'] = '/opt/custom/ffprobe';

            $cfg = require config_path('media.php');
            $this->assertSame('/opt/custom/ffmpeg', $cfg['video']['ffmpeg']);
            $this->assertSame('/opt/custom/ffprobe', $cfg['video']['ffprobe']);
        } finally {
            foreach (['VIDEO_FFMPEG' => $savedFfmpeg, 'VIDEO_FFPROBE' => $savedProbe] as $k => $v) {
                if ($v === null) {
                    putenv($k);
                    unset($_ENV[$k], $_SERVER[$k]);
                } else {
                    putenv("$k=$v");
                    $_ENV[$k] = $_SERVER[$k] = $v;
                }
            }
        }

        config(['media.video.ffmpeg' => '/custom/bin/ffmpeg', 'media.video.ffprobe' => '/custom/bin/ffprobe']);
        $real = new VideoFfmpeg;
        $this->assertSame('/custom/bin/ffmpeg', $real->ffmpegPath());
        $this->assertSame('/custom/bin/ffprobe', $real->ffprobePath());
    }

    public function test_fake_ffmpeg_records_arguments_without_running_the_binary(): void
    {
        $fake = VideoFfmpeg::fake();
        $fake->runFfmpeg(['-i', 'in.mp4', 'out.mp4']);
        $fake->runFfmpeg(['-ss', '1.000', 'x.webp']);
        $this->assertSame([['-i', 'in.mp4', 'out.mp4'], ['-ss', '1.000', 'x.webp']], $fake->recorded());
    }

    public function test_nice_prefix_uses_nice_n_10_when_nice_exists(): void
    {
        $prefix = VideoFfmpeg::nicePrefix();
        if (VideoFfmpeg::findOnPath('nice') === null && ! is_executable('/usr/bin/nice') && ! is_executable('/bin/nice')) {
            $this->assertSame([], $prefix, 'tanpa nice di sistem: ffmpeg dijalankan langsung');
            $this->markTestIncomplete('nice tidak tersedia di sistem ini');
        }
        $this->assertSame('-n', $prefix[1] ?? null);
        $this->assertSame('10', $prefix[2] ?? null);
        $this->assertTrue(is_executable($prefix[0]), 'biner nice harus ada');
    }

    public function test_output_size_rule_caps_the_shorter_side_at_720_with_even_dimensions(): void
    {
        $cases = [
            // [lebar sumber, tinggi sumber, lebar harapan, tinggi harapan]
            [1920, 1080, 1280, 720],     // lanskap 16:9 → sisi terpendek (tinggi) 720
            [3840, 2160, 1280, 720],     // 4K 16:9 → tinggi 720
            [1440, 1080, 960, 720],      // 4:3 → tinggi 720
            [1280, 720, 1280, 720],      // sudah pas (tidak diubah)
            [640, 360, 640, 360],        // ≤ 720 tidak diperbesar
            [642, 361, 640, 360],        // tinggi ganjil diturunkan 1 px; lebar ikut rasio (genap ke bawah)
            [1080, 1920, 720, 1280],     // potret 9:16 → sisi terpendek (lebar) 720, tinggi 1280
            [720, 1280, 720, 1280],      // potret 9:16 sudah pas (tidak diubah)
            [1080, 1350, 720, 900],      // potret 4:5 → 720×900
            [720, 720, 720, 720],        // persegi sudah pas
            [1080, 1080, 720, 720],      // persegi > 720 → 720×720
            [1280, 721, 1278, 720],      // tinggi 721 → 720, lebar ikut rasio (genap)
            [721, 1280, 720, 1278],      // potret tinggi 721 → lebar 720, tinggi ikut rasio (genap)
            [701, 1280, 700, 1278],      // potret ganjil: lebar 701 → 700 (genap ke bawah), tinggi ikut rasio
        ];

        foreach ($cases as [$sw, $sh, $ew, $eh]) {
            [$w, $h] = VideoFfmpeg::outputSize($sw, $sh, 720);
            $this->assertSame([$ew, $eh], [$w, $h], "ukuran {$sw}x{$sh}");
            $this->assertSame(0, $w % 2, 'lebar harus genap');
            $this->assertSame(0, $h % 2, 'tinggi harus genap');
            $this->assertLessThanOrEqual(720, min($w, $h), 'sisi terpendek hasil selalu ≤ 720');
            $this->assertLessThanOrEqual($sw, $w, 'lebar tidak pernah diperbesar');
            $this->assertLessThanOrEqual($sh, $h, 'tinggi tidak pernah diperbesar');
            // Rasio dipertahankan dalam toleransi pembulatan genap (< 2 px per sisi).
            $this->assertLessThan(2.0, abs($w * $sh - $sw * $h) / $sh, "rasio {$sw}x{$sh}");
        }
    }

    public function test_remux_is_only_for_h264_up_to_720p_with_aac_or_silent(): void
    {
        $this->assertFalse(VideoFfmpeg::needsTranscode($this->video(1280, 720), $this->audio('aac')), 'H.264 720p + AAC → remux');
        $this->assertFalse(VideoFfmpeg::needsTranscode($this->video(640, 360), $this->audio('aac')), 'H.264 360p + AAC → remux');
        $this->assertFalse(VideoFfmpeg::needsTranscode($this->video(640, 360), null), 'H.264 360p tanpa audio → remux');
        $this->assertFalse(VideoFfmpeg::needsTranscode($this->video(720, 1280), $this->audio('aac')), 'H.264 potret 720×1280 + AAC → remux');
        $this->assertFalse(VideoFfmpeg::needsTranscode($this->video(720, 900), null), 'H.264 potret 720×900 tanpa audio → remux');

        $this->assertTrue(VideoFfmpeg::needsTranscode($this->video(1280, 720, 'hevc'), $this->audio('aac')), 'HEVC → transcode');
        $this->assertTrue(VideoFfmpeg::needsTranscode($this->video(1280, 720, 'vp9'), $this->audio('aac')), 'VP9 → transcode');
        $this->assertTrue(VideoFfmpeg::needsTranscode($this->video(1920, 1080), $this->audio('aac')), 'H.264 > 720p → transcode');
        $this->assertTrue(VideoFfmpeg::needsTranscode($this->video(1080, 1920), $this->audio('aac')), 'H.264 potret 1080×1920 (sisi terpendek 1080 > 720) → transcode');
        $this->assertTrue(VideoFfmpeg::needsTranscode($this->video(1280, 720), $this->audio('mp3')), 'audio bukan AAC → transcode');
        $this->assertTrue(VideoFfmpeg::needsTranscode($this->video(1280, 720, 'h264', 'yuv422p'), $this->audio('aac')), 'pix_fmt bukan 4:2:0 → transcode');
        $this->assertTrue(VideoFfmpeg::needsTranscode($this->video(641, 360), null), 'dimensi ganjil → transcode');
    }

    public function test_remux_arguments_copy_both_streams_strip_metadata_and_faststart(): void
    {
        $ff = new VideoFfmpeg;
        $args = $ff->remuxArgs('/tmp/in.mov', '/tmp/out.mp4', true);

        $this->assertNull($this->indexOf($args, '-vf'), 'remux tidak memakai filter video');
        $this->assertNull($this->indexOf($args, 'libx264'), 'remux tidak libx264');
        $copy = $this->indexOf($args, '-c');
        $this->assertNotNull($copy);
        $this->assertSame('copy', $args[$copy + 1]);
        $this->assertSame('+faststart', $this->valueAfter($args, '-movflags'));
        $this->assertSame(['0:v:0', '0:a:0'], $this->mapTargets($args));
        foreach (['-map_metadata' => '-1', '-map_chapters' => '-1', '-map_metadata:s' => '-1', '-map_metadata:g' => '-1'] as $flag => $val) {
            $this->assertSame($val, $this->valueAfter($args, $flag), "remux harus menyertakan {$flag} {$val}");
        }
        // -i input sebelum opsi keluaran; berkas output paling akhir.
        $this->assertLessThan($this->indexOf($args, '-c'), $this->indexOf($args, '-i'));
        $this->assertSame('/tmp/out.mp4', end($args));
        $this->assertSame('/tmp/in.mov', $this->valueAfter($args, '-i'));
    }

    public function test_remux_without_audio_drops_the_audio_track(): void
    {
        $ff = new VideoFfmpeg;
        $args = $ff->remuxArgs('/tmp/in.mp4', '/tmp/out.mp4', false);

        $this->assertSame(['0:v:0'], $this->mapTargets($args));
        $this->assertNotNull($this->indexOf($args, '-an'));
        $this->assertSame('copy', $this->valueAfter($args, '-c'));
    }

    public function test_transcode_arguments_use_libx264_veryfast_crf23_720_scale_aac_128k_and_strip_metadata(): void
    {
        $ff = new VideoFfmpeg;
        $args = $ff->transcodeArgs('/tmp/in.mov', '/tmp/out.mp4', $this->video(1920, 1080, 'hevc'), $this->audio('aac', 2));

        $this->assertSame('libx264', $this->valueAfter($args, '-c:v'));
        $this->assertSame('veryfast', $this->valueAfter($args, '-preset'));
        $this->assertSame('23', $this->valueAfter($args, '-crf'));
        $this->assertSame('yuv420p', $this->valueAfter($args, '-pix_fmt'));
        $this->assertSame('aac', $this->valueAfter($args, '-c:a'));
        $this->assertSame('128k', $this->valueAfter($args, '-b:a'));
        $this->assertSame('+faststart', $this->valueAfter($args, '-movflags'));
        $this->assertSame('2', $this->valueAfter($args, '-ac'));

        $vf = (string) $this->valueAfter($args, '-vf');
        $this->assertStringStartsWith('scale=1280:720:', $vf);

        // -threads 2 untuk encoder (sebelum -i) dan -filter_threads 2.
        $iPos = $this->indexOf($args, '-i');
        $this->assertSame('2', $this->valueAfter($args, '-threads'));
        $this->assertLessThan($iPos, $this->indexOf($args, '-threads'), '-threads sebelum -i (opsi masukan/decoder)');
        $this->assertSame('2', $this->valueAfter($args, '-filter_threads'));

        $this->assertSame(['0:v:0', '0:a:0'], $this->mapTargets($args));
        foreach (['-map_metadata' => '-1', '-map_chapters' => '-1', '-map_metadata:s' => '-1', '-map_metadata:g' => '-1'] as $flag => $val) {
            $this->assertSame($val, $this->valueAfter($args, $flag), "transcode harus menyertakan {$flag} {$val}");
        }
        // Opsi metadata sebelum -vf/-c:v dan sebelum berkas keluaran.
        $this->assertLessThan($this->indexOf($args, '-vf'), $this->indexOf($args, '-map_metadata'));
        $this->assertSame('/tmp/out.mp4', end($args));
    }

    public function test_transcode_of_a_portrait_video_scales_to_720x1280_and_keeps_mono_audio_mono(): void
    {
        $ff = new VideoFfmpeg;
        $args = $ff->transcodeArgs('/tmp/in.mp4', '/tmp/out.mp4', $this->video(1080, 1920, 'h264'), $this->audio('aac', 1));

        $this->assertStringStartsWith('scale=720:1280:', (string) $this->valueAfter($args, '-vf'));
        $this->assertSame('1', $this->valueAfter($args, '-ac'));
    }

    public function test_transcode_without_audio_has_no_audio_track(): void
    {
        $ff = new VideoFfmpeg;
        $args = $ff->transcodeArgs('/tmp/in.mp4', '/tmp/out.mp4', $this->video(1080, 1920, 'h264'), null);

        $this->assertSame(['0:v:0'], $this->mapTargets($args));
        $this->assertNotNull($this->indexOf($args, '-an'));
        $this->assertNull($this->valueAfter($args, '-c:a'));
    }

    public function test_poster_arguments_take_a_frame_at_one_second_or_zero_and_cap_width_at_1280_webp(): void
    {
        $ff = new VideoFfmpeg;

        $long = $ff->posterArgs('/tmp/in.mp4', '/tmp/p.webp', 10.5, $this->video(1920, 1080));
        $this->assertSame('1.000', $this->valueAfter($long, '-ss'));
        $this->assertSame('libwebp', $this->valueAfter($long, '-c:v'));
        $this->assertSame('webp', $this->valueAfter($long, '-f'));
        $this->assertSame('1', $this->valueAfter($long, '-frames:v'));
        $this->assertSame('0:v:0', $this->valueAfter($long, '-map'));
        $this->assertSame('-1', $this->valueAfter($long, '-map_metadata'));
        $this->assertSame('scale=1280:720:flags=bicubic,setsar=1', $this->valueAfter($long, '-vf'));
        $ssPos = $this->indexOf($long, '-ss');
        $this->assertLessThan($this->indexOf($long, '-i'), $ssPos, '-ss sebelum -i (seek cepat)');

        // Video lebih pendek dari 1 dtk: bingkai pertama.
        $short = $ff->posterArgs('/tmp/in.mp4', '/tmp/p.webp', 0.5, $this->video(640, 360));
        $this->assertNull($this->indexOf($short, '-ss'), 'video < 1 dtk → tanpa -ss (detik 0)');
        $this->assertSame('scale=640:360:flags=bicubic,setsar=1', $this->valueAfter($short, '-vf'));

        // Sumber > 1280 lebar tapi pendek (anamorphic/panorama): lebar sampul tetap ≤ 1280.
        $wide = $ff->posterArgs('/tmp/in.mp4', '/tmp/p.webp', 10, $this->video(2560, 720));
        $this->assertSame('scale=1280:360:flags=bicubic,setsar=1', $this->valueAfter($wide, '-vf'));

        // Potret 1080×1920: lebar ≤ 1280, tapi sisi terpanjang (tinggi) juga dibatasi 1280 → 720×1280.
        $portrait = $ff->posterArgs('/tmp/in.mp4', '/tmp/p.webp', 10, $this->video(1080, 1920));
        $this->assertSame('scale=720:1280:flags=bicubic,setsar=1', $this->valueAfter($portrait, '-vf'));
        // Potret kecil 640×1136: tidak diperbesar oleh batas 1280.
        $smallPortrait = $ff->posterArgs('/tmp/in.mp4', '/tmp/p.webp', 10, $this->video(640, 1136));
        $this->assertSame('scale=640:1136:flags=bicubic,setsar=1', $this->valueAfter($smallPortrait, '-vf'));
    }

    public function test_strip_arguments_remove_container_stream_and_chapter_metadata(): void
    {
        $args = VideoFfmpeg::stripArgs();

        $this->assertSame('-1', $this->valueAfter($args, '-map_metadata'), 'metadata kontainer/global');
        $this->assertSame('-1', $this->valueAfter($args, '-map_metadata:s'), 'metadata stream (termasuk handler_name/location)');
        $this->assertSame('-1', $this->valueAfter($args, '-map_chapters'));
    }

    /** @return list<string> nilai setelah tiap -map */
    private function mapTargets(array $args): array
    {
        $out = [];
        foreach ($args as $i => $a) {
            if ($a === '-map' && isset($args[$i + 1])) {
                $out[] = $args[$i + 1];
            }
        }

        return $out;
    }
}
