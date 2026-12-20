<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Folder kerja sementara untuk pemrosesan video (V3): storage/app/tmp/video-{uuid}.
 *
 * Isinya: input (unduhan tmp_key), output.mp4 (hasil remux/transcode), poster.webp (sampul).
 * Semuanya dihapus di blok finally job, apa pun hasilnya.
 */
final class VideoTemp
{
    /**
     * Folder kerja untuk satu job: storage/app/tmp/video-{uuid}. Dibuat kalau belum ada.
     *
     * @throws RuntimeException
     */
    public static function makeDir(): string
    {
        $dir = self::base().'/video-'.Str::uuid();
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Folder kerja video tidak bisa dibuat: {$dir}");
        }

        return $dir;
    }

    /** storage/app/tmp (config media.video.tmp_dir), selalu di bawah storage/app. */
    public static function base(): string
    {
        $sub = trim((string) config('media.video.tmp_dir', 'tmp'), '/');
        $sub = $sub === '' || str_contains($sub, '..') ? 'tmp' : $sub;

        return storage_path('app/'.$sub);
    }

    /**
     * Hapus isi folder kerja lalu foldernya sendiri. Best-effort: tidak pernah melempar.
     * Dipanggil di blok finally job, jadi kegagalan tidak boleh menutupi hasil/error aslinya.
     */
    public static function removeDir(?string $dir): void
    {
        if ($dir === null || $dir === '' || ! is_dir($dir)) {
            return;
        }

        $items = @scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path) && ! is_link($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
