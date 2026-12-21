<?php

return [
    // Simpan katalog yang sudah dibangun di bootstrap/cache/catalog.php (ikut opcache).
    // Dimatikan saat tes supaya tiap tes membaca database-nya sendiri.
    'file_cache' => env('CATALOG_FILE_CACHE', true),

    // Pencarian global di header (card #16): kata populer yang tampil sebelum pengunjung mengetik.
    // Daftar tetap, bisa diubah di sini; kata yang tidak bisa dicari (kosong) dilewati.
    'search' => [
        'popular' => [
            'Ballroom',
            'Catering halal',
            'Rooftop',
            'Jakarta Selatan',
            'Wedding',
            'Outdoor',
        ],
    ],
];
