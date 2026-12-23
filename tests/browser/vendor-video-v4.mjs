// Pemeriksaan browser V4 (pemutar video di halaman vendor lewat domain kita, cadangan lokal
// tanpa Caddy): galeri (sampul foto tetap pertama + tile video ▶ durasi + chip "▶ Video"),
// pemutar: poster, putar otomatis saat penampil dibuka (tutup = jeda), seek (Range → 206 dari cadangan lokal), caption,
// hanya satu video berbunyi, label aksesibel, tidak ada host R2 di HTML.
//
// Pakai: BASE=http://127.0.0.1:8024 node tests/browser/vendor-video-v4.mjs   (atau tests/browser/run-vendor-video-v4.sh)
import { chromium, webkit } from 'playwright';
const ENGINE = process.env.ENGINE || 'chromium';   // chromium | webkit (satu mesin per jalan)

const BASE = process.env.BASE || 'http://127.0.0.1:8024';
const ADMIN_EMAIL = process.env.ADMIN_EMAIL || 'admin@kamalan.local';
const ADMIN_PASS = process.env.ADMIN_PASS || 'rahasia-uji-123';
const VENDOR_ID = process.env.VENDOR_ID || '104';
const SLUG = process.env.VENDOR_SLUG || 'ballroom-kebayoran';
const PATH = `/wedding/venue/${SLUG}`;
let failures = 0;
const ok = (cond, label, extra = '') => {
    console.log(`${cond ? 'ok  ' : 'FAIL'} ${label}${extra ? ' — ' + extra : ''}`);
    if (!cond) failures++;
};
const step = (label, extra = '') => console.log(`\n-- ${label}${extra ? ' — ' + extra : ''}`);
const expectLoaded = async (img) => {
    await img.scrollIntoViewIfNeeded();
    await img.evaluate((el) => el.complete && el.naturalWidth > 0 ? null : new Promise((res, rej) => {
        el.addEventListener('load', res, { once: true });
        el.addEventListener('error', () => rej(new Error('gagal memuat sampul')), { once: true });
        setTimeout(() => rej(new Error('sampul tidak termuat')), 8000);
    }));
};

// Tanpa --autoplay-policy: autoplay harus lolos karena klik pengguna (gesture), bukan karena kebijakan dilonggarkan.
const browser = ENGINE === 'webkit' ? await webkit.launch() : await chromium.launch({ args: ['--no-sandbox'] });
console.log(`engine: ${ENGINE}`);
const context = await browser.newContext({ viewport: { width: 1280, height: 1100 } });
const page = await context.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
page.on('console', (m) => {
    const t = m.text();
    if (m.type() !== 'error' || /fonts\.g/.test(t)) return;
    if (/Failed to load resource/.test(t)) return;
    errors.push(t);
});
await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());

// Catat semua permintaan/balasan /media/video/... (kode status, Range, Content-Range, Content-Type, Cache-Control).
const media = [];
page.on('response', async (res) => {
    const u = res.url();
    if (!/\/media\/video\//.test(u)) return;
    const req = res.request();
    const h = res.headers();
    media.push({
        url: u.replace(BASE, ''), status: res.status(), type: h['content-type'] || '', cc: h['cache-control'] || '',
        range: req.headers()['range'] || '', cr: h['content-range'] || '', accept: h['accept-ranges'] || '',
        cd: h['content-disposition'] || '', len: h['content-length'] || '',
    });
});

step('halaman vendor dengan video');
await page.goto(BASE + PATH, { waitUntil: 'domcontentloaded' });
ok(await page.locator('[data-testid="vendor-videos"]').count() === 0, 'tidak ada sisa placeholder "Sampul" di halaman publik');
ok(await page.locator('.gallery .shot-main').count() === 1, 'sampul foto tetap tile utama galeri');
const mainImg = page.locator('.gallery .shot-main img').first();
ok(await mainImg.getAttribute('fetchpriority') === 'high', 'sampul foto tetap fetchpriority=high (LCP)');
const tiles = page.locator('.gallery [data-video-tile]');
ok(await tiles.count() === 2, 'dua tile video setelah sampul', await tiles.count());
const chip = page.locator('[data-testid="video-chip"]');
ok(await chip.count() === 1 && (await chip.textContent()).includes('▶ Video'), 'chip "▶ Video" tampil');
const tileAria = await tiles.evaluateAll((els) => els.map((e) => e.getAttribute('aria-label')));
ok(tileAria[0] === 'Putar video 1 dari 2, 0:04' && tileAria[1] === 'Putar video 2 dari 2, 0:02', 'label aksesibel tile video (durasi 0:04 / 0:02)', JSON.stringify(tileAria));
ok((await tiles.nth(0).locator('.play-badge').count()) === 1 && (await tiles.nth(0).locator('.video-dur').textContent()) === '0:04', 'tile: ▶ + durasi "0:04"');
// Sampul: tile memuat <img src> (lazy) lewat domain kita; cek juga langsung (request API).
const posterURL = new URL(await tiles.nth(0).locator('img').getAttribute('src'), BASE);
ok(posterURL.origin === new URL(BASE).origin && /^\/media\/video\/\d+\/poster$/.test(posterURL.pathname), 'URL sampul memakai domain kita: /media/video/{id}/poster', posterURL.href);
const posterResp = await page.request.get(posterURL.href);
const posterHdr = posterResp.headers();
ok(posterResp.status() === 200 && posterHdr['content-type'] === 'image/webp', 'sampul: 200 image/webp lewat domain kita', posterResp.status() + ' ' + posterHdr['content-type']);
await expectLoaded(page.locator('.gallery [data-video-tile] img').first());
ok(await page.locator('.gallery [data-video-tile] img').first().evaluate((img) => img.complete && img.naturalWidth > 0), 'sampul tampil di tile (naturalWidth > 0)');
ok(/public/.test(posterHdr['cache-control'] || '') && /max-age=86400/.test(posterHdr['cache-control'] || ''), 'sampul: Cache-Control public, max-age=86400', posterHdr['cache-control']);
ok(posterHdr['content-disposition'] === 'inline', 'sampul: Content-Disposition inline');
ok(!posterHdr['set-cookie'], 'sampul: tanpa Set-Cookie');
ok(!/cloudflarestorage|_private_r2|X-Amz-/i.test(await page.content()), 'HTML publik tanpa host R2 / presigned URL');

step('video pertama: tile → penampil, poster, label');
ok(media.filter((m) => /\/media\/video\/\d+$/.test(m.url)).length === 0 && await page.evaluate(() => document.querySelectorAll('video').length) === 0, 'tidak ada permintaan video (/media/video/{id}) dan tidak ada <video> sebelum penampil dibuka');
await tiles.nth(0).click();
const video = page.locator('dialog.viewer video.viewer-video');
await video.waitFor({ timeout: 5000 });
// Autoplay saat dibuka (klik tile = gesture). Chromium tanpa H.264 menolak MP4 (src error), jadi cukup
// terbukti: video berputar ATAU permintaan media ke /media/video/{id} terlihat setelah dibuka.
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && (!v.paused || v.readyState > 0 || v.networkState === 2 || v.error); }, null, { timeout: 8000 }).catch(() => {});
await page.waitForTimeout(500);
const auto = await video.evaluate((v) => ({ paused: v.paused, t: v.currentTime, err: v.error ? v.error.code : null }));
const autoReq = media.filter((m) => /\/media\/video\/\d+$/.test(m.url)).length;
ok((!auto.paused && auto.t > 0) || autoReq > 0, 'plays after opening: video berputar atau permintaan media terlihat tanpa menekan putar', JSON.stringify({ ...auto, autoReq }));
ok(await video.evaluate((v) => v.preload) === 'none', 'preload="none" (permintaan baru muncul setelah penampil dibuka)');
ok(await video.evaluate((v) => v.controls && v.playsInline), 'controls + playsinline');
const src = await video.getAttribute('src');
ok(/\/media\/video\/\d+$/.test(src || ''), 'sumber memakai domain kita: /media/video/{id}', src);
const poster = await video.getAttribute('poster');
ok(/\/media\/video\/\d+\/poster$/.test(poster || ''), 'poster memakai domain kita: /media/video/{id}/poster', poster);
const figcap = page.locator('dialog.viewer figcaption');
await page.waitForFunction(() => document.querySelector('dialog.viewer figcaption')?.textContent?.trim().length > 0, null, { timeout: 5000 }).catch(() => {});
ok((await figcap.textContent()).trim() === 'Suasana resepsi malam', 'caption video tampil di penampil', (await figcap.textContent()).trim());
ok(await video.getAttribute('aria-label') === 'Putar video 1 dari 2, 0:04', 'label aksesibel video aktif', await video.getAttribute('aria-label'));

step('putar & seek (Range → 206)');
// CanPlayType: Chromium resmi (proprietary codecs nonaktif di Linux) tidak bisa memutar H.264/AAC.
// Bila tidak bisa, bagian putar/seek diuji dengan WebM VP8 (pola elemen <video> yang sama) sebagai
// ganti sumbernya di elemen yang sudah dirender; byte MP4 + Range 206 tetap diuji lewat HTTP.
const canH264 = await video.evaluate((v) => v.canPlayType('video/mp4; codecs="avc1.42E01E, mp4a.40.2"') !== '');
console.log(`     (H.264 didukung Chromium ini: ${canH264})`);
// URL cadangan WebM (di domain kita juga): /media/video/{id}/webm. Sumber elemen <video>
// yang dirender tetap /media/video/{id} (MP4) dan sudah dicek di atas; di sini hanya diganti di
// memori bila browser tidak punya codec H.264, supaya putar/seek diuji di elemen <video> asli.
const webmSrc = playSource => new URL('/media/video/' + new URL(playSource, BASE).pathname.split('/').pop() + '/webm', BASE).href;
const usePlaySrc = async (el, currentSrc) => {
    if (!canH264) {
        const u = webmSrc(currentSrc);
        const r = await page.request.get(u);
        ok(r.status() === 200 && r.headers()['content-type'] === 'video/webm' && /private/.test(r.headers()['cache-control'] || '') && r.headers()['content-disposition'] === 'inline', 'cadangan lokal WebM: 200 video/webm, privat, inline', u + ' ' + r.status() + ' ' + r.headers()['content-type']);
        await el.evaluate((v, src) => { v.src = src; v.load(); }, u);
    }
    await el.evaluate((v) => v.play());
};
const setPlaySrc = async () => {
    await usePlaySrc(video, src);
    await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.paused && v.currentTime > 0.3; }, null, { timeout: 10000 });
};
await setPlaySrc();
const t1 = await video.evaluate((v) => ({ t: v.currentTime, d: v.duration, paused: v.paused, w: v.videoWidth }));
ok(!t1.paused && t1.t > 0.3 && t1.w > 0, 'video diputar (currentTime maju, videoWidth > 0)', JSON.stringify(t1));
// Seek ke detik 2 → browser meminta Range; cadangan lokal membalas 206.
await video.evaluate((v) => { v.currentTime = 2; });
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.seeking && v.currentTime >= 1.9; }, null, { timeout: 10000 });
const t2 = await video.evaluate((v) => v.currentTime);
ok(t2 >= 1.9, 'seek ke detik 2 berhasil', 'currentTime=' + t2.toFixed(2));
await page.waitForTimeout(400);
// Request Range MP4: Chromium dengan H.264 meminta sendiri saat play/seek; tanpa H.264 kita uji
// lewat fetch ber-Range ke /media/video/{id} (HTTP Range → 206 dari cadangan lokal).
if (canH264 && media.filter((m) => /\/media\/video\/\d+$/.test(m.url) && m.range && m.status === 206).length === 0) {
    await page.evaluate(async () => { const v = document.querySelector('dialog.viewer video.viewer-video'); v.currentTime = 1; });
    await page.waitForTimeout(800);
}
let vidReqs = media.filter((m) => /\/media\/video\/\d+$/.test(m.url) && m.range);
if (vidReqs.length === 0) {
    await page.evaluate(async (u) => { const r = await fetch(u, { headers: { Range: 'bytes=100000-100999' } }); return r.status; }, src);
    await page.waitForTimeout(300);
    vidReqs = media.filter((m) => /\/media\/video\/\d+$/.test(m.url) && m.range);
}
const ranged = vidReqs.filter((m) => m.status === 206);
ok(ranged.length > 0, 'permintaan Range ke /media/video/{id} dibalas 206', JSON.stringify(vidReqs.map((m) => ({ url: m.url, range: m.range, status: m.status, cr: m.cr }))));
ok(ranged.every((m) => /^bytes \d+-\d+\/\d+$/.test(m.cr) && /^bytes=/.test(m.range) && /video\/mp4/.test(m.type) && /private/.test(m.cc) && /max-age=3600/.test(m.cc) && m.cd === 'inline'), '206: Content-Range, video/mp4, Cache-Control private max-age=3600, inline', JSON.stringify(ranged[0]));
const allVid = media.filter((m) => /\/media\/video\/\d+$/.test(m.url));
ok(allVid.every((m) => !m.cc || (/private/.test(m.cc) && /max-age=3600/.test(m.cc))), 'video: Cache-Control private, max-age=3600', JSON.stringify(allVid.map((m) => m.cc)));
// status 0 = permintaan yang dibatalkan/tanpa respons (WebKit mencatatnya sebelum permintaan Range): tanpa header.
ok(allVid.some((m) => m.status !== 0), 'ada respons video yang dinilai (bukan lolos karena kosong)', JSON.stringify(allVid.map((m) => m.status)));
ok(allVid.filter((m) => m.status !== 0).every((m) => m.cd === 'inline'), 'video: Content-Disposition inline');
// Isi MP4 dari domain kita (206 untuk Range): Content-Range + ukuran sama dengan berkas asli.
const rangeProbe = await page.evaluate(async (u) => { const r = await fetch(u, { headers: { Range: 'bytes=0-15' } }); const b = new Uint8Array(await r.arrayBuffer()); return { status: r.status, cr: r.headers.get('content-range'), cc: r.headers.get('cache-control'), ct: r.headers.get('content-type'), ftyp: String.fromCharCode(...b.slice(4, 8)) }; }, src);
ok(rangeProbe.status === 206 && /^bytes 0-15\/\d+$/.test(rangeProbe.cr || '') && rangeProbe.ftyp === 'ftyp', 'Range bytes=0-15 → 206, isi MP4 (kotak ftyp) dari cadangan lokal', JSON.stringify(rangeProbe));

step('video kedua: tile kedua, caption kosong, autoplay; hanya satu yang berbunyi');
// Tutup penampil saat video pertama masih berputar → harus jeda ("pauses on close").
await page.evaluate(() => { window.__first = document.querySelector('dialog.viewer video.viewer-video'); });
await page.locator('dialog.viewer .viewer-x').click();
await page.waitForTimeout(300);
ok(await page.evaluate(() => window.__first ? window.__first.paused : null) === true, 'pauses on close: video pertama berhenti saat penampil ditutup');
await page.waitForFunction(() => !document.querySelector('dialog.viewer').open, null, { timeout: 5000 });
await tiles.nth(1).click();
const v2 = page.locator('dialog.viewer video.viewer-video');
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && /\/media\/video\/\d+$/.test(v.getAttribute('src') || '') && v.getAttribute('aria-label') === 'Putar video 2 dari 2, 0:02'; }, null, { timeout: 5000 });
const src2id = (await v2.getAttribute('src')).split('/').pop();
await page.waitForTimeout(600);
const a2 = await v2.evaluate((v) => ({ paused: v.paused, t: v.currentTime }));
ok((!a2.paused && a2.t > 0) || media.some((m) => m.url.endsWith('/media/video/' + src2id)), 'video kedua ikut diputar otomatis saat dibuka', JSON.stringify(a2));
ok(await page.evaluate(() => window.__first.paused), 'hanya satu video berbunyi: video pertama tetap berhenti');
const cap2 = (await page.locator('dialog.viewer figcaption').textContent()).trim();
ok(cap2 === '', 'video kedua tanpa caption (tidak meminjam caption video pertama)', JSON.stringify(cap2));
const src2 = await v2.getAttribute('src');
ok(/\/media\/video\/\d+$/.test(src2 || '') && src2 !== src, 'video kedua memakai /media/video/{id} lain', src2);
await usePlaySrc(v2, src2);
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.paused && v.currentTime > 0.2; }, null, { timeout: 10000 });
ok(!(await v2.evaluate((v) => v.paused)), 'video kedua berputar');
ok(await page.locator('dialog.viewer video').count() === 1, 'hanya satu elemen <video> di penampil');
// Hanya satu video berbunyi: simpan elemen video kedua yang sedang berputar, lalu buka video lain
// lewat navigasi → elemen lama harus berhenti (handler global onlyOne() + stopVideo()).
await page.evaluate(() => { window.__playing = document.querySelector('dialog.viewer video.viewer-video'); });
await page.locator('dialog.viewer .viewer-nav.next').click();
await page.waitForTimeout(400);
ok(await page.evaluate(() => window.__playing ? window.__playing.paused : null) === true, 'video yang sedang berputar berhenti saat pindah entri penampil');
ok(await page.locator('dialog.viewer video').count() === 0, 'entri foto tidak menampilkan <video>');
media.length = 0;   // hanya permintaan BARU setelah panah yang dihitung
await page.locator('dialog.viewer .viewer-nav.prev').click();
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && v.getAttribute('aria-label') === 'Putar video 2 dari 2, 0:02'; }, null, { timeout: 5000 });
ok(true, 'navigasi penampil kembali ke entri video');
// Autoplay lewat panah: Chromium tanpa H.264 menolak MP4 (src error), jadi terbukti bila berputar ATAU media diminta.
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && (!v.paused || v.readyState > 0 || v.networkState === 2 || v.error); }, null, { timeout: 8000 }).catch(() => {});
await page.waitForTimeout(500);
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.paused && v.currentTime > 0; }, null, { timeout: 5000 }).catch(() => {});
const viaArrow = await page.locator('dialog.viewer video.viewer-video').evaluate((v) => ({ rs: v.readyState, ns: v.networkState, err: v.error && v.error.code, paused: v.paused, t: v.currentTime, src: v.getAttribute('src') }));
const newReq = media.filter((m) => m.url.endsWith('/media/video/2')).length;
// Tidak ada H.264 di Playwright (MP4 ditolak, error 4; Chromium lalu paused=true, WebKit tetap paused=false), jadi currentTime tidak maju.
// Bukti: permintaan media BARU setelah panah (media dikosongkan sebelum klik); di WebKit juga video tidak paused
// (tanpa autoplay paused=true). Chromium: hanya bukti permintaan.
const playing = ENGINE === 'webkit' ? (!viaArrow.paused) : true;
ok(viaArrow.src.endsWith('/media/video/2') && newReq > 0 && playing, 'next video autoplays via arrow, the previous one pauses', JSON.stringify({ ...viaArrow, newReq }));
ok(await page.evaluate(() => window.__playing.paused), 'next video autoplays via arrow, the previous one pauses: video sebelumnya tetap berhenti');
ok(await page.evaluate(() => [...document.querySelectorAll('video')].filter((v) => !v.paused).length <= 1), 'paling banyak satu <video> berputar setelah panah');
await page.locator('dialog.viewer .viewer-x').click();
await page.waitForTimeout(300);
ok(await page.locator('dialog.viewer video').count() === 0, 'video berhenti/tertutup saat penampil ditutup');
ok(await page.evaluate(() => [...document.querySelectorAll('video')].every((v) => v.paused)), 'tidak ada <video> tersisa yang berbunyi');
await page.locator('[data-testid="video-chip"]').click();
await page.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && v.getAttribute('aria-label') === 'Putar video 1 dari 2, 0:04'; }, null, { timeout: 5000 });
ok(true, 'chip "▶ Video" melompat ke video pertama');
await page.locator('dialog.viewer .viewer-x').click();
await page.waitForFunction(() => !document.querySelector('dialog.viewer').open, null, { timeout: 5000 });

step('admin: sampul asli di bagian Video (tanpa placeholder "▶ Sampul")');
// Konteks browser baru (cookie kosong): halaman publik tadi memuat Alpine.store/skrip publik yang
// bentrok dengan Alpine panel Filament bila dokumen yang sama dipakai ulang untuk /admin.
const adminCtx = await browser.newContext({ viewport: { width: 1280, height: 1100 } });
const adminPage = await adminCtx.newPage();
await adminPage.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
await adminPage.goto(BASE + '/admin/login', { waitUntil: 'domcontentloaded' });
await adminPage.locator('#form\\.email').waitFor({ timeout: 30000 });
await adminPage.fill('#form\\.email', ADMIN_EMAIL);
await adminPage.fill('#form\\.password', ADMIN_PASS);
await adminPage.locator('button[type="submit"]').click();
await adminPage.waitForURL(/\/admin(?!\/login)($|\/)/, { timeout: 20000 });
ok(!/login/.test(adminPage.url()), 'admin: masuk panel', adminPage.url());
// Form edit vendor: bagian Video memakai poster_url = /media/video/{id}/poster (sampul asli).
await adminPage.goto(BASE + '/admin/vendors/' + VENDOR_ID + '/edit', { waitUntil: 'domcontentloaded' });
const section = adminPage.locator('[data-testid="vendor-videos"]');
await section.waitFor({ timeout: 30000 });
const posterImg = section.locator('[data-testid="video-row"] img').first();
await posterImg.waitFor({ state: 'attached', timeout: 20000 });
const srcAttr = await posterImg.getAttribute('src');
ok(!!srcAttr && /\/media\/video\/\d+\/poster$/.test(srcAttr), 'admin: poster_url mengarah ke /media/video/{id}/poster', String(srcAttr));
await posterImg.scrollIntoViewIfNeeded();
await adminPage.waitForFunction(() => { const img = document.querySelector('[data-testid="vendor-videos"] [data-testid="video-row"] img'); return img && img.complete && img.naturalWidth > 0; }, null, { timeout: 8000 }).catch(() => {});
ok(await posterImg.evaluate((img) => img.complete && img.naturalWidth > 0), 'admin: sampul asli tampil di bagian Video (naturalWidth > 0)');
const posterStatus = await adminPage.request.get(await posterImg.getAttribute('src'));
ok(posterStatus.status() === 200 && /image\/webp/.test(posterStatus.headers()['content-type'] || ''), 'admin: sampul asli 200 image/webp lewat domain kita', posterStatus.status() + ' ' + (posterStatus.headers()['content-type'] || ''));
const placeholderCount = await section.locator('[data-testid="video-poster-placeholder"]').count();
ok(placeholderCount === 0, 'admin: tidak ada placeholder "▶ Sampul" untuk video siap tayang', String(placeholderCount));
await adminCtx.close();

step('tile video di ponsel (360 / 414 px) dan desktop');
for (const w of [360, 414, 1280]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: 900 } });
    const pg = await ctx.newPage();
    await pg.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    // Tile 2: sampulnya gagal dimuat (404/abort) → <img> dibuang, tile netral + ▶ (bukan gambar rusak).
    let n = 0;
    await pg.route(/\/media\/video\/\d+\/poster/, (r) => (++n === 2 ? r.abort() : r.continue()));
    await pg.goto(BASE + PATH, { waitUntil: 'load' });
    await pg.locator('.gallery [data-video-tile]').first().scrollIntoViewIfNeeded();
    await pg.waitForTimeout(800);
    const m = await pg.evaluate(() => {
        const box = (e) => { const r = e.getBoundingClientRect(); return { x: r.x, y: r.y, w: r.width, h: r.height }; };
        const tiles = [...document.querySelectorAll('.gallery [data-video-tile]')];
        const chip = document.querySelector('[data-testid="video-chip"]');
        const main = document.querySelector('.gallery .shot-main');
        const cs = (e) => getComputedStyle(e);
        return {
            tiles: tiles.map((t) => {
                const img = t.querySelector('img'); const b = box(t); const bd = box(t.querySelector('.play-badge'));
                return { ...b, radius: cs(t).borderTopLeftRadius, img: !!img, fit: img ? cs(img).objectFit : null, imgW: img ? box(img).w : 0,
                    badgeCx: bd.x + bd.w / 2 - (b.x + b.w / 2), badgeCy: bd.y + bd.h / 2 - (b.y + b.h / 2) };
            }),
            mainRadius: cs(main).borderTopLeftRadius,
            chip: box(chip), main: box(main),
            overflowX: document.documentElement.scrollWidth > window.innerWidth,
        };
    });
    const t = m.tiles;
    ok(t.length === 2, `${w}px: dua tile video`);
    ok(t.every((x) => x.radius === m.mainRadius), `${w}px: sudut tile video sama dengan tile foto`, `${t[0].radius} vs ${m.mainRadius}`);
    ok(t[0].img && t[0].fit === 'cover' && Math.abs(t[0].imgW - t[0].w) < 1, `${w}px: sampul object-fit cover memenuhi tile`);
    ok(!t[1].img, `${w}px: sampul gagal dimuat → <img> dibuang (tanpa gambar rusak)`);
    ok(t.every((x) => Math.abs(x.badgeCx) < 1.5 && Math.abs(x.badgeCy) < 1.5), `${w}px: ikon putar di tengah tile`, JSON.stringify(t.map((x) => [x.badgeCx, x.badgeCy])));
    if (w < 800) {
        ok(t.every((x) => Math.abs(x.w / x.h - 4 / 3) < 0.05), `${w}px: rasio tile 4/3 seperti foto kecil`, t.map((x) => (x.w / x.h).toFixed(2)).join(','));
        ok(t.every((x) => x.w >= 44 && x.h >= 44) && t.every((x) => Math.abs(x.y - t[0].y) < 1), `${w}px: tile video = tile samping biasa (satu baris, cukup besar untuk disentuh)`, t.map((x) => Math.round(x.w) + 'x' + Math.round(x.h)).join(','));
        const overlap = t.some((x) => m.chip.x < x.x + x.w && m.chip.x + m.chip.w > x.x && m.chip.y < x.y + x.h && m.chip.y + m.chip.h > x.y);
        ok(!overlap && m.chip.y + m.chip.h <= m.main.y + m.main.h + 1, `${w}px: chip "Video" di atas sampul utama, tidak menimpa tile video`);
        ok(!m.overflowX, `${w}px: tanpa scroll horizontal`);
    }
    await ctx.close();
}

step('sisanya');
ok(errors.length === 0, 'tanpa error JS/halaman', errors.join(' | '));
console.log(`\nringkas media: ${JSON.stringify(media.map((m) => `${m.status} ${m.url.split('?')[0]}${m.range ? ' ' + m.range : ''}${m.cr ? ' → ' + m.cr : ''}`))}`);
ok(failures === 0, failures === 0 ? 'SEMUA LULUS' : `${failures} gagal`);
await browser.close();
process.exit(failures ? 1 : 0);
