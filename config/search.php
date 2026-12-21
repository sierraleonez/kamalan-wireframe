<?php

return [
    // Kata populer per kategori (card P3c-2): chip "Coba cari" di keadaan kosong pencarian
    // (/?q= dengan 0 hasil) di halaman daftar. Daftar tetap, bisa diubah di sini; maks. 6 per
    // kategori (EmptyState::POPULAR_LIMIT), kata yang tidak bisa dicari (kosong) dilewati,
    // kategori yang tidak punya daftar memakai 'default'.
    'popular' => [
        'default' => [
            'Jakarta Selatan',
            'Bandung',
            'Outdoor',
        ],
        'venue' => [
            'Ballroom',
            'Rooftop',
            'Outdoor',
            'Garden',
            'Indoor',
            'Jakarta Selatan',
        ],
        'catering' => [
            'Halal',
            'Prasmanan',
            'Buffet',
            'Box nasi',
            'Tumpeng',
            'Bandung',
        ],
        'eo' => [
            'Wedding organizer',
            'Corporate',
            'Jakarta Selatan',
            'Full vendor',
            'Intimate',
            'Bandung',
        ],
        'hiburan' => [
            'Band',
            'DJ',
            'Acoustic',
            'MC',
            'Tari tradisional',
            'Jakarta Selatan',
        ],
        'dekorasi' => [
            'Bunga',
            'Tradisional',
            'Modern',
            'Jakarta Selatan',
            'Bandung',
            'Outdoor',
        ],
        'dokumentasi' => [
            'Foto',
            'Video',
            'Pre-wedding',
            'Same day edit',
            'Jakarta Selatan',
            'Bandung',
        ],
        'av-produksi' => [
            'Sound system',
            'Lighting',
            'LED screen',
            'Panggung',
            'Jakarta Selatan',
            'Bandung',
        ],
    ],
];
