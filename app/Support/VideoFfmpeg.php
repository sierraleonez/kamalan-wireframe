<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Pembungkus ffprobe/ffmpeg untuk ProcessVendorVideo (V3). Semua perintah lewat Symfony Process
 * dengan daftar argumen (tanpa shell, tanpa string perintah yang dirangkai): nama berkas,
 * metadata, dan isi lain dari video tidak pernah ditafsirkan oleh shell.
 *
 * Jalur biner dari config media.video (ffmpeg/ffprobe, default /usr/bin/...). Di tes bisa diganti
 * lewat fake() (ffmpeg direkam, ffprobe tetap sungguhan), fakeWithProbe() (ffprobe & ffmpeg palsu),
 * atau realWithProbe() (ffprobe palsu, ffmpeg sungguhan).
 */
final class VideoFfmpeg
{
    /** Batas atas ffprobe (metadata video di disk lokal tetap cepat). */
    public const PROBE_TIMEOUT = 120;

    /** Batas atas ffmpeg: di bawah timeout job (1200 dtk) supaya unggah + pembersihan masih dapat waktu. */
    public const FFMPEG_TIMEOUT = 1080;

    /** Batas jumlah karakter stderr ffmpeg yang disimpan. */
    private const MAX_STDERR = 4000;

    /** @var array{files?: array<string, string>, results?: array<string, array{exit:int, stderr:string}>, empty?: list<string>}|null */
    private ?array $fakeOutput = null;

    /** @var array<string, mixed>|null hasil ffprobe mentah (format JSON) untuk berkas sumber, khusus tes */
    private ?array $rawProbe = null;

    /**
     * @param  list<list<string>>|null  $commands  perekam argumen ffmpeg (null = ffmpeg sungguhan)
     * @param  array<string, mixed>|null  $probeResult  hasil probe palsu untuk berkas sumber (null = ffprobe sungguhan)
     * @param  array<string, mixed>|null  $probeFinal  hasil probe palsu untuk hasil akhir (null = ffprobe sungguhan)
     * @param  int  $timeoutOverride  batas waktu ffmpeg (dtk) khusus tes; 0 = FFMPEG_TIMEOUT
     * @param  array<string, mixed>|null  $rawProbe  keluaran ffprobe JSON mentah untuk sumber (lewat jalur parsing asli)
     */
    public function __construct(
        private ?array $commands = null,
        private ?array $probeResult = null,
        private ?array $probeFinal = null,
        private int $timeoutOverride = 0,
        ?array $rawProbe = null,
    ) {
        $this->rawProbe = $rawProbe;
    }

    /** Untuk tes: ffmpeg tidak dijalankan; argumennya direkam. ffprobe tetap jalan sungguhan. */
    public static function fake(): self
    {
        return new self([]);
    }

    /**
     * Untuk tes: ffprobe mengembalikan JSON MENTAH (mis. ffprobe asli dengan stream attached_pic
     * saja), ffmpeg SUNGGUHAN. Argumen ffmpeg tidak direkam.
     *
     * @param  array<string, mixed>  $raw  keluaran `ffprobe -print_format json` (streams + format)
     */
    public static function realWithRawProbe(array $raw): self
    {
        return new self(null, null, null, 0, $raw);
    }

    /**
     * Untuk tes: ffprobe palsu, ffmpeg SUNGGUHAN (mis. uji ffmpeg menolak berkas rusak). Argumen
     * ffmpeg tidak direkam.
     *
     * @param  array<string, mixed>  $probe  array{video, audio, duration, container?, tags?}
     */
    public static function realWithProbe(array $probe): self
    {
        return new self(null, self::normalizeProbe($probe));
    }

    /**
     * Untuk tes: ffmpeg direkam (tidak menulis berkas) dan ffprobe mengembalikan $probe untuk
     * berkas sumber serta $final untuk hasil akhir (default: sama dengan $probe).
     *
     * $output (opsional) meniru hasil ffmpeg palsu:
     *   ['files' => [keluaran.mp4 => 'isi', poster.webp => 'isi'], 'results' => [0 => ['exit'=>1,'stderr'=>'...']]]
     * diindeks per jenis keluaran: mp4, webp (default sukses tapi berkas BERKAS ditulis kecil supaya
     * job lanjut ke probeFinal + unggah; tanpa berkas nyata ffmpeg tidak sungguhan dijalankan).
     *
     * @param  array<string, mixed>  $probe  array{video, audio, duration, container?, tags?}
     * @param  array<string, mixed>|null  $final
     * @param  array{files?: array<string, string>, results?: array<string, array{exit:int, stderr:string}>, empty?: list<string>}|null  $output
     */
    public static function fakeWithProbe(array $probe, ?array $final = null, ?array $output = null): self
    {
        $fake = new self([], self::normalizeProbe($probe), self::normalizeProbe($final ?? $probe));
        $fake->fakeOutput = $output;

        return $fake;
    }

    /**
     * Tulis berkas keluaran palsu (atau kembalikan hasil gagal) untuk satu panggilan ffmpeg palsu.
     *
     * @param  list<string>  $args
     * @return array{exit:int, stderr:string}
     */
    private function fakeFfmpegResult(array $args, array $output): array
    {
        $path = (string) end($args);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $result = $output['results'][$ext] ?? ['exit' => 0, 'stderr' => ''];
        if (($result['exit'] ?? 0) !== 0) {
            return ['exit' => (int) $result['exit'], 'stderr' => (string) ($result['stderr'] ?? '')];
        }
        // Sukses: tulis berkas keluaran palsu (kecuali diminta kosong/tidak ditulis).
        if (! in_array($ext, $output['empty'] ?? [], true)) {
            @file_put_contents($path, $output['files'][$ext] ?? ("berkas-{$ext}-palsu"));
        }

        return ['exit' => 0, 'stderr' => ''];
    }

    /** @return list<list<string>>|null argumen ffmpeg yang direkam (null = tidak palsu) */
    public function recorded(): ?array
    {
        return $this->commands;
    }

    public function ffmpegPath(): string
    {
        return (string) config('media.video.ffmpeg', '/usr/bin/ffmpeg');
    }

    public function ffprobePath(): string
    {
        return (string) config('media.video.ffprobe', '/usr/bin/ffprobe');
    }

    /**
     * Baca metadata berkas video: stream video, stream audio, format, dan tag tingkat-kontainer.
     *
     * @return array{
     *     video: array{codec:string, width:int, height:int, pix_fmt:string, sar:string},
     *     audio: array{codec:string, channels:int}|null,
     *     duration: float,
     *     container: string,
     *     tags: array<string, string>
     * }
     *
     * @throws VideoProcessingException isi berkas tidak bisa dibaca / bukan video
     */
    public function probe(string $path): array
    {
        return $this->probeFile($path, $this->probeResult);
    }

    /** Probe hasil akhir (keluaran ffmpeg). Saat palsu memakai $probeFinal. */
    public function probeFinal(string $path): array
    {
        return $this->probeFile($path, $this->probeFinal);
    }

    /**
     * @param  array<string, mixed>|null  $fake
     * @return array{video: array{codec:string, width:int, height:int, pix_fmt:string, sar:string}, audio: array{codec:string, channels:int}|null, duration: float, container: string, tags: array<string, string>}
     */
    private function probeFile(string $path, ?array $fake): array
    {
        if ($fake !== null) {
            return $fake;
        }

        if ($this->rawProbe !== null) {
            $data = $this->rawProbe;
        } else {
            $result = $this->run([$this->ffprobePath(), '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $path], self::PROBE_TIMEOUT);
            // ffprobe gagal / JSON rusak = isi berkas bukan video (bukan galat sistem).
            $data = $result['exit'] === 0 ? json_decode($result['stdout'], true) : null;
            if (! is_array($data)) {
                throw new VideoProcessingException(self::probeFailureMessage());
            }
        }

        return self::parseProbe($data);
    }

    /**
     * @param  array<string, mixed>  $data  keluaran `ffprobe -print_format json -show_format -show_streams`
     * @return array{video: array{codec:string, width:int, height:int, pix_fmt:string, sar:string}, audio: array{codec:string, channels:int}|null, duration: float, container: string, tags: array<string, string>}
     */
    private static function parseProbe(array $data): array
    {
        $streams = is_array($data['streams'] ?? null) ? array_values($data['streams']) : [];
        $format = is_array($data['format'] ?? null) ? $data['format'] : [];

        $video = null;
        $videoDuration = null;
        $audio = null;
        foreach ($streams as $s) {
            if (! is_array($s)) {
                continue;
            }
            $type = $s['codec_type'] ?? '';
            if ($type === 'video' && $video === null) {
                // Sampul yang tertanam di MP4/MOV (cover art, attached_pic) bukan stream video.
                if ((int) ($s['disposition']['attached_pic'] ?? 0) === 1) {
                    continue;
                }
                $video = [
                    'codec' => strtolower((string) ($s['codec_name'] ?? '')),
                    'width' => (int) ($s['width'] ?? 0),
                    'height' => (int) ($s['height'] ?? 0),
                    'pix_fmt' => strtolower((string) ($s['pix_fmt'] ?? '')),
                    'sar' => (string) ($s['sample_aspect_ratio'] ?? ''),
                ];
                $videoDuration = $s['duration'] ?? null;
            } elseif ($type === 'audio' && $audio === null) {
                $audio = [
                    'codec' => strtolower((string) ($s['codec_name'] ?? '')),
                    'channels' => (int) ($s['channels'] ?? 0),
                ];
            }
        }

        $tags = [];
        if (is_array($format['tags'] ?? null)) {
            foreach ($format['tags'] as $k => $v) {
                $tags[strtolower((string) $k)] = (string) $v;
            }
        }

        return [
            'video' => $video ?? ['codec' => '', 'width' => 0, 'height' => 0, 'pix_fmt' => '', 'sar' => ''],
            'audio' => $audio,
            'duration' => self::number($format['duration'] ?? null) ?: self::number($videoDuration),
            'container' => strtolower((string) ($format['format_name'] ?? '')),
            'tags' => $tags,
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{video: array{codec:string, width:int, height:int, pix_fmt:string, sar:string}, audio: array{codec:string, channels:int}|null, duration: float, container: string, tags: array<string, string>}
     */
    private static function normalizeProbe(array $p): array
    {
        $v = is_array($p['video'] ?? null) ? $p['video'] : [];
        $a = is_array($p['audio'] ?? null) ? $p['audio'] : null;

        return [
            'video' => [
                'codec' => strtolower((string) ($v['codec'] ?? '')),
                'width' => (int) ($v['width'] ?? 0),
                'height' => (int) ($v['height'] ?? 0),
                'pix_fmt' => strtolower((string) ($v['pix_fmt'] ?? 'yuv420p')),
                'sar' => (string) ($v['sar'] ?? '1:1'),
            ],
            'audio' => $a === null ? null : [
                'codec' => strtolower((string) ($a['codec'] ?? 'aac')),
                'channels' => (int) ($a['channels'] ?? 2),
            ],
            'duration' => (float) ($p['duration'] ?? 0.0),
            'container' => strtolower((string) ($p['container'] ?? 'mp4')),
            'tags' => is_array($p['tags'] ?? null) ? $p['tags'] : [],
        ];
    }

    /**
     * Perlu transcode? Tidak, kalau H.264 yuv420p dengan audio AAC (atau tanpa audio) dan
     * dimensinya sudah sesuai aturan outputSize (sisi terpendek ≤ media.video.height, keduanya
     * genap) → cukup remux -c copy.
     *
     * @param  array{codec:string, width:int, height:int, pix_fmt:string, sar:string}  $video
     * @param  array{codec:string, channels:int}|null  $audio
     */
    public static function needsTranscode(array $video, ?array $audio): bool
    {
        $max = self::maxSide();
        $w = $video['width'];
        $h = $video['height'];

        if ($video['codec'] !== 'h264' || $video['width'] < 1 || $video['height'] < 1) {
            return true;
        }
        if (! in_array($video['pix_fmt'], ['yuv420p', 'yuvj420p'], true)) {
            return true;
        }
        if ($audio !== null && $audio['codec'] !== 'aac') {
            return true;
        }
        // Dimensi harus sudah sesuai aturan keluaran (sisi terpendek ≤ 720, keduanya genap); kalau tidak → transcode.
        if (self::outputSize($w, $h, $max) !== [$w, $h]) {
            return true;
        }

        // H.264 High tidak boleh berukuran makroblock lebih dari batas level 3.1 (mis. 1920×1088).
        return $w * $h > 921_600;
    }

    private static function maxSide(): int
    {
        return max(2, (int) config('media.video.height', 720));
    }

    /**
     * ATURAN UKURAN KELUARAN (H = media.video.height = 720): "720p" = SISI TERPENDEK ≤ H.
     *   Sisi terpendek keluaran = min(H, sisi terpendek sumber): tidak pernah > 720 dan tidak pernah
     *   diperbesar. Sisi terpanjang = sisi terpanjang × sisi_terpendek_out / sisi_terpendek_sumber,
     *   dibulatkan ke BAWAH ke genap (keduanya genap, syarat yuv420p); rasio dipertahankan (< 1 px).
     *     - lanskap 1920×1080 → 1280×720; 3840×2160 → 1280×720; 4:3 1440×1080 → 960×720
     *     - sudah kecil 640×360 → 640×360 (tidak diperbesar)
     *     - potret 1080×1920 → 720×1280; 720×1280 → tetap 720×1280; 1080×1350 → 720×900
     *     - persegi 1080×1080 → 720×720; 720×720 → tetap
     *     - ganjil 642×361 → 640×360
     *   Sisi terpendek hasil selalu ≤ 720 untuk lanskap, persegi, maupun potret.
     */
    public static function outputSize(int $width, int $height, int $max): array
    {
        $width = max(1, $width);
        $height = max(1, $height);
        if ($max % 2 === 1) {
            $max--;
        }
        $portrait = $height > $width;
        $short = min($width, $height);
        $long = max($width, $height);
        $outShort = self::even(min($max, $short));
        // Pembagian pada sisi terpendek genap supaya rasio mengikuti sisi akhir.
        $outLong = self::even((int) round($long * $outShort / $short));

        return $portrait ? [$outShort, $outLong] : [$outLong, $outShort];
    }

    public static function scaleFilter(array $video): string
    {
        $max = max(2, (int) config('media.video.height', 720));
        [$w, $h] = self::outputSize($video['width'], $video['height'], $max);

        // setsar=1: piksel persegi (SAR anamorphic sumber tidak dipertahankan; bingkai sudah diskalakan sesuai rasio tampak).
        return "scale={$w}:{$h}:flags=bicubic,setsar=1";
    }

    /**
     * Argumen ffmpeg REMUX: H.264 ≤ 720p (+ AAC/tanpa audio) → -c copy tanpa filter video,
     * metadata + bab + stream metadata dibuang, faststart, mp4.
     */
    public function remuxArgs(string $input, string $output, bool $hasAudio): array
    {
        $args = [
            '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-i', $input,
            '-map', '0:v:0',
            ...($hasAudio ? ['-map', '0:a:0'] : ['-an']),
            ...self::stripArgs(),
        ];

        return [
            ...$args,
            '-c', 'copy',
            '-movflags', '+faststart',
            '-f', 'mp4',
            $output,
        ];
    }

    /**
     * Argumen ffmpeg TRANSCODE: libx264 veryfast crf 23 yuv420p + skala 720, audio AAC 128k
     * (mono tetap mono, lainnya stereo), metadata/bab/stream metadata dibuang, faststart, mp4.
     *
     * @param  array{codec:string, width:int, height:int, pix_fmt:string, sar:string}  $video
     * @param  array{codec:string, channels:int}|null  $audio
     */
    public function transcodeArgs(string $input, string $output, array $video, ?array $audio): array
    {
        $args = [
            '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-threads', $this->threads(), '-filter_threads', $this->threads(),
            '-i', $input,
            '-map', '0:v:0',
            ...($audio !== null ? ['-map', '0:a:0'] : ['-an']),
            ...self::stripArgs(),
            '-vf', self::scaleFilter($video),
            '-c:v', 'libx264',
            '-preset', (string) config('media.video.preset', 'veryfast'),
            '-crf', (string) (int) config('media.video.crf', 23),
            '-pix_fmt', 'yuv420p',
            '-profile:v', 'high',
        ];

        if ($audio !== null) {
            $args = [
                ...$args,
                '-c:a', 'aac',
                '-b:a', (string) config('media.video.audio_bitrate', '128k'),
                '-ac', (string) ($audio['channels'] === 1 ? 1 : 2),
            ];
        }

        return [
            ...$args,
            '-movflags', '+faststart',
            '-f', 'mp4',
            $output,
        ];
    }

    /**
     * Argumen ffmpeg SAMPUL: satu bingkai di poster_seconds, atau detik 0 kalau video lebih
     * pendek; WebP; lebar ≤ poster_max_width (tidak pernah diperbesar; tinggi ikut rasio, genap);
     * untuk potret sisi terpanjang (tinggi) juga ≤ poster_max_width.
     *
     * @param  array{codec:string, width:int, height:int, pix_fmt:string, sar:string}  $video
     */
    public function posterArgs(string $input, string $output, float $duration, array $video): array
    {
        $seconds = max(0.0, (float) config('media.video.poster_seconds', 1));
        // Video yang durasinya <= poster_seconds (mis. 0,9 dtk): bingkai pertama (detik 0).
        $at = $duration <= $seconds ? 0.0 : $seconds;
        $max = max(2, (int) config('media.video.poster_max_width', 1280));

        [$w, $h] = self::posterSize($video['width'], $video['height'], $max);
        $scale = "scale={$w}:{$h}:flags=bicubic,setsar=1";

        return [
            '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-threads', $this->threads(), '-filter_threads', $this->threads(),
            ...($at > 0 ? ['-ss', sprintf('%.3f', $at)] : []),
            '-i', $input,
            '-map', '0:v:0',
            '-an', '-sn', '-dn',
            ...self::stripArgs(),
            '-vf', $scale,
            '-frames:v', '1',
            '-c:v', 'libwebp',
            '-quality', '82',
            '-f', 'webp',
            $output,
        ];
    }

    /**
     * Ukuran sampul: lebar ≤ poster_max_width (tidak pernah diperbesar), dan untuk potret sisi
     * TERPANJANG (tinggi) juga ≤ poster_max_width. Keduanya genap, rasio dipertahankan.
     *
     * @return array{0:int, 1:int} [lebar, tinggi]
     */
    public static function posterSize(int $width, int $height, int $max): array
    {
        $srcW = max(1, $width);
        $srcH = max(1, $height);
        // Lebar ≤ poster_max_width (tidak diperbesar, genap), tinggi ikut rasio.
        $w = self::even(min($max, $srcW));
        $h = self::even(max(2, (int) round($w * $srcH / $srcW)));
        // Potret: sisi terpanjang (tinggi) dibatasi poster_max_width juga.
        if ($srcH > $srcW && $h > self::even($max)) {
            $h = self::even($max);
            $w = self::even(max(2, (int) round($h * $srcW / $srcH)));
        }

        return [$w, $h];
    }

    /**
     * Buang semua metadata: kontainer (location/©xyz, judul, komentar), chapter, metadata global
     * (-map_metadata -1), dan metadata per-stream (-map_metadata:s -1, mis. handler_name).
     * Location iPhone/Android ada di tag txng (3gp) atau ©xyz (mp4/mov) tingkat format/stream.
     */
    public static function stripArgs(): array
    {
        return [
            '-map_metadata', '-1',
            '-map_chapters', '-1',
            '-map_metadata:s', '-1',
            '-map_metadata:g', '-1',
        ];
    }

    /**
     * Jalankan ffmpeg (dengan nice -n 10 kalau tersedia) atau rekam argumennya saat fake().
     *
     * @param  list<string>  $args  argumen setelah nama biner ffmpeg
     * @return array{exit:int, stderr:string}
     *
     * @throws VideoProcessingException ffmpeg menolak video (isi tidak bisa dikonversi; tidak diulang)
     * @throws RuntimeException ffmpeg habis waktu (galat sistem; job boleh diulang)
     */
    public function runFfmpeg(array $args, ?int $timeout = null): array
    {
        if ($this->commands !== null) {
            $this->commands[] = $args;
            // Probe palsu + output palsu ($this->fakeOutput): tes tanpa ffmpeg sungguhan.
            if ($this->fakeOutput !== null) {
                return $this->fakeFfmpegResult($args, $this->fakeOutput);
            }

            return ['exit' => 0, 'stderr' => ''];
        }

        $timeout ??= $this->timeoutOverride > 0 ? $this->timeoutOverride : self::FFMPEG_TIMEOUT;
        $result = $this->run([...self::nicePrefix(), $this->ffmpegPath(), ...$args], $timeout);
        if ($result['exit'] === 0) {
            return $result;
        }
        $message = self::ffmpegFailureMessage($result['exit'], $result['stderr']);
        if ($result['exit'] === 124) {
            throw new RuntimeException($message);
        }

        throw new VideoProcessingException($message);
    }

    /**
     * Prefix nice -n 10 untuk ffmpeg (tanpa shell). Kalau `nice` tidak ada di sistem, ffmpeg
     * dijalankan langsung: nice hanya sopan-sopan memakai CPU (2 core dibagi), bukan syarat benar.
     *
     * @return list<string>
     */
    public static function nicePrefix(): array
    {
        $nice = trim((string) config('media.video.nice', 'nice'));
        if ($nice === '') {
            return [];
        }
        $level = (string) max(0, (int) config('media.video.nice_level', 10));
        $candidates = str_contains($nice, '/')
            ? [$nice]
            : [self::findOnPath($nice), '/usr/bin/nice', '/bin/nice', '/usr/local/bin/nice'];
        foreach ($candidates as $bin) {
            if (is_string($bin) && $bin !== '' && is_executable($bin)) {
                return [$bin, '-n', $level];
            }
        }

        return [];
    }

    /** Cari biner di PATH (tanpa shell `command -v`); null kalau tidak ada. */
    public static function findOnPath(string $name): ?string
    {
        if (str_contains($name, '/')) {
            return is_executable($name) ? $name : null;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $candidate = rtrim($dir, '/').'/'.$name;
            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Jalankan satu proses tanpa shell. Timeout: proses dibunuh, exit 124 + stderr 'timed out'.
     *
     * @param  list<string>  $command
     * @return array{exit:int, stderr:string, stdout:string}
     */
    private function run(array $command, int $timeout): array
    {
        $process = new Process($command, null, null, null, (float) $timeout);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['exit' => 124, 'stderr' => "timed out after {$timeout}s", 'stdout' => ''];
        }

        return [
            'exit' => (int) ($process->getExitCode() ?? -1),
            'stderr' => self::tail((string) $process->getErrorOutput()),
            'stdout' => (string) $process->getOutput(),
        ];
    }

    private function threads(): string
    {
        return (string) max(1, (int) config('media.video.threads', 2));
    }

    private static function even(int $n): int
    {
        $n = max(2, $n);

        return $n - ($n % 2);
    }

    private static function number(mixed $v): float
    {
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) {
            return (float) $v;
        }

        return 0.0;
    }

    private static function tail(string $text): string
    {
        $text = trim($text);

        return strlen($text) > self::MAX_STDERR ? '…'.substr($text, -self::MAX_STDERR) : $text;
    }

    public static function probeFailureMessage(): string
    {
        return 'File bukan video yang bisa diproses. Unggah file MP4, MOV, atau WebM.';
    }

    public static function ffmpegFailureMessage(int $exit, string $stderr): string
    {
        if ($exit === 124 || str_contains($stderr, 'timed out')) {
            return 'Konversi video melebihi batas waktu.';
        }
        $first = '';
        foreach (explode("\n", $stderr) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $first = $line;
                break;
            }
        }
        $detail = $first !== '' ? ' ('.mb_substr($first, 0, 160).')' : '';

        return "Video gagal dikonversi ke 720p{$detail}. Coba unggah ulang dengan format MP4, MOV, atau WebM.";
    }
}
