<?php

namespace App\Support;

use App\Models\VendorVideo;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Serah terima video vendor (V4) ke Caddy (deploy/caddy/private-video.caddy).
 *
 * Laravel tidak pernah mengalirkan byte video/sampul di produksi: ia membuat tautan GET R2 bertanda
 * tangan (umur media.video.presign_ttl, default 60 dtk) lalu membalas dengan header INTERNAL
 *
 *   X-Kamalan-Private:  https://<host><path>?<query>   (tautan R2 bertanda tangan)
 *   X-Kamalan-Host:     <host>[:<port>]                 (header Host ke R2 = bagian otoritas tautan)
 *   X-Kamalan-Sni:      <hostname>                      (SNI TLS ke R2, tanpa port)
 *   X-Kamalan-Upstream: <host>:<port>                   (alamat dial Caddy ke R2; 443 utk https)
 *
 * Karena Caddy 2.11 `rewrite` tidak bisa meneruskan query mentah (query dari placeholder dibuang di
 * 2.11.4 atau di-escape ulang; terbukti di produksi: R2 membalas 400 InvalidArgument karena
 * permintaan sampai tanpa tanda tangan), path dan SETIAP parameter query dikirim terpisah:
 *
 *   X-Kamalan-Path:  /<bucket>/<key>   (hanya [A-Za-z0-9._-/]; Caddy menyusun ulang dengan literal)
 *   X-Kamalan-Q-*:   nilai TERDEKODE tiap parameter (QUERY_HEADERS); Caddy meng-escape-nya lagi
 *                    (url.QueryEscape, hasil sama dengan RFC 3986 SDK untuk karakter ini) dalam
 *                    template `?name={nilai}&...` di snippet.
 *
 * Caddy (reverse_proxy 127.0.0.1:8125 → blok handle_response @kamalan_private) menangkap respons
 * itu, MEMBUANG header internal tersebut, lalu mengambil byte sendiri dari R2 lewat reverse_proxy
 * kedua (Host + SNI = host R2, Range/If-Range ikut, Content-Type/Cache-Control/Content-Disposition/
 * Content-Range dari Laravel dipertahankan, x-amz-* / Set-Cookie / Server R2 dibuang). Klien hanya
 * melihat domain kita; tautan R2 tidak pernah sampai ke browser.
 *
 * Laravel hanya membalas header serah terima bila permintaan membawa penanda dari Caddy:
 *   X-Kamalan-Proxy: <MEDIA_VIDEO_PROXY_SECRET>
 * (Caddy memasangnya lewat `header_up X-Kamalan-Proxy "{env.KAMALAN_PRIVATE_VIDEO_SECRET}"` di blok
 * reverse_proxy utama, dan menimpa header kiriman klien). Tanpa penanda di produksi rute media
 * menjawab 404 (tidak pernah mengalirkan dari PHP); di luar produksi (local/testing) ada cadangan
 * lokal stream dari disk (dengan Range) untuk tes otomatis dan `php artisan serve` — tidak pernah
 * aktif di produksi. Rahasia kosong di salah satu sisi = serah terima mati (tidak pernah "lewat
 * Caddy").
 */
final class CaddyVideo
{
    /** Header internal Laravel → Caddy: tautan GET R2 bertanda tangan (JANGAN pernah sampai ke klien). */
    public const HEADER = 'X-Kamalan-Private';

    /** Header internal Laravel → Caddy: host R2 untuk `header_up Host` (bagian otoritas tautan, termasuk port). */
    public const HOST_HEADER = 'X-Kamalan-Host';

    /** Header internal Laravel → Caddy: SNI TLS ke R2 (hostname tanpa port). */
    public const SNI_HEADER = 'X-Kamalan-Sni';

    /** Header internal Laravel → Caddy: alamat dial R2 `host:port` (port dari tautan, default 443). */
    public const UPSTREAM_HEADER = 'X-Kamalan-Upstream';

    /** Penanda dari deploy/caddy/private-video.caddy: nilainya = MEDIA_VIDEO_PROXY_SECRET. */
    public const PROXY_HEADER = 'X-Kamalan-Proxy';

    /** Header internal: path objek (/<bucket>/<key>) tanpa query. */
    public const PATH_HEADER = 'X-Kamalan-Path';

    /**
     * Parameter query tautan bertanda tangan → header internal (urutan = template di snippet Caddy).
     * Himpunan ini harus tepat sama dengan yang dibuat SDK untuk GetObject + ResponseContentType.
     */
    public const QUERY_HEADERS = [
        'response-content-type' => 'X-Kamalan-Q-Content-Type',
        'X-Amz-Content-Sha256' => 'X-Kamalan-Q-Sha256',
        'X-Amz-Algorithm' => 'X-Kamalan-Q-Algorithm',
        'X-Amz-Credential' => 'X-Kamalan-Q-Credential',
        'X-Amz-Date' => 'X-Kamalan-Q-Date',
        'X-Amz-SignedHeaders' => 'X-Kamalan-Q-Signed-Headers',
        'X-Amz-Expires' => 'X-Kamalan-Q-Expires',
        'X-Amz-Signature' => 'X-Kamalan-Q-Signature',
    ];

    /**
     * Pecah tautan GET bertanda tangan jadi host/path/query.
     *
     * @return array{host: string, hostname: string, path: string, query: string, upstream: string, params: array<string, string>}
     */
    public static function target(string $presignedUrl): array
    {
        $parts = parse_url($presignedUrl);
        $hostname = (string) ($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');
        if ($hostname === '' || $path === '' || $query === '') {
            throw new RuntimeException('Tautan R2 bertanda tangan tidak lengkap.');
        }
        if (! preg_match('#^/[A-Za-z0-9._\-]+(?:/[A-Za-z0-9._\-]+)+$#', $path)) {
            throw new RuntimeException('Path objek R2 tidak sah.');
        }
        // Host tanpa kredensial (user:pass@), tanpa port ganda; path/query tanpa CRLF/spasi/backslash.
        if (! preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.\-]{0,250}[A-Za-z0-9])?$/', $hostname)
            || str_contains($path, '..') || str_contains($path, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $path.$query)) {
            throw new RuntimeException('Tautan R2 bertanda tangan tidak sah.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== '' && $scheme !== 'https' && $scheme !== 'http') {
            throw new RuntimeException('Skema tautan R2 tidak didukung.');
        }
        // Host:port apa adanya dari tautan: tanda tangan SigV4 mengikat header Host (termasuk port
        // non-standar), jadi Host yang dikirim Caddy ke R2 harus sama persis dengan bagian otoritas
        // tautan (mis. 127.0.0.1:9443 di tes; akun.r2.cloudflarestorage.com tanpa port di produksi).
        $host = $port === null ? $hostname : $hostname.':'.$port;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new RuntimeException('Tautan R2 bertanda tangan tidak sah.');
        }

        // Alamat dial Caddy: port dari tautan; tautan https tanpa port eksplisit → 443.
        $upstream = $port === null ? $hostname.':'.($scheme === 'http' ? '80' : '443') : $host;

        return ['host' => $host, 'hostname' => $hostname, 'path' => $path, 'query' => $query, 'upstream' => $upstream, 'params' => self::params($query)];
    }

    /**
     * Parameter query terdekode, tepat sebanyak QUERY_HEADERS (tidak kurang/lebih), nilai ASCII yang
     * aman untuk header. Pengecualian bila beda: lebih baik 404 daripada kirim tautan yang ditolak R2.
     *
     * @return array<string, string>
     */
    private static function params(string $query): array
    {
        $params = [];
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $params[rawurldecode($name)] = rawurldecode($value);
        }
        if (array_diff_key($params, self::QUERY_HEADERS) !== [] || array_diff_key(self::QUERY_HEADERS, $params) !== []
            || substr_count($query, '&') + 1 !== count(self::QUERY_HEADERS)) {
            throw new RuntimeException('Parameter tautan R2 bertanda tangan tidak dikenal.');
        }
        foreach ($params as $value) {
            if ($value === '' || ! preg_match('/^[\x21-\x7e]+$/', $value)) {
                throw new RuntimeException('Nilai parameter tautan R2 tidak sah.');
            }
        }

        return $params;
    }

    /**
     * Tautan GET bertanda tangan untuk satu objek di bucket privat (disk media.video.disk).
     * Lewat klien S3 yang sama dengan unggahan (bisa ditukar di tes lewat VendorVideoUploads::fakeClient()).
     */
    public static function presignedGet(VendorVideo $video, string $key, ?string $mime = null): string
    {
        if ($key === '') {
            throw new RuntimeException('Kunci objek video kosong.');
        }
        $disk = VendorVideo::disk();   // menolak bucket kosong / sama dengan bucket publik
        $s3 = VendorVideoUploads::client();
        $ttl = max(5, (int) config('media.video.presign_ttl', 60));

        $args = ['Bucket' => VendorVideoUploads::bucket(), 'Key' => $key];
        if ($mime !== null) {
            $args['ResponseContentType'] = $mime;
        }
        $request = $s3->createPresignedRequest($s3->getCommand('GetObject', $args), now()->addSeconds($ttl));

        return (string) $request->getUri();
    }

    /**
     * Header respons serah terima: header internal untuk Caddy + header yang dilihat klien.
     *
     * Content-Type, Cache-Control, Content-Disposition dikirim dari PHP dan dipertahankan Caddy
     * (copy_response_headers di snippet). Body kosong: Caddy yang mengalirkan byte.
     *
     * @return array<string, string>
     */
    public static function headers(string $presignedUrl, string $contentType, string $cacheControl, bool $inline = true): array
    {
        $target = self::target($presignedUrl);

        return [
            self::HEADER => $presignedUrl,
            self::PATH_HEADER => $target['path'],
            self::HOST_HEADER => $target['host'],
            self::SNI_HEADER => $target['hostname'],
            self::UPSTREAM_HEADER => $target['upstream'],
            'Content-Type' => $contentType,
            'Cache-Control' => $cacheControl,
            'Content-Disposition' => $inline ? 'inline' : 'attachment',
        ] + array_combine(array_values(self::QUERY_HEADERS), array_map(fn (string $name) => $target['params'][$name], array_keys(self::QUERY_HEADERS)));
    }

    /**
     * Rahasia bersama Caddy ↔ Laravel (MEDIA_VIDEO_PROXY_SECRET). Kosong = serah terima tidak
     * diaktifkan (produksi: 404; lokal: cadangan stream).
     */
    public static function secret(): string
    {
        return (string) config('media.video.proxy_secret', '');
    }

    /**
     * Apakah permintaan datang lewat Caddy kita yang sudah memasang deploy/caddy/private-video.caddy?
     * Penanda X-Kamalan-Proxy harus SAMA PERSIS dengan rahasia di .env (perbandingan waktu-konstan);
     * klien tidak bisa memalsukannya tanpa tahu rahasia. Tanpa rahasia → selalu false.
     */
    public static function viaCaddy(Request $request): bool
    {
        $secret = self::secret();
        if ($secret === '') {
            return false;
        }
        $given = $request->headers->get(self::PROXY_HEADER, '');

        return is_string($given) && $given !== '' && hash_equals($secret, $given);
    }

    /** Boleh mengalirkan berkas sendiri dari disk (cadangan lokal): hanya di luar produksi. */
    public static function allowsLocalFallback(): bool
    {
        return ! app()->environment('production') && config('media.video.accel_fallback', true);
    }
}
