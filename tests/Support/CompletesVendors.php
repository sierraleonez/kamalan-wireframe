<?php

namespace Tests\Support;

use App\Models\Vendor;
use App\Models\VendorPhoto;

/** Admin kini mewajibkan alamat dan minimal satu foto; vendor demo belum punya keduanya. */
trait CompletesVendors
{
    protected function completeVendor(int|Vendor $vendor, bool $photo = true): Vendor
    {
        $vendor = $vendor instanceof Vendor ? $vendor : Vendor::findOrFail($vendor);
        $vendor->update(['address' => 'Jl. Contoh Raya No. 1, Jakarta Selatan']);
        if ($photo && ! $vendor->vendorPhotos()->exists()) {
            VendorPhoto::create(['vendor_id' => $vendor->id, 'path' => 'content/vendors/'.$vendor->id.'/seed', 'width' => 900, 'height' => 600, 'sort' => 1]);
        }

        return $vendor;
    }
}
