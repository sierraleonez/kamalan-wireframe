// Pemeriksaan serah terima video vendor V4 lewat Caddy sungguhan (lihat tests/proxy/run-caddy-v4.sh).
//
// Klien HTTP (Node fetch) → http://127.0.0.1:8030 (Caddy) → Laravel APP_ENV=production → Caddy
// handle_response → https://127.0.0.1:9443 (fake-r2 TLS, SigV4 diverifikasi).
//
// Yang dibuktikan:
//   1. video 200 video/mp4 dari R2 (byte = MP4 asli), header Laravel dipakai, tanpa kebocoran R2;
//   2. seek / Range → 206 + Content-Range yang benar, byte = potongan berkas yang tepat, If-Range;
//   3. sampul 200 image/webp;
//   4. tidak ada host R2 / presigned URL / x-amz-* / Set-Cookie R2 / Server R2 di respons browser;
//   5. klien tidak bisa memalsukan mode: kirim X-Kamalan-Proxy palsu / X-Kamalan-Private ke Caddy
//      → Laravel tetap tidak membalas header internal (Caddy menimpa X-Kamalan-Proxy; X-Kamalan-Private
//      dari klien bukan respons);
//   6. tanpa penanda Caddy (klien langsung ke Laravel 127.0.0.1:8025, tanpa X-Kamalan-Proxy) di
//      produksi → 404 (PHP tidak pernah mengalirkan byte);
//   7. /media/video/{id}/webm selalu 404 (produksi);
//   8. R2 tidak pernah menerima Authorization/Cookie/X-Forwarded-*/X-Kamalan-Proxy; Host + SNI = host R2;
//   9. header internal (X-Kamalan-*) tidak sampai ke klien; tidak ada X-Accel-Redirect (jalur nginx sudah dihapus);
//  10. pemutar: memutar MP4 dari respons (elemen <video> lewat fetch → Blob, codec H.264 bila ada)
//      dan seek; halaman vendor memuat src/poster domain kita tanpa host R2.
//
// Env: BASE (default http://127.0.0.1:8030), LARAVEL (default http://127.0.0.1:8025),
//      R2_LOG (file JSONL dari fake-r2), API (log permintaan ke fake-r2 API).
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const BASE = process.env.BASE || 'http://127.0.0.1:8030';
const LARAVEL = process.env.LARAVEL || 'http://127.0.0.1:8025';
const R2_LOG = process.env.R2_LOG || '/tmp/opencode/caddy-v4/r2-log.jsonl';
const HOST = 'kamalan.eventaries.cloud';
const SLUG = 'ballroom-kebayoran';
const VENDOR_PATH = `/wedding/venue/${SLUG}`;
const R2_HOST = 'localhost:9443';

let failures = 0;
let passes = 0;
const ok = (cond, label, extra = '') => {
    console.log(`${cond ? 'ok  ' : 'FAIL'} ${label}${extra ? ' — ' + extra : ''}`);
    if (cond) passes++; else failures++;
};
const step = (label) => console.log(`\n-- ${label}`);
// Log fake-r2 ditulis container sebagai root (di-host tidak bisa di-truncate): kursor baris meniru resetLog.
const readAllLines = () => fs.existsSync(R2_LOG) ? fs.readFileSync(R2_LOG, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : [];
let logCursor = 0;
const logLines = () => readAllLines().slice(logCursor);
const resetLog = () => { logCursor = readAllLines().length; };

const req = async (url, { headers = {}, method = 'GET', redirect = 'manual' } = {}) => {
    const res = await fetch(url, { method, headers: { Host: HOST, ...headers }, redirect });
    const buf = Buffer.from(await res.arrayBuffer());
    return { status: res.status, headers: Object.fromEntries(res.headers.entries()), rawHeaders: res.headers, buf };
};
const lower = (h) => Object.fromEntries(Object.entries(h).map(([k, v]) => [k.toLowerCase(), v]));
const JSON_BODYLESS = (b) => b === undefined || b === null || b.length === 0;

// Header yang TIDAK boleh terlihat browser (Bocor dari R2 / internal).
const FORBIDDEN = ['x-amz-id-2', 'x-amz-request-id', 'x-amz-version-id', 'x-amz-storage-class', 'x-amz-meta-leak',
    'x-kamalan-private', 'x-kamalan-host', 'x-kamalan-proxy', 'x-kamalan-internal', 'x-accel-redirect'];
const leakReport = (h) => {
    const bad = [];
    for (const [k, v] of Object.entries(h)) {
        const lk = k.toLowerCase();
        const lv = String(v).toLowerCase();
        if (lk.startsWith('x-amz-')) bad.push(`${k}: ${v}`);
        else if (FORBIDDEN.includes(lk)) bad.push(`${k}: ${v}`);
        else if (/cloudflarestorage|r2\.cloudflarestorage|(?:127\.0\.0\.1|localhost):9443|x-amz-signature|_private_r2/.test(lv)) bad.push(`${k}: ${v}`);
    }
    if (h['set-cookie'] && /r2-|r2-internal|r2-tls/.test(h['set-cookie'])) bad.push(`Set-Cookie: ${h['set-cookie']}`);
    if (!h['set-cookie']) { /* tidak ada cookie sama sekali yang diharapkan pada respons media */ }
    return bad;
};

// ---------- 1. halaman vendor: src/poster domain kita, tanpa host R2 ----------
step('halaman vendor (lewat Caddy) memuat video dengan URL domain kita');
const page = await (await fetch(BASE + VENDOR_PATH, { headers: { Host: HOST }, redirect: 'manual' })).text();
const htmlHasVideo = /\/media\/video\/\d+/.test(page);
ok(page.length > 1000, 'halaman vendor tampil lewat Caddy', `len=${page.length}`);
ok(htmlHasVideo, 'halaman memuat /media/video/{id}');
ok(!/cloudflarestorage|(?:127\.0\.0\.1|localhost):9443|X-Amz-|x-amz-|_private_r2/i.test(page), 'HTML tanpa host R2 / presigned / _private_r2');
const ids = [...new Set([...page.matchAll(/\/media\/video\/(\d+)(?=\/poster|"|'|\s|\?)/g)].map((m) => m[1]))];
const id = ids[0];
ok(!!id, 'id video ditemukan di halaman', `ids=${JSON.stringify(ids)}`);

// ---------- 2. poster: 200 image/webp, cache publik, tanpa bocoran ----------
step('sampul /media/video/{id}/poster');
resetLog();
const poster = await req(`${BASE}/media/video/${id}/poster`);
const ph = lower(poster.headers);
ok(poster.status === 200, 'sampul 200', String(poster.status));
ok(ph['content-type'] === 'image/webp', 'Content-Type image/webp', ph['content-type']);
ok(/public/.test(ph['cache-control'] || '') && /max-age=86400/.test(ph['cache-control'] || ''), 'Cache-Control public, max-age=86400', ph['cache-control']);
ok(ph['content-disposition'] === 'inline', 'Content-Disposition inline', ph['content-disposition']);
ok(!ph['set-cookie'], 'tanpa Set-Cookie', ph['set-cookie'] || '(tidak ada)');
ok(!ph['location'], 'tanpa Location (bukan redirect ke R2)', ph['location'] || '(tidak ada)');
ok(poster.buf.length > 100 && poster.buf.subarray(0, 4).toString() === 'RIFF' && poster.buf.subarray(8, 12).toString() === 'WEBP', 'byte = berkas WebP asli dari fake-r2', `${poster.buf.length} byte, magic=${poster.buf.subarray(0, 4).toString()}`);
const pLeaks = leakReport(poster.headers);
ok(pLeaks.length === 0, 'sampul: tanpa header R2/internal (x-amz-*, Set-Cookie R2, X-Kamalan-*, Server R2)', pLeaks.join(' | '));
ok(!/AmazonS3|r2\.internal/.test(poster.headers['server'] || '') && !/r2\.internal/.test(poster.headers['via'] || ''), 'tanpa Server/Via R2', `server=${poster.headers['server']} via=${poster.headers['via'] || ''}`);

// ---------- 3. video penuh: 200 video/mp4, byte = MP4 ----------
step('video /media/video/{id} (200 penuh)');
resetLog();
const video = await req(`${BASE}/media/video/${id}`);
const vh = lower(video.headers);
ok(video.status === 200, 'video 200', String(video.status));
ok(vh['content-type'] === 'video/mp4', 'Content-Type video/mp4', vh['content-type']);
ok(/private/.test(vh['cache-control'] || '') && /max-age=3600/.test(vh['cache-control'] || ''), 'Cache-Control private, max-age=3600', vh['cache-control']);
ok(vh['content-disposition'] === 'inline', 'Content-Disposition inline', vh['content-disposition']);
ok(vh['accept-ranges'] === 'bytes', 'Accept-Ranges bytes', vh['accept-ranges']);
const ftyp = video.buf.subarray(4, 8).toString();
ok(video.buf.length > 10000 && ftyp === 'ftyp', 'byte = MP4 asli dari R2 (box ftyp)', `${video.buf.length} byte, offset4="${ftyp}"`);
ok(!vh['location'], 'tanpa Location/redirect', vh['location'] || '(tidak ada)');
const vLeaks = leakReport(video.headers);
ok(vLeaks.length === 0, 'video: tanpa header R2/internal', vLeaks.join(' | '));
const total = video.buf.length;
ok(Number(vh['content-length']) === total, 'Content-Length = jumlah byte tubuh', `${vh['content-length']} vs ${total}`);

const r2Entries = logLines();
const presignReqs = r2Entries.filter((e) => e.mode === 'presign');
ok(presignReqs.length >= 1, 'fake-r2 menerima permintaan presigned dari Caddy (mode presign)', `${presignReqs.length} permintaan`);
const lastP = presignReqs[presignReqs.length - 1];
ok(lastP && lastP.signed === true && lastP.sigError === null, 'tanda tangan SigV4 tautan dari Laravel lolos verifikasi fake-r2', lastP ? `sigError=${lastP.sigError}` : '');
ok(lastP && lastP.host === R2_HOST, 'Host ke R2 = host tautan (X-Kamalan-Host)', lastP?.host);
ok(lastP && lastP.sni === 'localhost' && lastP.encrypted, 'TLS ke R2 dengan SNI = host (localhost)', `sni=${lastP?.sni} encrypted=${lastP?.encrypted}`);
const sent = lastP ? lower(lastP.headers) : {};
ok(!sent['authorization'], 'R2 tidak menerima Authorization', sent['authorization'] || '(tidak ada)');
ok(!sent['cookie'], 'R2 tidak menerima Cookie', sent['cookie'] || '(tidak ada)');
ok(!sent['x-kamalan-proxy'] && !sent['x-kamalan-private-hop'] && !sent['x-kamalan-private'] && !sent['x-kamalan-host'], 'R2 tidak menerima header internal X-Kamalan-*', JSON.stringify(Object.keys(sent).filter((k) => k.startsWith('x-kamalan'))));
ok(!sent['x-forwarded-for'] && !sent['x-forwarded-proto'] && !sent['x-forwarded-host'], 'R2 tidak menerima X-Forwarded-*', JSON.stringify(Object.keys(sent).filter((k) => k.startsWith('x-forwarded'))));
ok(/X-Amz-Signature=/.test(lastP?.query || ''), 'tautan yang dipakai Caddy membawa X-Amz-Signature (presign)', String(lastP?.query).slice(0, 40) + '...');
ok(!sent['range'], 'permintaan penuh tanpa Range ke R2', sent['range'] || '(tidak ada)');

// ---------- 4. seek: Range → 206 + Content-Range benar, byte tepat ----------
step('seek / Range → 206');
resetLog();
const r1 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=1000-1999' } });
const r1h = lower(r1.headers);
ok(r1.status === 206, 'Range bytes=1000-1999 → 206', String(r1.status));
ok(r1h['content-range'] === `bytes 1000-1999/${total}`, 'Content-Range benar', `${r1h['content-range']} (harap bytes 1000-1999/${total})`);
ok(r1.buf.length === 1000, 'panjang tubuh 1000', String(r1.buf.length));
ok(r1.buf.equals(video.buf.subarray(1000, 2000)), 'byte 206 = potongan berkas yang sama (1000..1999)', '');
ok(r1h['content-type'] === 'video/mp4', '206: Content-Type video/mp4', r1h['content-type']);
ok(r1h['content-disposition'] === 'inline', '206: Content-Disposition inline', r1h['content-disposition']);
ok(/private/.test(r1h['cache-control'] || ''), '206: Cache-Control private dipertahankan', r1h['cache-control']);
const r1Leaks = leakReport(r1.headers);
ok(r1Leaks.length === 0, '206: tanpa header R2/internal (mis. Content-Disposition R2/Set-Cookie R2)', r1Leaks.join(' | '));
const r1r2 = logLines().filter((e) => e.mode === 'presign');
ok(r1r2.length === 1 && r1r2[0].range === 'bytes=1000-1999', 'Caddy meneruskan Range ke R2 apa adanya', r1r2[0]?.range);
ok(r1r2[0]?.status === 206 && r1r2[0]?.contentRange === `bytes 1000-1999/${total}`, 'fake-r2 membalas 206 + Content-Range', `${r1r2[0]?.status} ${r1r2[0]?.contentRange}`);

step('Range terbuka & suffix & If-Range & 416');
resetLog();
const r2 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=200000-' } });
ok(r2.status === 206 && lower(r2.headers)['content-range'] === `bytes 200000-${total - 1}/${total}`, 'bytes=200000- → 206 sampai akhir', `${r2.status} ${lower(r2.headers)['content-range']}`);
const r3 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=-500' } });
ok(r3.status === 206 && lower(r3.headers)['content-range'] === `bytes ${total - 500}-${total - 1}/${total}`, 'bytes=-500 → 500 byte terakhir', `${r3.status} ${lower(r3.headers)['content-range']}`);
ok(r3.buf.equals(video.buf.subarray(total - 500)), 'suffix: byte tepat', '');
const r4 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=0-99', 'If-Range': vh['etag'] || 'x' } });
ok(r4.status === 206, 'If-Range cocok (ETag) → 206', `${r4.status} etag=${vh['etag']}`);
const r5 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=0-99', 'If-Range': '"salah"' } });
ok(r5.status === 200 && r5.buf.length === total, 'If-Range tidak cocok → 200 penuh', `${r5.status} len=${r5.buf.length}`);
const r6 = await req(`${BASE}/media/video/${id}`, { headers: { Range: `bytes=${total + 1000}-${total + 2000}` } });
ok(r6.status === 416 && lower(r6.headers)['content-range'] === `bytes */${total}`, 'Range di luar berkas → 416 + Content-Range */total', `${r6.status} ${lower(r6.headers)['content-range']}`);
const r6l = leakReport(r6.headers);
ok(r6l.length === 0, '416: tanpa header R2/internal', r6l.join(' | '));
ok(fs.existsSync(R2_LOG) && !/X-Amz-Signature|cloudflarestorage|(?:127\.0\.0\.1|localhost):9443/.test(r1.buf.toString('latin1').slice(0, 200000)), 'tubuh 206 tanpa URL R2', '');

// ---------- 5. klien tidak bisa memalsukan mode ----------
step('klien tidak bisa memalsukan penanda Caddy');
resetLog();
// Klien mengirim X-Kamalan-Proxy berisi nilai lain / X-Kamalan-Private palsu / X-Kamalan-Private-Hop
// (Caddy menulis ulang X-Kamalan-Proxy dan X-Kamalan-Private-Hop di hop 1; X-Kamalan-Private dari klien
// bukanlah respons PHP) → Laravel tetap memakai rahasia Caddy; respons sama seperti biasa, tanpa bocoran.
const fake = await req(`${BASE}/media/video/${id}`, { headers: { 'X-Kamalan-Proxy': 'tebakan-klien', 'X-Kamalan-Private': 'https://evil.example/steal?X-Amz-Signature=1', 'X-Kamalan-Host': 'evil.example', 'X-Kamalan-Private-Hop': 'deadbeefdeadbeef' } });
ok(fake.status === 200 && fake.buf.equals(video.buf), 'spoof penanda: respons tetap video asli', `${fake.status} len=${fake.buf.length}`);
ok(!leakReport(fake.headers).length, 'spoof penanda: respons tanpa header internal/R2', leakReport(fake.headers).join(' | '));
const fakeR2 = logLines().filter((e) => e.mode === 'presign');
ok(fakeR2.length === 1 && fakeR2[0].host === R2_HOST && /X-Amz-Signature=/.test(fakeR2[0].query || ''), 'spoof penanda: Caddy tetap memakai tautan dari Laravel (bukan kiriman klien)', fakeR2[0]?.host);
const fakeSent = fakeR2[0] ? lower(fakeR2[0].headers) : {};
ok(fakeSent['x-kamalan-proxy'] === undefined && !JSON.stringify(fakeSent).includes('tebakan-klien'), 'rahasia bersama tidak pernah diteruskan ke R2', '');

// ---------- 6. tanpa penanda Caddy di produksi: 404 (PHP tidak mengalirkan byte) ----------
step('permintaan LANGSUNG ke Laravel produksi (tanpa X-Kamalan-Proxy dari Caddy) → 404');
resetLog();
const directVideo = await req(`${LARAVEL}/media/video/${id}`, { headers: { Host: '127.0.0.1:8025' } });
ok(directVideo.status === 404, 'video langsung ke PHP → 404', String(directVideo.status));
ok(!/video\/mp4|ftyp|X-Kamalan-Private|X-Accel-Redirect/i.test(directVideo.buf.toString('latin1').slice(0, 4000)), 'tidak ada byte MP4/header serah terima di respons 404', '');
const directPoster = await req(`${LARAVEL}/media/video/${id}/poster`, { headers: { Host: '127.0.0.1:8025' } });
ok(directPoster.status === 404, 'sampul langsung ke PHP → 404', String(directPoster.status));
ok(!/image\/webp|RIFF/.test(directPoster.buf.toString('latin1').slice(0, 200)), 'sampul: tidak ada WebP di 404', '');
const wrongSecret = await req(`${LARAVEL}/media/video/${id}`, { headers: { Host: '127.0.0.1:8025', 'X-Kamalan-Proxy': 'salah-rahasia' } });
ok(wrongSecret.status === 404, 'X-Kamalan-Proxy dengan rahasia salah → 404', String(wrongSecret.status));
ok(logLines().filter((e) => e.mode === 'presign').length === 0, 'tidak ada tautan R2 yang dibuat untuk permintaan 404 (Laravel tidak memanggil R2)', '');
const wrongSecret2 = await req(`${BASE}/media/video/${id}`, { headers: { 'X-Kamalan-Proxy': '' } });
ok(wrongSecret2.status === 200 && wrongSecret2.buf.equals(video.buf), 'klien mengirim X-Kamalan-Proxy kosong lewat Caddy → Caddy mengisi rahasia, tetap 200', String(wrongSecret2.status));

// ---------- 7. webm cadangan lokal: 404 di produksi ----------
step('/media/video/{id}/webm di produksi → 404');
const webm = await req(`${BASE}/media/video/${id}/webm`);
ok(webm.status === 404, 'webm lewat Caddy → 404', String(webm.status));
const webmDirect = await req(`${LARAVEL}/media/video/${id}/webm`, { headers: { Host: '127.0.0.1:8025' } });
ok(webmDirect.status === 404, 'webm langsung → 404', String(webmDirect.status));

// ---------- 8. id salah / tidak ada → 404 lewat Caddy ----------
step('id salah / tidak ada');
for (const bad of ['0', '999999', 'abc']) {
    const r = await req(`${BASE}/media/video/${bad}`);
    ok(r.status === 404, `/media/video/${bad} → 404`, String(r.status));
}

// ---------- 9. pemutar: <video> memutar & seek MP4 dari respons (bila codec H.264 tersedia) ----------
step('pemutar: elemen <video> memutar MP4 dari respons Caddy (lewat Blob) dan seek');
{
    let chromium = null;
    try { ({ chromium } = await import('playwright')); } catch { /* playwright tidak ada → lewati */ }
    if (!chromium) {
        console.log('skip  playwright tidak tersedia di node ini');
    } else {
        const browser = await chromium.launch({ args: ['--no-sandbox', '--autoplay-policy=no-user-gesture-required'] });
        const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
        const pg = await ctx.newPage();
        await pg.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
        // Halaman dirender Laravel dengan Host kamalan.eventaries.cloud + X-Forwarded-Proto https, jadi
        // aset (/build/...) dan URL media absolutnya memakai origin produksi; arahkan ke Caddy tes (BASE).
        await pg.route(/^https:\/\/(kamalan\.eventaries\.cloud|127\.0\.0\.1)(\/.*)?$/, async (route) => {
            const u = new URL(route.request().url());
            const resp = await route.fetch({ url: BASE + u.pathname + u.search, headers: { ...route.request().headers(), host: HOST } });
            await route.fulfill({ response: resp });
        });
        const media = [];
        pg.on('response', (res) => {
            if (/\/media\/video\//.test(res.url())) {
                const h = res.headers();
                media.push({ url: res.url().replace(BASE, ''), status: res.status(), range: res.request().headers()['range'] || '', cr: h['content-range'] || '', ct: h['content-type'] || '' });
            }
        });
        // Halaman dimuat dari origin yang SAMA dengan URL media (https://127.0.0.1, dialihkan route ke BASE):
        // di produksi halaman & /media/video/{id} juga same-origin, jadi fetch/headers tak terfilter CORS.
        await pg.goto(`https://127.0.0.1${VENDOR_PATH}`, { waitUntil: 'domcontentloaded' });
        const tiles = pg.locator('.gallery [data-video-tile]');
        ok(await tiles.count() === 2, 'dua tile video tampil di galeri (lewat Caddy)', String(await tiles.count()));
        const posterResp = await pg.request.get(`${BASE}/media/video/${id}/poster`);
        ok(posterResp.status() === 200 && posterResp.headers()['content-type'] === 'image/webp', 'sampul dimuat browser: 200 image/webp', `${posterResp.status()} ${posterResp.headers()['content-type']}`);
        const ph2 = posterResp.headers();
        ok(!Object.keys(ph2).some((k) => k.toLowerCase().startsWith('x-amz-') || /cloudflarestorage|(?:127\.0\.0\.1|localhost):9443/.test(String(ph2[k]))), 'header sampul di browser tanpa R2', '');
        ok(!/cloudflarestorage|(?:127\.0\.0\.1|localhost):9443|X-Amz-|x-amz-|_private_r2/.test(await pg.content()), 'HTML publik (browser) tanpa host R2 / presigned URL', '');

        await tiles.nth(0).click();
        const videoEl = pg.locator('dialog.viewer video.viewer-video');
        await videoEl.waitFor({ timeout: 5000 });
        const srcAttr = await videoEl.getAttribute('src');
        const posterAttr = await videoEl.getAttribute('poster');
        ok(/\/media\/video\/\d+$/.test(srcAttr || ''), 'penampil memakai src domain kita', srcAttr);
        ok(/\/media\/video\/\d+\/poster$/.test(posterAttr || ''), 'penampil memakai poster domain kita', posterAttr);
        ok(await videoEl.evaluate((v) => v.paused), 'video tidak autoplay saat penampil dibuka', '');
        // Ambil MP4 lewat Caddy (seperti pemutar) lalu putar dari Blob supaya tidak bergantung pada codec di Chromium Linux.
        const canH264 = await videoEl.evaluate((v) => v.canPlayType('video/mp4; codecs="avc1.42E01E, mp4a.40.2"') !== '');
        console.log(`     (H.264 didukung Chromium ini: ${canH264})`);
        const blob = await pg.evaluate(async (u) => {
            const r = await fetch(u);
            const b = await r.blob();
            return { type: b.type, size: b.size, url: URL.createObjectURL(b) };
        }, srcAttr);
        ok(blob.size > 10000 && /video\/mp4/.test(blob.type), 'fetch MP4 lewat Caddy dari browser: tipe + ukuran benar', `${blob.type} ${blob.size} byte`);
        if (canH264) {
            await videoEl.evaluate((v, u) => { v.src = u; v.load(); return v.play(); }, blob.url);
            await pg.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.paused && v.currentTime > 0.3; }, null, { timeout: 10000 });
            const t1 = await videoEl.evaluate((v) => ({ t: v.currentTime, d: v.duration, w: v.videoWidth, paused: v.paused }));
            ok(!t1.paused && t1.t > 0.3 && t1.w > 0, 'video diputar (currentTime maju, videoWidth > 0)', JSON.stringify(t1));
            await videoEl.evaluate((v) => { v.currentTime = 2; });
            await pg.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.seeking && v.currentTime >= 1.9; }, null, { timeout: 10000 });
            ok(true, 'seek ke detik 2 berhasil di elemen <video>', 'currentTime=' + (await videoEl.evaluate((v) => v.currentTime)).toFixed(2));
        } else {
            // Codec H.264 tidak ada di Chromium Linux resmi: buktikan seek lewat fetch ber-Range dari konteks browser.
            const seek = await pg.evaluate(async (u) => {
                const r = await fetch(u, { headers: { Range: 'bytes=100000-101000' } });
                const b = await r.arrayBuffer();
                return { status: r.status, cr: r.headers.get('content-range'), type: r.headers.get('content-type'), len: b.byteLength };
            }, srcAttr);
            ok(seek.status === 206 && /^bytes 100000-101000\//.test(seek.cr || '') && seek.len === 1001 && seek.type === 'video/mp4', 'fetch Range dari browser lewat Caddy → 206 + Content-Range + video/mp4', JSON.stringify(seek));
        }
        await browser.close();
    }
}

console.log(`\n${failures === 0 ? 'LULUS' : 'GAGAL'}: ${passes} ok, ${failures} gagal`);
process.exit(failures === 0 ? 0 : 1);
