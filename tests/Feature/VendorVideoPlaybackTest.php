<?php

namespace Tests\Feature;

use App\Catalog\Catalog;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Models\Category;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorVideo;
use App\Support\CaddyVideo;
use App\Support\VendorVideoUploads;
use Aws\CommandInterface;
use Aws\S3\S3ClientInterface;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\Support\CompletesVendors;
use Tests\TestCase;

/**
 * V4: pemutar video di halaman vendor lewat domain kita (serah terima Caddy reverse_proxy +
 * handle_response → R2 privat; deploy/caddy/private-video.caddy).
 * Klien S3 palsu (tanpa jaringan, tanpa bucket sungguhan); Storage::fake('r2_private') untuk
 * cadangan lokal / cek kunci objek.
 */
class VendorVideoPlaybackTest extends TestCase
{
    use CompletesVendors;

    private const SECRET = 'test-secret';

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
            'media.video.proxy_secret' => self::SECRET,
            'media.video.accel_fallback' => false,   // tes header serah terima: selalu lewat Caddy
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
            // Himpunan + urutan parameter sama dengan yang dibuat aws-sdk-php untuk R2 (dilihat di produksi).
            $q = http_build_query([
                'response-content-type' => $args['ResponseContentType'] ?? 'application/octet-stream',
                'X-Amz-Content-Sha256' => 'UNSIGNED-PAYLOAD', 'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => 'key/20261221/auto/s3/aws4_request',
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

    /**
     * Permintaan seperti yang diteruskan Caddy (header penanda X-Kamalan-Proxy) dari tamu.
     * Keluar pakai freshRequest(): guard & cookie/header permintaan sebelumnya tidak ikut.
     */
    private function viaCaddy(string $uri)
    {
        $this->freshRequest();

        return $this->withHeaders([CaddyVideo::PROXY_HEADER => self::SECRET])->get($uri);
    }

    /** Permintaan tanpa penanda Caddy (cadangan lokal di local/testing, atau 404 di produksi). */
    private function direct(string $uri)
    {
        $this->freshRequest();

        return $this->get($uri);
    }

    /**
     * Sesi login admin sungguhan, seperti di browser: guard web menulis ID user ke sesi dengan kunci
     * login_web_<sha1(SessionGuard::class)>; rute media tanpa StartSession hanya membaca sesi itu
     * lewat cookie. Sesi disimpan di driver file (direktori sementara) supaya isinya benar-benar
     * bisa dibaca ulang oleh request — driver array di tes hilang saat store dibuat ulang.
     */
    private function sessionCookieFor(?User $user = null): string
    {
        $dir = sys_get_temp_dir().'/kamalan-video-sesi-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        config(['session.driver' => 'file', 'session.files' => $dir]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();

        $session = $this->app['session']->driver();
        $session->start();
        $this->app['auth']->guard('web')->login($user ?? $this->admin);
        $session->save();
        $sid = $session->getId();

        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        return $sid;
    }

    /** Setiap permintaan di tes ini berdiri sendiri: tanpa cookie/header sisa permintaan sebelumnya. */
    private function freshRequest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
    }

    /**
     * Cookie remember-me (recaller) sah untuk user: nilai mentah "id|token|hash" seperti yang dibuat
     * SessionGuard::queueRecallerCookie; withCookie() yang mengenkripsinya seperti browser.
     */
    private function rememberCookieFor(User $user): array
    {
        $guard = $this->app['auth']->guard('web');
        $name = $guard->getRecallerName();
        $value = $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$guard->hashPasswordForCookie($user->getAuthPassword());
        $this->app['auth']->forgetGuards();

        return [$name => $value];
    }

    /**
     * Permintaan atas nama admin lewat cookie sesi sungguhan (bukan actingAs): rute media tidak
     * memakai $request->user(), jadi cookie sesi-lah yang dibaca (kunci login_web_* di store sesi).
     */
    private function adminGet(string $uri, bool $caddy = false)
    {
        $this->freshRequest();
        $session = $this->sessionCookieFor();

        return $this->withCookie((string) config('session.cookie'), $session)
            ->withHeaders($caddy ? [CaddyVideo::PROXY_HEADER => self::SECRET] : [])
            ->get($uri);
    }

    /** Sesi login pengunjung (is_admin false) lewat cookie sesi sungguhan, bukan actingAs. */
    private function visitorGet(string $uri, bool $caddy = false)
    {
        $this->freshRequest();
        $session = $this->sessionCookieFor($this->visitor);

        return $this->withCookie((string) config('session.cookie'), $session)
            ->withHeaders($caddy ? [CaddyVideo::PROXY_HEADER => self::SECRET] : [])
            ->get($uri);
    }

    public function test_ready_video_answers_with_caddy_handoff_headers_to_r2_private_url(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();

        $res = $this->viaCaddy('/media/video/'.$v->id)->assertOk();
        $this->assertNull($res->headers->get('Location'), 'Tidak boleh redirect ke R2.');
        $this->assertSame([], $res->headers->getCookies(), 'Respons video tidak boleh memasang cookie.');
        $this->assertSame('', (string) $res->headers->get('Set-Cookie'));

        // Serah terima: tautan GET R2 bertanda tangan penuh + bagian-bagian untuk Caddy.
        $url = (string) $res->headers->get(CaddyVideo::HEADER);
        $this->assertStringStartsWith('https://acc123.r2.cloudflarestorage.com/private-bucket/videos/'.$this->vendor->id.'/clip.mp4?', $url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
        $this->assertStringContainsString('X-Amz-Expires=60', $url);
        $this->assertSame('acc123.r2.cloudflarestorage.com', $res->headers->get(CaddyVideo::HOST_HEADER));
        $this->assertSame('acc123.r2.cloudflarestorage.com', $res->headers->get(CaddyVideo::SNI_HEADER));
        $this->assertSame('acc123.r2.cloudflarestorage.com:443', $res->headers->get(CaddyVideo::UPSTREAM_HEADER));
        // Path + tiap parameter query dikirim terpisah (Caddy 2.11 tidak bisa meneruskan query mentah).
        $this->assertSame('/private-bucket/videos/'.$this->vendor->id.'/clip.mp4', $res->headers->get(CaddyVideo::PATH_HEADER));
        $this->assertSame('video/mp4', $res->headers->get('X-Kamalan-Q-Content-Type'));
        $this->assertSame('60', $res->headers->get('X-Kamalan-Q-Expires'));
        $this->assertNotEmpty($res->headers->get('X-Kamalan-Q-Signature'));
        // Byte tidak dialirkan Laravel.
        $this->assertSame('', $res->getContent());
        // Header respons yang dilihat klien: Content-Type, Cache-Control private, Content-Disposition inline.
        $res->assertHeader('Content-Type', 'video/mp4');
        $this->assertCacheControl($res, 'private', 3600);
        $res->assertHeader('Content-Disposition', 'inline');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        // Presign = GetObject pada kunci mp4 di bucket privat, umur ~60 dtk, ResponseContentType mp4.
        $this->assertCount(1, $this->presigns);
        $this->assertSame('GetObject', $this->presigns[0]['name']);
        $this->assertSame('private-bucket', $this->presigns[0]['args']['Bucket']);
        $this->assertSame($v->key, $this->presigns[0]['args']['Key']);
        $this->assertSame('video/mp4', $this->presigns[0]['args']['ResponseContentType']);
        $this->assertEqualsWithDelta(now()->timestamp + 60, $this->presigns[0]['expires'], 5);
    }

    public function test_poster_answers_with_caddy_handoff_webp_public_cache(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();

        $res = $this->viaCaddy('/media/video/'.$v->id.'/poster')->assertOk();
        $url = (string) $res->headers->get(CaddyVideo::HEADER);
        $this->assertStringStartsWith('https://acc123.r2.cloudflarestorage.com/private-bucket/videos/'.$this->vendor->id.'/clip.webp?', $url);
        $this->assertSame('acc123.r2.cloudflarestorage.com', $res->headers->get(CaddyVideo::HOST_HEADER));
        $this->assertSame([], $res->headers->getCookies(), 'Respons sampul (Cache-Control publik) tidak boleh memasang cookie sesi/XSRF.');
        $this->assertSame('', (string) $res->headers->get('Set-Cookie'));
        $res->assertHeader('Content-Type', 'image/webp');
        $this->assertCacheControl($res, 'public', 86400);
        $res->assertHeader('Content-Disposition', 'inline');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('image/webp', $this->presigns[0]['args']['ResponseContentType']);
        $this->assertSame($v->poster_key, $this->presigns[0]['args']['Key']);
    }

    public function test_video_without_poster_key_or_without_key_is_404(): void
    {
        $this->fakeS3();
        $noPoster = $this->readyVideo(['poster_key' => null]);
        $noKey = $this->readyVideo(['key' => null]);

        $this->viaCaddy('/media/video/'.$noPoster->id.'/poster')->assertNotFound();
        $this->viaCaddy('/media/video/'.$noKey->id)->assertNotFound();
        $this->viaCaddy('/media/video/'.$noKey->id.'/poster')->assertOk();   // sampul tetap bisa
    }

    public function test_unpublished_vendor_is_404_for_video_and_poster(): void
    {
        $this->fakeS3();
        Storage::fake('r2_private');
        // Vendor ada di database tapi tidak tampil di katalog publik: tanpa jenis acara (halaman
        // vendornya juga 404 di /{type}/{cat}/{slug}).
        $hidden = Vendor::create([
            'slug' => 'vendor-belum-tayang', 'name' => 'Vendor Belum Tayang',
            'category_id' => Category::where('slug', 'venue')->value('id'),
            'area_id' => $this->vendor->area_id, 'hood' => 'Cipete', 'price' => 1000000, 'wa' => '081234567890',
        ]);
        $v = $this->readyVideo(['vendor_id' => $hidden->id, 'key' => 'videos/'.$hidden->id.'/a.mp4', 'poster_key' => 'videos/'.$hidden->id.'/a.webp']);
        Storage::disk('r2_private')->put($v->poster_key, 'WEBP');
        // Cadangan lokal aktif (di produksi tanpa penanda Caddy tetap 404, lihat tes produksi).
        config(['media.video.accel_fallback' => true]);

        $this->viaCaddy('/media/video/'.$v->id)->assertNotFound();
        $this->viaCaddy('/media/video/'.$v->id.'/poster')->assertNotFound();
        // Halaman vendor-nya memang 404.
        $this->get('/wedding/venue/vendor-belum-tayang')->assertNotFound();

        // Admin tetap boleh melihat sampulnya (form admin) lewat Caddy, juga lewat cadangan lokal
        // tanpa penanda Caddy (mis. di server pengembangan).
        $this->adminGet('/media/video/'.$v->id.'/poster', true)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->adminGet('/media/video/'.$v->id.'/poster')->assertOk()->assertHeader('Content-Type', 'image/webp');
        // Admin tidak bisa memutar video vendor yang belum tampil di katalog publik (hanya sampul).
        $this->adminGet('/media/video/'.$v->id, true)->assertNotFound();
        // Pengunjung biasa yang masuk: tidak.
        $this->visitorGet('/media/video/'.$v->id.'/poster')->assertNotFound();
        $this->visitorGet('/media/video/'.$v->id)->assertNotFound();
    }

    /**
     * Rute media tanpa middleware StartSession: di browser sungguhan admin masuk lewat cookie sesi
     * (bukan actingAs). Admin dengan cookie sesi sah harus mendapat sampul baris pending/create;
     * tanpa cookie (atau cookie salah) tetap 404; respons tidak memasang Set-Cookie.
     */
    public function test_admin_session_cookie_from_real_login_can_see_pending_poster_without_set_cookie(): void
    {
        $this->fakeS3();
        Storage::fake('r2_private');
        config(['media.video.accel_fallback' => true]);
        $pending = $this->readyVideo(['vendor_id' => null, 'key' => 'videos/tmp/p.mp4', 'poster_key' => 'videos/tmp/p.webp']);
        Storage::disk('r2_private')->put($pending->poster_key, 'WEBP');

        // Tanpa cookie sesi: 404.
        $this->freshRequest();
        $this->get('/media/video/'.$pending->id.'/poster')->assertNotFound();

        // Sesi login sungguhan (guard web menulis login_web_<sha1(SessionGuard::class)> ke sesi):
        // rute media membacanya langsung dari store sesi, hanya-baca.
        $sid = $this->sessionCookieFor();

        $this->freshRequest();
        $res = $this->withCookie((string) config('session.cookie'), $sid)->get('/media/video/'.$pending->id.'/poster');
        $res->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertNull($res->headers->get('set-cookie'), 'respons sampul tanpa Set-Cookie');
        $this->assertSame('WEBP', $res->streamedContent());

        // Cookie sesi ngawur (bukan id 40 alfanumerik): tetap 404.
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->freshRequest();
        $this->withCookie((string) config('session.cookie'), 'bukan-sesi')->get('/media/video/'.$pending->id.'/poster')->assertNotFound();
    }

    /**
     * Produksi memakai SESSION_DRIVER=cookie: CookieSessionHandler membaca payload dari request, dan
     * handler itu baru diberi request oleh StartSession (tidak dipakai rute media). Dulu admin
     * mendapat 500 "Attempt to read property cookies on null" di sampul pending. Harus 200 untuk
     * admin, 404 untuk pengunjung biasa dan tamu, tanpa Set-Cookie.
     */
    public function test_admin_poster_works_with_cookie_session_driver(): void
    {
        $this->fakeS3();
        Storage::fake('r2_private');
        config(['media.video.accel_fallback' => true, 'session.driver' => 'cookie']);
        $pending = $this->readyVideo(['vendor_id' => null, 'key' => 'videos/tmp/p.mp4', 'poster_key' => 'videos/tmp/p.webp']);
        Storage::disk('r2_private')->put($pending->poster_key, 'WEBP');

        foreach ([[$this->admin, 200], [$this->visitor, 404], [null, 404]] as [$user, $status]) {
            $this->freshRequest();
            $this->app['session']->forgetDrivers();
            $this->app->forgetInstance('session.store');
            $cookies = [];
            if ($user !== null) {
                // Seperti StartSession: handler cookie diberi request, sesi login ditulis, cookie antrean dibaca.
                $session = $this->app['session']->driver();
                $session->getHandler()->setRequest(\Illuminate\Http\Request::create('/'));
                $session->start();
                $this->app['auth']->guard('web')->login($user);
                $session->save();
                $queued = collect($this->app['cookie']->getQueuedCookies())->first(fn ($c) => $c->getName() === $session->getId());
                $this->assertNotNull($queued, 'driver cookie menulis payload sesi ke cookie bernama id sesi');
                $cookies = [(string) config('session.cookie') => $session->getId(), $session->getId() => $queued->getValue()];
                $this->app['cookie']->flushQueuedCookies();
                $this->app['auth']->forgetGuards();
                $this->app['session']->forgetDrivers();
                $this->app->forgetInstance('session.store');
            }

            $res = $this->withCookies($cookies)->get('/media/video/'.$pending->id.'/poster');
            $res->assertStatus($status);
            $this->assertNull($res->headers->get('set-cookie'));
        }
    }

    /**
     * Fix 1: Cache-Control mengikuti siapa yang dilayani. Sampul publik (vendor tampil di katalog)
     * tetap "public, max-age=86400"; sampul jalur admin untuk vendor yang belum tayang (atau baris
     * belum tertaut) "private, no-store" — lewat Caddy maupun cadangan lokal. Video selalu privat.
     */
    public function test_poster_cache_control_is_public_only_for_public_vendors_and_private_no_store_for_admin_path(): void
    {
        $this->fakeS3();
        Storage::fake('r2_private');
        config(['media.video.accel_fallback' => true]);

        // Vendor publik: sampul untuk tamu tetap publik 1 hari (lewat Caddy dan cadangan lokal).
        $public = $this->readyVideo(['key' => 'videos/'.$this->vendor->id.'/pub.mp4', 'poster_key' => 'videos/'.$this->vendor->id.'/pub.webp']);
        Storage::disk('r2_private')->put($public->poster_key, 'WEBP');
        $this->assertCacheControl($this->viaCaddy('/media/video/'.$public->id.'/poster')->assertOk(), 'public', 86400);
        $this->assertCacheControl($this->direct('/media/video/'.$public->id.'/poster')->assertOk(), 'public', 86400);

        // Baris halaman create (vendor_id null): untuk tamu 404; untuk admin sampulnya private, no-store.
        $pending = $this->readyVideo(['vendor_id' => null, 'key' => 'videos/tmp/pen.mp4', 'poster_key' => 'videos/tmp/pen.webp']);
        Storage::disk('r2_private')->put($pending->poster_key, 'WEBP');
        $this->viaCaddy('/media/video/'.$pending->id.'/poster')->assertNotFound();
        foreach ([true, false] as $caddy) {
            $res = $this->adminGet('/media/video/'.$pending->id.'/poster', $caddy)->assertOk();
            $this->assertCacheControlPrivateNoStore($res);
        }

        // Vendor yang belum tampil di katalog publik (tanpa jenis acara): untuk tamu 404;
        // sampul untuk admin private, no-store (Caddy dan cadangan lokal).
        $hidden = Vendor::create([
            'slug' => 'vendor-sembunyi-cache', 'name' => 'Vendor Sembunyi Cache',
            'category_id' => Category::where('slug', 'venue')->value('id'),
            'area_id' => $this->vendor->area_id, 'hood' => 'Cipete', 'price' => 1000000, 'wa' => '081234567890',
        ]);
        $h = $this->readyVideo(['vendor_id' => $hidden->id, 'key' => 'videos/'.$hidden->id.'/h.mp4', 'poster_key' => 'videos/'.$hidden->id.'/h.webp']);
        Storage::disk('r2_private')->put($h->poster_key, 'WEBP');
        $this->viaCaddy('/media/video/'.$h->id.'/poster')->assertNotFound();
        foreach ([true, false] as $caddy) {
            $res = $this->adminGet('/media/video/'.$h->id.'/poster', $caddy)->assertOk();
            $this->assertCacheControlPrivateNoStore($res);
        }
    }

    /**
     * Fix 2: isAdmin membaca ID user langsung dari store sesi (kunci login_web_<sha1(SessionGuard)>
     * = SessionGuard::getName()), bukan lewat Auth::guard()->user(). Akibatnya cookie remember-me
     * saja (tanpa sesi login) tidak dianggap admin: 404 dan tidak ada event Login. Kunci yang dibaca
     * juga sama dengan nama kunci milik guard.
     */
    public function test_remember_me_cookie_alone_is_not_admin_and_fires_no_login_event(): void
    {
        $this->fakeS3();
        Storage::fake('r2_private');
        config(['media.video.accel_fallback' => true]);
        $hidden = Vendor::create([
            'slug' => 'vendor-belum-tayang-recaller', 'name' => 'Vendor Belum Tayang Recaller',
            'category_id' => Category::where('slug', 'venue')->value('id'),
            'area_id' => $this->vendor->area_id, 'hood' => 'Cipete', 'price' => 1000000, 'wa' => '081234567890',
        ]);
        $v = $this->readyVideo(['vendor_id' => $hidden->id, 'key' => 'videos/'.$hidden->id.'/r.mp4', 'poster_key' => 'videos/'.$hidden->id.'/r.webp']);
        Storage::disk('r2_private')->put($v->poster_key, 'WEBP');

        // Kunci sesi guard web = 'login_web_'.sha1(SessionGuard::class), persis yang dibaca controller.
        $guard = $this->app['auth']->guard('web');
        $this->assertSame('login_web_'.sha1(SessionGuard::class), $guard->getName());
        $this->app['auth']->forgetGuards();

        // Admin punya remember_token sah (cookie remember-me akan cocok) tetapi tidak ada sesi login.
        $this->admin->forceFill(['remember_token' => 'recaller-token-123'])->save();
        $recaller = $this->rememberCookieFor($this->admin->fresh());
        $this->assertCount(1, $recaller);

        // 1) Cookie remember-me saja: 404 (bukan admin lewat jalur remember-me) dan TIDAK ada event
        // Login: isAdmin tidak memanggil Auth::guard()->user(), jadi jalur remember-me guard tidak
        // pernah dilalui. Accept: application/json → 404 JSON (halaman 404 situs memanggil
        // auth()->user() di layout dan itu di luar controller media).
        Event::fake([Login::class]);
        $this->freshRequest();
        $res = $this->withCookie(array_key_first($recaller), $recaller[array_key_first($recaller)])
            ->get('/media/video/'.$v->id.'/poster', ['Accept' => 'application/json']);
        $res->assertNotFound();
        Event::assertNotDispatched(Login::class);

        // 2) Cookie sesi admin yang sah (login sungguhan, sesi dilayani): sampul vendor belum tayang 200.
        // Login saat menyiapkan sesi adalah milik tes; Event::fake dipasang sesudahnya untuk request.
        $sid = $this->sessionCookieFor();
        Event::fake([Login::class]);
        $this->freshRequest();
        $res = $this->withCookie((string) config('session.cookie'), $sid)
            ->get('/media/video/'.$v->id.'/poster', ['Accept' => 'application/json']);
        $res->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame('WEBP', $res->streamedContent());
        $this->assertCacheControlPrivateNoStore($res);
        Event::assertNotDispatched(Login::class);
    }

    /** Fix 2 (lanjutan): remember-me saja tidak boleh memicu Login; sesi admin sah tetap boleh. */
    private function assertCacheControlPrivateNoStore($res): void
    {
        $header = (string) $res->headers->get('Cache-Control');
        $parts = array_map('trim', explode(',', $header));
        $this->assertContains('private', $parts, 'Cache-Control: '.$header);
        $this->assertContains('no-store', $parts, 'Cache-Control: '.$header);
        $this->assertNotContains('public', $parts, 'Cache-Control: '.$header);
        $this->assertNotContains('max-age=86400', $parts, 'Cache-Control: '.$header);
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
    }

    public function test_vendor_without_public_catalog_entry_is_404(): void
    {
        $this->fakeS3();
        // Vendor yatim: kategori sudah tidak ada / tidak punya jenis acara → halaman publik 404.
        $v = $this->readyVideo();
        $this->vendor->occasions()->detach();

        $this->viaCaddy('/media/video/'.$v->id)->assertNotFound();
        $this->viaCaddy('/media/video/'.$v->id.'/poster')->assertNotFound();
    }

    public function test_non_ready_videos_are_404(): void
    {
        $this->fakeS3();
        foreach ([VendorVideo::UPLOADING, VendorVideo::PROCESSING, VendorVideo::FAILED] as $status) {
            $v = $this->readyVideo(['status' => $status]);
            $this->viaCaddy('/media/video/'.$v->id)->assertNotFound();
            $this->viaCaddy('/media/video/'.$v->id.'/poster')->assertNotFound();
            $this->direct('/media/video/'.$v->id)->assertNotFound();
            $this->adminGet('/media/video/'.$v->id.'/poster')->assertNotFound();
            $this->adminGet('/media/video/'.$v->id.'/poster', true)->assertNotFound();
        }
        // Baris milik halaman create (vendor_id null, belum tertaut ke vendor): belum tayang untuk
        // publik; admin boleh melihat sampulnya di form buat vendor (pendingVideos).
        $pending = $this->readyVideo(['vendor_id' => null]);
        $this->viaCaddy('/media/video/'.$pending->id)->assertNotFound();
        $this->viaCaddy('/media/video/'.$pending->id.'/poster')->assertNotFound();
        $this->visitorGet('/media/video/'.$pending->id.'/poster')->assertNotFound();
        $this->adminGet('/media/video/'.$pending->id.'/poster', true)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->adminGet('/media/video/'.$pending->id, true)->assertNotFound();
    }

    public function test_wrong_id_is_404(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        foreach (['999999', '0', '-1', 'abc', '1abc', '1.0', '../../etc/passwd', '999999999999999999999'] as $id) {
            $this->viaCaddy('/media/video/'.$id)->assertNotFound();
            $this->viaCaddy('/media/video/'.$id.'/poster')->assertNotFound();
        }
        $this->viaCaddy('/media/video/'.$v->id.'/poster/extra')->assertNotFound();
    }

    public function test_no_login_needed_and_visitor_can_play_published_vendor(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        $this->app['auth']->forgetGuards();

        $this->viaCaddy('/media/video/'.$v->id)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->actingAs($this->visitor)->withHeaders([CaddyVideo::PROXY_HEADER => self::SECRET])->get('/media/video/'.$v->id)->assertOk();   // pengunjung yang masuk juga boleh memutar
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

    public function test_video_overflow_tile_keeps_own_aria_label_and_appends_remaining_count(): void
    {
        // 2 foto + 4 video (total 6): sampul + 1 foto + 3 video di samping, sisa 1.
        // Tile video di loop adalah tile samping terakhir → label aslinya + ", +1 lainnya".
        $this->vendor->vendorPhotos()->delete();
        foreach (range(1, 2) as $n) {
            \App\Models\VendorPhoto::create(['vendor_id' => $this->vendor->id, 'path' => 'content/vendors/'.$this->vendor->id.'/seed', 'width' => 900, 'height' => 600, 'sort' => $n]);
        }
        foreach ([0 => 84, 1 => 5, 2 => 9, 3 => 12] as $s => $d) {
            $this->readyVideo(['sort' => $s, 'duration_s' => $d]);
        }
        Catalog::flush();
        $html = $this->get('/wedding/venue/'.$this->vendor->slug)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~aria-label="Putar video 1 dari 4, 1:24" data-video-tile="\d+"~', $html);
        $this->assertMatchesRegularExpression('~aria-label="Putar video 2 dari 4, 0:05" data-video-tile="\d+"~', $html);
        $this->assertMatchesRegularExpression('~aria-label="Putar video 3 dari 4, 0:09, \+1 lainnya" data-video-tile="\d+"~', $html);
        $this->assertStringContainsString('>+1<', $html);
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

        // Permintaan tanpa penanda Caddy (php artisan serve): byte mengalir dari disk, 206 untuk Range.
        $full = $this->get('/media/video/'.$v->id)->assertOk();
        $full->assertHeader('Content-Type', 'video/mp4');
        $this->assertCacheControl($full, 'private', 3600);
        $full->assertHeader('Accept-Ranges', 'bytes');
        $full->assertHeader('Content-Length', '1024');
        $full->assertHeader('X-Content-Type-Options', 'nosniff');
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
        $bad->assertHeader('X-Content-Type-Options', 'nosniff');

        $poster = $this->get('/media/video/'.$v->id.'/poster')->assertOk();
        $poster->assertHeader('Content-Type', 'image/webp');
        $this->assertCacheControl($poster, 'public', 86400);
        $poster->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('WEBP', $poster->streamedContent());

        // Kunci objek tidak ada di disk → 404.
        Storage::disk('r2_private')->delete($v->key);
        $this->get('/media/video/'.$v->id)->assertNotFound();
    }

    public function test_production_without_caddy_marker_is_404_and_never_streams(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        $bytes = str_repeat('0123456789abcdef', 64);
        Storage::fake('r2_private');
        Storage::disk('r2_private')->put($v->key, $bytes);
        Storage::disk('r2_private')->put($v->poster_key, 'WEBP');
        config(['media.video.accel_fallback' => true]);   // cadangan lokal pun tidak boleh aktif di produksi
        $this->app['env'] = 'production';
        $this->app->detectEnvironment(fn () => 'production');
        $this->app->instance('env', 'production');

        try {
            // Tanpa penanda Caddy: 404, tidak ada byte berkas, tidak ada header serah terima, tidak ada presign.
            // (Badan 404 adalah halaman error HTML biasa, bukan isi MP4/WebP.)
            foreach (['/media/video/'.$v->id, '/media/video/'.$v->id.'/poster', '/media/video/'.$v->id.'/webm'] as $uri) {
                $res = $this->direct($uri)->assertNotFound();
                $this->assertStringNotContainsString($bytes, (string) $res->getContent());
                $this->assertStringNotContainsString('WEBP', (string) $res->getContent());
                $this->assertNull($res->headers->get(CaddyVideo::HEADER));
                $this->assertNull($res->headers->get('X-Accel-Redirect'));
            }
            // Penanda salah → 404 juga.
            $this->withHeaders([CaddyVideo::PROXY_HEADER => 'salah'])->get('/media/video/'.$v->id)->assertNotFound();
            $this->freshRequest();
            $this->withHeaders([CaddyVideo::PROXY_HEADER => ''])->get('/media/video/'.$v->id)->assertNotFound();

            // Rahasia tidak diisi di .env → penanda apa pun tidak dianggap lewat Caddy → 404.
            config(['media.video.proxy_secret' => '']);
            $this->freshRequest();
            $this->withHeaders([CaddyVideo::PROXY_HEADER => self::SECRET])->get('/media/video/'.$v->id)->assertNotFound();

            // Dengan penanda yang benar: serah terima (bukan stream dari PHP), badan kosong.
            config(['media.video.proxy_secret' => self::SECRET]);
            $this->freshRequest();
            $res = $this->withHeaders([CaddyVideo::PROXY_HEADER => self::SECRET])->get('/media/video/'.$v->id)->assertOk();
            $this->assertSame('', $res->getContent());
            $this->assertStringStartsWith('https://acc123.r2.cloudflarestorage.com/private-bucket/', (string) $res->headers->get(CaddyVideo::HEADER));
        } finally {
            $this->app['env'] = 'testing';
            $this->app->detectEnvironment(fn () => 'testing');
            $this->app->instance('env', 'testing');
        }
    }

    public function test_target_parsing_and_validation(): void
    {
        $q = 'response-content-type=video%2Fmp4&X-Amz-Content-Sha256=UNSIGNED-PAYLOAD&X-Amz-Algorithm=AWS4-HMAC-SHA256'
            .'&X-Amz-Credential=KEY%2F20261223%2Fauto%2Fs3%2Faws4_request&X-Amz-Date=20261223T062448Z&X-Amz-SignedHeaders=host'
            .'&X-Amz-Expires=60&X-Amz-Signature=0123abcd';
        $t = CaddyVideo::target('https://acc.r2.cloudflarestorage.com/private-bucket/videos/104/a.mp4?'.$q);
        $this->assertSame('acc.r2.cloudflarestorage.com', $t['host']);
        $this->assertSame('acc.r2.cloudflarestorage.com', $t['hostname']);
        $this->assertSame('/private-bucket/videos/104/a.mp4', $t['path']);
        $this->assertSame($q, $t['query']);
        $this->assertSame('acc.r2.cloudflarestorage.com:443', $t['upstream']);
        // Parameter dikirim ke Caddy terpisah dan TERDEKODE (Caddy meng-escape ulang di template).
        $this->assertSame('video/mp4', $t['params']['response-content-type']);
        $this->assertSame('KEY/20261223/auto/s3/aws4_request', $t['params']['X-Amz-Credential']);

        $h = CaddyVideo::headers('https://acc.r2.cloudflarestorage.com/private-bucket/videos/104/a.mp4?'.$q, 'video/mp4', 'private');
        $this->assertSame('/private-bucket/videos/104/a.mp4', $h[CaddyVideo::PATH_HEADER]);
        $this->assertSame('KEY/20261223/auto/s3/aws4_request', $h['X-Kamalan-Q-Credential']);
        $this->assertSame('video/mp4', $h['X-Kamalan-Q-Content-Type']);
        $this->assertSame('0123abcd', $h['X-Kamalan-Q-Signature']);
        $this->assertCount(8, array_intersect_key($h, array_flip(CaddyVideo::QUERY_HEADERS)));

        // Port non-standar: Host ikut port (SigV4 mengikat Host), SNI tanpa port, dial = host:port.
        $t = CaddyVideo::target('https://localhost:9443/private-bucket/v.mp4?'.$q);
        $this->assertSame('localhost:9443', $t['host']);
        $this->assertSame('localhost', $t['hostname']);
        $this->assertSame('localhost:9443', $t['upstream']);

        // Himpunan parameter harus tepat (kurang/lebih/ngawur = ditolak, bukan dikirim ke R2).
        foreach (['X-Amz-Signature=x', $q.'&extra=1', str_replace('X-Amz-Date=20261223T062448Z', 'X-Amz-Date=', $q)] as $badQuery) {
            try {
                CaddyVideo::target('https://localhost:9443/private-bucket/v.mp4?'.$badQuery);
                $this->fail('Sebaiknya ditolak: '.$badQuery);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            'https://acc.r2.cloudflarestorage.com/k',                       // tanpa query
            'https:///k?x=1',                                               // tanpa host
            'not a url?x=1',                                                // bukan URL
            "https://a/r2.evil.com/x?x=1\nSet-Cookie: a=b",                // CRLF
            'https://acc.r2.cloudflarestorage.com/../x?y=1',                // ..
            'https://user:pass@acc.r2.cloudflarestorage.com/x?y=1',         // kredensial
            'ftp://acc.r2.cloudflarestorage.com/x?y=1',                     // skema lain
        ] as $bad) {
            try {
                CaddyVideo::target($bad);
                $this->fail('Sebaiknya ditolak: '.$bad);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * S3Client ASLI (kredensial palsu; presign tidak butuh jaringan): himpunan parameter query yang dibuat
     * aws-sdk-php untuk GetObject + ResponseContentType harus cocok dengan CaddyVideo::QUERY_HEADERS
     * (dan template di deploy/caddy/private-video.caddy). Upgrade SDK yang mengubahnya gagal di sini.
     */
    public function test_real_sdk_presigned_get_matches_caddy_query_contract(): void
    {
        $s3 = new \Aws\S3\S3Client([
            'version' => 'latest', 'region' => 'auto', 'endpoint' => 'https://acc123.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => 'AKIDUMMY', 'secret' => 'dummysecretdummysecretdummysecret00'],
        ]);
        $cmd = $s3->getCommand('GetObject', ['Bucket' => 'private-bucket', 'Key' => 'videos/104/a.mp4', 'ResponseContentType' => 'video/mp4']);
        $url = (string) $s3->createPresignedRequest($cmd, now()->addSeconds(60))->getUri();

        $t = CaddyVideo::target($url);   // melempar bila himpunan parameter berubah
        $this->assertSame(array_keys(CaddyVideo::QUERY_HEADERS), array_map(fn ($kv) => explode('=', $kv)[0], explode('&', $t['query'])), 'urutan parameter = template Caddy');
        $this->assertSame('/private-bucket/videos/104/a.mp4', $t['path']);
        $this->assertSame('video/mp4', $t['params']['response-content-type']);
        $this->assertStringContainsString('%2F', $t['query']);
        $headers = CaddyVideo::headers($url, 'video/mp4', 'private');
        $this->assertCount(8, array_intersect_key($headers, array_flip(CaddyVideo::QUERY_HEADERS)));
    }

    public function test_caddy_marker_must_match_secret_exactly(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        Storage::disk('r2_private')->put($v->key, 'MP4BYTES');
        config(['media.video.accel_fallback' => false]);   // tanpa cadangan: hanya jalur serah terima

        $this->withHeaders([CaddyVideo::PROXY_HEADER => self::SECRET])->get('/media/video/'.$v->id)->assertOk();
        $this->assertCount(1, $this->presigns);

        // Penanda beda (salah / kosong / beda huruf) bukan lewat Caddy: ditolak, tidak membuat tautan R2.
        foreach ([self::SECRET.'x', 'x'.self::SECRET, '', 'TEST-SECRET', 'test-secret '] as $wrong) {
            $this->freshRequest();
            $this->withHeaders([CaddyVideo::PROXY_HEADER => $wrong])->get('/media/video/'.$v->id)->assertNotFound();
        }
        $this->assertCount(1, $this->presigns, 'Penanda salah tidak boleh membuat tautan R2.');

        // Di luar produksi dengan cadangan lokal aktif, penanda salah jatuh ke cadangan lokal (stream),
        // bukan serah terima.
        config(['media.video.accel_fallback' => true]);
        $this->withHeaders([CaddyVideo::PROXY_HEADER => 'salah'])->get('/media/video/'.$v->id)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->assertCount(1, $this->presigns);
    }

    /**
     * Penjaga rahasia kosong (MEDIA_VIDEO_PROXY_SECRET tidak diisi, env() = "" atau tidak ada):
     * penanda kosong == rahasia kosong TIDAK boleh dianggap "lewat Caddy" — di produksi media 404,
     * tanpa presign, tanpa header serah terima; halaman biasa tetap 200.
     */
    public function test_empty_proxy_secret_never_counts_as_caddy_and_media_is_404_in_production(): void
    {
        $this->fakeS3();
        $v = $this->readyVideo();
        Storage::disk('r2_private')->put($v->key, 'MP4BYTES');
        Storage::disk('r2_private')->put($v->poster_key, 'WEBP');
        config(['media.video.accel_fallback' => true]);   // cadangan lokal pun tidak boleh aktif di produksi
        $this->app['env'] = 'production';
        $this->app->detectEnvironment(fn () => 'production');
        $this->app->instance('env', 'production');

        try {
            // config() dari env('MEDIA_VIDEO_PROXY_SECRET'): tidak diisi → '' (kosong), bukan null/error.
            config(['media.video.proxy_secret' => env('MEDIA_VIDEO_PROXY_SECRET', '')]);
            $this->assertSame('', config('media.video.proxy_secret'));

            // MODE=HEADER (dari .env yang di-baca env()): X-Kamalan-Proxy kosong/spasi/apa pun → false.
            foreach ([null, '', ' ', self::SECRET] as $given) {
                $request = new \Illuminate\Http\Request;
                if ($given !== null) {
                    $request->headers->set(CaddyVideo::PROXY_HEADER, $given);
                }
                $this->assertFalse(CaddyVideo::viaCaddy($request), 'rahasia kosong: header '.var_export($given, true).' bukan lewat Caddy');
            }

            foreach (['/media/video/'.$v->id, '/media/video/'.$v->id.'/poster'] as $uri) {
                // Penanda kosong, spasi, rahasia apa pun, atau tanpa header: semuanya 404.
                foreach ([
                    'tanpa header' => [],
                    'penanda kosong' => [CaddyVideo::PROXY_HEADER => ''],
                    'penanda spasi' => [CaddyVideo::PROXY_HEADER => ' '],
                    'penanda sama dengan rahasia nilai lama' => [CaddyVideo::PROXY_HEADER => self::SECRET],
                ] as $label => $headers) {
                    $this->app['auth']->forgetGuards();
                    $this->freshRequest();
                    $this->withHeaders($headers);
                    $res = $this->get($uri)->assertNotFound();
                    $this->assertNull($res->headers->get(CaddyVideo::HEADER), $label.': tidak boleh ada header serah terima');
                    $this->assertStringNotContainsString('MP4BYTES', (string) $res->getContent());
                    $this->assertStringNotContainsString('WEBP', (string) $res->getContent());
                }
            }
            $this->assertCount(0, $this->presigns, 'Rahasia kosong tidak boleh membuat tautan R2.');
            $this->assertFalse(CaddyVideo::viaCaddy(new \Illuminate\Http\Request));

            // Halaman biasa tetap normal.
            $this->freshRequest();
            $this->get('/admin/login')->assertOk();
        } finally {
            $this->app['env'] = 'testing';
            $this->app->detectEnvironment(fn () => 'testing');
            $this->app->instance('env', 'testing');
        }
    }

    public function test_webm_fallback_route_is_local_only_and_streams_webm(): void
    {
        Storage::fake('r2_private');
        Storage::disk('r2_private')->put('videos/1/v.webm', 'webm-bytes');
        $video = VendorVideo::create(['vendor_id' => $this->vendor->id, 'status' => 'ready', 'key' => 'videos/1/v.mp4', 'poster_key' => 'videos/1/v.webp', 'duration_s' => 4, 'sort' => 0]);

        // Di luar produksi + tanpa penanda Caddy (permintaan langsung): /webm menyajikan salinan .webm lokal.
        config(['media.video.accel_fallback' => true]);
        $this->freshRequest();
        $res = $this->get('/media/video/'.$video->id.'/webm');
        $res->assertOk();
        $this->assertSame('video/webm', $res->headers->get('content-type'));
        $this->assertSame('webm-bytes', $res->streamedContent());

        // Lewat Caddy (penanda X-Kamalan-Proxy): /webm tidak ada (404), bukan serah terima.
        config(['media.video.proxy_secret' => self::SECRET]);
        $this->viaCaddy('/media/video/'.$video->id.'/webm')->assertNotFound();

        // Di produksi selalu 404: cadangan lokal tidak pernah ada di produksi.
        $this->app['env'] = 'production';
        $this->app->detectEnvironment(fn () => 'production');
        $this->app->instance('env', 'production');
        try {
            $this->direct('/media/video/'.$video->id.'/webm')->assertNotFound();
        } finally {
            $this->app['env'] = 'testing';
            $this->app->detectEnvironment(fn () => 'testing');
            $this->app->instance('env', 'testing');
        }
    }
}
