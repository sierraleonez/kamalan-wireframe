<?php

namespace App\Livewire;

use Livewire\Attributes\Url as BaseUrl;

/**
 * #[Url] yang aman untuk properti bertipe string: nilai query di alamat yang bukan string
 * (?kategori[]=venue, ?tipe[]=1) diabaikan, bukan diisi ke properti (TypeError → 500).
 * Nilai yang diabaikan berperilaku sama dengan parameter yang tidak sah: daftar tanpa filter.
 */
#[\Attribute]
class Url extends BaseUrl
{
    public function setPropertyFromQueryString()
    {
        $marker = uniqid('__no_value__', true);
        $raw = $this->getFromUrlQueryString($this->urlName(), $marker);
        // Tidak ada di alamat, atau berupa array/skalar lain: biarkan nilai awal properti.
        if ($raw !== $marker && ! is_string($raw)) {
            return;
        }

        parent::setPropertyFromQueryString();
    }
}
