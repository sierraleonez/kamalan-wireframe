<?php

return [
    // Penyimpanan semua foto konten (vendor, hero, jenis acara, kategori): 'public' (server ini) atau 'r2'.
    // Pindah ke R2: isi R2_* di .env, jalankan `php artisan media:copy public r2`, lalu set MEDIA_DISK=r2.
    'disk' => env('MEDIA_DISK', 'public'),

    // Lebar tiap ukuran foto vendor (px); tidak pernah diperbesar.
    'vendor_sizes' => ['card' => 640, 'gallery' => 1280, 'full' => 2048],

    'vendor_max_photos' => 30,

    // Foto di ulasan pengunjung: kecil untuk daftar, besar untuk penampil layar penuh.
    'review_sizes' => ['thumb' => 400, 'full' => 1600],

    'review_max_photos' => 5,

    // Video vendor (V1: unggah & penyimpanan; V2 tautan unggah bertanda tangan, V3 ffmpeg, V4 pemutar).
    // File hidup di disk r2_private (config/filesystems.php); tidak pernah diakses langsung oleh publik.
    'video' => [
        'disk' => 'r2_private',
        'max_per_vendor' => 3,                   // video siap per vendor
        'max_seconds' => 180,                    // 3 menit
        'max_bytes' => 500 * 1024 * 1024,        // 500 MB
        'height' => 720,                         // hasil konversi: 720p H.264 (V3)
        'upload_ttl' => 15 * 60,                 // detik; umur tautan unggah bertanda tangan (V2)
        'part_size' => 16 * 1024 * 1024,         // unggahan per bagian (V2, multipart); S3: 5 MB–5 GB
        'max_parts' => 100,                      // batas jumlah bagian satu unggahan multipart
        'tmp_retention_hours' => 24,             // sisa unggahan yang belum jadi dihapus media:prune-video-tmp
        // Jenis video yang diterima (label => MIME). Dipakai browser dan server; ekstensi kunci ikut label.
        'mime' => [
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
        ],
    ],
];
