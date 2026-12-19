<?php

namespace App\Support;

use App\Models\Vendor;
use App\Models\VendorPackage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/** Menambah gambar paket harga ke vendor. */
final class VendorPackages
{
    /** Simpan satu gambar paket dari bytes. */
    public static function addBytes(Vendor $vendor, string $bytes, ?string $caption = null): VendorPackage
    {
        $path = ImageStore::DIR.'/packages/'.$vendor->id.'/'.Str::lower(Str::random(12)).'.webp';
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            throw new RuntimeException('File itu bukan gambar yang bisa dibaca (pakai JPG, PNG, atau WebP).');
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $nw = min($w, VendorPackage::MAX_WIDTH);
        $nh = (int) round($h * $nw / $w);
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagewebp($dst, null, 80);
        $webp = ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        ImageStore::disk()->put($path, $webp);

        return $vendor->vendorPackages()->create([
            'path' => $path,
            'caption' => $caption,
            'sort' => (int) $vendor->vendorPackages()->max('sort') + 1,
        ]);
    }

    /** Dari unggahan file sementara. */
    public static function addUpload(Vendor $vendor, string $uploadPath): VendorPackage
    {
        $disk = ImageStore::disk();
        $bytes = $disk->get($uploadPath);
        try {
            return self::addBytes($vendor, $bytes);
        } finally {
            DB::afterCommit(fn () => $disk->delete($uploadPath));
        }
    }

    /** Dari URL. */
    public static function addUrl(Vendor $vendor, string $url): VendorPackage
    {
        return self::addBytes($vendor, ImageStore::download(trim($url)));
    }

    /**
     * Dari formulir: unggahan sementara dan/atau link.
     *
     * @param  list<mixed>  $uploads
     * @return array{0:int, 1:list<string>}
     */
    public static function addFromForm(Vendor $vendor, array $uploads, string $urls): array
    {
        $added = 0;
        $errors = [];
        $jobs = [];
        foreach ($uploads as $file) {
            if (is_string($file)) {
                $jobs[] = [basename($file), fn () => self::addUpload($vendor, $file)];
            } elseif ($file instanceof TemporaryUploadedFile && $file->exists()) {
                $jobs[] = [$file->getClientOriginalName(), function () use ($vendor, $file) {
                    $bytes = $file->get();
                    try {
                        return self::addBytes($vendor, $bytes);
                    } finally {
                        DB::afterCommit(fn () => $file->delete());
                    }
                }];
            }
        }
        foreach (array_values(array_filter(array_map('trim', preg_split('/\\R/', $urls)))) as $url) {
            $jobs[] = [$url, fn () => self::addUrl($vendor, $url)];
        }
        foreach ($jobs as [$label, $add]) {
            try {
                $add();
                $added++;
            } catch (RuntimeException $e) {
                $errors[] = $label.': '.$e->getMessage();
            }
        }

        return [$added, $errors];
    }
}
