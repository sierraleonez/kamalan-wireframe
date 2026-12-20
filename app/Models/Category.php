<?php

namespace App\Models;

use App\Catalog\Catalog;
use App\Models\Concerns\FlushesCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Kategori vendor (venue, catering, …). Daftarnya tetap: filter dan tulisan per kategori ada di kode. */
class Category extends Model
{
    use FlushesCatalog;

    protected $guarded = ['id', 'slug', 'code'];

    protected $casts = ['hero_slides' => 'array', 'highlights' => 'array'];

    /** Slug kategori tidak boleh memakai kata yang sudah dipakai halaman lain (mis. "vendor" → /{type}/vendor). */
    protected static function booted(): void
    {
        static::saving(function (self $c) {
            if (in_array($c->slug, Catalog::RESERVED_CATEGORY, true)) {
                throw new \InvalidArgumentException('Slug kategori "'.$c->slug.'" dipakai halaman lain situs.');
            }
        });
    }

    /** Satuan kolom harga vendor, untuk label di admin. Sama dengan Present::priceFrom(). */
    public function priceUnitLabel(): string
    {
        return match ($this->unit) {
            'pax' => 'ribu rupiah per pax',
            'pcs' => 'ribu rupiah per pcs',
            'hari' => 'juta rupiah per hari',
            'acara' => 'juta rupiah per acara',
            default => 'juta rupiah',
        };
    }

    public function occasionLinks(): HasMany
    {
        return $this->hasMany(CategoryOccasion::class);
    }

    public function vendors(): HasMany
    {
        return $this->hasMany(Vendor::class);
    }
}
