<?php

namespace App\Support;

use App\Models\VendorVideo;
use Aws\S3\S3ClientInterface;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Serah terima video vendor (V4) ke nginx lewat X-Accel-Redirect.
 *
 * Laravel tidak pernah mengalirkan byte video/sampul: ia membuat tautan GET R2 bertanda tangan
 * (umur media.video.presign_ttl, default 60 dtk) lalu membalas dengan header
 *
 *   X-Accel-Redirect: /_private_r2/<host>/<path>?<query>
 *
 * nginx (deploy/nginx/private-r2.conf, location internal ^~ /_private_r2/) mengambil alamat itu,
 * memecahnya jadi https://<host><path>?<query> dan proxy_pass ke sana dengan SNI + Range. Prefix
 * "/_private_r2" tidak pernah ada di URL yang dilihat klien (hanya header internal); lokasinya
 * "internal", jadi permintaan luar ke /_private_r2/... sendiri dibalas 404 oleh nginx.
 *
 * Tanpa nginx (tes otomatis, `php artisan serve`, APP_ENV local/testing): bila MEDIA_VIDEO_ACCEL=0
 * atau tidak ada permintaan lewat nginx, controller boleh memakai streamFake() untuk mengalirkan
 * berkas dari disk (palsu di tes) dengan dukungan Range — tidak pernah dipakai di produksi.
 */
final class NginxVideo
{
    public const HEADER = 'X-Accel-Redirect';

    public const PREFIX = '/_private_r2';

    /** Header internal yang membawa prefix; nginx meneruskannya apa adanya. */
    public const PREFIX_HEADER = 'X-Accel-Prefix';

    /** Penanda dari deploy/nginx/private-r2.conf: lebih besar dari 0 berarti permintaan lewat nginx. */
    public const NGINX_HEADER = 'X-Accel-Nginx';

    /**
     * URI internal untuk nginx: prefix + '/<host><path>?<query>' dari tautan GET bertanda tangan.
     *
     * @return array{host: string, path: string, query: string, uri: string}
     */
    public static function internalUri(string $presignedUrl, ?string $prefix = null): array
    {
        $prefix = rtrim($prefix ?? (string) config('media.video.accel_prefix', self::PREFIX), '/');
        if ($prefix === '' || $prefix[0] !== '/') {
            throw new RuntimeException('Prefix X-Accel-Redirect harus diawali "/".');
        }

        $parts = parse_url($presignedUrl);
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');
        if ($host === '' || $path === '' || $query === '') {
            throw new RuntimeException('Tautan R2 bertanda tangan tidak lengkap.');
        }
        if (! preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host) || str_contains($path, '..') || preg_match('/[\s\r\n]/', $path.$query)) {
            throw new RuntimeException('Tautan R2 bertanda tangan tidak sah.');
        }

        return [
            'host' => $host,
            'path' => $path,
            'query' => $query,
            'uri' => $prefix.'/'.$host.$path.'?'.$query,
        ];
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
     * Header untuk nginx: X-Accel-Redirect + header respons yang dipakai klien.
     *
     * Content-Type, Cache-Control, dan Content-Disposition dikirim dari PHP (nginx hanya menambahkan
     * yang belum ada; lihat snippet). Laravel membiarkan klien melihat header ini seperti biasa.
     *
     * @return array<string, string>
     */
    public static function headers(string $internalUri, string $contentType, string $cacheControl, bool $inline = true): array
    {
        return [
            self::HEADER => $internalUri,
            'Content-Type' => $contentType,
            // HeaderBag Laravel mengurutkan ulang directive (max-age dulu); urutan tidak penting bagi
            // browser. String yang sama juga dikirim jalur cadangan lokal.
            'Cache-Control' => $cacheControl,
            'Content-Disposition' => $inline ? 'inline' : 'attachment',
        ];
    }

    /**
     * Apakah permintaan datang lewat nginx yang sudah memasang deploy/nginx/private-r2.conf.
     * false → tidak ada nginx (tes, `php artisan serve`); controller memakai CADANGAN lokal (hanya
     * APP_ENV local/testing).
     */
    public static function viaNginx(Request $request): bool
    {
        return (int) $request->headers->get(self::NGINX_HEADER, '0') > 0;
    }

    /** Boleh mengalirkan berkas sendiri dari disk (tanpa X-Accel): hanya di luar produksi. */
    public static function allowsLocalFallback(): bool
    {
        return ! app()->environment('production') && config('media.video.accel_fallback', true);
    }
}
