<?php

namespace App\Support;

use App\Models\Vendor;
use App\Models\VendorPhoto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/** Menambah foto ke vendor: dari unggahan (disk public) atau dari link, dalam semua ukuran. */
final class VendorPhotos
{
    public static function addBytes(Vendor $vendor, string $bytes, ?string $caption = null): VendorPhoto
    {
        $max = config('media.vendor_max_photos');
        if ($vendor->vendorPhotos()->count() >= $max) {
            throw new RuntimeException("Maksimal {$max} foto per vendor.");
        }

        $path = ImageStore::DIR.'/vendors/'.$vendor->id.'/'.Str::lower(Str::random(12));
        $size = ImageStore::storeVariants($bytes, $path, config('media.vendor_sizes'));

        return $vendor->vendorPhotos()->create([
            'path' => $path,
            'width' => $size['width'],
            'height' => $size['height'],
            'caption' => $caption,
            'sort' => (int) $vendor->vendorPhotos()->max('sort') + 1,
        ]);
    }

    /** Unggahan lama berupa path di penyimpanan media; file sementara dihapus setelah diproses. */
    public static function addUpload(Vendor $vendor, string $uploadPath): VendorPhoto
    {
        $disk = ImageStore::disk();
        $bytes = $disk->get($uploadPath);
        try {
            return self::addBytes($vendor, $bytes);
        } finally {
            // Di dalam transaksi: file baru dibuang setelah commit, jadi kalau di-rollback unggahan masih bisa dipakai ulang.
            DB::afterCommit(fn () => $disk->delete($uploadPath));
        }
    }

    public static function addUrl(Vendor $vendor, string $url): VendorPhoto
    {
        return self::addBytes($vendor, ImageStore::download(trim($url)));
    }

    /**
     * Foto dari formulir buat vendor: unggahan sementara dan/atau link (satu per baris).
     *
     * @param  list<mixed>  $uploads  TemporaryUploadedFile atau path di disk public
     * @return array{0:int, 1:list<string>} [jumlah foto tersimpan, pesan galat per foto]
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
        foreach (array_values(array_filter(array_map('trim', preg_split('/\R/', $urls)))) as $url) {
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
