<?php

namespace App\Catalog;

use App\Models\Category;
use App\Models\CategoryOccasion;
use App\Models\Occasion;
use App\Models\Vendor;

/** Perubahan data bawaan yang dipakai bersama oleh migrasi (situs berjalan) dan seeder (instalasi baru). */
final class CatalogDefaults
{
    /**
     * AV / produksi tampil di semua jenis acara, dan semua vendor AV melayani semuanya.
     * Judul H1 mengikuti judul venue jenis acara itu: "Venue pernikahan" → "AV dan produksi pernikahan".
     */
    public static function avEverywhere(): void
    {
        $av = Category::where('slug', 'av-produksi')->first();
        $venue = Category::where('slug', 'venue')->first();
        if (! $av || ! $venue) {
            return;
        }

        $occasions = Occasion::orderBy('sort')->get();
        foreach ($occasions as $occ) {
            if (CategoryOccasion::where(['occasion_id' => $occ->id, 'category_id' => $av->id])->exists()) {
                continue;
            }
            $venueH1 = CategoryOccasion::where(['occasion_id' => $occ->id, 'category_id' => $venue->id])->value('h1');
            CategoryOccasion::forceCreate([
                'occasion_id' => $occ->id,
                'category_id' => $av->id,
                'h1' => 'AV dan produksi '.($venueH1 ? preg_replace('/^Venue\s+/u', '', $venueH1) : mb_strtolower($occ->name)),
                'sort' => (int) CategoryOccasion::where('occasion_id', $occ->id)->max('sort') + 1,
            ]);
        }

        foreach (Vendor::where('category_id', $av->id)->get() as $vendor) {
            $vendor->occasions()->syncWithoutDetaching($occasions->pluck('id'));
        }

        Catalog::flush();
    }

    /**
     * Kategori Souvenir (Des 2026): harga per pcs, di semua jenis acara, sebelum AV / produksi.
     * Dipanggil migrasi (situs berjalan) dan seeder (instalasi baru); aman dipanggil berulang.
     */
    public static function souvenir(): void
    {
        if (! Category::where('slug', 'venue')->exists() || Category::where('slug', 'souvenir')->exists()) {
            return;
        }
        $av = Category::where('slug', 'av-produksi')->first();
        $sort = $av ? $av->sort : (int) Category::max('sort') + 1;
        Category::where('sort', '>=', $sort)->increment('sort');
        $cat = Category::forceCreate(['slug' => 'souvenir', 'name' => 'Souvenir', 'code' => 'SVN', 'unit' => 'pcs', 'sort' => $sort]);

        $h1 = [
            'wedding' => 'Souvenir pernikahan',
            'corporate' => 'Souvenir dan merchandise kantor',
            'ulang-tahun' => 'Souvenir ulang tahun',
            'baby-kids' => 'Souvenir acara bayi & anak',
            'social-gathering' => 'Souvenir acara kumpul-kumpul',
            'perayaan' => 'Souvenir perayaan',
        ];
        foreach (Occasion::orderBy('sort')->get() as $occ) {
            // Sebelum AV / produksi di urutan kategori jenis acara itu.
            $avLink = $av ? CategoryOccasion::where(['occasion_id' => $occ->id, 'category_id' => $av->id])->first() : null;
            $at = $avLink ? $avLink->sort : (int) CategoryOccasion::where('occasion_id', $occ->id)->max('sort') + 1;
            CategoryOccasion::where('occasion_id', $occ->id)->where('sort', '>=', $at)->increment('sort');
            CategoryOccasion::forceCreate([
                'occasion_id' => $occ->id, 'category_id' => $cat->id, 'sort' => $at,
                'h1' => $h1[$occ->slug] ?? 'Souvenir '.mb_strtolower($occ->name),
            ]);
        }

        Catalog::flush();
    }

    /**
     * Dekorasi juga untuk acara kantor (corporate), Dec 2026: tautan kategori di jenis acara corporate
     * ditaruh setelah Hiburan, dan semua vendor dekorasi ikut melayani corporate. Aman dipanggil berulang.
     */
    public static function decorCorporate(): void
    {
        $dek = Category::where('slug', 'dekorasi')->first();
        $corp = Occasion::where('slug', 'corporate')->first();
        if (! $dek || ! $corp) {
            return;
        }
        if (! CategoryOccasion::where(['occasion_id' => $corp->id, 'category_id' => $dek->id])->exists()) {
            $hib = Category::where('slug', 'hiburan')->first();
            $hibLink = $hib ? CategoryOccasion::where(['occasion_id' => $corp->id, 'category_id' => $hib->id])->first() : null;
            $at = $hibLink ? $hibLink->sort + 1 : (int) CategoryOccasion::where('occasion_id', $corp->id)->max('sort') + 1;
            CategoryOccasion::where('occasion_id', $corp->id)->where('sort', '>=', $at)->increment('sort');
            CategoryOccasion::forceCreate([
                'occasion_id' => $corp->id,
                'category_id' => $dek->id,
                'h1' => 'Dekorasi acara kantor',
                'sort' => $at,
            ]);
        }
        foreach (Vendor::where('category_id', $dek->id)->get() as $vendor) {
            $vendor->occasions()->syncWithoutDetaching([$corp->id]);
        }

        Catalog::flush();
    }

    /**
     * Kategori Beauty and Styling (Des 2026): harga per acara, di semua jenis acara kecuali corporate,
     * setelah Dokumentasi. Tautan halaman listing tidak diberi judul sendiri: memakai nama kategori
     * ("Beauty and Styling di …") karena nama itu sudah berupa frasa. Aman dipanggil berulang.
     */
    public const BEAUTY_OCCASIONS = ['wedding', 'ulang-tahun', 'baby-kids', 'social-gathering', 'perayaan'];

    public static function beauty(): void
    {
        if (! Category::where('slug', 'venue')->exists() || Category::where('slug', 'beauty')->exists()) {
            return;
        }
        $doc = Category::where('slug', 'dokumentasi')->first();
        $sort = $doc ? $doc->sort + 1 : (int) Category::max('sort') + 1;
        Category::where('sort', '>=', $sort)->increment('sort');
        $cat = Category::forceCreate(['slug' => 'beauty', 'name' => 'Beauty and Styling', 'code' => 'BTY', 'unit' => 'acara', 'sort' => $sort]);

        foreach (Occasion::orderBy('sort')->get() as $occ) {
            if (! in_array($occ->slug, self::BEAUTY_OCCASIONS, true)) {
                continue;
            }
            $before = Category::where('slug', 'av-produksi')->first();
            $avLink = $before ? CategoryOccasion::where(['occasion_id' => $occ->id, 'category_id' => $before->id])->first() : null;
            $at = $avLink ? $avLink->sort : (int) CategoryOccasion::where('occasion_id', $occ->id)->max('sort') + 1;
            CategoryOccasion::where('occasion_id', $occ->id)->where('sort', '>=', $at)->increment('sort');
            CategoryOccasion::forceCreate([
                'occasion_id' => $occ->id, 'category_id' => $cat->id, 'sort' => $at,
                'h1' => self::beautyH1($occ),
            ]);
        }

        Catalog::flush();
    }

    /** Judul H1 kategori Beauty and Styling per jenis acara. */
    public static function beautyH1($occ): string
    {
        return match ($occ->slug) {
            'wedding' => 'Beauty and Styling pernikahan',
            'ulang-tahun' => 'Beauty and Styling ulang tahun',
            'baby-kids' => 'Beauty and Styling acara bayi & anak',
            'social-gathering' => 'Beauty and Styling kumpul-kumpul',
            'perayaan' => 'Beauty and Styling perayaan',
            default => 'Beauty and Styling '.mb_strtolower($occ->name),
        };
    }
}
