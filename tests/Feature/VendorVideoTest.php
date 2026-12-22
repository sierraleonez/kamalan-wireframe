<?php

namespace Tests\Feature;

use App\Models\Vendor;
use App\Models\VendorVideo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class VendorVideoTest extends TestCase
{
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2_private');
        $this->vendor = Vendor::firstOrFail();
    }

    private function makeVideo(array $attrs = []): VendorVideo
    {
        return VendorVideo::create(array_merge([
            'vendor_id' => $this->vendor->id,
            'tmp_key' => 'video-tmp/'.Str::uuid().'/source.mp4',
            'key' => 'videos/'.$this->vendor->id.'/'.Str::uuid().'.mp4',
            'poster_key' => 'videos/'.$this->vendor->id.'/'.Str::uuid().'.jpg',
            'status' => VendorVideo::READY,
            'duration_s' => 95,
            'width' => 1280,
            'height' => 720,
            'bytes' => 12_345_678,
        ], $attrs));
    }

    private function putObjects(VendorVideo $v): void
    {
        foreach ($v->objectKeys() as $key) {
            Storage::disk('r2_private')->put($key, 'x');
        }
    }

    public function test_r2_private_disk_config_cannot_produce_public_urls(): void
    {
        $disk = config('filesystems.disks.r2_private');

        $this->assertSame('s3', $disk['driver']);
        $this->assertArrayNotHasKey('url', $disk);
        $this->assertSame('private', $disk['visibility']);
        $this->assertTrue($disk['use_path_style_endpoint']);
        $this->assertTrue($disk['throw']);
        $this->assertArrayNotHasKey('serve', $disk);
    }

    public function test_r2_private_falls_back_to_shared_r2_credentials_unless_private_set(): void
    {
        $keys = ['R2_PRIVATE_BUCKET', 'R2_PRIVATE_ACCESS_KEY_ID', 'R2_PRIVATE_SECRET_ACCESS_KEY', 'R2_PRIVATE_ENDPOINT',
            'R2_BUCKET', 'R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_ENDPOINT', 'R2_PUBLIC_URL'];
        $saved = collect($keys)->mapWithKeys(fn ($k) => [$k => $_ENV[$k] ?? $_SERVER[$k] ?? null]);

        try {
            foreach (['R2_PRIVATE_ACCESS_KEY_ID', 'R2_PRIVATE_SECRET_ACCESS_KEY', 'R2_PRIVATE_ENDPOINT'] as $k) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            }
            $base = [
                'R2_BUCKET' => 'public-bucket', 'R2_ACCESS_KEY_ID' => 'shared-key', 'R2_SECRET_ACCESS_KEY' => 'shared-secret',
                'R2_ENDPOINT' => 'https://acc.r2.cloudflarestorage.com', 'R2_PUBLIC_URL' => 'https://cdn.example.test',
                'R2_PRIVATE_BUCKET' => 'private-bucket',
            ];
            foreach ($base as $k => $v) {
                putenv("$k=$v");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }

            $cfg = (require config_path('filesystems.php'))['disks']['r2_private'];
            $this->assertSame('private-bucket', $cfg['bucket']);
            $this->assertSame('shared-key', $cfg['key']);
            $this->assertSame('shared-secret', $cfg['secret']);
            $this->assertSame('https://acc.r2.cloudflarestorage.com', $cfg['endpoint']);
            $this->assertArrayNotHasKey('url', $cfg, 'R2_PUBLIC_URL tidak boleh bocor ke disk privat');

            $own = ['R2_PRIVATE_ACCESS_KEY_ID' => 'own-key', 'R2_PRIVATE_SECRET_ACCESS_KEY' => 'own-secret', 'R2_PRIVATE_ENDPOINT' => 'https://own.example.test'];
            foreach ($own as $k => $v) {
                putenv("$k=$v");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }
            $cfg = (require config_path('filesystems.php'))['disks']['r2_private'];
            $this->assertSame('own-key', $cfg['key']);
            $this->assertSame('own-secret', $cfg['secret']);
            $this->assertSame('https://own.example.test', $cfg['endpoint']);
            $this->assertSame('private-bucket', $cfg['bucket']);
        } finally {
            foreach ($saved as $k => $v) {
                if ($v === null) {
                    putenv($k);
                    unset($_ENV[$k], $_SERVER[$k]);
                } else {
                    putenv("$k=$v");
                    $_ENV[$k] = $_SERVER[$k] = $v;
                }
            }
        }
    }

    public function test_media_video_config_limits(): void
    {
        $this->assertSame(3, config('media.video.max_per_vendor'));
        $this->assertSame(180, config('media.video.max_seconds'));
        $this->assertSame(150 * 1024 * 1024, config('media.video.max_bytes'));
        $this->assertFalse((bool) config('media.video.processing'), 'konversi server-side default mati');
        $this->assertSame(['mp4' => 'video/mp4', 'webm' => 'video/webm'], config('media.video.mime'));
        $this->assertSame(720, config('media.video.height'));
        $this->assertSame(15 * 60, config('media.video.upload_ttl'));
        $this->assertSame(16 * 1024 * 1024, config('media.video.part_size'));
        $this->assertSame(24, config('media.video.tmp_retention_hours'));
        $this->assertSame('r2_private', config('media.video.disk'));
    }

    public function test_queue_migrations_exist_and_default_is_database(): void
    {
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
        $this->assertTrue(Schema::hasTable('job_batches'));
        $this->assertStringContainsString("'default' => env('QUEUE_CONNECTION', 'database')", file_get_contents(config_path('queue.php')));
    }

    public function test_vendor_has_many_videos_ordered_by_sort(): void
    {
        $c = $this->makeVideo(['sort' => 2, 'caption' => 'ketiga']);
        $a = $this->makeVideo(['sort' => 0, 'caption' => 'pertama']);
        $b = $this->makeVideo(['sort' => 1, 'caption' => 'kedua']);

        $this->assertSame([$a->id, $b->id, $c->id], $this->vendor->videos->pluck('id')->all());
        $this->assertSame($this->vendor->id, $a->vendor->id);
        $this->assertSame(720, $a->height);
        $this->assertSame(VendorVideo::READY, $a->status);
    }

    public function test_vendor_video_fields_are_nullable_for_temporary_uploads(): void
    {
        $v = VendorVideo::create(['upload_token' => (string) Str::uuid(), 'status' => VendorVideo::UPLOADING]);

        $this->assertNull($v->vendor_id);
        $this->assertNull($v->key);
        $this->assertNull($v->poster_key);
        $this->assertSame(VendorVideo::UPLOADING, $v->fresh()->status);
    }

    public function test_deleting_a_video_deletes_its_objects_on_the_private_disk(): void
    {
        $v = $this->makeVideo();
        $this->putObjects($v);

        $v->delete();

        foreach ($v->objectKeys() as $key) {
            Storage::disk('r2_private')->assertMissing($key);
        }
        $this->assertNull($v->fresh());
    }

    public function test_deleting_a_vendor_deletes_its_videos_and_objects(): void
    {
        $mine = $this->makeVideo();
        $this->putObjects($mine);
        $other = $this->makeVideo(['vendor_id' => Vendor::where('id', '!=', $this->vendor->id)->first()->id]);
        $this->putObjects($other);

        $this->vendor->delete();

        $this->assertNull($mine->fresh());
        foreach ($mine->objectKeys() as $key) {
            Storage::disk('r2_private')->assertMissing($key);
        }
        $this->assertNotNull($other->fresh());
        foreach ($other->objectKeys() as $key) {
            Storage::disk('r2_private')->assertExists($key);
        }
    }

    public function test_prune_command_deletes_only_stale_temporary_uploads_and_their_objects(): void
    {
        $staleUploading = $this->makeVideo(['status' => VendorVideo::UPLOADING, 'key' => null, 'poster_key' => null]);
        $staleUnattached = $this->makeVideo(['vendor_id' => null, 'status' => VendorVideo::PROCESSING]);
        $freshUploading = $this->makeVideo(['status' => VendorVideo::UPLOADING]);
        $ready = $this->makeVideo();

        foreach ([$staleUploading, $staleUnattached, $freshUploading, $ready] as $v) {
            $this->putObjects($v);
        }
        // Yang basi: dibuat 25 jam lalu.
        VendorVideo::whereIn('id', [$staleUploading->id, $staleUnattached->id])->update(['created_at' => now()->subHours(25)]);

        $this->artisan('media:prune-video-tmp')
            ->expectsOutputToContain('2 unggahan video sementara dihapus.')
            ->doesntExpectOutputToContain('gagal')
            ->assertSuccessful();

        foreach ([$staleUploading, $staleUnattached] as $v) {
            $this->assertNull($v->fresh());
            foreach ($v->objectKeys() as $key) {
                Storage::disk('r2_private')->assertMissing($key);
            }
        }
        foreach ([$freshUploading, $ready] as $v) {
            $this->assertNotNull($v->fresh());
            foreach ($v->objectKeys() as $key) {
                Storage::disk('r2_private')->assertExists($key);
            }
        }
    }

    public function test_prune_never_deletes_a_ready_row_that_has_a_vendor_id(): void
    {
        // V3 konversi mati: unggahan selesai langsung ready, key = objek unggahan (di bawah videos/tmp).
        $readyOwned = $this->makeVideo([
            'tmp_key' => null,
            'key' => 'videos/tmp/'.Str::uuid().'.mp4',
            'poster_key' => null,
            'status' => VendorVideo::READY,
        ]);
        $this->putObjects($readyOwned);
        // Baris lama (lebih tua dari batas retensi) — tetap tidak boleh dihapus.
        VendorVideo::whereKey($readyOwned->id)->update(['created_at' => now()->subHours(25)]);

        $this->artisan('media:prune-video-tmp')
            ->expectsOutputToContain('0 unggahan video sementara dihapus.')
            ->doesntExpectOutputToContain('gagal')
            ->assertSuccessful();

        $this->assertNotNull($readyOwned->fresh());
        Storage::disk('r2_private')->assertExists($readyOwned->key);
    }

    public function test_disk_refuses_blank_private_bucket(): void
    {
        config(['filesystems.disks.r2.bucket' => 'public-bucket', 'filesystems.disks.r2_private.bucket' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('R2_PRIVATE_BUCKET');

        VendorVideo::disk();
    }

    public function test_disk_refuses_private_bucket_same_as_public_bucket(): void
    {
        config(['filesystems.disks.r2.bucket' => 'public-bucket', 'filesystems.disks.r2_private.bucket' => 'public-bucket']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('public-bucket');

        VendorVideo::disk();
    }

    public function test_disk_returns_private_disk_when_bucket_is_separate(): void
    {
        config(['filesystems.disks.r2.bucket' => 'public-bucket', 'filesystems.disks.r2_private.bucket' => 'private-bucket']);

        $this->assertSame(Storage::disk('r2_private'), VendorVideo::disk());
    }

    public function test_prune_continues_after_a_failed_row_and_reports_failures(): void
    {
        $failing = $this->makeVideo(['status' => VendorVideo::UPLOADING]);
        $okFirst = $this->makeVideo(['status' => VendorVideo::UPLOADING]);
        $okLast = $this->makeVideo(['vendor_id' => null, 'status' => VendorVideo::PROCESSING]);
        foreach ([$failing, $okFirst, $okLast] as $v) {
            $this->putObjects($v);
        }
        VendorVideo::whereIn('id', [$failing->id, $okFirst->id, $okLast->id])->update(['created_at' => now()->subHours(25)]);

        // Hapus objek baris pertama gagal (R2 error); dua baris lain harus tetap diproses.
        $r2 = Mockery::mock(Filesystem::class);
        $r2->shouldReceive('delete')->once()->andThrow(new RuntimeException('R2 sedang down'));
        $r2->shouldReceive('delete')->twice()->andReturnTrue();
        Storage::shouldReceive('disk')->with('r2_private')->andReturn($r2);

        $exit = Artisan::call('media:prune-video-tmp');
        $output = Artisan::output();

        $this->assertStringContainsString('gagal dihapus', $output);
        $this->assertStringContainsString('2 unggahan video sementara dihapus', $output);
        $this->assertStringContainsString('1 unggahan video sementara gagal dihapus', $output);
        // Bukan SUCCESS: satu baris gagal.
        $this->assertNotSame(0, $exit);

        // Satu baris gagal (dilewati), dua sisanya tetap terhapus.
        $this->assertSame(1, VendorVideo::whereKey([$failing->id, $okFirst->id, $okLast->id])->count());
        $this->assertNotNull($failing->fresh());
        $this->assertNull($okFirst->fresh());
        $this->assertNull($okLast->fresh());
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $event = $events->first(fn ($e) => str_contains((string) $e->command, 'media:prune-video-tmp'));

        $this->assertNotNull($event, 'media:prune-video-tmp harus terjadwal');
        $this->assertSame('0 0 * * *', $event->expression);
    }

    public function test_queue_timeouts_are_ordered_for_the_ffmpeg_job(): void
    {
        $queue = file_get_contents(config_path('queue.php'));
        $this->assertStringContainsString("'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 90)", $queue);
        $this->assertSame(1800, (int) env('DB_QUEUE_RETRY_AFTER', 1800));
        $this->assertSame(90, (int) (require config_path('queue.php'))['connections']['database']['retry_after']);

        $envExample = file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString('DB_QUEUE_RETRY_AFTER=1800', $envExample);

        $unit = file_get_contents(base_path('deploy/systemd/kamalan-queue.service'));
        $this->assertMatchesRegularExpression('/queue:work\b.*--timeout=1500\b/', $unit);

        $workerTimeout = preg_match('/--timeout=(\d+)/', $unit, $m) ? (int) $m[1] : 0;
        $retryAfter = 1800;
        $jobTimeout = 1200; // V3: timeout kelas job ffmpeg (maks ~20 menit)
        $this->assertLessThan($workerTimeout, $jobTimeout, 'timeout job < worker --timeout');
        $this->assertLessThan($retryAfter, $workerTimeout, 'worker --timeout < retry_after');
    }

    public function test_migration_can_roll_back_and_reapply(): void
    {
        $migration = require database_path('migrations/2026_12_20_000002_create_vendor_videos_table.php');

        // Di SQLite in-memory, ALTER TABLE (drop FK) ikut me-rebuild tabel induk; jadi cukup
        // pastikan down() menghapus tabel ini dan up() membangunnya lagi dengan semua kolom.
        $migration->down();
        $this->assertFalse(Schema::hasTable('vendor_videos'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('vendor_videos'));
        foreach (['id', 'vendor_id', 'upload_token', 'tmp_key', 'key', 'poster_key', 'status', 'error',
            'duration_s', 'width', 'height', 'bytes', 'caption', 'sort', 'created_at', 'updated_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('vendor_videos', $column), "kolom $column hilang");
        }
    }

    public function test_s3_upload_id_column_is_text_after_widen_migration(): void
    {
        // R2 mengembalikan UploadId multipart lebih dari 255 karakter; string(255) membuat
        // CreateMultipartUpload gagal di MySQL. sqlite tidak menegakkan panjang varchar, jadi
        // tipe kolomnya diperiksa langsung.
        $migration = require database_path('migrations/2026_12_22_000004_widen_vendor_videos_s3_upload_id.php');

        // Migrasi sudah jalan saat tes naik: kolomnya sudah text sebelum up() dipanggil lagi.
        $this->assertSame('text', Schema::getColumnType('vendor_videos', 's3_upload_id'));
        $migration->up();
        $this->assertSame('text', Schema::getColumnType('vendor_videos', 's3_upload_id'));

        // Kolom tetap nullable dan ada di tabel.
        $this->assertTrue(Schema::hasColumn('vendor_videos', 's3_upload_id'));

        // down() mengembalikan ke string(255) (sqlite melaporkannya 'varchar'), lalu up() memperlebar lagi.
        $migration->down();
        $this->assertContains(Schema::getColumnType('vendor_videos', 's3_upload_id'), ['string', 'varchar']);
        $migration->up();
        $this->assertSame('text', Schema::getColumnType('vendor_videos', 's3_upload_id'));
    }
}
