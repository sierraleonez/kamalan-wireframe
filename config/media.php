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
        'max_bytes' => 150 * 1024 * 1024,        // 150 MB
        'height' => 720,                         // hasil konversi: 720p = sisi terpendek ≤ 720 (V3)
        'upload_ttl' => 15 * 60,                 // detik; umur tautan unggah bertanda tangan (V2)
        'part_size' => 16 * 1024 * 1024,         // unggahan per bagian (V2, multipart); S3: 5 MB–5 GB
        'max_parts' => 100,                      // batas jumlah bagian satu unggahan multipart
        'tmp_retention_hours' => 24,             // sisa unggahan yang belum jadi dihapus media:prune-video-tmp
        // Jenis video yang diterima (label => MIME). Dipakai browser dan server; ekstensi kunci ikut label.
        'mime' => [
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
        ],
        // Konversi server-side (ffmpeg → 720p MP4 + sampul, App\Jobs\ProcessVendorVideo).
        // Mati (default): unggahan yang selesai langsung 'ready' dan disajikan apa adanya.
        'processing' => env('VIDEO_PROCESSING', false),
        // Alat ffmpeg untuk pemrosesan video (V3, App\Jobs\ProcessVendorVideo). Default /usr/bin
        // (server produksi); ubah lewat VIDEO_FFMPEG / VIDEO_FFPROBE kalau lokasinya lain.
        'ffmpeg' => env('VIDEO_FFMPEG', '/usr/bin/ffmpeg'),
        'ffprobe' => env('VIDEO_FFPROBE', '/usr/bin/ffprobe'),
        'nice' => 'nice',                        // ffmpeg dijalankan lewat nice -n 10 (CPU dibagi job lain); '' = tanpa nice
        'nice_level' => 10,
        'threads' => 2,                          // -threads 2: encoder dibatasi 2 utas
        'preset' => 'veryfast',                  // libx264 -preset
        'crf' => 23,                             // libx264 -crf
        'audio_bitrate' => '128k',               // -c:a aac -b:a
        'poster_seconds' => 1,                   // frame sampul; 0 kalau video lebih pendek
        'poster_max_width' => 1280,              // lebar maksimum sampul WebP (potret: sisi terpanjang juga)
        'job_timeout' => 1200,                   // harus < worker --timeout (1500)
        'job_tries' => 3,
        'job_backoff' => [30, 120],              // jeda (detik) sebelum percobaan ke-2 dan ke-3
        'tmp_dir' => 'tmp',                      // folder kerja under storage/app (storage_path('app/tmp'))
        // Pemutar (V4): rute publik /media/video/{video}[/poster] menyerahkan byte ke Caddy lewat header
        // internal X-Kamalan-Private (tautan GET R2 bertanda tangan; deploy/caddy/private-video.caddy).
        // Caddy hanya dipercaya bila membawa penanda X-Kamalan-Proxy yang sama dengan rahasia ini.
        // Isi MEDIA_VIDEO_PROXY_SECRET di .env (acak, panjang) dan pasang nilai yang sama di Caddyfile
        // (`header_up X-Kamalan-Proxy {$KAMALAN_PRIVATE_VIDEO_SECRET}`). Kosong = serah terima mati
        // (produksi: 404 untuk /media/video/...; lokal: cadangan stream).
        'proxy_secret' => env('MEDIA_VIDEO_PROXY_SECRET', ''),
        'presign_ttl' => 60,                     // detik; umur tautan GET bertanda tangan yang dipakai Caddy
        // Cadangan lokal (tanpa Caddy, HANYA APP_ENV local/testing): stream langsung dari disk supaya
        // pemutar bisa diuji. Di produksi cabang ini tidak pernah jalan (tanpa penanda Caddy → 404).
        'accel_fallback' => true,
    ],
];
