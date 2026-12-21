<?php

/*
|--------------------------------------------------------------------------
| Kata populer keadaan kosong pencarian (card P3c-2)
|--------------------------------------------------------------------------
|
| Chip "Coba cari" di keadaan kosong pencarian (/?q= dengan 0 hasil) di halaman daftar.
| Daftar tetap, bisa diubah di sini; maks. 6 per kategori (EmptyState::POPULAR_LIMIT).
|
| Setiap kata harus bisa dicocokkan oleh indeks pencarian daftar (App\Catalog\Search::text):
| nama vendor, nama kategori, nama/kawasan area, dan fakta Sorotan (halal certified, indoor,
| outdoor, rooftop, sound system/lighting/AV, panggung, parkir bus, ruang transit, faktur pajak,
| catering bebas, …). Kata yang tidak ada di indeks (mis. kota di luar Jabodetabek seperti
| "Bandung", nama gaya layanan yang tidak diisi) tidak pernah cocok dan tidak ditampilkan:
| EmptyState hanya menampilkan chip yang memberi ≥ 1 hasil dengan filter aktif (aturan
| Pages::countFor yang sama dengan jalan keluar), jadi daftar ini sebaiknya berisi istilah
| yang benar-benar ada di katalog. Kata yang tidak bisa dicari (kosong/tanda baca) dilewati;
| kategori yang tidak punya daftar memakai 'default'.
|
*/

return [
    'popular' => [
        'default' => [
            'Jakarta Selatan',
            'Indoor',
            'Outdoor',
            'Ballroom',
            'Rooftop',
            'Halal',
        ],
        'venue' => [
            'Ballroom',
            'Rooftop',
            'Indoor',
            'Outdoor',
            'Kebun',
            'Pendopo',
        ],
        'catering' => [
            'Halal',
            'Jakarta Selatan',
            'Tangerang',
            'Bekasi',
            'Depok',
            'Bogor',
        ],
        'eo' => [
            'Lighting',
            'Jakarta Selatan',
            'Tangerang',
            'Bekasi',
            'Depok',
            'Bogor',
        ],
        'hiburan' => [
            'Band',
            'Jakarta Selatan',
            'Tangerang',
            'Bekasi',
            'Depok',
            'Bogor',
        ],
        'dekorasi' => [
            'Jakarta Selatan',
            'Tangerang',
            'Bekasi',
            'Depok',
            'Bogor',
            'Tangerang Selatan',
        ],
        'dokumentasi' => [
            'Jakarta Selatan',
            'Tangerang',
            'Bekasi',
            'Depok',
            'Bogor',
            'Tangerang Selatan',
        ],
        'av-produksi' => [
            'Lighting',
            'Panggung',
            'Jakarta Selatan',
            'Tangerang',
            'Bekasi',
            'Depok',
        ],
    ],
];
