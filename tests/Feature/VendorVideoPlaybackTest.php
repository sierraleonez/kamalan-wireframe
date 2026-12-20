<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Models\Category;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorVideo;
use App\Support\NginxVideo;
use App\Support\VendorVideoUploads;
use Aws\CommandInterface;
use Aws\S3\S3ClientInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

/**
 * V4: pemutar video di halaman vendor lewat domain kita (X-Accel-Redirect ke nginx → R2 privat).
 * Klien S3 palsu (tanpa jaringan, tanpa bucket sungguhan); Storage::fake('r2_private') untuk
 * cadangan lokal / cek kunci objek.
 */
class VendorVideoPlaybackTest extends TestCase
{
    use CompletesVendors;

    private Vendor $vendor;

    private User $admin;

    private User $visitor;

    /** @var list<array{name:string, args:array, expires:int}> presign yang diminta */
    public array $presigns = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'filesystems.disks.r2.bucket' => 'public-bucket',
            'filesystems.disks.r2_private.bucket' => 'private-bucket',
            'media.video.accel_fallback' => false,   // tes header X-Accel: selalu rute nginx
        ]);
        Storage::fake('r2_private');
        $this->admin = User::factory()->create();
        $this->visitor = User::factory()->visitor()->create();
        $this->vendor = $this->completeVendor(Vendor::where('slug', 'ballroom-kebayoran')->firstOrFail());
    }

    protected function tearDown(): void
    {
        VendorVideoUploads::fakeClient(null);
        parent::tearDown();
    }

    /** Klien S3 palsu: hanya GetObject → tautan GET bertanda tangan bergaya R2 (path-style, X-Amz-*). */
    private function fakeS3(array $overrides = []): void
    {
        $s3 = Mockery::mock(S3ClientInterface::class);
        $s3->shouldReceive('getCommand')->andReturnUsing(function (string $name, array $args) {
            $command = Mockery::mock(CommandInterface::class);
            $command->shouldReceive('getName')->andReturn($name);
            $command->shouldReceive('toArray')->andReturn($args);
            $command->shouldReceive('offsetGet')->andReturnUsing(fn ($k) => $args[$k] ?? null);

            return $command;
        });
        $s3->shouldReceive('createPresignedRequest')->andReturnUsing(function (CommandInterface $command, $expires) use ($overrides) {
            $args = $command->toArray();
            $expiresAt = $expires instanceof \DateTimeInterface ? $expires->getTimestamp() : (int) $expires;
            $this->presigns[] = ['name' => $command->getName(), 'args' => $args, 'expires' => $expiresAt];
            $host = $overrides['host'] ?? 'acc123.r2.cloudflarestorage.com';
            $q = http_build_query([
                'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => 'key/20261221/auto/s3/aws4_request',
                'X-Amz-Date' => '20261221T000000Z', 'X-Amz-Expires' => 60, 'X-Amz-SignedHeaders' => 'host',
                'X-Amz-Signature' => 'deadbeef'.md5($args['Key'] ?? ''),
            ]);

            return new PsrRequest('GET', 'https://'.$host.'/'.$args['Bucket'].'/'.$args['Key'].'?'.$q);
        });
        foreach ($overrides as $name => $fn) {
            if ($name !== 'host') {
                $s3->shouldReceive($name)->andReturnUsing($fn);
            }
        }
        VendorVideoUploads::fakeClient($s3);
    }

    private function readyVideo(array $attrs = []): VendorVideo
    {
        return VendorVideo::create($attrs + [
            'vendor_id' => $this->vendor->id,
            'status' => VendorVideo::READY,
            'key' => 'videos/'.$this->vendor->id.'/clip.mp4',
            'poster_key' => 'videos/'.$this->vendor->id.'/clip.webp',
            'duration_s' => 84,
            'width' => 1280,
            'height' => 720,
            'bytes' => 1234,
            'caption' => 'Suasana resepsi',
            'sort' => 0,
        ]);
    }

    /** Cache-Control berisi direktif yang diminta (urutan directive bebas). */
    private function assertCacheControl($res, string $visibility, int $maxAge): void
    {
        $parts = array_map('trim', explode(',', (string) $res->headers->get('Cache-Control')));
        $this->assertContains($visibility, $parts, 'Cache-Control: '.$res->headers->get('Cache-Control'));
        $this->assertContains('max-age='.$maxAge, $parts, 'Cache-Control: '.$res->headers->get('Cache-Control'));
        $this->assertNotContains('no-store', $parts);
    }

    /** Permintaan seperti yang diteruskan nginx (header penanda X-Accel-Nginx) dari tamu. */
    private function viaNginx(string $uri)
    {
        auth()->logout();
        $this->flushHeaders();

        return $this->withHeaders([NginxVideo::NGINX_HEADER => '1'])->get($uri);
    }

    /** Permintaan tanpa header nginx (cadangan lokal di local/testing) dari tamu. */
    private function direct(string $uri)
    {
        auth()->logout();
        $this->flushHeaders();

        return $this->withHeaders([NginxVideo::NGINX_HEADER => '0'])->get($uri);
    }

    private function adminGet(string $uri, bool $nginx = false)
    {
        auth()->logout();
        $this->flushHeaders();
        $this->actingAs($this->admin);

        return ($nginx ? $this->withHeaders([NginxVideo::NGINX_HEADER => '1']) : $this->withHeaders([NginxVideo::NGINX_HEADER => '0']))->get($uri);
    }

    private function visitorGet(string $uri, bool $nginx = false)
    {
        auth()->logout();
        $this->flushHeaders();
        $this->actingAs($this->visitor);

        return ($nginx ? $this->withHeaders([NginxVideo::NGINX_HEADER => '1']) : $this->withHeaders([NginxVideo::NGINX_HEADER => '0']))->get($uri);
    }

    public function test_ready_video_answers_with_x_accel_redirect_to_internal_r2_location(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();

        $res = $this->viaNginx('/media/video/'.$v->id)->assertOk();
        $this->assertNull($res->headers->get('Location'), 'Tidak boleh redirect ke R2.');
        $this->assertSame([], $res->headers->getCookies(), 'Respons video tidak boleh memasang cookie.');
        $this->assertSame('', (string) $res->headers->get('Set-Cookie'));

        $accel = (string) $res->headers->get('X-Accel-Redirect');
        $this->assertStringStartsWith('/_private_r2/acc123.r2.cloudflarestorage.com/private-bucket/videos/'.$this->vendor->id.'/clip.mp4?', $accel);
        $this->assertStringContainsString('X-Amz-Signature=', $accel);
        $this->assertStringContainsString('X-Amz-Expires=60', $accel);
        // Byte tidak dialirkan Laravel.
        $this->assertSame('', $res->getContent());
        // Header respons: Content-Type, Cache-Control private, Content-Disposition inline.
        $res->assertHeader('Content-Type', 'video/mp4');
        $this->assertCacheControl($res, 'private', 3600);
        $res->assertHeader('Content-Disposition', 'inline');
        // Presign = GetObject pada kunci mp4 di bucket privat, umur ~60 dtk, ResponseContentType mp4.
        $this->assertCount(1, $this->presigns);
        $this->assertSame('GetObject', $this->presigns[0]['name']);
        $this->assertSame('private-bucket', $this->presigns[0]['args']['Bucket']);
        $this->assertSame($v->key, $this->presigns[0]['args']['Key']);
        $this->assertSame('video/mp4', $this->presigns[0]['args']['ResponseContentType']);
        $this->assertEqualsWithDelta(now()->timestamp + 60, $this->presigns[0]['expires'], 5);
    }

    public function test_poster_answers_with_x_accel_redirect_webp_public_cache(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();

        $res = $this->viaNginx('/media/video/'.$v->id.'/poster')->assertOk();
        $accel = (string) $res->headers->get('X-Accel-Redirect');
        $this->assertStringStartsWith('/_private_r2/acc123.r2.cloudflarestorage.com/private-bucket/videos/'.$this->vendor->id.'/clip.webp?', $accel);
        $this->assertSame([], $res->headers->getCookies(), 'Respons sampul (Cache-Control publik) tidak boleh memasang cookie sesi/XSRF.');
        $this->assertSame('', (string) $res->headers->get('Set-Cookie'));
        $res->assertHeader('Content-Type', 'image/webp');
        $this->assertCacheControl($res, 'public', 86400);
        $res->assertHeader('Content-Disposition', 'inline');
        $this->assertSame('image/webp', $this->presigns[0]['args']['ResponseContentType']);
        $this->assertSame($v->poster_key, $this->presigns[0]['args']['Key']);
    }

    public function test_video_without_poster_key_or_without_key_is_404(): void
    {
        $this->fakeS3();
        $noPoster = $this->readyVideo(['poster_key' => null]);
        $noKey = $this->readyVideo(['key' => null]);

        $this->viaNginx('/media/video/'.$noPoster->id.'/poster')->assertNotFound();
        $this->viaNginx('/media/video/'.$noKey->id)->assertNotFound();
        $this->viaNginx('/media/video/'.$noKey->id.'/poster')->assertOk();   // sampul tetap bisa
    }

    public function test_unpublished_vendor_is_404_for_video_and_poster(): void
    {
        $this->fakeS3();
        // Vendor ada di database tapi tidak tampil di katalog publik: tanpa jenis acara (halaman
        // vendornya juga 404 di /{type}/{cat}/{slug}).
        $hidden = Vendor::create([
            'slug' => 'vendor-belum-tayang', 'name' => 'Vendor Belum Tayang',
            'category_id' => Category::where('slug', 'venue')->value('id'),
            'area_id' => $this->vendor->area_id, 'hood' => 'Cipete', 'price' => 1000000, 'wa' => '081234567890',
        ]);
        $v = $this->readyVideo(['vendor_id' => $hidden->id, 'key' => 'videos/'.$hidden->id.'/a.mp4', 'poster_key' => 'videos/'.$hidden->id.'/a.webp']);

        $this->viaNginx('/media/video/'.$v->id)->assertNotFound();
        $this->viaNginx('/media/video/'.$v->id.'/poster')->assertNotFound();
        // Halaman vendor-nya memang 404.
        $this->get('/wedding/venue/vendor-belum-tayang')->assertNotFound();

        // Admin tetap boleh melihat sampulnya (form admin), juga lewat cadangan lokal tanpa header nginx.
        $this->adminGet('/media/video/'.$v->id.'/poster')->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->adminGet('/media/video/'.$v->id.'/poster', true)->assertOk()->assertHeader('Content-Type', 'image/webp');
        // Admin tidak bisa memutar video vendor yang belum tampil di katalog publik (hanya sampul).
        $this->adminGet('/media/video/'.$v->id, true)->assertNotFound();
        // Pengunjung biasa yang masuk: tidak.
        $this->visitorGet('/media/video/'.$v->id.'/poster')->assertNotFound();
        $this->visitorGet('/media/video/'.$v->id)->assertNotFound();
    }

    public function test_vendor_without_public_catalog_entry_is_404(): void
    {
        $this->fakeS3();
        // Vendor yatim: kategori sudah tidak ada / tidak punya jenis acara → halaman publik 404.
        $v = $this->readyVideo();
        $this->vendor->occasions()->detach();

        $this->viaNginx('/media/video/'.$v->id)->assertNotFound();
        $this->viaNginx('/media/video/'.$v->id.'/poster')->assertNotFound();
    }

    public function test_non_ready_videos_are_404(): void
    {
        $this->fakeS3();
        foreach ([VendorVideo::UPLOADING, VendorVideo::PROCESSING, VendorVideo::FAILED] as $status) {
            $v = $this->readyVideo(['status' => $status]);
            $this->viaNginx('/media/video/'.$v->id)->assertNotFound();
            $this->viaNginx('/media/video/'.$v->id.'/poster')->assertNotFound();
            $this->direct('/media/video/'.$v->id)->assertNotFound();
            $this->adminGet('/media/video/'.$v->id.'/poster')->assertNotFound();
            $this->adminGet('/media/video/'.$v->id.'/poster', true)->assertNotFound();
        }
        // Baris milik halaman create (vendor_id null, belum tertaut ke vendor): belum tayang untuk
        // publik; admin boleh melihat sampulnya di form buat vendor (pendingVideos).
        $pending = $this->readyVideo(['vendor_id' => null]);
        $this->viaNginx('/media/video/'.$pending->id)->assertNotFound();
        $this->viaNginx('/media/video/'.$pending->id.'/poster')->assertNotFound();
        $this->visitorGet('/media/video/'.$pending->id.'/poster')->assertNotFound();
        $this->adminGet('/media/video/'.$pending->id.'/poster', true)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->adminGet('/media/video/'.$pending->id, true)->assertNotFound();
    }

    public function test_wrong_id_is_404(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        foreach (['999999', '0', '-1', 'abc', '1abc', '1.0', '../../etc/passwd', '999999999999999999999'] as $id) {
            $this->viaNginx('/media/video/'.$id)->assertNotFound();
            $this->viaNginx('/media/video/'.$id.'/poster')->assertNotFound();
        }
        $this->viaNginx('/media/video/'.$v->id.'/poster/extra')->assertNotFound();
    }

    public function test_no_login_needed_and_visitor_can_play_published_vendor(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        auth()->logout();

        $this->viaNginx('/media/video/'.$v->id)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->actingAs($this->visitor)->withHeaders([NginxVideo::NGINX_HEADER => '1'])->get('/media/video/'.$v->id)->assertOk();   // pengunjung yang masuk juga boleh memutar
    }

    public function test_no_r2_host_or_presigned_url_leaks_into_public_vendor_html(): void
    {
        $this->fakeS3();
        $a = $this->readyVideo(['sort' => 0, 'caption' => 'Akad <b>&</b>']);
        $b = $this->readyVideo(['sort' => 1, 'duration_s' => 180, 'caption' => '']);

        $html = $this->get('/wedding/venue/'.$this->vendor->slug)->assertOk()->getContent();

        // Tidak ada host R2 / tautan bertanda tangan / kunci objek di HTML publik.
        $this->assertStringNotContainsString('cloudflarestorage.com', $html);
        $this->assertStringNotContainsString('r2_private', $html);
        $this->assertStringNotContainsString('X-Amz-', $html);
        $this->assertStringNotContainsString('_private_r2', $html);
        $this->assertStringNotContainsString('videos/'.$this->vendor->id.'/clip', $html);
        $this->assertStringNotContainsString('private-bucket', $html);

        // Yang tampil hanya URL domain kita (tidak ada URL R2).
        $this->assertStringContainsString('/media/video/'.$a->id, $html);
        $this->assertStringContainsString('/media/video/'.$a->id.'/poster', $html);
        $this->assertStringContainsString('/media/video/'.$b->id, $html);
        // Sampul urutan 0 = sampul foto, sama seperti tanpa video (LCP/fetchpriority).
        $this->assertMatchesRegularExpression('/class="shot shot-main"[^>]*>\s*<img[^>]*fetchpriority="high"/', $html);
    }

    public function test_gallery_shows_videos_after_cover_with_play_badge_duration_and_chip(): void
    {
        $a = $this->readyVideo(['sort' => 0, 'duration_s' => 84, 'caption' => 'Suasana resepsi']);
        $b = $this->readyVideo(['sort' => 1, 'duration_s' => 5, 'caption' => '']);

        $html = $this->get('/wedding/venue/'.$this->vendor->slug)->assertOk()->getContent();

        // Chip lompat ke video pertama.
        $this->assertStringContainsString('data-testid="video-chip"', $html);
        $this->assertStringContainsString('▶ Video', $html);
        // Tile video: poster + ▶ + durasi "1:24" / "0:05", label aksesibel.
        $this->assertStringContainsString('data-video-tile="'.$a->id.'"', $html);
        $this->assertStringContainsString('aria-label="Putar video 1 dari 2, 1:24"', $html);
        $this->assertStringContainsString('aria-label="Putar video 2 dari 2, 0:05"', $html);
        $this->assertMatchesRegularExpression('~data-video-tile="'.$a->id.'"[^>]*>\s*<img src="'.preg_quote(rtrim(url('/'), '/'), '~').'/media/video/'.$a->id.'/poster"~', $html);
        $this->assertStringContainsString('<span class="video-dur" aria-hidden="true">1:24</span>', $html);
        $this->assertStringContainsString('<span class="play-badge" aria-hidden="true">▶</span>', $html);
        // Video setelah semua foto di galeri: tile video muncul setelah tile foto terakhir.
        $this->assertGreaterThan(strpos($html, 'Lihat foto 2 dari'), strpos($html, 'data-video-tile="'.$a->id.'"'));
        // Data penampil: foto dulu, lalu video urut sort; tidak ada autoplay; preload none + playsinline + controls + poster; caption video.
        $this->assertDoesNotMatchRegularExpression('/<video[^>]*\bautoplay\b/', $html);
        $this->assertStringContainsString('controls playsinline preload="none"', $html);
        // x-data="gallery(@js(foto), @js(video), alt, nama)": argumen pertama daftar foto (hanya
        // foto), argumen kedua daftar video urut sort (src/poster domain kita, caption, label
        // aksesibel). Blade @js menghasilkan JSON.parse('...') dengan \u0022 untuk kutip.
        preg_match('~x-data="gallery\((.*)\)">~m', $html, $mm);
        $this->assertNotEmpty($mm[1] ?? '', 'x-data galeri tidak ditemukan.');
        preg_match_all("~JSON\\.parse\\('(.*?)'\\)~s", $mm[1], $parsed);
        $this->assertCount(2, $parsed[1], 'galeri harus punya dua argumen JSON: foto dan video');
        // Di sini teks masih JSON mentah (\u0022 = kutip, \/ = garis miring = escape JSON standar).
        // json_decode membuka keduanya; loop hanya untuk memastikan nilai string-nya bentuk biasa.
        $decode = function (string $js): array {
            $data = json_decode(str_replace('\\u0022', '"', $js), true);
            array_walk_recursive($data, function (&$v) {
                if (is_string($v)) {
                    $v = str_replace('\\/', '/', $v);
                }
            });

            return $data;
        };
        $photos = $decode($parsed[1][0]);
        $videos = $decode($parsed[1][1]);
        $this->assertIsArray($photos, 'JSON foto: '.substr($parsed[1][0], 0, 200));
        $this->assertIsArray($videos, 'JSON video: '.substr($parsed[1][1], 0, 200));
        $this->assertNotEmpty($photos);
        $this->assertSame(['photo'], array_values(array_unique(array_column($photos, 'type'))));
        $this->assertSame(['video', 'video'], array_column($videos, 'type'));
        $this->assertSame(['Suasana resepsi', ''], array_column($videos, 'caption'));
        $this->assertSame(['Putar video 1 dari 2, 1:24', 'Putar video 2 dari 2, 0:05'], array_column($videos, 'aria'));
        $this->assertSame(url('/media/video/'.$a->id), $videos[0]['src']);
        $this->assertSame(url('/media/video/'.$a->id.'/poster'), $videos[0]['poster']);
        $this->assertSame(url('/media/video/'.$b->id), $videos[1]['src']);
        $this->assertStringNotContainsString('cloudflarestorage', $parsed[1][1]);
        $this->assertLessThan(strpos($html, 'data-video-tile="'.$b->id.'"'), strpos($html, 'data-video-tile="'.$a->id.'"'));
    }

    public function test_vendor_without_videos_has_no_video_markup_or_chip(): void
    {
        $this->readyVideo(['status' => VendorVideo::PROCESSING]);   // belum siap: tidak tampil
        $html = $this->get('/wedding/venue/'.$this->vendor->slug)->assertOk()->getContent();

        $this->assertStringNotContainsString('/media/video/', $html);
        $this->assertStringNotContainsString('video-chip', $html);
        $this->assertStringNotContainsString('▶ Video', $html);
        $this->assertStringNotContainsString('shot-video', $html);
        $this->assertStringNotContainsString('"type":"video"', $html);
        // x-data galeri tetap punya bentuk lama: daftar foto + argumen video kosong.
        $this->assertStringContainsString("gallery([", $html);
        // Chip "Video" hanya untuk vendor yang punya video: tidak ada teks "Putar video".
        $this->assertStringNotContainsString('Putar video', $html);
    }

    public function test_vendor_with_only_videos_and_no_photo_still_renders_gallery(): void
    {
        $v = $this->vendor;
        $v->vendorPhotos()->delete();
        $a = $this->readyVideo(['sort' => 0]);

        $html = $this->get('/wedding/venue/'.$v->slug)->assertOk()->getContent();
        $this->assertStringContainsString('data-video-tile="'.$a->id.'"', $html);
        $this->assertStringContainsString('data-testid="video-chip"', $html);
    }

    public function test_catalog_carries_only_ready_videos_in_sort_order(): void
    {
        $a = $this->readyVideo(['sort' => 2]);
        $b = $this->readyVideo(['sort' => 0]);
        $this->readyVideo(['sort' => 1, 'status' => VendorVideo::PROCESSING]);
        $this->readyVideo(['sort' => 1, 'status' => VendorVideo::READY, 'key' => null]);
        Catalog::flush();

        $videos = Catalog::vendor($this->vendor->slug)['videos'];
        $this->assertSame([$b->id, $a->id], array_column($videos, 'id'));
        $this->assertSame(url('/media/video/'.$b->id), $videos[0]['src']);
        $this->assertSame(url('/media/video/'.$b->id.'/poster'), $videos[0]['poster']);
    }

    public function test_admin_form_uses_real_poster_url_for_ready_videos(): void
    {
        $this->actingAs($this->admin);
        $processing = $this->readyVideo(['status' => VendorVideo::PROCESSING, 'sort' => 1]);
        $ready = $this->readyVideo(['status' => VendorVideo::READY, 'sort' => 0]);

        $rows = collect(Livewire::test(EditVendor::class, ['record' => $this->vendor->id])->instance()->videos())->keyBy('id');
        $this->assertSame(url('/media/video/'.$ready->id.'/poster'), $rows[$ready->id]['poster_url']);
        $this->assertNull($rows[$processing->id]['poster_url']);
        $this->assertSame(url('/media/video/'.$ready->id.'/poster'), $ready->posterUrl());
        $this->assertNull($processing->posterUrl());
    }

    public function test_local_fallback_streams_from_fake_disk_with_range_only_outside_production(): void
    {
        config(['media.video.accel_fallback' => true]);
        $v = $this->readyVideo();
        $bytes = str_repeat('0123456789abcdef', 64);   // 1024 byte
        Storage::fake('r2_private');
        Storage::disk('r2_private')->put($v->key, $bytes);
        Storage::disk('r2_private')->put($v->poster_key, 'WEBP');

        // Permintaan tanpa header nginx (php artisan serve): byte mengalir dari disk, 206 untuk Range.
        $full = $this->get('/media/video/'.$v->id)->assertOk();
        $full->assertHeader('Content-Type', 'video/mp4');
        $this->assertCacheControl($full, 'private', 3600);
        $full->assertHeader('Accept-Ranges', 'bytes');
        $full->assertHeader('Content-Length', '1024');
        $this->assertSame($bytes, $full->streamedContent());

        $range = fn (string $value) => $this->call('GET', '/media/video/'.$v->id, [], [], [], ['HTTP_RANGE' => $value]);

        $part = $range('bytes=100-199')->assertStatus(206);
        $part->assertHeader('Content-Range', 'bytes 100-199/1024');
        $part->assertHeader('Content-Length', '100');
        $this->assertSame(substr($bytes, 100, 100), $part->streamedContent());

        $open = $range('bytes=1000-')->assertStatus(206);
        $open->assertHeader('Content-Range', 'bytes 1000-1023/1024');
        $this->assertSame(substr($bytes, 1000), $open->streamedContent());

        $bad = $range('bytes=5000-6000')->assertStatus(416);
        $bad->assertHeader('Content-Range', 'bytes */1024');

        $poster = $this->get('/media/video/'.$v->id.'/poster')->assertOk();
        $poster->assertHeader('Content-Type', 'image/webp');
        $this->assertCacheControl($poster, 'public', 86400);
        $this->assertSame('WEBP', $poster->streamedContent());

        // Kunci objek tidak ada di disk → 404.
        Storage::disk('r2_private')->delete($v->key);
        $this->get('/media/video/'.$v->id)->assertNotFound();
    }

    public function test_local_fallback_is_disabled_in_production(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        config(['media.video.accel_fallback' => true]);
        $this->app['env'] = 'production';

        // Produksi tanpa nginx sekalipun: tetap X-Accel-Redirect (tidak pernah stream sendiri).
        try {
            $res = $this->get('/media/video/'.$v->id)->assertOk();
            $this->assertStringStartsWith('/_private_r2/', (string) $res->headers->get('X-Accel-Redirect'));
            $this->assertSame('', $res->getContent());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_internal_uri_parsing_and_validation(): void
    {
        $uri = NginxVideo::internalUri('https://acc.r2.cloudflarestorage.com/private-bucket/videos/104/a.mp4?X-Amz-Algorithm=AWS4&X-Amz-Signature=abc%2Fdef&X-Amz-Expires=60');
        $this->assertSame('acc.r2.cloudflarestorage.com', $uri['host']);
        $this->assertSame('/private-bucket/videos/104/a.mp4', $uri['path']);
        $this->assertSame('/_private_r2/acc.r2.cloudflarestorage.com/private-bucket/videos/104/a.mp4?X-Amz-Algorithm=AWS4&X-Amz-Signature=abc%2Fdef&X-Amz-Expires=60', $uri['uri']);
        $this->assertStringNotContainsString('https://', $uri['uri']);

        foreach (['https://acc.r2.cloudflarestorage.com/k', 'https:///k?x=1', 'not a url?x=1', "https://a/r2.evil.com/x?x=1\nSet-Cookie: a=b", 'https://acc.r2.cloudflarestorage.com/../x?y=1'] as $bad) {
            try {
                NginxVideo::internalUri($bad);
                $this->fail('Sebaiknya ditolak: '.$bad);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_accel_prefix_is_configurable(): void
    {
        $this->fakeS3();
        config(['media.video.accel_prefix' => '/_r2_internal/']);
        $v = $this->readyVideo();

        $res = $this->viaNginx('/media/video/'.$v->id)->assertOk();
        $this->assertStringStartsWith('/_r2_internal/acc123.r2.cloudflarestorage.com/private-bucket/', (string) $res->headers->get('X-Accel-Redirect'));
    }

    public function test_webm_fallback_route_is_local_only_and_streams_webm(): void
    {
        Storage::fake('r2_private');
        Storage::disk('r2_private')->put('videos/1/v.webm', 'webm-bytes');
        $video = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => 'ready', 'key' => 'videos/1/v.mp4', 'poster_key' => 'videos/1/v.webp', 'duration_s' => 4, 'sort' => 0]);

        // Di luar produksi + tanpa nginx (permintaan langsung): /webm menyajikan salinan .webm lokal.
        config(['media.video.accel_fallback' => true]);
        $this->flushHeaders();   // tes lain bisa saja membiarkan header X-Accel-Nginx: 1 terbawa
        $res = $this->withHeaders([NginxVideo::NGINX_HEADER => '0'])->get('/media/video/'.$video->id.'/webm');
        $res->assertOk();
        $this->assertSame('video/webm', $res->headers->get('content-type'));
        $this->assertSame('webm-bytes', $res->streamedContent());

        // Lewat nginx (penanda X-Accel-Nginx): /webm tidak ada (404), bukan X-Accel.
        $this->viaNginx('/media/video/'.$video->id.'/webm')->assertNotFound();

        // Di produksi selalu 404: cadangan lokal tidak pernah ada di produksi.
        $this->app['env'] = 'production';
        try {
            $this->direct('/media/video/'.$video->id.'/webm')->assertNotFound();
        } finally {
            $this->app['env'] = 'testing';
        }
    }
}
