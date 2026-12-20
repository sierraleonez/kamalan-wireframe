<?php

/**
 * Router untuk server bawaan PHP (`php artisan serve`) saat Kamalan berada di belakang Caddy.
 *
 * Sama dengan router bawaan Laravel (`vendor/laravel/framework/.../resources/server.php`), ditambah
 * satu hal: Caddy bisa memanggil url yang sama DUA kali untuk satu permintaan klien —
 *   1. Laravel (index.php) → balasan 200 + header internal X-Kamalan-Private (tautan R2);
 *   2. Caddy `handle_response` → reverse_proxy kedua ke url permintaan yang SAMA, dengan header
 *      `X-Kamalan-Private-Hop: <id>` (bukan tautan R2). Balasan kedua inilah yang dibuang oleh Caddy.
 * Tanpa penanganan, panggilan ke-2 menjalankan Laravel lagi dan membuat tautan R2 baru di setiap
 * permintaan (sia-sia). Di sini panggilan hop-2 langsung dijawab 204 tanpa bootstrap Laravel.
 *
 * Penanda hop-2 hanya berasal dari Caddy: reverse_proxy utama menulis ulang
 * `header_up X-Kamalan-Private-Hop: ...` untuk SEMUA permintaan klien (klien tidak bisa memalsukannya),
 * dan reverse_proxy pada handle_response menghapus penanda itu (`header_up -X-Kamalan-Private-Hop`).
 * Tanpa penanda hop-2, router ini identik dengan router bawaan Laravel.
 *
 * Hanya dipakai `php artisan serve` (`-t ... server.php`); PHP-FPM/Caddy produksi tidak memuat file ini.
 */
$hop = $_SERVER['HTTP_X_KAMALAN_PRIVATE_HOP'] ?? '';
if (is_string($hop) && preg_match('/^[a-f0-9]{8,64}$/', $hop) === 1) {
    http_response_code(204);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Kamalan-Private-Hop: ack');

    return true;
}

$publicPath = getcwd();

$uri = urldecode(
    parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? ''
);

// This file allows us to emulate Apache's "mod_rewrite" functionality from the
// built-in PHP web server. This provides a convenient way to test a Laravel
// application without having installed a "real" web server software here.
if ($uri !== '/' && file_exists($publicPath.$uri)) {
    return false;
}

$formattedDateTime = date('D M j H:i:s Y');

$requestMethod = $_SERVER['REQUEST_METHOD'];
$remoteAddress = $_SERVER['REMOTE_ADDR'].':'.$_SERVER['REMOTE_PORT'];

file_put_contents('php://stdout', "[$formattedDateTime] $remoteAddress [$requestMethod] URI: $uri\n");

require_once $publicPath.'/index.php';
