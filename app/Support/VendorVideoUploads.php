<?php

namespace App\Support;

use App\Jobs\ProcessVendorVideo;
use App\Models\Vendor;
use App\Models\VendorVideo;
use Aws\S3\S3ClientInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Unggahan video vendor V2: multipart upload langsung dari browser ke R2 privat (disk r2_private)
 * lewat tautan PUT bertanda tangan. Server yang membuat multipart upload dan memilih kunci objek
 * (videos/tmp/{uuid}.{ext}); browser hanya menerima tautan UploadPart (PUT, satu kunci, umur
 * media.video.upload_ttl) dan tidak pernah menerima tautan GET.
 *
 * Satu-satunya tempat yang memanggil S3Client: dibuat dari adapter disk r2_private (bucket privat)
 * dan bisa ditukar di tes lewat VendorVideoUploads::fakeClient().
 */
final class VendorVideoUploads
{
    private static ?S3ClientInterface $client = null;

    /** Ganti klien S3 (tes). Panggil dengan null untuk kembali ke klien asli. */
    public static function fakeClient(?S3ClientInterface $client): void
    {
        self::$client = $client;
    }

    /** @deprecated pakai fakeClient(); dipertahankan untuk tes V1 */
    public static function useClient(?S3ClientInterface $client): void
    {
        self::fakeClient($client);
    }

    public static function client(): S3ClientInterface
    {
        if (self::$client !== null) {
            return self::$client;
        }

        $disk = VendorVideo::disk();   // menolak bucket kosong / sama dengan bucket publik
        $s3 = self::clientOrNull($disk);
        if (! $s3 instanceof S3ClientInterface) {
            throw new RuntimeException('Disk video tidak mendukung unggahan S3.');
        }

        return self::$client = $s3;
    }

    /** Klien S3 milik disk (kalau ada). Disk palsu di tes (Storage::fake / mock Filesystem) → null. */
    public static function clientOrNull(mixed $disk): ?S3ClientInterface
    {
        // Disk palsu di tes: mock Filesystem (V1) / Storage::fake() (FilesystemAdapter dengan driver
        // League Flysystem biasa) tidak punya klien S3 → null, jadi penghapusan lewat disk itu sendiri.
        if (! $disk instanceof \Illuminate\Filesystem\AwsS3V3Adapter && ! $disk instanceof \League\Flysystem\AwsS3V3\AwsS3V3Adapter) {
            return null;
        }
        if (! $disk instanceof Filesystem && ! method_exists($disk, 'getClient')) {
            return null;
        }
        // Storage::disk('r2_private') → Illuminate\Filesystem\AwsS3V3Adapter ($client = S3Client),
        // atau Storage::fake() → FilesystemAdapter dengan driver League\Flysystem\Filesystem (bukan S3).
        try {
            if (method_exists($disk, 'getClient')) {
                $s3 = $disk->getClient();
            } else {
                $adapter = self::readProperty($disk, 'adapter');   // League AwsS3V3Adapter di disk S3 asli
                $s3 = $adapter ? self::readProperty($adapter, 'client') : null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $s3 instanceof S3ClientInterface ? $s3 : null;
    }

    private static function readProperty(object $obj, string $name): mixed
    {
        for ($c = new \ReflectionObject($obj); $c; $c = $c->getParentClass()) {
            if ($c->hasProperty($name)) {
                $p = $c->getProperty($name);
                $p->setAccessible(true);

                return $p->getValue($obj);
            }
        }

        return null;
    }

    public static function bucket(): string
    {
        $name = config('media.video.disk', 'r2_private');
        $bucket = (string) config("filesystems.disks.{$name}.bucket", '');
        if ($bucket === '') {
            throw new RuntimeException('R2_PRIVATE_BUCKET belum diisi.');
        }

        return $bucket;
    }

    /** Ukuran bagian (byte) dan jumlah bagian untuk satu file. @return array{0:int, 1:int} */
    public static function partPlan(int $bytes): array
    {
        $part = max(5 * 1024 * 1024, (int) config('media.video.part_size', 16 * 1024 * 1024));
        $parts = max(1, (int) ceil($bytes / $part));

        return [$part, $parts];
    }

    public static function maxParts(): int
    {
        return max(1, (int) config('media.video.max_parts', 100));
    }

    public static function maxBytes(): int
    {
        return (int) config('media.video.max_bytes', 150 * 1024 * 1024);
    }

    /** Konversi server-side (ffmpeg) aktif? Default tidak: unggahan selesai langsung 'ready'. */
    public static function processingEnabled(): bool
    {
        return (bool) config('media.video.processing', false);
    }

    public static function maxPerVendor(): int
    {
        return (int) config('media.video.max_per_vendor', 3);
    }

    /** Jumlah video yang dihitung terhadap batas: semua yang sudah siap dan yang masih diunggah/diproses. */
    public static function activeCountForVendor(int $vendorId): int
    {
        return VendorVideo::query()
            ->where('vendor_id', $vendorId)
            ->whereIn('status', [VendorVideo::UPLOADING, VendorVideo::PROCESSING, VendorVideo::READY])
            ->count();
    }

    public static function activeCountForToken(string $token): int
    {
        return VendorVideo::query()
            ->whereNull('vendor_id')
            ->where('upload_token', $token)
            ->whereIn('status', [VendorVideo::UPLOADING, VendorVideo::PROCESSING, VendorVideo::READY])
            ->count();
    }

    /** @return list<string> MIME yang diterima (dari config media.video.mime). */
    public static function acceptedMimes(): array
    {
        return array_values((array) config('media.video.mime', ['mp4' => 'video/mp4', 'webm' => 'video/webm']));
    }

    /** Ekstensi kunci untuk MIME yang diterima, atau null. Kunci selalu dipilih server dari daftar ini. */
    public static function extensionFor(?string $mime): ?string
    {
        $ext = array_search(strtolower(trim((string) $mime)), (array) config('media.video.mime', []), true);

        return $ext === false ? null : $ext;
    }

    /**
     * Mulai unggahan untuk vendor yang sudah ada (halaman edit).
     *
     * @return array{video: VendorVideo, parts: list<array{part:int, url:string}>, part_size:int, part_count:int, expires_at:string}
     *
     * @throws VideoLimitException
     */
    public static function start(Vendor $vendor, string $mime, int $bytes, ?int $duration = null): array
    {
        self::validateSize($bytes, $duration);

        return DB::transaction(function () use ($vendor, $mime, $bytes) {
            // Kunci baris vendor: dua permintaan bersamaan menghitung bergantian, bukan bersamaan.
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->first();

            return self::createUpload($vendor, $mime, $bytes, null, self::activeCountForVendor($vendor->id));
        });
    }

    /**
     * Mulai unggahan untuk halaman buat vendor (vendor belum ada): baris ditautkan ke upload_token
     * milik formulir; batas dihitung dari unggahan dengan token itu.
     *
     * @return array{video: VendorVideo, parts: list<array{part:int, url:string}>, part_size:int, part_count:int, expires_at:string}
     *
     * @throws VideoLimitException
     */
    public static function startForToken(string $token, string $mime, int $bytes, ?int $duration = null): array
    {
        self::validateSize($bytes, $duration);

        return DB::transaction(function () use ($token, $mime, $bytes) {
            return self::createUpload(null, $mime, $bytes, $token, self::activeCountForToken($token));
        });
    }

    /** @throws VideoLimitException */
    private static function validateSize(int $bytes, ?int $duration): void
    {
        if ($bytes < 1) {
            throw new VideoLimitException('File video kosong.', 422);
        }
        if ($bytes > self::maxBytes()) {
            throw new VideoLimitException('File lebih dari '.self::mbLabel(self::maxBytes()).'.', 422);
        }
        [, $count] = self::partPlan($bytes);
        if ($count > self::maxParts()) {
            throw new VideoLimitException('File terlalu besar untuk diunggah.', 422);
        }
        $maxSeconds = (int) config('media.video.max_seconds', 180);
        if ($duration !== null && $duration > $maxSeconds) {
            throw new VideoLimitException("Durasi video lebih dari {$maxSeconds} detik.", 422);
        }
    }

    /** @throws VideoLimitException */
    private static function createUpload(?Vendor $vendor, string $mime, int $bytes, ?string $token, int $count): array
    {
        $ext = self::extensionFor($mime);
        if ($ext === null) {
            throw new VideoLimitException('Format video tidak didukung. Pakai MP4 atau WebM.', 422);
        }
        if ($count >= self::maxPerVendor()) {
            throw new VideoLimitException('Maksimal '.self::maxPerVendor().' video per vendor.', 422);
        }

        $key = 'videos/tmp/'.Str::uuid().'.'.$ext;
        $bucket = self::bucket();
        $s3 = self::client();

        $created = $s3->createMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'ContentType' => $mime]);
        $uploadId = (string) ($created['UploadId'] ?? '');
        if ($uploadId === '') {
            throw new RuntimeException('CreateMultipartUpload tidak mengembalikan UploadId.');
        }

        try {
            $video = VendorVideo::create([
                'vendor_id' => $vendor?->id,
                'upload_token' => $vendor ? null : $token,
                'tmp_key' => $key,
                'mime' => $mime,
                's3_upload_id' => $uploadId,
                'status' => VendorVideo::UPLOADING,
                'expected_bytes' => $bytes,
                'sort' => $vendor ? (int) $vendor->videos()->max('sort') + 1 : 0,
            ]);
        } catch (Throwable $e) {
            self::abortMultipartRaw($bucket, $key, $uploadId);
            throw $e;
        }

        return self::presignParts($video);
    }

    /** Tautan PUT bertanda tangan untuk setiap bagian (hanya UploadPart, satu kunci, umur upload_ttl). */
    private static function presignParts(VendorVideo $video): array
    {
        $bucket = self::bucket();
        $s3 = self::client();
        $ttl = max(30, (int) config('media.video.upload_ttl', 15 * 60));
        $expires = now()->addSeconds($ttl);
        [$part, $count] = self::partPlan(max(1, (int) $video->expected_bytes));
        $parts = [];
        for ($n = 1; $n <= $count; $n++) {
            $command = $s3->getCommand('UploadPart', [
                'Bucket' => $bucket,
                'Key' => $video->tmp_key,
                'UploadId' => $video->s3_upload_id,
                'PartNumber' => $n,
            ]);
            $request = $s3->createPresignedRequest($command, $expires);
            $parts[] = ['part' => $n, 'url' => (string) $request->getUri()];
        }

        return [
            'video' => $video,
            'parts' => $parts,
            'part_size' => $part,
            'part_count' => $count,
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /**
     * Selesaikan unggahan yang sudah berstatus uploading: CompleteMultipartUpload → HeadObject → cek
     * ukuran → status processing → job (hanya untuk baris yang sudah punya vendor). Kegagalan S3 atau
     * file kelebihan ukuran: objek dihapus, baris ditandai failed dengan alasan, dan VideoLimitException.
     *
     * @param  list<array{0:int, 1:string}>  $parts  pasangan [partNumber, etag] berurutan
     *
     * @throws VideoLimitException
     */
    public static function finish(VendorVideo $video, array $parts): VendorVideo
    {
        $bucket = self::bucket();
        $s3 = self::client();
        $complete = array_map(fn ($p) => ['PartNumber' => (int) $p[0], 'ETag' => (string) $p[1]], $parts);

        try {
            $s3->completeMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $video->tmp_key,
                'UploadId' => $video->s3_upload_id,
                'MultipartUpload' => ['Parts' => $complete],
            ]);
            $head = $s3->headObject(['Bucket' => $bucket, 'Key' => $video->tmp_key]);
        } catch (Throwable $e) {
            report($e);
            self::failAndClean($video, 'Unggahan gagal diselesaikan. Coba unggah ulang.');
            throw new VideoLimitException('Unggahan gagal diselesaikan. Coba unggah ulang.', 422);
        }

        $size = (int) ($head['ContentLength'] ?? 0);
        if ($size > self::maxBytes()) {
            $video->bytes = $size;
            self::failAndClean($video, 'File lebih dari '.self::mbLabel(self::maxBytes()));
            throw new VideoLimitException('File lebih dari '.self::mbLabel(self::maxBytes()).'.', 422);
        }

        if (! self::processingEnabled()) {
            // Tanpa konversi server-side: objek unggahan langsung jadi video siap tayang.
            $video->forceFill([
                'bytes' => $size,
                'status' => VendorVideo::READY,
                'key' => $video->tmp_key,
                'tmp_key' => null,
                'error' => null,
            ])->save();

            return $video;
        }

        $video->forceFill([
            'bytes' => $size,
            'status' => VendorVideo::PROCESSING,
            'error' => null,
        ])->save();

        // Untuk halaman buat vendor, job dikirim setelah vendor tersimpan (attachToVendor).
        if ($video->vendor_id !== null) {
            ProcessVendorVideo::dispatch($video);
        }

        return $video;
    }

    /** Hapus objek yang sudah terlanjur masuk + tandai baris gagal dengan alasan yang terlihat admin. */
    public static function failAndClean(VendorVideo $video, string $reason): void
    {
        self::deleteObjectQuietly((string) $video->tmp_key);
        $video->forceFill(['status' => VendorVideo::FAILED, 'error' => $reason])->save();
    }

    public static function deleteObjectQuietly(string $key): void
    {
        if ($key === '') {
            return;
        }
        try {
            self::client()->deleteObject(['Bucket' => self::bucket(), 'Key' => $key]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Batalkan multipart yang belum selesai (dipanggil model saat baris unggahan dihapus). */
    public static function abortMultipart(VendorVideo $video): void
    {
        self::abortMultipartRaw(self::bucket(), (string) $video->tmp_key, (string) $video->s3_upload_id);
    }

    /** Batalkan unggahan yang masih berjalan: AbortMultipartUpload, lalu hapus barisnya. */
    public static function abort(VendorVideo $video): void
    {
        if ($video->status === VendorVideo::UPLOADING) {
            self::abortMultipartRaw(self::bucket(), (string) $video->tmp_key, (string) $video->s3_upload_id);
        }
        $video->delete();
    }

    private static function abortMultipartRaw(string $bucket, string $key, string $uploadId): void
    {
        if ($key === '' || $uploadId === '') {
            return;
        }
        try {
            self::client()->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (Throwable $e) {
            // Sudah selesai/tidak ada: bukan galat yang perlu menghentikan pembersihan.
            Log::info('abortMultipartUpload dilewati', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Tautkan video dari halaman buat vendor (milik upload_token ini) ke vendor yang baru dibuat, lalu
     * kirim job pemrosesannya. Hanya unggahan yang sudah selesai diunggah (status processing/ready) yang
     * ikut; unggahan yang masih berjalan (uploading) dibiarkan telantar di tokennya untuk di-prune.
     *
     * @return int jumlah video yang ditautkan
     */
    public static function attachToVendor(Vendor $vendor, string $token): int
    {
        $rows = VendorVideo::query()
            ->whereNull('vendor_id')
            ->where('upload_token', $token)
            ->whereIn('status', [VendorVideo::PROCESSING, VendorVideo::READY])
            ->orderBy('id')
            ->get();

        $attached = 0;
        $max = self::maxPerVendor();

        foreach ($rows as $video) {
            if ($attached >= $max) {
                break;
            }
            $video->forceFill([
                'vendor_id' => $vendor->id,
                'upload_token' => null,
                'sort' => $attached,
            ])->save();
            if (self::processingEnabled() && $video->status === VendorVideo::PROCESSING) {
                ProcessVendorVideo::dispatch($video);
            }
            $attached++;
        }

        return $attached;
    }

    /** Label MB yang ramah: 500 MB, 12,5 MB, … */
    public static function mbLabel(int $bytes): string
    {
        $mb = $bytes / (1024 * 1024);

        return (abs($mb - round($mb)) < 0.0001 ? (string) (int) round($mb) : number_format($mb, 1, ',', '.')).' MB';
    }
}
