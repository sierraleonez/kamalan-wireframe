<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Jobs\ProcessVendorVideo;
use App\Models\Category;
use App\Models\Occasion;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorVideo;
use App\Support\VendorVideoUploads;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\S3ClientInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mockery;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

/**
 * V2: unggahan video multipart bertanda tangan ke R2 privat (klien S3 palsu, tanpa jaringan).
 */
class VendorVideoUploadTest extends TestCase
{
    use CompletesVendors;

    private Vendor $vendor;

    private User $admin;

    /** Akun pengunjung (masuk lewat Google/kode email, is_admin false): tidak boleh menyentuh endpoint admin. */
    private User $visitor;

    /** @var list<array{0:string, 1:array}> panggilan API S3 yang tercatat */
    public array $s3Calls = [];

    /** Ukuran objek yang dilaporkan HeadObject setelah Complete. */
    public int $headBytes = 3 * 1024 * 1024 + 100;

    /** Ukuran objek sampul (kunci poster_key sementara); null = tidak ada di bucket (HeadObject 404). */
    public ?int $posterHeadBytes = null;

    private int $uploadSeq = 0;

    /** Argumen GetObject terakhir yang ditandatangani (respons Caddy). */
    public array $presignArgs = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.r2.bucket' => 'public-bucket', 'filesystems.disks.r2_private.bucket' => 'private-bucket']);
        Storage::fake('r2_private');   // tidak pernah menyentuh bucket sungguhan
        Queue::fake();
        $this->admin = User::factory()->create();
        $this->visitor = User::factory()->visitor()->create();
        $this->actingAs($this->admin);
        $this->vendor = $this->completeVendor(104);

    }

    protected function tearDown(): void
    {
        VendorVideoUploads::fakeClient(null);
        parent::tearDown();
    }

    /** Klien S3 palsu: mencatat perintah, membuat UploadId, menandatangani UploadPart (PUT, satu kunci). */
    private function fakeS3(array $overrides = []): S3ClientInterface
    {
        $s3 = Mockery::mock(S3ClientInterface::class);
        $default = fn (string $name) => ! array_key_exists($name, $overrides);

        if ($default('createMultipartUpload')) $s3->shouldReceive('createMultipartUpload')->andReturnUsing(function (array $args) {
            $this->s3Calls[] = ['CreateMultipartUpload', $args];

            return new Result(['UploadId' => 'up-'.(++$this->uploadSeq), 'Key' => $args['Key'], 'Bucket' => $args['Bucket']]);
        });
        $s3->shouldReceive('getCommand')->andReturnUsing(function (string $name, array $args) {
            $command = Mockery::mock(CommandInterface::class);
            $command->shouldReceive('getName')->andReturn($name);
            $command->shouldReceive('toArray')->andReturn($args);
            $command->shouldReceive('offsetGet')->andReturnUsing(fn ($k) => $args[$k] ?? null);
            $command->shouldReceive('offsetExists')->andReturnUsing(fn ($k) => array_key_exists($k, $args));

            return $command;
        });
        $s3->shouldReceive('createPresignedRequest')->andReturnUsing(function (CommandInterface $command, $expires) {
            $args = $command->toArray();
            if ($command->getName() === 'PutObject') {
                // Tautan PUT sampul: satu kunci, umur sama dengan bagian (upload_ttl), PUT saja.
                $this->s3Calls[] = ['PutObject', $args + ['expires' => $expires->getTimestamp(), 'expires_at' => $expires]];
                $q = http_build_query(['X-Amz-Expires' => 900, 'X-Amz-Signature' => 'sig'.md5(json_encode($args))]);

                return new PsrRequest('PUT', 'https://acc.r2.cloudflarestorage.com/private-bucket/'.$args['Key'].'?'.$q);
            }
            if ($command->getName() !== 'UploadPart') {
                // GetObject (serah terima Caddy): tautan GET, bukan UploadPart.
                $this->presignArgs = $args;
                $q = http_build_query([
                    'response-content-type' => $args['ResponseContentType'] ?? 'application/octet-stream',
                    'X-Amz-Content-Sha256' => 'UNSIGNED-PAYLOAD', 'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
                    'X-Amz-Credential' => 'key/20261221/auto/s3/aws4_request', 'X-Amz-Date' => '20261221T000000Z',
                    'X-Amz-SignedHeaders' => 'host', 'X-Amz-Expires' => 60, 'X-Amz-Signature' => 'sig'.md5(json_encode($args)),
                ]);

                return new PsrRequest('GET', 'https://acc.r2.cloudflarestorage.com/private-bucket/'.$args['Key'].'?'.$q);
            }
            $this->s3Calls[] = ['UploadPart', $args + ['expires' => $expires->getTimestamp(), 'expires_at' => $expires]];
            $q = http_build_query(['partNumber' => $args['PartNumber'], 'uploadId' => $args['UploadId'], 'X-Amz-Expires' => 900, 'X-Amz-Signature' => 'sig'.md5(json_encode($args))]);

            return new PsrRequest('PUT', 'https://acc.r2.cloudflarestorage.com/private-bucket/'.$args['Key'].'?'.$q);
        });
        if ($default('completeMultipartUpload')) $s3->shouldReceive('completeMultipartUpload')->andReturnUsing(function (array $args) {
            $this->s3Calls[] = ['CompleteMultipartUpload', $args];

            return new Result(['Key' => $args['Key'], 'ETag' => '"final"']);
        });
        $s3->shouldReceive('abortMultipartUpload')->andReturnUsing(function (array $args) {
            $this->s3Calls[] = ['AbortMultipartUpload', $args];

            return new Result([]);
        });
        $s3->shouldReceive('headObject')->andReturnUsing(function (array $args) {
            $this->s3Calls[] = ['HeadObject', $args];
            // Objek sampul (kunci .webp/.jpg): ada hanya bila $posterHeadBytes diisi.
            if (preg_match('/\.(webp|jpg)$/', (string) ($args['Key'] ?? ''))) {
                if ($this->posterHeadBytes === null) {
                    throw new \Aws\S3\Exception\S3Exception('Not Found', Mockery::mock(CommandInterface::class), ['code' => '404', 'response' => new \GuzzleHttp\Psr7\Response(404)]);
                }

                return new Result(['ContentLength' => $this->posterHeadBytes]);
            }

            return new Result(['ContentLength' => $this->headBytes]);
        });
        $s3->shouldReceive('deleteObject')->andReturnUsing(function (array $args) {
            $this->s3Calls[] = ['DeleteObject', $args];

            return new Result([]);
        });
        $s3->shouldReceive('deleteObjects')->andReturnUsing(function (array $args) {
            $this->s3Calls[] = ['DeleteObjects', $args];

            return new Result([]);
        });
        foreach ($overrides as $name => $fn) {
            $s3->shouldReceive($name)->andReturnUsing($fn);
        }

        VendorVideoUploads::fakeClient($s3);

        return $s3;
    }

    /** @return list<array{0:string, 1:array}> */
    private function calls(string $name): array
    {
        return array_values(array_filter($this->s3Calls, fn ($c) => $c[0] === $name));
    }

    private function startEdit(array $payload = []): TestResponse
    {
        return $this->postJson('/admin/videos/start', array_merge([
            'vendor_id' => $this->vendor->id,
            'mime' => 'video/mp4',
            'bytes' => 3 * 1024 * 1024 + 100,
        ], $payload));
    }

    private function startCreate(string $token, array $payload = []): TestResponse
    {
        return $this->postJson('/admin/videos/start', array_merge([
            'upload_token' => $token,
            'mime' => 'video/mp4',
            'bytes' => 3 * 1024 * 1024 + 100,
        ], $payload));
    }

    private function complete(int $id, ?array $parts = null, array $headers = []): TestResponse
    {
        return $this->postJson("/admin/videos/{$id}/complete", ['parts' => $parts ?? [['part' => 1, 'etag' => '"etag-1"']]], $headers);
    }

    /** Isian minimal vendor venue, sama dengan AdminTest::requiredOnly. */
    private function requiredOnly(array $extra = []): array
    {
        return array_replace([
            'name' => 'Pendopo Cipete', 'slug' => 'pendopo-cipete',
            'category_id' => Category::where('slug', 'venue')->value('id'), 'area_id' => 1,
            'occasions' => [Occasion::where('slug', 'wedding')->value('id')],
            'address' => 'Jl. Cipete Raya No. 12, Jakarta Selatan', 'price' => '30.000.000', 'wa' => '628120001111',
            'open_from' => '08:00', 'open_to' => '22:00', 'cap_max' => 300, 'setting' => 'both', 'specs' => ['duration_hours' => 6],
            'new_photos' => [UploadedFile::fake()->image('depan.jpg', 1600, 1000)],
        ], $extra);
    }

    private function createVendorViaForm(string $token): void
    {
        Storage::fake('public');
        $component = Livewire::test(CreateVendor::class);
        // Token formulir yang sedang diuji menggantikan token acak yang dibuat mount().
        $component->set('uploadToken', $token);
        $component->fillForm($this->requiredOnly())->call('create')->assertHasNoFormErrors();
    }

    /**
     * Vendor yang baru dibuat lewat formulir create bisa tampil publik: punya minimal satu jenis acara
     * dan ada di katalog statis (rute media memeriksa Catalog::vendor()).
     */
    private function makeVendorPublic(string $slug): Vendor
    {
        $vendor = Vendor::where('slug', $slug)->sole();
        $vendor->occasions()->syncWithoutDetaching([Occasion::where('slug', 'wedding')->value('id')]);
        Catalog::flush();

        return $vendor;
    }

    // ---- start ------------------------------------------------------------

    public function test_start_creates_uploading_row_and_presigned_put_parts_only(): void
    {
        $this->fakeS3();
        $res = $this->startEdit();

        $res->assertCreated()
            ->assertJsonStructure(['id', 'part_size', 'part_count', 'parts', 'expires_at'])
            ->assertJsonPath('part_count', 1)
            ->assertJsonPath('part_size', 16 * 1024 * 1024);

        $video = VendorVideo::findOrFail($res->json('id'));
        $this->assertSame(VendorVideo::UPLOADING, $video->status);
        $this->assertSame($this->vendor->id, $video->vendor_id);
        $this->assertMatchesRegularExpression('#^videos/tmp/[0-9a-f-]{36}\.mp4$#', $video->tmp_key);
        $this->assertSame('up-1', $video->s3_upload_id);
        $this->assertSame(3 * 1024 * 1024 + 100, $video->expected_bytes);

        // CreateMultipartUpload di bucket privat, bukan bucket publik.
        $create = $this->calls('CreateMultipartUpload')[0][1];
        $this->assertSame('private-bucket', $create['Bucket']);
        $this->assertSame($video->tmp_key, $create['Key']);

        // Hanya UploadPart: PUT, satu kunci, umur <= upload_ttl.
        $parts = $res->json('parts');
        $this->assertCount(1, $parts);
        $this->assertSame(1, $parts[0]['part']);
        $this->assertStringContainsString('partNumber=1', $parts[0]['url']);
        $this->assertStringContainsString('uploadId=up-1', $parts[0]['url']);
        $this->assertStringContainsString('/private-bucket/'.$video->tmp_key, $parts[0]['url']);
        $signed = $this->s3Calls[1];
        $this->assertSame('UploadPart', $signed[0]);
        $this->assertLessThanOrEqual(now()->getTimestamp() + config('media.video.upload_ttl'), $signed[1]['expires']);
        $this->assertGreaterThan(now()->getTimestamp(), $signed[1]['expires']);

        // Respons tidak membocorkan kunci/ID unggahan, dan tidak pernah ada tautan GET.
        $json = $res->json();
        $this->assertArrayNotHasKey('tmp_key', $json);
        $this->assertArrayNotHasKey('upload_id', $json);
        $this->assertArrayNotHasKey('s3_upload_id', $json);
        $this->assertSame([], $this->calls('GetObject'));
    }

    public function test_start_splits_file_into_16mb_parts(): void
    {
        $this->fakeS3();
        $bytes = 40 * 1024 * 1024 + 5;
        $res = $this->startEdit(['bytes' => $bytes])->assertCreated();

        $this->assertSame(16 * 1024 * 1024, $res->json('part_size'));
        $this->assertSame(3, $res->json('part_count'));
        $this->assertSame([1, 2, 3], array_column($res->json('parts'), 'part'));
        $this->assertCount(3, $this->calls('UploadPart'));
    }

    public function test_start_ignores_client_supplied_key(): void
    {
        $this->fakeS3();
        $res = $this->startEdit(['key' => 'videos/evil.mp4', 'tmp_key' => '../../etc/passwd', 'poster_key' => 'x.jpg'])->assertCreated();

        $video = VendorVideo::findOrFail($res->json('id'));
        $this->assertMatchesRegularExpression('#^videos/tmp/[0-9a-f-]{36}\.mp4$#', $video->tmp_key);
        $this->assertNull($video->key);
        $this->assertNull($video->poster_key);
        $this->assertNotSame('videos/evil.mp4', $this->calls('CreateMultipartUpload')[0][1]['Key']);
    }

    public function test_start_rejects_unsupported_mime_and_oversize(): void
    {
        $this->fakeS3();

        $this->startEdit(['mime' => 'video/x-msvideo'])->assertStatus(422)->assertJsonPath('message', 'Format video tidak didukung. Pakai MP4 atau WebM.');
        $this->startEdit(['mime' => 'video/quicktime'])->assertStatus(422)->assertJsonPath('message', 'Format video tidak didukung. Pakai MP4 atau WebM.');
        $this->startEdit(['bytes' => config('media.video.max_bytes') + 1])->assertStatus(422)
            ->assertJsonPath('message', 'File lebih dari 150 MB.');
        $this->startEdit(['duration' => 181])->assertStatus(422)->assertJsonPath('message', 'Durasi video lebih dari 180 detik.');
        $this->startEdit(['duration' => 181.5])->assertStatus(422)->assertJsonPath('message', 'Durasi video lebih dari 180 detik.');
        $this->startEdit(['bytes' => 0])->assertStatus(422)->assertJsonValidationErrors('bytes');

        // Semua yang ditolak: tidak ada baris, tidak ada CreateMultipartUpload.
        $this->assertSame(0, VendorVideo::count());
        $this->assertSame([], $this->calls('CreateMultipartUpload'));

        // Tepat di batas (180 dtk): boleh.
        $this->startEdit(['duration' => 180])->assertCreated();
        $this->assertSame(180, VendorVideo::first()->duration_s);
    }

    public function test_start_stores_duration_width_height_and_returns_poster_url_only_for_allowed_poster_mime(): void
    {
        $this->fakeS3();
        $res = $this->startEdit(['duration' => 12.5, 'width' => 1280, 'height' => 720, 'poster_mime' => 'image/webp'])->assertCreated();
        $video = VendorVideo::findOrFail($res->json('id'));
        $this->assertSame(12, $video->duration_s);   // 12,5 dtk disimpan sebagai detik bulat (floor)
        $this->assertSame(1280, $video->width);
        $this->assertSame(720, $video->height);
        $this->assertSame('image/webp', $video->poster_mime);

        // poster_url: PUT bertanda tangan ke kunci videos/tmp/<uuid>.webp (folder yang sama dengan video),
        // umur sama dengan bagian (upload_ttl), PUT saja.
        $posterUrl = $res->json('poster_url');
        $this->assertIsString($posterUrl);
        $this->assertStringStartsWith('https://acc.r2.cloudflarestorage.com/private-bucket/', $posterUrl);
        $this->assertMatchesRegularExpression('#/private-bucket/videos/tmp/[0-9a-f-]{36}\.webp\?#', $posterUrl);
        $this->assertStringContainsString('X-Amz-Signature=', $posterUrl);
        $put = $this->calls('PutObject')[0][1];
        $this->assertSame('image/webp', $put['ContentType']);
        $this->assertSame(dirname($video->tmp_key), dirname($put['Key']));
        $this->assertLessThanOrEqual(now()->getTimestamp() + config('media.video.upload_ttl'), $put['expires']);
        $this->assertGreaterThan(now()->getTimestamp(), $put['expires']);
        $this->assertStringEndsWith('.webp', $video->poster_key);
        $this->assertSame($put['Key'], $video->poster_key);

        // JPEG juga diterima → ekstensi .jpg.
        $jpg = $this->startEdit(['poster_mime' => 'image/jpeg'])->assertCreated();
        $this->assertMatchesRegularExpression('#/videos/tmp/[0-9a-f-]{36}\.jpg\?#', (string) $jpg->json('poster_url'));

        // Tanpa poster_mime: poster_url null, tidak ada PutObject.
        $putBefore = count($this->calls('PutObject'));
        $none = $this->startEdit()->assertCreated();
        $this->assertNull($none->json('poster_url'));
        $this->assertSame($putBefore, count($this->calls('PutObject')));

        // poster_mime lain (bukan webp/jpeg): ditolak validasi.
        $this->startEdit(['poster_mime' => 'image/png'])->assertStatus(422)->assertJsonValidationErrors('poster_mime');
        $this->startEdit(['poster_mime' => 'image/gif'])->assertStatus(422)->assertJsonValidationErrors('poster_mime');
        $this->startEdit(['width' => 0])->assertStatus(422)->assertJsonValidationErrors('width');
    }

    public function test_start_with_poster_mime_marks_upload_boundary_only(): void
    {
        $this->fakeS3();
        $res = $this->startEdit(['poster_mime' => 'image/webp'])->assertCreated();
        $video = VendorVideo::findOrFail($res->json('id'));
        // poster_key sementara disimpan untuk HeadObject saat complete, tapi poster_url() belum ada (baris belum ready).
        $this->assertNull($video->posterUrl());
        // Semua panggilan S3 saat start tetap hanya CreateMultipartUpload + sign (UploadPart + PutObject).
        foreach ($this->s3Calls as [$name, $args]) {
            $this->assertContains($name, ['CreateMultipartUpload', 'UploadPart', 'PutObject'], $name);
            $this->assertSame('private-bucket', $args['Bucket']);
        }
        $this->assertSame([], $this->calls('GetObject'));
    }

    public function test_start_accepts_mp4_and_webm_only(): void
    {
        $this->fakeS3();
        $this->startEdit(['mime' => 'video/mp4'])->assertCreated();
        $this->startEdit(['mime' => 'video/webm'])->assertCreated();
        $this->assertSame(['mp4', 'webm'], array_map(fn ($v) => pathinfo($v->tmp_key, PATHINFO_EXTENSION), VendorVideo::orderBy('id')->get()->all()));

        // video/quicktime (MOV) tidak lagi diterima.
        $this->startEdit(['mime' => 'video/quicktime'])->assertStatus(422)
            ->assertJsonPath('message', 'Format video tidak didukung. Pakai MP4 atau WebM.');
        $this->assertSame(2, VendorVideo::count());
    }

    public function test_start_requires_admin_and_valid_payload(): void
    {
        $this->fakeS3();

        auth()->logout();
        $this->startEdit()->assertStatus(401);
        $this->postJson('/admin/videos/start', [])->assertStatus(401);

        $this->actingAs($this->admin);
        $this->postJson('/admin/videos/start', ['mime' => 'video/mp4', 'bytes' => 1000])->assertStatus(422)->assertJsonValidationErrors(['vendor_id', 'upload_token']);
        $this->postJson('/admin/videos/start', ['vendor_id' => 999999, 'mime' => 'video/mp4', 'bytes' => 1000])->assertStatus(422)->assertJsonValidationErrors('vendor_id');
        $this->postJson('/admin/videos/start', ['upload_token' => 'not-a-uuid', 'mime' => 'video/mp4', 'bytes' => 1000])->assertStatus(422)->assertJsonValidationErrors('upload_token');
        $this->assertSame(0, VendorVideo::count());
    }

    public function test_start_is_rate_limited_per_admin(): void
    {
        $this->fakeS3();
        $limit = 20;   // VendorVideoController::START_LIMIT
        for ($i = 0; $i < $limit; $i++) {
            // Tiap formulir punya token sendiri: batas jumlah video per vendor tidak ikut terpakai.
            $this->startCreate((string) Str::uuid())->assertCreated();
        }
        $this->startCreate((string) Str::uuid())->assertStatus(429)->assertHeader('Retry-After')
            ->assertJsonPath('message', 'Terlalu banyak unggahan dimulai. Coba lagi sebentar lagi.');
        $this->assertSame(0, VendorVideo::where('upload_token', 'x')->count());

        // Admin lain tidak ikut kena.
        $this->actingAs(User::factory()->create());
        $this->startCreate((string) Str::uuid())->assertCreated();

        // Pengunjung (bukan admin) ditolak 403 sebelum rate limit/validasi dijalankan.
        $this->actingAs($this->visitor);
        $this->startCreate((string) Str::uuid())->assertStatus(403);
        $this->startEdit()->assertStatus(403);
    }

    // ---- batas jumlah -------------------------------------------------------

    public function test_count_limit_blocks_fourth_video_server_side(): void
    {
        $this->fakeS3();
        for ($i = 0; $i < 3; $i++) {
            $this->startEdit()->assertCreated();
        }
        $this->startEdit()->assertStatus(422)->assertJsonPath('message', 'Maksimal 3 video per vendor.');
        $this->assertSame(3, $this->vendor->videos()->count());
        $this->assertCount(3, $this->calls('CreateMultipartUpload'));
    }

    public function test_count_limit_counts_processing_and_ready_and_failed_do_not_count(): void
    {
        $this->fakeS3();
        $this->vendor->videos()->create(['status' => VendorVideo::READY, 'tmp_key' => 'videos/tmp/a.mp4']);
        $this->vendor->videos()->create(['status' => VendorVideo::PROCESSING, 'tmp_key' => 'videos/tmp/b.mp4']);
        $this->vendor->videos()->create(['status' => VendorVideo::FAILED, 'tmp_key' => 'videos/tmp/c.mp4']);

        $this->startEdit()->assertCreated();
        $this->startEdit()->assertStatus(422)->assertJsonPath('message', 'Maksimal 3 video per vendor.');
    }

    public function test_count_limit_is_enforced_inside_the_transaction_before_create_multipart(): void
    {
        // Hitungan diambil di dalam transaksi setelah kunci baris induk diperoleh. Buktinya di sini:
        // (1) saat sudah penuh, CreateMultipartUpload tidak pernah dipanggil; (2) CreateMultipartUpload
        // yang gagal tidak meninggalkan baris; (3) saat permintaan sedang berjalan dan permintaan lain
        // menyerobot baris (disisipkan di tengah transaksi), baris si penyela ikut dibatalkan bersama
        // transaksi yang gagal — tidak pernah ada baris ke-4 yang tersimpan.
        $this->fakeS3();
        $this->startEdit()->assertCreated();
        $this->startEdit()->assertCreated();
        $before = count($this->calls('CreateMultipartUpload'));

        $this->fakeS3(['createMultipartUpload' => function (array $args) {
            $this->s3Calls[] = ['CreateMultipartUpload', $args];
            // Permintaan lain menang duluan dan menyimpan video ke-3.
            VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::READY, 'tmp_key' => 'videos/tmp/won.mp4']);

            throw new \RuntimeException('R2 down');
        }]);
        try {
            VendorVideoUploads::start($this->vendor, 'video/mp4', 1024);
            $this->fail('CreateMultipartUpload gagal seharusnya melempar.');
        } catch (\RuntimeException $e) {
            $this->assertSame('R2 down', $e->getMessage());
        }
        $this->assertSame($before + 1, count($this->calls('CreateMultipartUpload')));
        // Transaksi di-rollback: baris si penyela tidak ikut tersimpan, tidak ada baris ke-4.
        $this->assertSame(2, $this->vendor->videos()->count());

        // Sekarang isi sampai penuh; panggilan berikutnya ditolak SEBELUM CreateMultipartUpload.
        $this->fakeS3();
        $this->startEdit()->assertCreated();
        $full = count($this->calls('CreateMultipartUpload'));
        $this->startEdit()->assertStatus(422)->assertJsonPath('message', 'Maksimal 3 video per vendor.');
        $this->assertSame($full, count($this->calls('CreateMultipartUpload')));
    }

    public function test_s3_client_is_resolved_from_the_private_disk(): void
    {
        // Disk r2_private asli (Illuminate AwsS3V3Adapter): klien S3 diambil dari disk, bucket privat.
        config(['filesystems.disks.r2_private.driver' => 's3']);
        Storage::forgetDisk('r2_private');
        VendorVideoUploads::fakeClient(null);

        $this->assertInstanceOf(S3ClientInterface::class, VendorVideoUploads::client());
        $this->assertSame('private-bucket', VendorVideoUploads::bucket());
        $this->assertInstanceOf(\Aws\S3\S3Client::class, VendorVideoUploads::client());

        // Disk non-S3 (driver lokal) → null, bukan error; klien palsu (self::$client) tetap dipakai client().
        config(['filesystems.disks.r2_private.driver' => 'local', 'filesystems.disks.r2_private.root' => sys_get_temp_dir()]);
        Storage::forgetDisk('r2_private');
        $this->assertNull(VendorVideoUploads::clientOrNull(Storage::disk('r2_private')));
    }

    public function test_start_stores_long_r2_upload_id_unchanged_and_returns_the_plan(): void
    {
        // R2 mengembalikan UploadId multipart lebih dari 255 karakter (di produksi MySQL dulu gagal
        // dengan "Data too long for column 's3_upload_id'"). sqlite tidak menegakkan panjang varchar,
        // jadi yang dijaga di sini: UploadId 600 karakter tersimpan utuh dan rencana unggah dikembalikan
        // dengan UploadId yang sama di setiap tautan UploadPart.
        $longId = substr(str_repeat('R2-upload-id-', 50), 0, 600);   // 600 karakter
        $this->assertSame(600, strlen($longId));

        $this->fakeS3(['createMultipartUpload' => function (array $args) use ($longId) {
            $this->s3Calls[] = ['CreateMultipartUpload', $args];

            return new Result(['UploadId' => $longId, 'Key' => $args['Key'], 'Bucket' => $args['Bucket']]);
        }]);

        $res = $this->startEdit();
        $res->assertCreated()
            ->assertJsonStructure(['id', 'part_size', 'part_count', 'parts', 'expires_at'])
            ->assertJsonPath('part_count', 1);

        $video = VendorVideo::findOrFail($res->json('id'));
        $this->assertSame(VendorVideo::UPLOADING, $video->status);
        $this->assertSame($longId, $video->s3_upload_id);
        $this->assertSame($longId, $video->fresh()->s3_upload_id);

        // Rencana unggah memakai UploadId penuh pada setiap bagian.
        $parts = $res->json('parts');
        $this->assertCount(1, $parts);
        $this->assertSame(1, $parts[0]['part']);
        $this->assertSame($longId, $this->calls('UploadPart')[0][1]['UploadId']);
        $this->assertStringContainsString('uploadId='.rawurlencode($longId), $parts[0]['url']);

        // start() langsung (bukan lewat HTTP) juga menyimpan UploadId utuh dan mengembalikan rencana.
        $plan = VendorVideoUploads::start($this->vendor, 'video/mp4', 1024);
        $this->assertSame($longId, $plan['video']->s3_upload_id);
        $this->assertSame($longId, $plan['video']->fresh()->s3_upload_id);
        $this->assertSame('private-bucket', $this->calls('CreateMultipartUpload')[1][1]['Bucket']);
        $this->assertCount(1, $plan['parts']);
        $this->assertStringContainsString('uploadId='.rawurlencode($longId), $plan['parts'][0]['url']);
    }

    public function test_count_limit_for_create_page_is_per_upload_token(): void
    {
        $this->fakeS3();
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        for ($i = 0; $i < 3; $i++) {
            $this->startCreate($a)->assertCreated();
        }
        $this->startCreate($a)->assertStatus(422)->assertJsonPath('message', 'Maksimal 3 video per vendor.');
        $this->startCreate($b)->assertCreated();
        $this->assertSame(3, VendorVideo::where('upload_token', $a)->count());
        $this->assertSame(1, VendorVideo::where('upload_token', $b)->count());
    }

    // ---- complete -----------------------------------------------------------

    public function test_complete_finalises_checks_size_marks_processing_and_dispatches_job(): void
    {
        config(['media.video.processing' => true]);
        $this->fakeS3();
        $this->headBytes = 3 * 1024 * 1024 + 99;
        $id = $this->startEdit()->assertCreated()->json('id');

        $res = $this->complete($id, [['part' => 1, 'etag' => '"etag-1"']]);

        $res->assertOk()->assertJsonPath('id', $id)->assertJsonPath('status', VendorVideo::PROCESSING)->assertJsonPath('status_label', 'Memproses');

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::PROCESSING, $video->status);
        $this->assertSame(3 * 1024 * 1024 + 99, $video->bytes);
        $this->assertNull($video->error);

        $complete = $this->calls('CompleteMultipartUpload')[0][1];
        $this->assertSame('private-bucket', $complete['Bucket']);
        $this->assertSame($video->tmp_key, $complete['Key']);
        $this->assertSame('up-1', $complete['UploadId']);
        $this->assertSame([['PartNumber' => 1, 'ETag' => '"etag-1"']], $complete['MultipartUpload']['Parts']);

        $head = $this->calls('HeadObject')[0][1];
        $this->assertSame($video->tmp_key, $head['Key']);

        Queue::assertPushed(ProcessVendorVideo::class, 1);
        Queue::assertPushedOn('video', ProcessVendorVideo::class);
        Queue::assertPushed(ProcessVendorVideo::class, fn (ProcessVendorVideo $job) => $job->video->is($video));
    }

    public function test_complete_sorts_parts_and_does_not_repeat_s3_on_retry(): void
    {
        config(['media.video.processing' => true]);
        $this->fakeS3();
        $id = $this->startEdit(['bytes' => 20 * 1024 * 1024])->assertCreated()->json('id');

        $this->complete($id, [['part' => 2, 'etag' => '"two"'], ['part' => 1, 'etag' => '"one"']])->assertOk();
        $this->complete($id, [['part' => 2, 'etag' => '"two"'], ['part' => 1, 'etag' => '"one"']])->assertOk()->assertJsonPath('status', VendorVideo::PROCESSING);

        $this->assertSame([['PartNumber' => 1, 'ETag' => '"one"'], ['PartNumber' => 2, 'ETag' => '"two"']], $this->calls('CompleteMultipartUpload')[0][1]['MultipartUpload']['Parts']);
        $this->assertCount(1, $this->calls('CompleteMultipartUpload'));
        Queue::assertPushed(ProcessVendorVideo::class, 1);
    }

    public function test_complete_rejects_oversize_object_deletes_it_and_marks_failed(): void
    {
        $this->fakeS3();
        $this->headBytes = config('media.video.max_bytes') + 1;
        $id = $this->startEdit()->assertCreated()->json('id');

        $this->complete($id)->assertStatus(422)->assertJsonPath('message', 'File lebih dari 150 MB.');

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::FAILED, $video->status);
        $this->assertSame('File lebih dari 150 MB', $video->error);
        $this->assertSame($video->tmp_key, $this->calls('DeleteObject')[0][1]['Key']);
        $this->assertSame('private-bucket', $this->calls('DeleteObject')[0][1]['Bucket']);
        Queue::assertNotPushed(ProcessVendorVideo::class);
    }

    public function test_complete_accepts_object_exactly_at_limit(): void
    {
        config(['media.video.processing' => true]);
        $this->fakeS3();
        $this->headBytes = config('media.video.max_bytes');
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->complete($id)->assertOk()->assertJsonPath('status', VendorVideo::PROCESSING);
    }

    public function test_complete_s3_failure_marks_failed(): void
    {
        $this->fakeS3(['completeMultipartUpload' => function (array $args) {
            $this->s3Calls[] = ['CompleteMultipartUpload', $args];

            throw new \RuntimeException('R2 down');
        }]);
        $id = $this->startEdit()->assertCreated()->json('id');

        $this->complete($id)->assertStatus(422)->assertJsonPath('message', 'Unggahan gagal diselesaikan. Coba unggah ulang.');
        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::FAILED, $video->status);
        $this->assertSame('Unggahan gagal diselesaikan. Coba unggah ulang.', $video->error);
        $this->assertCount(1, $this->calls('DeleteObject'));
        Queue::assertNotPushed(ProcessVendorVideo::class);
    }

    public function test_complete_with_poster_le_1mb_sets_poster_key_and_poster_url(): void
    {
        $this->fakeS3();
        $this->posterHeadBytes = 96 * 1024;
        $res = $this->startEdit(['poster_mime' => 'image/webp', 'duration' => 5, 'width' => 640, 'height' => 360])->assertCreated();
        $id = $res->json('id');
        $posterKey = VendorVideo::findOrFail($id)->poster_key;
        $this->assertNotNull($posterKey);

        $done = $this->complete($id)->assertOk()->assertJsonPath('status', VendorVideo::READY);

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::READY, $video->status);
        $this->assertSame($posterKey, $video->poster_key);
        $this->assertSame('image/webp', $video->poster_mime);
        $this->assertSame(url('/media/video/'.$id.'/poster'), $done->json('poster_url'));
        $this->assertSame(url('/media/video/'.$id.'/poster'), $video->posterUrl());

        // HeadObject: dulu potongan unggahan (tmp_key), lalu sampul; sampul ≤ 1 MB dipertahankan.
        $heads = array_map(fn ($c) => $c[1]['Key'], $this->calls('HeadObject'));
        $this->assertSame([$video->key, $posterKey], $heads);
        $this->assertSame([], $this->calls('DeleteObject'), 'sampul ≤ 1 MB tidak dihapus');
    }

    public function test_complete_with_2mb_poster_sets_poster_key_null_and_video_is_ready(): void
    {
        $this->fakeS3();
        $this->posterHeadBytes = 2 * 1024 * 1024;
        $id = $this->startEdit(['poster_mime' => 'image/jpeg'])->assertCreated()->json('id');
        $candidate = VendorVideo::findOrFail($id)->poster_key;

        $done = $this->complete($id)->assertOk()->assertJsonPath('status', VendorVideo::READY);

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::READY, $video->status);
        $this->assertNull($video->poster_key);
        $this->assertNull($video->poster_mime);
        $this->assertNull($video->posterUrl());
        $this->assertNull($done->json('poster_url'));
        $this->assertSame([$video->key, $candidate], array_map(fn ($c) => $c[1]['Key'], $this->calls('HeadObject')));
        // Sampul > 1 MB dihapus dari bucket; video tetap selesai.
        $deleted = array_map(fn ($c) => $c[1]['Key'], $this->calls('DeleteObject'));
        $this->assertContains($candidate, $deleted);
        $this->assertNotContains($video->key, $deleted);
    }

    public function test_complete_with_empty_poster_sets_poster_key_null_and_video_is_ready(): void
    {
        $this->fakeS3();
        $this->posterHeadBytes = 0;
        $id = $this->startEdit(['poster_mime' => 'image/webp'])->assertCreated()->json('id');

        $this->complete($id)->assertOk()->assertJsonPath('status', VendorVideo::READY);

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::READY, $video->status);
        $this->assertNull($video->poster_key);
        $this->assertNull($video->poster_mime);
    }

    public function test_complete_with_missing_poster_sets_poster_key_null_and_video_is_ready(): void
    {
        $this->fakeS3();
        $this->posterHeadBytes = null;   // HeadObject sampul → 404
        $id = $this->startEdit(['poster_mime' => 'image/webp'])->assertCreated()->json('id');

        $this->complete($id)->assertOk()->assertJsonPath('status', VendorVideo::READY);

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::READY, $video->status);
        $this->assertNull($video->poster_key);
        $this->assertNull($video->poster_mime);
    }

    public function test_complete_without_poster_mime_does_not_head_poster(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->complete($id)->assertOk()->assertJsonPath('status', VendorVideo::READY);
        $heads = array_map(fn ($c) => $c[1]['Key'], $this->calls('HeadObject'));
        $this->assertCount(1, $heads, 'hanya HeadObject bagian video');
        $this->assertNull(VendorVideo::findOrFail($id)->poster_key);
    }

    public function test_poster_is_served_with_its_stored_type(): void
    {
        $this->fakeS3();
        // Baris dengan poster_mime image/jpeg: /poster menjawab image/jpeg (bukan selalu webp).
        $token = (string) Str::uuid();
        $this->posterHeadBytes = 50 * 1024;
        $id = $this->startCreate($token, ['poster_mime' => 'image/jpeg'])->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $token])->assertOk();
        $video = VendorVideo::findOrFail($id);
        $this->assertSame('image/jpeg', $video->poster_mime);
        $this->createVendorViaForm($token);
        $this->makeVendorPublic('pendopo-cipete');
        Storage::disk('r2_private')->put($video->poster_key, 'JPEGBYTES');
        config(['media.video.accel_fallback' => true]);
        auth()->logout();
        $this->flushHeaders();
        $res = $this->get('/media/video/'.$video->id.'/poster')->assertOk();
        $res->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame('JPEGBYTES', $res->streamedContent());

        // Baris lama tanpa poster_mime tetap WebP. Dilihat admin (vendor yang sama, sesi login
        // sungguhan lewat cookie sesi — isAdmin membaca store sesi, bukan actingAs).
        Storage::disk('r2_private')->put('videos/tmp/legacy.webp', 'WEBPBYTES');
        $legacy = VendorVideo::create(['vendor_id' => $video->vendor_id, 'status' => VendorVideo::READY, 'key' => 'videos/tmp/legacy.mp4', 'poster_key' => 'videos/tmp/legacy.webp', 'poster_mime' => null, 'sort' => 1]);
        $sid = $this->sessionCookieFor($this->admin);
        $this->flushHeaders();
        $this->defaultCookies = [];
        $res = $this->withCookie((string) config('session.cookie'), $sid)->get('/media/video/'.$legacy->id.'/poster')->assertOk();
        $res->assertHeader('Content-Type', 'image/webp');
        $this->assertSame('WEBPBYTES', $res->streamedContent());
    }

    /** Sesi login user sungguhan di driver file (cookie sesi 40 alfanumerik) untuk dibaca isAdmin. */
    private function sessionCookieFor(User $user): string
    {
        $dir = sys_get_temp_dir().'/kamalan-video-sesi-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        config(['session.driver' => 'file', 'session.files' => $dir]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();

        $session = $this->app['session']->driver();
        $session->start();
        $this->app['auth']->guard('web')->login($user);
        $session->save();
        $sid = $session->getId();

        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        return $sid;
    }

    public function test_complete_requires_parts(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$id}/complete", [])->assertStatus(422)->assertJsonValidationErrors('parts');
        $this->postJson("/admin/videos/{$id}/complete", ['parts' => [['part' => 0, 'etag' => 'x']]])->assertStatus(422);
        $this->postJson("/admin/videos/{$id}/complete", ['parts' => [['part' => 1]]])->assertStatus(422);
        $this->assertSame(VendorVideo::UPLOADING, VendorVideo::find($id)->status);
    }

    /**
     * Fix 3: jumlah bagian dibatasi VendorVideoUploads::maxParts() di validasi complete dan attach:
     * maxParts()+1 bagian → 422 (sebelum S3 dipanggil), tepat maxParts() bagian lolos validasi.
     */
    public function test_complete_and_attach_reject_more_parts_than_max_parts(): void
    {
        $this->fakeS3();
        $max = VendorVideoUploads::maxParts();
        $tooMany = [];
        for ($i = 1; $i <= $max + 1; $i++) {
            $tooMany[] = ['part' => $i, 'etag' => '"etag-'.$i.'"'];
        }
        $atLimit = array_slice($tooMany, 0, $max);

        // complete: maxParts()+1 bagian → 422, tidak ada CompleteMultipartUpload; tepat batas → lolos.
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$id}/complete", ['parts' => $tooMany])
            ->assertStatus(422)->assertJsonValidationErrors('parts');
        $this->assertSame([], $this->calls('CompleteMultipartUpload'));
        $this->assertSame(VendorVideo::UPLOADING, VendorVideo::find($id)->status);
        $this->postJson("/admin/videos/{$id}/complete", ['parts' => $atLimit])->assertOk();

        // attach (halaman create, dengan X-Upload-Token): maxParts()+1 bagian → 422; tepat batas → lolos.
        $token = (string) Str::uuid();
        $pendingId = $this->startCreate($token)->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$pendingId}/attach", ['parts' => $tooMany], ['X-Upload-Token' => $token])
            ->assertStatus(422)->assertJsonValidationErrors('parts');
        $this->assertSame(VendorVideo::UPLOADING, VendorVideo::find($pendingId)->status);
        $this->postJson("/admin/videos/{$pendingId}/attach", ['parts' => $atLimit], ['X-Upload-Token' => $token])->assertOk();
    }

    // ---- abort ----------------------------------------------------------------

    public function test_abort_aborts_multipart_and_deletes_row(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $video = VendorVideo::findOrFail($id);

        $this->postJson("/admin/videos/{$id}/abort")->assertOk()->assertJsonPath('ok', true);

        $this->assertNull(VendorVideo::find($id));
        $abort = $this->calls('AbortMultipartUpload')[0][1];
        $this->assertSame(['Bucket' => 'private-bucket', 'Key' => $video->tmp_key, 'UploadId' => 'up-1'], $abort);
    }

    public function test_abort_is_refused_after_upload_completed(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->complete($id)->assertOk();

        $this->postJson("/admin/videos/{$id}/abort")->assertStatus(409);
        $this->assertNotNull(VendorVideo::find($id));
        $this->assertSame([], $this->calls('AbortMultipartUpload'));
    }

    // ---- otorisasi per baris ----------------------------------------------------

    public function test_video_endpoints_require_authentication(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        auth()->logout();

        $this->complete($id)->assertStatus(401);
        $this->postJson("/admin/videos/{$id}/abort")->assertStatus(401);
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]])->assertStatus(401);
        $this->patchJson("/admin/videos/{$id}/caption", ['caption' => 'x'])->assertStatus(401);
        $this->postJson("/admin/videos/{$id}/move", ['direction' => 'up'])->assertStatus(401);
        $this->deleteJson("/admin/videos/{$id}")->assertStatus(401);

        $video = VendorVideo::find($id);
        $this->assertSame(VendorVideo::UPLOADING, $video->status);
        $this->assertNull($video->caption);
    }

    /** Pengunjung yang sudah masuk (is_admin false, aturan sama dengan User::canAccessPanel()): 403 JSON. */
    public function test_non_admin_logged_in_user_is_forbidden_on_every_video_endpoint(): void
    {
        config(['media.video.processing' => true]);
        $this->assertFalse($this->visitor->is_admin);

        // --- start: tidak membuat baris, tidak ada panggilan S3 sama sekali.
        $this->fakeS3();
        $this->actingAs($this->visitor);

        $this->startEdit()->assertStatus(403)->assertJsonPath('message', 'Hanya admin.');
        $this->postJson('/admin/videos/start', [
            'upload_token' => (string) Str::uuid(), 'mime' => 'video/mp4', 'bytes' => 3 * 1024 * 1024 + 100,
        ])->assertStatus(403)->assertJsonPath('message', 'Hanya admin.');
        $this->assertSame(0, VendorVideo::count());
        $this->assertSame([], $this->s3Calls);

        // --- Baris milik vendor (uploading) dan baris halaman create (dengan token yang benar).
        $this->actingAs($this->admin);
        $this->headBytes = 3 * 1024 * 1024;
        $vendorRow = $this->startEdit()->assertCreated()->json('id');
        $token = (string) Str::uuid();
        $pendingId = $this->startCreate($token)->assertCreated()->json('id');
        $video = VendorVideo::findOrFail($vendorRow);
        $video->forceFill(['key' => 'videos/'.$this->vendor->id.'/final.mp4', 'poster_key' => 'videos/'.$this->vendor->id.'/poster.jpg'])->save();
        $pending = VendorVideo::findOrFail($pendingId);
        foreach ([$video, $pending] as $v) {
            foreach ($v->objectKeys() as $key) {
                Storage::disk('r2_private')->put($key, 'x');
            }
        }
        $this->s3Calls = [];
        $before = $this->snapshot();

        $this->actingAs($this->visitor);
        $parts = ['parts' => [['part' => 1, 'etag' => '"etag-1"']]];

        // complete (baris vendor & baris create dengan X-Upload-Token yang benar)
        $this->complete($vendorRow)->assertStatus(403)->assertJsonPath('message', 'Hanya admin.');
        $this->postJson("/admin/videos/{$pendingId}/complete", $parts, ['X-Upload-Token' => $token])->assertStatus(403);
        // abort
        $this->postJson("/admin/videos/{$vendorRow}/abort")->assertStatus(403);
        $this->postJson("/admin/videos/{$pendingId}/abort", [], ['X-Upload-Token' => $token])->assertStatus(403);
        // attach
        $this->postJson("/admin/videos/{$pendingId}/attach", $parts, ['X-Upload-Token' => $token])->assertStatus(403);
        $this->postJson("/admin/videos/{$vendorRow}/attach", $parts)->assertStatus(403);
        // caption
        $this->patchJson("/admin/videos/{$vendorRow}/caption", ['caption' => 'x'])->assertStatus(403);
        $this->patchJson("/admin/videos/{$pendingId}/caption", ['caption' => 'x'], ['X-Upload-Token' => $token])->assertStatus(403);
        // move
        $this->postJson("/admin/videos/{$vendorRow}/move", ['direction' => 'up'])->assertStatus(403);
        $this->postJson("/admin/videos/{$pendingId}/move", ['direction' => 'up'], ['X-Upload-Token' => $token])->assertStatus(403);
        // destroy
        $this->deleteJson("/admin/videos/{$vendorRow}")->assertStatus(403);
        $this->deleteJson("/admin/videos/{$pendingId}", [], ['X-Upload-Token' => $token])->assertStatus(403);

        // Tidak ada yang berubah: baris, status, cap, urutan, dan objek di bucket tetap; tidak ada S3, job, atau rate limit.
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->s3Calls);
        Queue::assertNotPushed(ProcessVendorVideo::class);
        $this->assertFalse(RateLimiter::tooManyAttempts('video-start:'.$this->visitor->id, 1));

        // Admin (tim) tetap bisa: semua endpoint bekerja seperti biasa.
        $this->actingAs($this->admin);
        $this->complete($vendorRow)->assertOk()->assertJsonPath('status', VendorVideo::PROCESSING);
        $this->patchJson("/admin/videos/{$vendorRow}/caption", ['caption' => 'oleh admin'])->assertOk();
        $this->postJson("/admin/videos/{$pendingId}/attach", $parts, ['X-Upload-Token' => $token])->assertOk()->assertJsonPath('status', VendorVideo::PROCESSING);
        $this->postJson("/admin/videos/{$pendingId}/abort", [], ['X-Upload-Token' => $token])->assertStatus(409);   // sudah selesai diunggah → tidak boleh dibatalkan
        $this->postJson("/admin/videos/{$vendorRow}/move", ['direction' => 'down'])->assertOk();
        $this->postJson("/admin/videos/{$vendorRow}/move", ['direction' => 'up'])->assertOk();
        $this->deleteJson("/admin/videos/{$vendorRow}")->assertOk();
        $this->assertNull(VendorVideo::find($vendorRow));
        $this->assertNotNull(VendorVideo::find($pendingId));
    }

    /**
     * Aksi Livewire di CreateVendor/EditVendor (videos(), pendingVideos(), refreshVideos(), save()) ada di
     * balik panel Filament: pada permintaan /livewire/update Livewire memutar ulang persistent middleware
     * rute asal snapshot (path di memo), jadi panel:admin + Filament Authenticate (canAccessPanel)
     * dijalankan. Pengunjung yang masuk ditolak 403 dan tidak ada data yang bocor; admin tetap bisa.
     */
    public function test_livewire_vendor_pages_are_behind_the_filament_panel_for_visitors(): void
    {
        $this->fakeS3();
        $pendingId = $this->startCreate((string) Str::uuid())->assertCreated()->json('id');

        // Snapshot sah (seperti yang dititipkan browser setelah halaman admin dirender) dengan path
        // halaman edit/create yang sebenarnya; memo path itulah yang dicocokkan Livewire ke rute asal.
        // Checksum dihitung ulang dengan kunci aplikasi, sama seperti yang dibuat Livewire saat merender.
        $sign = function (array $snapshot, string $path): array {
            $snapshot['memo']['path'] = $path;
            $snapshot['memo']['method'] = 'GET';
            unset($snapshot['checksum']);
            // Sama dengan Checksum::generate(): memo children tidak ikut di-hash.
            $forHash = $snapshot;
            unset($forHash['memo']['children']);
            $snapshot['checksum'] = hash_hmac('sha256', json_encode($forHash), app('encrypter')->getKey());

            return $snapshot;
        };
        $editSnapshot = $sign(Livewire::test(EditVendor::class, ['record' => $this->vendor->id])->snapshot, 'admin/vendors/'.$this->vendor->id.'/edit');
        $createSnapshot = $sign(Livewire::test(CreateVendor::class)->snapshot, 'admin/vendors/create');

        $payload = fn (array $snapshot, string $method) => ['components' => [[
            'snapshot' => json_encode($snapshot), 'calls' => [['method' => $method, 'params' => [], 'path' => '']], 'updates' => [],
        ]]];

        // Pengunjung yang masuk: aksi baca/daftar ditolak 403, tidak ada nama vendor/video yang bocor.
        auth()->logout();
        $this->actingAs($this->visitor);
        $denied = $this->postJson('/livewire/update', $payload($editSnapshot, 'videos'), ['X-Livewire' => 'true']);
        $denied->assertStatus(403);
        $this->assertStringNotContainsString($this->vendor->name, (string) $denied->getContent());
        $this->assertStringNotContainsString('video-row', (string) $denied->getContent());
        $this->postJson('/livewire/update', $payload($createSnapshot, 'pendingVideos'), ['X-Livewire' => 'true'])->assertStatus(403);
        $this->postJson('/livewire/update', $payload($editSnapshot, '$refresh'), ['X-Livewire' => 'true'])->assertStatus(403);
        $this->postJson('/livewire/update', $payload($editSnapshot, 'refreshVideos'), ['X-Livewire' => 'true'])->assertStatus(403);

        // Pengunjung mencoba menyimpan form edit (save): ditolak 403, vendor tidak berubah.
        $before = $this->vendor->fresh()->only(['name', 'price', 'updated_at']);
        $this->postJson('/livewire/update', ['components' => [[
            'snapshot' => json_encode($editSnapshot), 'calls' => [['method' => 'save', 'params' => [], 'path' => '']],
            'updates' => ['data.price' => '1.000.000'],
        ]]], ['X-Livewire' => 'true'])->assertStatus(403);
        $this->assertEquals($before, $this->vendor->fresh()->only(['name', 'price', 'updated_at']));
        $this->assertSame($before['price'], $this->vendor->fresh()->price);

        // Tamu ditolak 401 JSON (Authenticate), aksi tidak pernah dijalankan.
        auth()->logout();
        $this->postJson('/livewire/update', $payload($editSnapshot, 'videos'), ['X-Livewire' => 'true'])->assertStatus(401);

        // Admin: aksi yang sama berjalan.
        $this->actingAs($this->admin);
        $this->postJson('/livewire/update', $payload($editSnapshot, 'videos'), ['X-Livewire' => 'true'])
            ->assertOk()->assertJsonPath('components.0.snapshot', fn ($s) => is_string($s));
        $this->postJson('/livewire/update', $payload($createSnapshot, 'pendingVideos'), ['X-Livewire' => 'true'])->assertOk();
        $this->assertNotNull(VendorVideo::find($pendingId));

        // Middleware panel memang persistent untuk Livewire (kalau tidak, baris di atas 200 untuk pengunjung).
        $persistent = app(\Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(\Filament\Http\Middleware\Authenticate::class, $persistent);
        $this->assertContains(\Filament\Http\Middleware\SetUpPanel::class, $persistent);
    }

    /** Isi tabel vendor_videos + objek r2_private, untuk membandingkan sebelum/sesudah permintaan yang ditolak. */
    private function snapshot(): array
    {
        return [
            'rows' => VendorVideo::orderBy('id')->get(['id', 'vendor_id', 'upload_token', 'tmp_key', 'key', 'poster_key', 'status', 'error', 'caption', 'sort', 'bytes'])->toArray(),
            'objects' => Storage::disk('r2_private')->allFiles(),
        ];
    }

    public function test_create_page_rows_require_the_same_upload_token(): void
    {
        config(['media.video.processing' => true]);
        $this->fakeS3();
        $token = (string) Str::uuid();
        $id = $this->startCreate($token)->assertCreated()->json('id');

        // Tanpa token / token formulir lain: ditolak, tidak ada yang berubah.
        $this->complete($id)->assertStatus(403);
        $this->complete($id, null, ['X-Upload-Token' => (string) Str::uuid()])->assertStatus(403);
        $this->postJson("/admin/videos/{$id}/abort")->assertStatus(403);
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => (string) Str::uuid()])->assertStatus(403);
        $this->patchJson("/admin/videos/{$id}/caption", ['caption' => 'x'])->assertStatus(403);
        $this->deleteJson("/admin/videos/{$id}")->assertStatus(403);
        $this->assertSame(VendorVideo::UPLOADING, VendorVideo::find($id)->status);
        $this->assertSame([], $this->calls('CompleteMultipartUpload'));

        // Token yang benar (dari formulir): boleh.
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $token])
            ->assertOk()->assertJsonPath('status', VendorVideo::PROCESSING);
    }

    public function test_vendor_rows_do_not_need_upload_token(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->complete($id)->assertOk();
        $this->patchJson("/admin/videos/{$id}/caption", ['caption' => 'ok'])->assertOk();
    }

    public function test_video_endpoints_are_in_web_middleware_with_auth_and_csrf(): void
    {
        foreach (['admin.videos.start', 'admin.videos.complete', 'admin.videos.abort', 'admin.videos.attach',
            'admin.videos.caption', 'admin.videos.move', 'admin.videos.destroy'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = app('router')->gatherRouteMiddleware($route);
            $aliases = app('router')->getMiddleware();
            $resolved = array_map(fn ($m) => $aliases[$m] ?? $m, $middleware);
            $this->assertContains(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, $resolved, $name);
            $this->assertContains(\Illuminate\Auth\Middleware\Authenticate::class, $resolved, $name);
            $this->assertContains(\App\Http\Middleware\EnsureAdmin::class, $resolved, $name);
            $this->assertContains(\Illuminate\Routing\Middleware\SubstituteBindings::class, $resolved, $name);
            // Urutan: auth dulu (tamu → 401), baru admin (pengunjung yang masuk → 403).
            $this->assertLessThan(array_search(\App\Http\Middleware\EnsureAdmin::class, $resolved, true), array_search(\Illuminate\Auth\Middleware\Authenticate::class, $resolved, true), $name);
        }
    }

    // ---- halaman create: attach -----------------------------------------------------

    public function test_create_flow_uploads_with_token_then_attach_on_create(): void
    {
        config(['media.video.processing' => true]);
        $this->fakeS3();
        $token = (string) Str::uuid();
        $start = $this->startCreate($token)->assertCreated();
        $id = $start->json('id');
        $this->assertNull(VendorVideo::find($id)->vendor_id);
        $this->assertSame($token, VendorVideo::find($id)->upload_token);

        // Attach (finish) di halaman create: status processing, tapi job BELUM dikirim (belum ada vendor).
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $token])
            ->assertOk()->assertJsonPath('status', VendorVideo::PROCESSING);
        $video = VendorVideo::findOrFail($id);
        $this->assertNull($video->vendor_id);
        $this->assertSame(VendorVideo::PROCESSING, $video->status);
        $this->assertSame(3 * 1024 * 1024 + 100, $video->bytes);
        Queue::assertNotPushed(ProcessVendorVideo::class);

        // Saat vendor dibuat lewat Livewire, video ditautkan dan job dikirim.
        $this->createVendorViaForm($token);
        $this->makeVendorPublic('pendopo-cipete');

        $vendor = Vendor::where('slug', 'pendopo-cipete')->sole();
        $video->refresh();
        $this->assertSame($vendor->id, $video->vendor_id);
        $this->assertNull($video->upload_token);
        $this->assertSame(0, $video->sort);
        Queue::assertPushed(ProcessVendorVideo::class, 1);
        Queue::assertPushed(ProcessVendorVideo::class, fn (ProcessVendorVideo $job) => $job->video->is($video));
        Queue::assertPushedOn('video', ProcessVendorVideo::class);
    }

    public function test_create_does_not_touch_other_tokens(): void
    {
        config(['media.video.processing' => true]);
        $this->fakeS3();
        $mine = (string) Str::uuid();
        $other = (string) Str::uuid();
        $id = $this->startCreate($mine)->assertCreated()->json('id');
        $otherId = $this->startCreate($other)->assertCreated()->json('id');
        // $other selesai diunggah (processing), $id sengaja masih uploading.
        $this->postJson("/admin/videos/{$otherId}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $other])->assertOk();

        // Formulir ini membuat vendor dengan token $mine; baris token lain tidak ikut.
        $this->createVendorViaForm($mine);
        $vendor = Vendor::where('slug', 'pendopo-cipete')->sole();

        $this->assertNull(VendorVideo::find($id)->vendor_id, 'baris token lain tidak ikut tertaut oleh formulir ini');
        $this->assertNull(VendorVideo::find($otherId)->vendor_id, 'baris token formulir lain tidak ikut tertaut');
        Queue::assertNotPushed(ProcessVendorVideo::class);

        // Token milik formulir ini yang sudah selesai diunggah: tertaut dan job dikirim.
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $mine])->assertOk();
        $this->assertSame(1, VendorVideoUploads::attachToVendor($vendor, $mine));
        $this->assertSame($vendor->id, VendorVideo::find($id)->vendor_id);
        $this->assertSame($id, $vendor->videos()->first()->id);
        Queue::assertPushed(ProcessVendorVideo::class, 1);
        Queue::assertPushed(ProcessVendorVideo::class, fn (ProcessVendorVideo $job) => $job->video->id === $id);
        $this->assertNull(VendorVideo::find($otherId)->vendor_id);
    }

    public function test_create_without_videos_creates_no_videos(): void
    {
        $this->fakeS3();
        $this->createVendorViaForm((string) Str::uuid());
        $vendor = Vendor::where('slug', 'pendopo-cipete')->sole();
        $this->assertCount(0, $vendor->videos);
        Queue::assertNotPushed(ProcessVendorVideo::class);
    }

    public function test_attach_refuses_rows_already_owned_by_a_vendor(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]])
            ->assertStatus(409);
        $this->assertSame(VendorVideo::UPLOADING, VendorVideo::find($id)->status);
    }

    public function test_create_page_view_renders_with_upload_token_and_pending_videos(): void
    {
        $this->fakeS3();
        // Token formulir create (dibuat saat mount) terlihat di markup; video yang selesai diunggah
        // dengan token itu (belum tertaut) masuk daftar pending halaman create.
        $component = Livewire::test(CreateVendor::class);
        $own = $component->get('uploadToken');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $own, 'formulir create punya upload_token sendiri');

        $id = $this->startCreate($own)->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $own])->assertOk();
        $html = $component->html();

        $this->assertStringContainsString('data-mode="create"', $html);
        $this->assertStringContainsString('vendorVideos(', $html);
        $this->assertStringContainsString($own, $html);
        $this->assertStringContainsString('Tambah video', $html);
        $this->assertStringContainsString('video/mp4,video/webm', $html);
        $this->assertStringContainsString('Tunggu unggahan video selesai', $html);
        // Baris pending untuk token formulir ini ada di data existing komponen.
        $this->assertContains($id, array_column($component->instance()->pendingVideos(), 'id'));
    }

    // ---- caption, delete, move ---------------------------------------------------------

    public function test_caption_is_saved_and_limited(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->complete($id)->assertOk();

        $this->patchJson("/admin/videos/{$id}/caption", ['caption' => '  Suasana resepsi  '])->assertOk()->assertJsonPath('caption', 'Suasana resepsi');
        $this->assertSame('Suasana resepsi', VendorVideo::find($id)->caption);

        $this->patchJson("/admin/videos/{$id}/caption", ['caption' => str_repeat('a', 161)])->assertStatus(422);
        $this->patchJson("/admin/videos/{$id}/caption", ['caption' => ''])->assertOk()->assertJsonPath('caption', null);
    }

    public function test_delete_is_allowed_while_processing_and_deletes_objects(): void
    {
        config(['media.video.processing' => true]);
        $this->fakeS3();
        $this->headBytes = 3 * 1024 * 1024;
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->complete($id)->assertOk();
        $video = VendorVideo::findOrFail($id);
        $video->forceFill(['key' => 'videos/'.$this->vendor->id.'/final.mp4', 'poster_key' => 'videos/'.$this->vendor->id.'/poster.jpg'])->save();
        $this->assertSame(VendorVideo::PROCESSING, $video->status);

        // Disk r2_private palsu (Storage::fake): objek ada sebelum dihapus, hilang setelahnya,
        // dan hanya kunci milik baris ini yang dihapus dari bucket privat.
        foreach ($video->objectKeys() as $key) {
            Storage::disk('r2_private')->put($key, 'x');
        }
        Storage::disk('r2_private')->put('videos/'.$this->vendor->id.'/lain.mp4', 'jangan dihapus');

        $this->deleteJson("/admin/videos/{$id}")->assertOk()->assertJsonPath('ok', true);

        $this->assertNull(VendorVideo::find($id));
        foreach ($video->objectKeys() as $key) {
            Storage::disk('r2_private')->assertMissing($key);
        }
        Storage::disk('r2_private')->assertExists('videos/'.$this->vendor->id.'/lain.mp4');
    }

    public function test_delete_of_uploading_row_aborts_multipart_first(): void
    {
        $this->fakeS3();
        $id = $this->startEdit()->assertCreated()->json('id');
        $this->deleteJson("/admin/videos/{$id}")->assertOk();
        $this->assertCount(1, $this->calls('AbortMultipartUpload'));
        $this->assertNull(VendorVideo::find($id));
    }

    public function test_move_reorders_within_vendor_only(): void
    {
        $this->fakeS3();
        $a = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::READY, 'sort' => 0, 'tmp_key' => 'videos/tmp/a.mp4']);
        $b = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::READY, 'sort' => 1, 'tmp_key' => 'videos/tmp/b.mp4']);
        $c = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::READY, 'sort' => 2, 'tmp_key' => 'videos/tmp/c.mp4']);
        $otherVendor = Vendor::where('id', '!=', $this->vendor->id)->first();
        $x = VendorVideo::create(['vendor_id' => $otherVendor->id, 'status' => VendorVideo::READY, 'sort' => 0, 'tmp_key' => 'videos/tmp/x.mp4']);

        $this->postJson("/admin/videos/{$c->id}/move", ['direction' => 'up'])->assertOk()->assertJsonPath('ids', [$a->id, $c->id, $b->id]);
        $this->assertSame([$a->id, $c->id, $b->id], $this->vendor->videos()->pluck('id')->all());

        $this->postJson("/admin/videos/{$a->id}/move", ['direction' => 'up'])->assertOk();
        $this->postJson("/admin/videos/{$b->id}/move", ['direction' => 'down'])->assertOk();
        $this->assertSame([$a->id, $c->id, $b->id], $this->vendor->videos()->pluck('id')->all());

        $this->postJson("/admin/videos/{$x->id}/move", ['direction' => 'up'])->assertOk();
        $this->assertSame([$x->id], $otherVendor->videos()->pluck('id')->all());
        $this->postJson("/admin/videos/{$c->id}/move", ['direction' => 'sideways'])->assertStatus(422);
    }

    // ---- halaman edit: daftar video ---------------------------------------------------

    public function test_edit_page_lists_videos_with_status_and_caption(): void
    {
        $this->fakeS3();
        $processing = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::PROCESSING, 'tmp_key' => 'videos/tmp/x.mp4', 'sort' => 0]);
        $ready = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::READY, 'tmp_key' => 'videos/tmp/y.mp4', 'key' => 'videos/104/y.mp4', 'poster_key' => 'videos/104/y.jpg', 'caption' => 'Resepsi malam', 'sort' => 1]);
        $failed = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::FAILED, 'error' => 'File lebih dari 150 MB', 'tmp_key' => 'videos/tmp/z.mp4', 'sort' => 2]);

        $component = Livewire::test(EditVendor::class, ['record' => $this->vendor->id]);
        $html = $component->html();
        $this->assertStringContainsString('data-mode="edit"', $html);
        $this->assertStringContainsString('vendorVideos(', $html);
        $this->assertStringContainsString('data-testid="video-busy"', $html);
        $this->assertStringContainsString('Resepsi malam', $html);
        $this->assertStringContainsString('File lebih dari 150 MB', $html);

        $rows = $component->instance()->videos();
        $this->assertSame([$processing->id, $ready->id, $failed->id], array_column($rows, 'id'));
        $this->assertSame(['Memproses', 'Siap', 'Gagal'], array_column($rows, 'status_label'));
    }

    public function test_saving_the_vendor_form_does_not_touch_videos(): void
    {
        $this->fakeS3();
        $video = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::PROCESSING, 'tmp_key' => 'videos/tmp/x.mp4', 'caption' => 'lama', 'sort' => 0]);

        Livewire::test(EditVendor::class, ['record' => $this->vendor->id])
            ->fillForm(['price' => '46.000.000'])
            ->call('save')
            ->assertHasNoFormErrors();

        $video->refresh();
        $this->assertSame('lama', $video->caption);
        $this->assertSame(VendorVideo::PROCESSING, $video->status);
    }

    public function test_process_job_is_queued_on_the_video_queue_with_v3_limits(): void
    {
        $video = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => VendorVideo::PROCESSING, 'tmp_key' => 'videos/tmp/x.mp4']);
        $job = new ProcessVendorVideo($video);

        // Job ffmpeg V3 (lihat tests/Feature/ProcessVendorVideoTest.php untuk perilaku lengkap).
        $this->assertSame('video', $job->queue);
        $this->assertSame(1200, $job->timeout);
        $this->assertSame(3, $job->tries);
        $this->assertSame([30, 120], $job->backoff);
    }

    // ---- penjaga: tidak ada jalur ke tautan GET di V2 ----------------------------------

    public function test_upload_service_only_uses_multipart_put_calls(): void
    {
        $this->fakeS3();
        $res = $this->startEdit();
        foreach ($this->s3Calls as [$name, $args]) {
            $this->assertContains($name, ['CreateMultipartUpload', 'UploadPart'], 'hanya Create + sign UploadPart saat mulai');
            $this->assertSame('private-bucket', $args['Bucket']);
        }
        foreach ($res->json('parts') as $part) {
            $this->assertStringContainsString('X-Amz-Signature=', $part['url']);
            $this->assertStringNotContainsString('response-content-disposition', $part['url']);
            $this->assertStringNotContainsString('X-Amz-Expires=0', $part['url']);
        }
    }

    // ---- V3: konversi server-side mati (default) ---------------------------------------

    public function test_processing_off_complete_marks_ready_with_uploaded_key_and_dispatches_nothing(): void
    {
        $this->assertFalse((bool) config('media.video.processing'), 'default: konversi mati');
        $this->fakeS3();
        $this->headBytes = 3 * 1024 * 1024 + 99;
        $id = $this->startEdit()->assertCreated()->json('id');
        $uploadedKey = VendorVideo::findOrFail($id)->tmp_key;

        $this->complete($id)->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('status', VendorVideo::READY)
            ->assertJsonPath('status_label', 'Siap');

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::READY, $video->status);
        $this->assertSame($uploadedKey, $video->key);
        $this->assertNull($video->tmp_key);
        $this->assertSame(3 * 1024 * 1024 + 99, $video->bytes);
        $this->assertSame('video/mp4', $video->mime);
        $this->assertNull($video->error);
        Queue::assertNothingPushed();
    }

    public function test_processing_off_attach_to_vendor_of_a_ready_row_pushes_nothing(): void
    {
        $this->assertFalse((bool) config('media.video.processing'));
        $this->fakeS3();
        $token = (string) Str::uuid();
        $id = $this->startCreate($token)->assertCreated()->json('id');

        // Halaman create: selesai unggah → langsung ready, tanpa job.
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $token])
            ->assertOk()->assertJsonPath('status', VendorVideo::READY);
        $video = VendorVideo::findOrFail($id);
        $this->assertNull($video->vendor_id);
        $this->assertNotNull($video->key);
        $this->assertNull($video->tmp_key);
        Queue::assertNothingPushed();

        // Vendor baru dibuat lewat Livewire: baris ready ditautkan, tetap tidak ada job.
        $this->createVendorViaForm($token);
        $vendor = $this->makeVendorPublic('pendopo-cipete');
        $video->refresh();
        $this->assertSame($vendor->id, $video->vendor_id);
        $this->assertSame(0, $video->sort);
        Queue::assertNothingPushed();

        // attachToVendor langsung untuk baris ready juga tidak mengirim job.
        $token2 = (string) Str::uuid();
        $id2 = $this->startCreate($token2)->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$id2}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $token2])->assertOk();
        $this->assertSame(1, VendorVideoUploads::attachToVendor($vendor, $token2));
        $this->assertSame($vendor->id, VendorVideo::find($id2)->vendor_id);
        Queue::assertNothingPushed();
    }

    public function test_complete_rejects_151_mb_object(): void
    {
        $this->fakeS3();
        $this->headBytes = 151 * 1024 * 1024;
        $id = $this->startEdit(['bytes' => 3 * 1024 * 1024])->assertCreated()->json('id');

        $this->complete($id)->assertStatus(422)->assertJsonPath('message', 'File lebih dari 150 MB.');

        $video = VendorVideo::findOrFail($id);
        $this->assertSame(VendorVideo::FAILED, $video->status);
        $this->assertSame('File lebih dari 150 MB', $video->error);
        $this->assertSame($video->tmp_key, $this->calls('DeleteObject')[0][1]['Key']);
        Queue::assertNothingPushed();
    }

    public function test_processing_off_finished_webm_is_served_with_webm_content_type(): void
    {
        $this->fakeS3();
        $token = (string) Str::uuid();
        $id = $this->startCreate($token, ['mime' => 'video/webm'])->assertCreated()->json('id');
        $this->postJson("/admin/videos/{$id}/attach", ['parts' => [['part' => 1, 'etag' => '"e"']]], ['X-Upload-Token' => $token])
            ->assertOk()->assertJsonPath('status', VendorVideo::READY);
        $this->createVendorViaForm($token);
        $vendor = $this->makeVendorPublic('pendopo-cipete');

        $video = VendorVideo::findOrFail($id);
        $this->assertSame($vendor->id, $video->vendor_id);
        $this->assertSame('video/webm', $video->mime);
        $this->assertStringEndsWith('.webm', $video->key);
        $this->assertTrue($video->isReady());

        // Lewat Caddy (serah terima ke R2): Content-Type dan ResponseContentType mengikuti mime baris.
        $this->s3Calls = [];
        $this->presignArgs = [];
        $this->fakeS3();
        config(['media.video.proxy_secret' => 'test-secret', 'media.video.accel_fallback' => false]);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $res = $this->withHeaders([\App\Support\CaddyVideo::PROXY_HEADER => 'test-secret'])->get('/media/video/'.$id);
        $res->assertOk();
        $this->assertSame('video/webm', $res->headers->get('content-type'));
        $this->assertSame('video/webm', $this->presignArgs['ResponseContentType'] ?? null);
        $this->assertSame($video->key, $this->presignArgs['Key'] ?? null);
    }

    public function test_ready_video_without_mime_falls_back_to_video_mp4(): void
    {
        $token = (string) Str::uuid();
        $video = VendorVideo::create([
            'upload_token' => $token, 'status' => VendorVideo::READY,
            'key' => 'videos/tmp/legacy.mp4', 'mime' => null, 'sort' => 0,
        ]);
        $this->createVendorViaForm($token);
        $this->makeVendorPublic('pendopo-cipete');
        Storage::disk('r2_private')->put($video->key, 'mp4-bytes');
        config(['media.video.accel_fallback' => true]);
        auth()->logout();
        $this->flushHeaders();
        $res = $this->get('/media/video/'.$video->id);
        $res->assertOk();
        $this->assertSame('video/mp4', $res->headers->get('content-type'));
    }
}
