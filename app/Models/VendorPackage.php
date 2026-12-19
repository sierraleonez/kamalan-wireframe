<?php

namespace App\Models;

use App\Models\Concerns\FlushesCatalog;
use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Gambar paket harga vendor. Setiap record satu gambar WebP. */
class VendorPackage extends Model
{
    use FlushesCatalog;

    protected $guarded = ['id'];

    const MAX_WIDTH = 1280;

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function url(): string
    {
        return ImageStore::url($this->path);
    }

    /** Hapus file dari penyimpanan. */
    protected static function booted(): void
    {
        static::deleted(function (VendorPackage $pkg) {
            ImageStore::disk()->delete($pkg->path);
        });
    }
}
