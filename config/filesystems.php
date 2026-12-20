<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Cloudflare R2 (S3-compatible) untuk foto vendor dan foto beranda. Dipakai kalau MEDIA_DISK=r2.
        // R2_PUBLIC_URL = alamat publik bucket (r2.dev atau subdomain sendiri), tanpa garis miring di akhir.
        'r2' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),   // https://<account-id>.r2.cloudflarestorage.com
            'url' => env('R2_PUBLIC_URL'),
            'use_path_style_endpoint' => true,
            'throw' => true,
            'report' => false,
        ],

        // Cloudflare R2 PRIVAT untuk video vendor (config/media.php → 'video'). Hanya server ini yang
        // boleh membaca: tidak ada 'url', visibility privat, dan tidak pernah dipakai untuk URL publik.
        // Pakai kredensial/endpoint R2_PRIVATE_* kalau diisi (bucket privat terpisah), selain itu ikut R2_*.
        // Akses klien hanya lewat tautan unggah bertanda tangan (V2) dan rute pemutar (V4) di server kita.
        // R2_PRIVATE_DRIVER=local + R2_PRIVATE_ROOT: HANYA untuk uji lokal/Playwright tanpa jaringan
        // (berkas video uji dibaca cadangan lokal pemutar V4 dari folder biasa); produksi tetap s3.
        'r2_private' => array_merge([
            'driver' => 's3',
            'key' => env('R2_PRIVATE_ACCESS_KEY_ID') ?: env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_PRIVATE_SECRET_ACCESS_KEY') ?: env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_PRIVATE_BUCKET'),
            'endpoint' => env('R2_PRIVATE_ENDPOINT') ?: env('R2_ENDPOINT'),   // https://<account-id>.r2.cloudflarestorage.com
            'visibility' => 'private',
            'use_path_style_endpoint' => true,
            'throw' => true,
            'report' => false,
        ], env('R2_PRIVATE_DRIVER') === 'local' ? [
            'driver' => 'local',
            'root' => env('R2_PRIVATE_ROOT') ?: storage_path('app/private'),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ] : []),

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
