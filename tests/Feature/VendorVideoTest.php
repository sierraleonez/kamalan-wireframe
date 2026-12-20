<?php

namespace Tests\Feature;

use App\Models\Vendor;
use App\Models\VendorVideo;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
        $this->assertSame(500 * 1024 * 1024, config('media.video.max_bytes'));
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

        $this->artisan('media:prune-video-tmp')->assertSuccessful();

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

    public function test_prune_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $event = $events->first(fn ($e) => str_contains((string) $e->command, 'media:prune-video-tmp'));

        $this->assertNotNull($event, 'media:prune-video-tmp harus terjadwal');
        $this->assertSame('0 0 * * *', $event->expression);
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
}
