<?php

namespace Tests\Support;

use App\Models\Vendor;
use App\Models\VendorPhoto;

/** Admin kini mewajibkan alamat, minimal satu foto, dan (venue) Sorotan; vendor demo belum punya semuanya. */
trait CompletesVendors
{
    protected function completeVendor(int|Vendor $vendor, bool $photo = true): Vendor
    {
        $vendor = $vendor instanceof Vendor ? $vendor : Vendor::findOrFail($vendor);
        $vendor->update(['address' => 'Jl. Contoh Raya No. 1, Jakarta Selatan']);
        if ($vendor->category->slug === 'venue') {
            // Sorotan wajib untuk venue.
            $vendor->update([
                'open_from' => $vendor->open_from ?? '08:00', 'open_to' => $vendor->open_to ?? '22:00',
                'cap_max' => $vendor->cap_max ?? 300, 'setting' => $vendor->setting ?? 'indoor',
                'specs' => ($vendor->specs ?? []) + ['duration_hours' => 6],
            ]);
        }
        if ($photo && ! $vendor->vendorPhotos()->exists()) {
            VendorPhoto::create(['vendor_id' => $vendor->id, 'path' => 'content/vendors/'.$vendor->id.'/seed', 'width' => 900, 'height' => 600, 'sort' => 1]);
        }

        return $vendor;
    }
}
