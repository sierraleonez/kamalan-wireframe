// Pemeriksaan browser V2 (unggah video vendor dengan tautan bertanda tangan) di mesin Chromium/WebKit:
//   A) halaman edit: berkas tak bisa diputar (acak bernama x.mp4) ditolak di browser — pesan "tidak bisa
//      diputar", TIDAK ada POST /admin/videos/start. Video kecil sah (WebM VP8): diperiksa + sampul
//      dibuat di browser (canvas WebP/JPEG), PUT bagian ditahan → Simpan ditolak; dilepas → selesai
//      (/complete) → baris Siap dengan gambar sampul yang termuat; keterangan (PATCH), Simpan, Hapus.
//   B) halaman buat vendor: unggah → /attach (Siap, vendor_id null) → isi form → Create → video tertaut
//      ke vendor baru (halaman edit).
// PUT bagian dan PUT sampul dari browser dicegat (route) dan dijawab header ETag; satu PUT bagian
// pertama gagal 503 untuk membuktikan percobaan ulang. PutObject sampul + panggilan S3 server dijawab
// stub tests/browser/fake-s3.mjs. Tidak ada jaringan sungguhan (route /fonts di-abort).
//
// Pakai: BASE=http://127.0.0.1:8023 node tests/browser/vendor-video.mjs [chromium|webkit]
//        (atau tests/browser/run-vendor-video.sh)
// Sampel WebM dibuat di container oleh vendor-video-entrypoint.sh di SAMPLE (default /app/storage/framework/testing/vendor-video-sample.webm).
import { chromium, webkit } from 'playwright';
import fs from 'node:fs';

const ENGINE = (process.argv[2] || process.env.ENGINE || 'chromium').toLowerCase();
const engines = { chromium, webkit };
if (!engines[ENGINE]) { console.error(`mesin tidak dikenal: ${ENGINE} (chromium|webkit)`); process.exit(2); }
const BASE = process.env.BASE || 'http://127.0.0.1:8023';
const ADMIN_EMAIL = process.env.ADMIN_EMAIL || 'admin@kamalan.local';
const ADMIN_PASS = process.env.ADMIN_PASS || 'rahasia-uji-123';
const VENDOR_ID = process.env.VENDOR_ID || '';   // kosong → ambil vendor pertama dari daftar admin
const SAMPLE = process.env.SAMPLE
    || ['/app/storage/framework/testing/vendor-video-sample.webm', new URL('./vendor-video-sample.webm', import.meta.url).pathname]
        .find((p) => fs.existsSync(p));
if (!SAMPLE) { console.error('sampel video WebM tidak ada (SAMPLE=/path/ke/sample.webm)'); process.exit(2); }
const sampleBytes = fs.readFileSync(SAMPLE);
// Sampel tambahan (dibuat entrypoint di folder yang sama): WebM hitam penuh (tanpa sampul) dan MP4 H.264 (WebKit).
const sampleDir = SAMPLE.replace(/[^/]+$/, '');
const readOpt = (n) => { try { return fs.readFileSync(sampleDir + n); } catch { return null; } };
const blackBytes = readOpt('vendor-video-black.webm');
const h264Bytes = readOpt('vendor-video-h264.mp4');
console.log(`mesin: ${ENGINE}; sampel: ${SAMPLE} (${sampleBytes.length} byte)`);
let failures = 0;
const ok = (cond, label, extra = '') => {
    console.log(`${cond ? 'ok  ' : 'FAIL'} ${label}${extra ? ' — ' + extra : ''}`);
    if (!cond) failures++;
};
const step = (label, extra = '') => console.log(`\n-- ${label}${extra ? ' — ' + extra : ''}`);

// Berkas acak bernama .mp4: tidak bisa diputar (bukan media sah) — pemeriksaan browser harus menolaknya.
const garbage = Buffer.alloc(256 * 1024);
for (let i = 0; i < garbage.length; i++) garbage[i] = (i * 7919 + 13) % 251;

const partLog = [];         // URL PUT bagian (UploadPart) yang dijawab route
const posterLog = [];       // URL PUT sampul (PutObject) yang dijawab route
let failNextPut = 0;        // PUT bagian berikutnya dijawab 503 sekian kali (uji retry)
let holdNextPut = 0;        // PUT bagian berikutnya ditahan (tidak dijawab) sampai release() dipanggil
let held = [];              // [{ url, release }]
const releaseHeld = async () => { const h = held; held = []; for (const x of h) await x.release(); return h.length; };

const launch = ENGINE === 'chromium'
    ? chromium.launch({ args: ['--no-sandbox'] })
    : webkit.launch();
const browser = await launch;
const context = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
const page = await context.newPage();
// WebKit (Playwright) tidak memberi postDataBuffer() untuk body Blob (selalu kosong) padahal browser mengirimnya;
// supaya route bisa meneruskan byte sungguhan ke fake-s3, PUT bertubuh Blob diubah dulu jadi Uint8Array (hanya di tes).
await page.addInitScript(() => {
    const send = XMLHttpRequest.prototype.send;
    const open = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function (method, ...rest) { this.__m = method; return open.call(this, method, ...rest); };
    XMLHttpRequest.prototype.send = function (body) {
        if (this.__m === 'PUT' && body instanceof Blob) {
            body.arrayBuffer().then((buf) => send.call(this, new Uint8Array(buf)));
            return;
        }
        return send.call(this, body);
    };
});
const errors = [];
page.on('pageerror', (e) => { if (/livewire\/update due to access control checks/.test(e.message)) return; errors.push(e.message); });   // WebKit: permintaan Livewire terbatalkan oleh navigasi
// Respons non-2xx dari route (503 uji retry) dicatat browser sebagai "Failed to load resource"; yang
// penting tidak ada pageerror atau error JS/CORS lain.
page.on('console', (m) => {
    const t = m.text();
    if (m.type() !== 'error' || /fonts\.g/.test(t)) return;
    if (/Failed to load resource|due to access control checks/.test(t)) return;   // WebKit: permintaan Livewire dibatalkan saat navigasi
    errors.push(t);
});
await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());

// PUT ke kunci sementara di bucket privat (host R2 lokal 127.0.0.1:<port fake-s3>, path /bucket/videos/tmp/...).
// Browser tidak boleh langsung ke 127.0.0.1:9023 (beda origin → CORS), jadi route ini meneruskan PUT
// sungguhan ke fake-s3 dari sisi Node (tanpa CORS) lalu menjawab browser dengan header CORS seperti R2:
// - bagian video: videos/tmp/<uuid>.(mp4|webm)?partNumber=..&uploadId=.. → 200 + ETag (di-expose seperti CORS R2)
// - sampul:       videos/tmp/<uuid>.(webp|jpg)?X-Amz-Signature=.. → 200 (PUT polos, tanpa ETag)
// Dengan begitu fake-s3 benar-benar menyimpan objek/part → CompleteMultipartUpload + HeadObject melihat
// ukuran nyata, dan HeadObject sampul menemukan sampul ≤ 1 MB.
const forwardPut = async (req) => {
    const body = req.postDataBuffer() || Buffer.alloc(0);
    const res = await fetch(req.url(), { method: 'PUT', body, headers: { 'Content-Type': req.headers()['content-type'] || 'application/octet-stream' } });
    return { status: res.status, etag: res.headers.get('etag') };
};
await page.route(/\/videos\/tmp\/[0-9a-f-]{36}\.(mp4|webm|webp|jpg)\?/, async (route) => {
    const req = route.request();
    if (req.method() !== 'PUT') return route.continue();
    const u = new URL(req.url());
    if (u.port === new URL(BASE).port) return route.continue();   // app sendiri, bukan R2
    if (!/\/videos\/tmp\/[0-9a-f-]{36}\.(webp|jpg)$/.test(u.pathname)) {
        const n = partLog.length + 1;
        partLog.push(req.url());
        if (failNextPut > 0) {
            failNextPut--;
            return route.fulfill({ status: 503, headers: { 'Access-Control-Allow-Origin': BASE, 'Access-Control-Expose-Headers': 'ETag' }, body: 'try again' });
        }
        // Seperti CORS R2: ETag hanya terbaca browser bila di-expose (ExposeHeaders CORS).
        const answer = async () => {
            const up = await forwardPut(req);
            return route.fulfill({ status: up.status, headers: { ETag: up.etag || `"etag-bagian-${n}"`, 'Access-Control-Allow-Origin': BASE, 'Access-Control-Expose-Headers': 'ETag' } }).catch(() => {});
        };
        if (holdNextPut > 0) {
            holdNextPut--;
            held.push({ url: req.url(), release: answer });
            return;
        }
        return answer();
    }
    posterLog.push(req.url());
    const up = await forwardPut(req);
    return route.fulfill({ status: up.status, headers: { 'Access-Control-Allow-Origin': BASE } }).catch(() => {});
});

// Login admin lewat /admin/login.
step('login admin');
await page.goto(BASE + '/admin/login');
ok((await page.title()).length > 0 && await page.locator('input[type="email"]').count() === 1, 'login: form tampil');
await page.fill('input[type="email"]', ADMIN_EMAIL);
await page.fill('input[type="password"]', ADMIN_PASS);
await page.locator('button[type="submit"]').click();
await page.waitForURL(/\/admin(?!\/login)($|\/)/, { timeout: 20000 });
ok(/\/admin/.test(page.url()) && !/login/.test(page.url()), 'login: masuk panel admin', page.url());

const videoPanel = '[data-testid="vendor-videos"]';
const dropBox = '[data-testid="video-drop"]';
const busy = '[data-testid="video-busy"]';
// Seret-lepas berkas ke kotak unggah: DataTransfer diisi File dari byte yang diteruskan ke evaluate.
// Enter/over dulu, beri Alpine satu giliran untuk menandai sorotan, lalu drop.
const dropFile = async (sel, { name, type, bytes }) => {
    await page.locator(sel).evaluate((el, f) => {
        const dt = new DataTransfer();
        dt.items.add(new File([new Uint8Array(f.bytes)], f.name, { type: f.type }));
        window.__dropDt = dt;
        const enter = new DragEvent('dragenter', { bubbles: true, cancelable: true, dataTransfer: dt });
        const over = new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: dt });
        el.dispatchEvent(enter);
        el.dispatchEvent(over);
        window.__dropPrev = { enter: enter.defaultPrevented, over: over.defaultPrevented };
    }, { name, type, bytes: [...bytes] });
    await page.waitForTimeout(150);
    return page.locator(sel).evaluate((el) => {
        const highlight = el.classList.contains('is-dragging') && /Lepaskan untuk mengunggah/.test(el.textContent);
        const drop = new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: window.__dropDt });
        window.__dropAt = performance.now();
        el.dispatchEvent(drop);
        const prev = window.__dropPrev || {};
        delete window.__dropDt; delete window.__dropPrev;
        return new Promise((res) => setTimeout(() => res({
            enter: prev.enter, over: prev.over, drop: drop.defaultPrevented, highlight,
            cleared: !el.classList.contains('is-dragging') && !/Lepaskan untuk mengunggah/.test(el.textContent),
        }), 100));
    });
};
const rowSel = '[data-testid="video-row"]';
const errBox = '[data-testid="video-error"]';
// Tombol Simpan/Create form vendor (form#form), bukan tombol submit lain (mis. "Keluar" di dropdown).
const saveBtn = () => page.locator('form#form button[type="submit"]').first();
const idFromRow = async (loc) => (await loc.getAttribute('data-id')) || null;
const jsonOf = async (res) => { try { return await res.json(); } catch { return {}; } };
const waitFor = async (fn, timeout = 15000) => {
    const end = Date.now() + timeout;
    while (Date.now() < end) { if (await fn()) return true; await page.waitForTimeout(100); }
    return false;
};
// Tunggu gambar sampul benar-benar termuat di <img> (naturalWidth > 0).
const posterLoaded = (loc) => loc.evaluate((el) => el.complete && el.naturalWidth > 0 ? true : new Promise((res) => {
    el.addEventListener('load', () => res(el.naturalWidth > 0), { once: true });
    el.addEventListener('error', () => res(false), { once: true });
    setTimeout(() => res(el.naturalWidth > 0), 8000);
}));

// Ambil sampul dari rute publik, dekode di browser, dan hitung statistik piksel (bukan sekadar naturalWidth > 0:
// sampul transparan/hitam penuh juga "termuat").
const posterStats = (url) => page.evaluate(async (u) => {
    const res = await fetch(u);
    const blob = await res.blob();
    const bmp = await createImageBitmap(blob);
    const c = document.createElement('canvas');
    c.width = 64; c.height = 36;
    const ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(bmp, 0, 0, 64, 36);
    const d = ctx.getImageData(0, 0, 64, 36).data;
    let n = 0, opaque = 0, sum = 0, sumSq = 0;
    const colors = new Set();
    for (let i = 0; i < d.length; i += 4) {
        n++; if (d[i + 3] > 8) opaque++;
        const l = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
        sum += l; sumSq += l * l; colors.add((d[i] >> 4) + ',' + (d[i + 1] >> 4) + ',' + (d[i + 2] >> 4));
    }
    const mean = sum / n;
    return { type: blob.type, bytes: blob.size, w: bmp.width, h: bmp.height, opaque: opaque / n, mean, sd: Math.sqrt(Math.max(0, sumSq / n - mean * mean)), colors: colors.size };
}, url);
const nonBlank = (st) => st.opaque > 0.95 && st.sd > 15 && st.colors > 6;
// Pasang pengamat DOM: catat kapan baris unggah berstatus "checking" pertama kali tampak (relatif __dropAt) + isinya.
const watchChecking = () => page.evaluate(() => {
    window.__checking = null;
    const look = () => {
        const row = document.querySelector('[data-testid="video-upload"][data-status="checking"]');
        if (!row || window.__checking) return;
        const btn = document.querySelector('form#form button[type="submit"]');
        window.__checking = {
            at: performance.now() - (window.__dropAt ?? performance.now()),
            label: row.querySelector('[data-testid="video-upload-status"]')?.textContent.trim(),
            name: row.textContent,
            indet: row.querySelector('[data-testid="video-upload-bar"]')?.getAttribute('data-indeterminate'),
            saveDisabled: btn ? btn.disabled : null,
        };
    };
    new MutationObserver(look).observe(document.body, { subtree: true, childList: true, attributes: true, characterData: true });
});

let vendorId = VENDOR_ID;
if (!vendorId) {
    await page.goto(`${BASE}/admin/vendors`);
    const editLink = page.locator('a[href*="/admin/vendors/"][href$="/edit"]').first();
    await editLink.waitFor({ timeout: 20000 });
    vendorId = (await editLink.getAttribute('href')).match(/\/vendors\/(\d+)\/edit/)[1];
}

// ---------------------------------------------------------------------------------------------
// A. Halaman edit: berkas tak bisa diputar ditolak, lalu unggah sah dengan sampul dari browser.
// ---------------------------------------------------------------------------------------------
step('A. halaman edit', `vendor #${vendorId}`);
await page.goto(`${BASE}/admin/vendors/${vendorId}/edit`);
await page.locator(videoPanel).waitFor({ timeout: 20000 });
ok(await page.locator(videoPanel).getAttribute('data-mode') === 'edit', 'edit: bagian Video mode edit');
ok(await saveBtn().isEnabled(), 'edit: Simpan aktif sebelum ada unggahan');
// Teks petunjuk: hanya MP4/WebM, tanpa MOV dan tanpa "Memproses".
const panelText = (await page.locator(videoPanel).innerText()).toLowerCase();
ok(!/mov\b/.test(panelText) && !/memproses/.test(panelText), 'edit: teks panel tidak menyebut MOV / Memproses');
const rowsBefore = await page.locator(rowSel).count();
const idsBefore = [];
for (let i = 0; i < rowsBefore; i++) idsBefore.push(await idFromRow(page.locator(rowSel).nth(i)));

// A1. Berkas acak bernama x.mp4: tidak bisa diputar → pesan galat, TIDAK memulai unggahan.
const startRequests = [];
const startBodies = [];
page.on('request', (r) => { if (/\/admin\/videos\/start$/.test(new URL(r.url()).pathname) && r.method() === 'POST') { startRequests.push(r.url()); try { startBodies.push(JSON.parse(r.postData() || '{}')); } catch { startBodies.push({}); } } });
const partCountBeforeBad = partLog.length;
const posterCountBeforeBad = posterLog.length;
await page.setInputFiles('[data-testid="video-input"]', { name: 'x.mp4', mimeType: 'video/mp4', buffer: garbage });
await page.locator(errBox).waitFor({ state: 'visible', timeout: 15000 });
const badErr = (await page.locator(errBox).textContent()).trim();
ok(badErr === 'Video "x.mp4" tidak bisa diputar di browser. Ekspor ulang sebagai MP4 (H.264).', 'edit: pesan "tidak bisa diputar" untuk x.mp4 acak', badErr);
await page.waitForTimeout(600);
ok(startRequests.length === 0, 'edit: x.mp4 tidak memanggil POST /admin/videos/start', `start=${startRequests.length}`);
ok(partLog.length === partCountBeforeBad && posterLog.length === posterCountBeforeBad, 'edit: x.mp4 tidak mengunggah bagian/sampul apa pun');
ok(await page.locator('[data-testid="video-upload"]').count() === 0, 'edit: tidak ada baris unggahan dibuat untuk x.mp4');
ok(await saveBtn().isEnabled(), 'edit: Simpan tetap aktif setelah penolakan');
ok(await page.locator('[data-testid="video-status"]').allTextContents().then((ts) => ts.every((t) => t.trim() !== 'Memproses')), 'edit: tidak ada baris berlabel Memproses');

// A2. Berkas tipe salah (.mov): ditolak sebelum pemeriksaan browser, pesan format baru.
await page.setInputFiles('[data-testid="video-input"]', { name: 'welcome.mov', mimeType: 'video/quicktime', buffer: garbage });
await page.waitForFunction((sel) => /tidak didukung/.test(document.querySelector(sel)?.textContent || ''), errBox, { timeout: 5000 });
ok((await page.locator(errBox).textContent()).trim() === 'Format "welcome.mov" tidak didukung. Pakai MP4 atau WebM.', 'edit: pesan format baru (MP4 atau WebM)', (await page.locator(errBox).textContent()).trim());
ok(startRequests.length === 0, 'edit: .mov tidak memanggil /start');

// A2b. Seret-lepas: berkas video/quicktime yang di-drop → pesan format yang sama, tanpa unggah.
const dropBad = await dropFile(dropBox, { name: 'drop.mov', type: 'video/quicktime', bytes: garbage });
ok(dropBad.enter && dropBad.over && dropBad.drop, 'drop: dragenter/dragover/drop dicegah (preventDefault) untuk berkas', JSON.stringify(dropBad));
ok(dropBad.highlight && dropBad.cleared, 'drop: sorotan + teks "Lepaskan untuk mengunggah" saat diseret, hilang setelah drop');
await page.waitForFunction((sel) => /tidak didukung/.test(document.querySelector(sel)?.textContent || ''), errBox, { timeout: 5000 });
ok((await page.locator(errBox).textContent()).trim() === 'Format "drop.mov" tidak didukung. Pakai MP4 atau WebM.', 'drop: pesan format untuk video/quicktime yang di-drop', (await page.locator(errBox).textContent()).trim());
ok(startRequests.length === 0, 'drop: .mov yang di-drop tidak memanggil /start');
ok((await page.locator(dropBox).innerText()).includes('Seret video ke sini atau pilih file'), 'drop: teks normal kotak unggah tampil lagi');

// A3. Video sah (WebM 2 dtk): diperiksa, sampul dibuat di browser, PUT bagian pertama gagal 503 lalu
// ditahan; selama ditahan Simpan wajib mati.
failNextPut = 1;
holdNextPut = 1;
const posterBeforeA = posterLog.length;
const startReqBeforeA = startRequests.length;
// Tunggu galat sebelumnya hilang saat berkas baru diproses (pick() mengosongkan error).
await page.setInputFiles('[data-testid="video-input"]', { name: 'profil.webm', mimeType: 'video/webm', buffer: sampleBytes });
ok(await waitFor(() => held.length === 1, 20000), 'edit: PUT bagian sedang berjalan (ditahan)', held[0]?.url?.split('?')[0]);
ok(startRequests.length === startReqBeforeA + 1, 'edit: video sah memanggil POST /admin/videos/start sekali', `start=${startRequests.length - startReqBeforeA}`);
ok(partLog.length >= 2 && partLog[partLog.length - 2] === partLog[partLog.length - 1], 'edit: PUT pertama gagal 503 lalu dicoba ulang (retry)', `PUT=${partLog.length}`);
ok(posterLog.length === posterBeforeA + 1, 'edit: sampul (PutObject) di-PUT lebih dulu sebelum bagian video', posterLog[posterLog.length - 1]?.split('?')[0]);
ok(/\/videos\/tmp\/[0-9a-f-]{36}\.(webp|jpg)\?/.test(posterLog[posterLog.length - 1] || ''), 'edit: sampul ke kunci videos/tmp/<uuid>.(webp|jpg) bertanda tangan');

await page.locator(busy).waitFor({ state: 'visible', timeout: 5000 });
const busyText = (await page.locator(busy).textContent()).trim();
ok(/Tunggu unggahan video selesai \(\d+%\)/.test(busyText), 'edit: pesan busy tampil saat mengunggah', busyText);
ok(await saveBtn().isDisabled(), 'edit: Simpan DITOLAK (disabled) saat mengunggah');
ok((await saveBtn().getAttribute('aria-disabled')) === 'true', 'edit: Simpan aria-disabled=true saat mengunggah');
ok((await saveBtn().getAttribute('data-video-busy')) !== null, 'edit: Simpan ditandai data-video-busy');
ok((await page.locator(videoPanel).getAttribute('data-busy')) === 'true', 'edit: kontainer data-busy=true');
const upRow = page.locator('[data-testid="video-upload"]');
ok(await upRow.count() === 1, 'edit: baris unggahan tampil (progress)');
ok(/Mengunggah \d+%/.test(await upRow.locator('[data-testid="video-upload-status"]').textContent()), 'edit: label Mengunggah N%');

// Paksa kirim form saat busy (Enter/Ctrl+S): penjaga submit menahan; tidak ada request simpan.
const saveRequests = [];
page.on('request', (r) => { if (r.method() !== 'GET' && /livewire/i.test(r.url())) saveRequests.push(r.method() + ' ' + r.url()); });
const prevented = await page.locator('form#form').evaluate((f) => {
    const ev = new Event('submit', { bubbles: true, cancelable: true });
    f.dispatchEvent(ev);
    return ev.defaultPrevented;
});
ok(prevented === true, 'edit: event submit dibatalkan (preventDefault) selama busy');
await page.waitForTimeout(400);
ok(saveRequests.length === 0, 'edit: tidak ada request simpan yang terkirim selama busy', saveRequests.join(', '));
ok(await saveBtn().isDisabled() && (await page.locator(videoPanel).isVisible()), 'edit: Simpan tetap disabled, halaman tidak berpindah');
ok(page.url().endsWith(`/admin/vendors/${vendorId}/edit`), 'edit: URL tetap di halaman edit');

// Lepas PUT yang tertahan: unggahan selesai → /complete → Siap → Simpan aktif lagi.
ok(await releaseHeld() === 1, 'edit: PUT dilepas (2xx + ETag)');
await page.waitForFunction((n) => document.querySelectorAll('[data-testid="video-row"]').length > n, rowsBefore, { timeout: 20000 });
await page.waitForFunction(() => !document.querySelector('form#form button[type="submit"]')?.hasAttribute('data-video-busy'), null, { timeout: 10000 });
ok(await saveBtn().isEnabled(), 'edit: Simpan AKTIF kembali setelah video selesai (Siap)');
ok(await page.locator(busy).waitFor({ state: 'hidden', timeout: 5000 }).then(() => true, () => false), 'edit: pesan busy hilang setelah selesai');
ok(await page.locator('[data-testid="video-upload"]').count() === 0, 'edit: baris unggahan progress dibuang setelah selesai');
const newRow = page.locator(rowSel).last();
const newId = await idFromRow(newRow);
ok(!!newId && !idsBefore.includes(String(newId)), 'edit: baris video resmi muncul (id baru)', `id=${newId}`);
ok((await newRow.getAttribute('data-status')) === 'ready', 'edit: status baris ready (konversi mati)', await newRow.getAttribute('data-status'));
ok((await newRow.locator('[data-testid="video-status"]').textContent()).trim() === 'Siap', 'edit: label status Siap');
// Sampul dari browser: <img src="/media/video/<id>/poster"> dan benar-benar termuat.
const posterImg = newRow.locator('.kv-thumb img');
ok(await posterImg.count() === 1, 'edit: baris Siap punya gambar sampul');
ok((await posterImg.getAttribute('src') || '').endsWith(`/media/video/${newId}/poster`), 'edit: src sampul = /media/video/<id>/poster', await posterImg.getAttribute('src'));
ok(await posterLoaded(posterImg), 'edit: sampul termuat di browser (naturalWidth > 0)');
const posterResp = await page.request.get(new URL(await posterImg.getAttribute('src'), BASE).href);
const posterType = posterResp.headers()['content-type'] || '';
ok(posterResp.ok() && /^image\/(webp|jpeg)$/.test(posterType), 'edit: rute sampul menjawab image/webp atau image/jpeg', `${posterResp.status()} ${posterType}`);
ok(await newRow.locator('[data-testid="video-poster-placeholder"]').count() === 0, 'edit: placeholder sampul tidak tampil');
const st1 = await posterStats(new URL(await posterImg.getAttribute('src'), BASE).href);
ok(nonBlank(st1), 'edit: BYTE sampul yang diunggah didekode jadi gambar TIDAK kosong (bukan transparan/hitam)', JSON.stringify(st1));
ok(st1.w >= 320 && st1.h >= 180, 'edit: sampul berukuran wajar', `${st1.w}x${st1.h}`);

// Keterangan (PATCH) — form tidak disimpan.
let patchRes = null;
page.on('response', (r) => { if (/\/caption$/.test(r.url())) patchRes = r; });
const cap = newRow.locator('[data-testid="video-caption"]');
await cap.fill('Suasana resepsi malam');
await cap.blur();
const patchDeadline = Date.now() + 5000;
while (!patchRes && Date.now() < patchDeadline) await page.waitForTimeout(100);
ok(patchRes && patchRes.status() === 200 && (await jsonOf(patchRes)).caption === 'Suasana resepsi malam', 'edit: keterangan tersimpan (PATCH /caption)');

// Muat ulang: data bertahan dari DB (status ready, sampul, keterangan tersimpan).
await page.reload();
await page.locator(videoPanel).waitFor({ timeout: 20000 });
const persisted = page.locator(`${rowSel}[data-id="${newId}"]`);
ok(await persisted.count() === 1, 'edit: setelah reload baris video masih ada');
ok((await persisted.getAttribute('data-status')) === 'ready', 'edit: setelah reload status ready');
ok((await persisted.locator('[data-testid="video-caption"]').inputValue()) === 'Suasana resepsi malam', 'edit: setelah reload keterangan tetap');
ok(await posterLoaded(persisted.locator('.kv-thumb img')), 'edit: setelah reload sampul tetap termuat');

// Simpan form vendor → berhasil; video tidak berubah.
let saveRes = null;
page.on('response', (r) => { if (/livewire/i.test(r.url()) && r.request().method() === 'POST') saveRes = r; });
await saveBtn().click();
await page.waitForTimeout(1200);
ok(saveRes ? saveRes.status() === 200 : false, 'edit: Simpan vendor saat video ready berhasil (Livewire 200)', saveRes ? String(saveRes.status()) : 'tidak ada request');
const persisted2 = page.locator(`${rowSel}[data-id="${newId}"]`);
ok(await persisted2.count() === 1 && (await persisted2.getAttribute('data-status')) === 'ready', 'edit: Simpan vendor tidak mengubah baris video');
ok((await persisted2.locator('[data-testid="video-caption"]').inputValue()) === 'Suasana resepsi malam', 'edit: Simpan vendor tidak menyentuh keterangan video');

// Hapus video (DELETE) → baris hilang.
let delRes = null;
page.on('response', (r) => { if (r.request().method() === 'DELETE' && new RegExp(`/admin/videos/${newId}$`).test(r.url())) delRes = r; });
const confirmBox = persisted2.locator('[data-testid="video-confirm"]');
ok(await confirmBox.isHidden(), 'hapus: konfirmasi tersembunyi sebelum klik Hapus');
await persisted2.locator('[data-testid="video-delete"]').click();
await confirmBox.waitFor({ state: 'visible', timeout: 3000 });
ok((await confirmBox.innerText()).replace(/\s+/g, ' ').includes('Hapus video ini? Video akan dihapus dari halaman vendor.'), 'hapus: teks konfirmasi sesuai', (await confirmBox.innerText()).replace(/\s+/g, ' '));
ok(await confirmBox.locator('[data-testid="video-delete-confirm"]').textContent().then((t) => t.trim()) === 'Hapus' && await confirmBox.locator('[data-testid="video-delete-cancel"]').textContent().then((t) => t.trim()) === 'Batal', 'hapus: tombol "Hapus" dan "Batal"');
await page.waitForTimeout(200);
ok(await confirmBox.locator('[data-testid="video-delete-confirm"]').evaluate((el) => document.activeElement === el), 'hapus: fokus pindah ke tombol Hapus konfirmasi');
ok(delRes === null, 'hapus: klik Hapus pertama TIDAK langsung menghapus (belum ada DELETE)');
await confirmBox.locator('[data-testid="video-delete-cancel"]').click();
await page.waitForTimeout(500);
ok(await confirmBox.isHidden() && await persisted2.count() === 1 && delRes === null, 'hapus: Batal menutup konfirmasi, baris tetap, tanpa DELETE');
await persisted2.locator('[data-testid="video-delete"]').click();
await confirmBox.waitFor({ state: 'visible', timeout: 3000 });
await page.keyboard.press('Escape');
await page.waitForTimeout(300);
ok(await confirmBox.isHidden() && delRes === null, 'hapus: Escape membatalkan konfirmasi');
await persisted2.locator('[data-testid="video-delete"]').click();
await confirmBox.locator('[data-testid="video-delete-confirm"]').click();
await page.waitForFunction((id) => !document.querySelector(`[data-testid="video-row"][data-id="${id}"]`), newId, { timeout: 10000 });
ok(delRes && delRes.status() === 200, 'edit: Hapus video setelah konfirmasi (DELETE 200)');
ok(await page.locator(`${rowSel}[data-id="${newId}"]`).count() === 0, 'edit: baris video terhapus dari daftar');

// A4. Seret-lepas video sah (sampel WebM): baris unggahan baru mencapai Siap.
const rowsBeforeDrop = await page.locator(rowSel).count();
// Drop berkas di luar kotak unggah (di window) ditahan supaya browser tidak membuka video di tab.
const strayDrop = await page.evaluate(() => {
    const dt = new DataTransfer();
    dt.items.add(new File([new Uint8Array(16)], 'nyasar.mp4', { type: 'video/mp4' }));
    const ev = new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt });
    document.body.dispatchEvent(ev);
    return ev.defaultPrevented;
});
ok(strayDrop === true, 'drop: drop berkas di luar kotak dicegah di window (tidak membuka video di tab)');
await watchChecking();
const dropOk = await dropFile(dropBox, { name: 'seret.webm', type: 'video/webm', bytes: sampleBytes });
ok(dropOk.enter && dropOk.over && dropOk.drop, 'drop: dragenter/dragover/drop dicegah untuk video sah');
ok(dropOk.highlight && dropOk.cleared, 'drop: sorotan tampil saat diseret lalu hilang setelah drop');
await page.waitForFunction((n) => document.querySelectorAll('[data-testid="video-row"]').length > n, rowsBeforeDrop, { timeout: 25000 });
await page.waitForFunction(() => !document.querySelector('form#form button[type="submit"]')?.hasAttribute('data-video-busy'), null, { timeout: 10000 });
const droppedRow = page.locator(rowSel).last();
const droppedId = await idFromRow(droppedRow);
ok(!!droppedId && !idsBefore.includes(String(droppedId)), 'drop: baris video baru muncul dari seret-lepas', `id=${droppedId}`);
const chk = await page.evaluate(() => window.__checking);
ok(!!chk && chk.at <= 100, 'drop: baris "Memeriksa video…" muncul <= 100 ms setelah drop', chk ? `${chk.at.toFixed(1)} ms` : 'tidak pernah muncul');
ok(chk && chk.label === 'Memeriksa video…' && chk.name.includes('seret.webm'), 'drop: baris berisi nama berkas + label "Memeriksa video…"', chk && chk.label);
ok(chk && chk.indet === 'true', 'drop: bar indeterminate selama pemeriksaan');
ok(chk && chk.saveDisabled === true, 'drop: Simpan diblokir selama pemeriksaan');
ok(await posterLoaded(droppedRow.locator('.kv-thumb img')) && nonBlank(await posterStats(new URL(await droppedRow.locator('.kv-thumb img').getAttribute('src'), BASE).href)), 'drop: sampul hasil drop berisi gambar (bukan kosong)');
ok((await droppedRow.getAttribute('data-status')) === 'ready', 'drop: status baris ready');
ok((await droppedRow.locator('[data-testid="video-status"]').textContent()).trim() === 'Siap', 'drop: label status Siap');
ok(await posterLoaded(droppedRow.locator('.kv-thumb img')), 'drop: sampul baris hasil drop termuat');
// Bersihkan baris uji supaya vendor yang dipakai ulang tidak menumpuk video.
await droppedRow.locator('[data-testid="video-delete"]').click();
await droppedRow.locator('[data-testid="video-delete-confirm"]').click();
await page.waitForFunction((id) => !document.querySelector(`[data-testid="video-row"][data-id="${id}"]`), droppedId, { timeout: 10000 });
ok(await page.locator(`${rowSel}[data-id="${droppedId}"]`).count() === 0, 'drop: baris hasil drop dibersihkan (dihapus)');

// A4b. Dua berkas sekaligus: berkas 2 harus keluar dari "Memeriksa video…" (mulai mengunggah) selagi berkas 1
// masih mengunggah (PUT bagian berkas 1 ditahan); lalu keduanya Siap.
{
    step('A4b. dua berkas sekaligus');
    const rowsBefore2 = await page.locator(rowSel).count();
    holdNextPut = 1;   // hanya PUT bagian pertama (berkas 1) yang ditahan
    const heldBefore = held.length;
    await page.setInputFiles('[data-testid="video-input"]', [
        { name: 'dua-a.webm', mimeType: 'video/webm', buffer: sampleBytes },
        { name: 'dua-b.webm', mimeType: 'video/webm', buffer: sampleBytes },
    ]);
    ok(await waitFor(() => held.length === heldBefore + 1, 20000), 'dua berkas: PUT berkas 1 ditahan (masih mengunggah)');
    const states = () => page.locator('[data-testid="video-upload"]').evaluateAll((rows) => rows.map((r) => r.getAttribute('data-status')));
    ok(await waitFor(async () => { const st = await states(); return st.length === 2 && st.every((x) => x === 'uploading'); }, 15000), 'dua berkas: berkas 2 sudah mengunggah selagi berkas 1 belum selesai', JSON.stringify(await states()));
    ok(await releaseHeld() >= 1, 'dua berkas: PUT berkas 1 dilepas');
    await page.waitForFunction((n) => document.querySelectorAll('[data-testid="video-row"]').length >= n + 2, rowsBefore2, { timeout: 30000 });
    await page.waitForFunction(() => !document.querySelector('form#form button[type="submit"]')?.hasAttribute('data-video-busy'), null, { timeout: 10000 });
    const newIds = [];
    for (const r of await page.locator(rowSel).all()) { const id = await idFromRow(r); if (!idsBefore.includes(String(id))) newIds.push(id); }
    ok(newIds.length === 2, 'dua berkas: keduanya muncul sebagai baris resmi', JSON.stringify(newIds));
    for (const id of newIds) {
        const r = page.locator(`${rowSel}[data-id="${id}"]`);
        ok((await r.locator('[data-testid="video-status"]').textContent()).trim() === 'Siap', `dua berkas: video ${id} Siap`);
        await r.locator('[data-testid="video-delete"]').click();
        await r.locator('[data-testid="video-delete-confirm"]').click();
        await page.waitForFunction((x) => !document.querySelector(`[data-testid="video-row"][data-id="${x}"]`), id, { timeout: 10000 });
    }
}

// A5. Video yang semua bingkainya hitam: sampul kosong terdeteksi (dicoba ulang di waktu lain), lalu TIDAK ada
// sampul yang diunggah (payload /start tanpa poster_mime, tanpa PUT sampul) → baris Siap dengan placeholder "Sampul".
if (blackBytes) {
    step('A5. video hitam penuh → tanpa sampul');
    const rowsBeforeBlack = await page.locator(rowSel).count();
    const posterBeforeBlack = posterLog.length;
    const startsBeforeBlack = startBodies.length;
    await page.setInputFiles('[data-testid="video-input"]', { name: 'hitam.webm', mimeType: 'video/webm', buffer: blackBytes });
    await page.waitForFunction((n) => document.querySelectorAll('[data-testid="video-row"]').length > n, rowsBeforeBlack, { timeout: 25000 });
    const blackRow = page.locator(rowSel).last();
    const blackId = await idFromRow(blackRow);
    ok(startBodies.length === startsBeforeBlack + 1 && !('poster_mime' in startBodies[startBodies.length - 1]), 'hitam: /start tanpa poster_mime', JSON.stringify(startBodies[startBodies.length - 1]));
    ok(posterLog.length === posterBeforeBlack, 'hitam: tidak ada PUT sampul');
    ok((await blackRow.getAttribute('data-status')) === 'ready' && await blackRow.locator('[data-testid="video-poster-placeholder"]').count() === 1, 'hitam: video tetap Siap, tampil placeholder tanpa sampul');
    await blackRow.locator('[data-testid="video-delete"]').click();
    await blackRow.locator('[data-testid="video-delete-confirm"]').click();
    await page.waitForFunction((id) => !document.querySelector(`[data-testid="video-row"][data-id="${id}"]`), blackId, { timeout: 10000 });
} else console.log('skip A5: vendor-video-black.webm tidak ada');

// A6. MP4 H.264 nyata (hanya bila mesin bisa memutarnya; Chromium uji tidak punya dekoder H.264).
const canH264 = await page.evaluate(() => document.createElement('video').canPlayType('video/mp4; codecs="avc1.42E01E"') !== '');
if (h264Bytes && canH264) {
    step('A6. MP4 H.264 nyata', ENGINE);
    const rowsBeforeH = await page.locator(rowSel).count();
    await page.setInputFiles('[data-testid="video-input"]', { name: 'nyata.mp4', mimeType: 'video/mp4', buffer: h264Bytes });
    await page.waitForFunction((n) => document.querySelectorAll('[data-testid="video-row"]').length > n, rowsBeforeH, { timeout: 30000 });
    const hRow = page.locator(rowSel).last();
    const hId = await idFromRow(hRow);
    const hSrc = await hRow.locator('.kv-thumb img').getAttribute('src');
    const hst = await posterStats(new URL(hSrc, BASE).href);
    ok(nonBlank(hst), 'h264: sampul dari MP4 H.264 nyata bukan gambar kosong', JSON.stringify(hst));
    await hRow.locator('[data-testid="video-delete"]').click();
    await hRow.locator('[data-testid="video-delete-confirm"]').click();
    await page.waitForFunction((id) => !document.querySelector(`[data-testid="video-row"][data-id="${id}"]`), hId, { timeout: 10000 });
} else console.log(`skip A6: H.264 tidak bisa diputar di ${ENGINE} (canPlayType=${canH264}) atau sampel tidak ada`);

// ---------------------------------------------------------------------------------------------
// B. Halaman buat vendor: unggah → /attach → Simpan (Create) → video tertaut ke vendor baru.
// ---------------------------------------------------------------------------------------------
step('B. halaman buat vendor');
const stamp = Date.now().toString(36);
const name = 'Pendopo Video ' + stamp;
const slug = 'pendopo-video-' + stamp;
const partBeforeB = partLog.length;
const posterBeforeB = posterLog.length;
await page.goto(BASE + '/admin/vendors/create');
await page.locator(videoPanel).waitFor({ timeout: 20000 });
ok(await page.locator(videoPanel).getAttribute('data-mode') === 'create', 'create: bagian Video mode create');
const uploadToken = await page.locator(videoPanel).evaluate((el) => {
    // x-data='vendorVideos(JSON.parse('{"mode":"create","uploadToken":"..."}'))' — JSON di-escape (@js).
    const raw = el.getAttribute('x-data') || '';
    const unescaped = raw.replace(/\\u0022/g, '"').replace(/\\"/g, '"');
    const m = unescaped.match(/"uploadToken":"([0-9a-f-]{36})"/);
    return m ? m[1] : '';
});
ok(/^[0-9a-f-]{36}$/.test(uploadToken), 'create: formulir punya upload_token (uuid)', uploadToken);
ok(await saveBtn().isEnabled(), 'create: tombol Create aktif sebelum unggah');
ok(await page.locator(`${rowSel}`).count() === 0, 'create: belum ada video');

let attachRes = null;
page.on('response', (r) => { if (/\/attach$/.test(r.url())) attachRes = r; });
holdNextPut = 1;
await page.setInputFiles('[data-testid="video-input"]', { name: 'welcome.webm', mimeType: 'video/webm', buffer: sampleBytes });
ok(await waitFor(() => held.length === 1, 20000), 'create: PUT bagian sedang berjalan (ditahan)');
ok(await page.locator(busy).waitFor({ state: 'visible', timeout: 5000 }).then(() => true).catch(() => false), 'create: pesan busy tampil saat mengunggah');
ok(await saveBtn().isDisabled(), 'create: Create ditolak selama unggah');
ok(await page.locator(videoPanel).getAttribute('data-busy') === 'true', 'create: kontainer data-busy=true');
ok(partLog.length === partBeforeB + 1, 'create: satu PUT bagian ke R2');
ok(/\/videos\/tmp\/[0-9a-f-]{36}\.webm\?/.test(partLog[partBeforeB]), 'create: PUT ke kunci .webm (ekstensi dari MIME)', partLog[partBeforeB].split('?')[0]);
ok(/uploadId=up-/.test(partLog[partBeforeB]), 'create: UploadPart memakai uploadId dari /start');
ok(posterLog.length === posterBeforeB + 1 && /\.(webp|jpg)\?/.test(posterLog[posterBeforeB]), 'create: sampul di-PUT ke tautan PutObject', posterLog[posterBeforeB]?.split('?')[0]);
ok(await releaseHeld() === 1, 'create: PUT dilepas');
await page.locator(rowSel).last().waitFor({ timeout: 20000 });
await page.waitForFunction(() => !document.querySelector('form#form button[type="submit"]')?.hasAttribute('data-video-busy'), null, { timeout: 10000 });
const attachJson = attachRes ? await jsonOf(attachRes) : {};
ok(attachRes && attachRes.status() === 200 && attachJson.status === 'ready' && attachJson.vendor_id === null, 'create: /attach → ready, belum tertaut vendor (vendor_id null)', JSON.stringify({ status: attachRes?.status(), s: attachJson.status, vendor_id: attachJson.vendor_id }));
ok(!!attachJson.poster_url, 'create: /attach mengembalikan poster_url', attachJson.poster_url);
const pendingRow = page.locator(rowSel).last();
const pendingId = await idFromRow(pendingRow);
ok((await pendingRow.getAttribute('data-status')) === 'ready', 'create: baris pending berstatus ready');
ok((await pendingRow.locator('[data-testid="video-status"]').textContent()).trim() === 'Siap', 'create: label status Siap');
ok(await posterLoaded(pendingRow.locator('.kv-thumb img')), 'create: sampul baris pending termuat');
ok(await saveBtn().isEnabled(), 'create: Create aktif kembali setelah /attach');
ok(await page.locator(busy).waitFor({ state: 'hidden', timeout: 5000 }).then(() => true, () => false), 'create: pesan busy hilang');

// Isi form create minimal (venue). Kategori/area/acara diambil dari katalog yang sudah di-seed.
const setField = async (name, value) => {
    const el = page.locator(`[id$="${name}"]`).first();
    await el.waitFor({ timeout: 5000 });
    const tag = await el.evaluate((e) => e.tagName);
    const type = await el.evaluate((e) => e.getAttribute('type') || '');
    if (tag === 'SELECT') await el.selectOption(value);
    else await el.fill(value);
    return { tag, type };
};
const sel = async (name) => {
    const el = page.locator(`select[id$="${name}"]`).first();
    await el.waitFor({ timeout: 5000 });
    const opts = await el.locator('option').evaluateAll((os) => os.map((o) => ({ v: o.value, t: o.textContent.trim() })));
    return { el, opts };
};
await setField('.name', name);
ok((await page.locator('[id$=".slug"]').first().inputValue()) === slug, 'create: slug terisi otomatis dari nama', await page.locator('[id$=".slug"]').first().inputValue());
const cat = await sel('.category_id');
const venue = cat.opts.find((o) => o.t === 'Venue' || o.v === 'venue' || /venue/i.test(o.t));
ok(!!venue, 'create: opsi kategori Venue ada', JSON.stringify(cat.opts.slice(0, 4)));
await cat.el.selectOption(venue.v);
await page.waitForTimeout(800);   // kategori live: field venue muncul
const area = await sel('.area_id');
await area.el.selectOption(area.opts.find((o) => o.v !== '').v);
// Acara: CheckboxList (input checkbox name berakhiran occasions[]).
await page.waitForTimeout(400);
// Acara (occasions) — CheckboxList Filament (input tanpa id/name; opsi berlabel "Wedding").
const occ = page.locator('label').filter({ hasText: 'Wedding' }).locator('input[type="checkbox"]').first();
await occ.waitFor({ timeout: 5000 });
await occ.check();
await setField('.address', 'Jl. Cipete Raya No. 12, Jakarta Selatan');
await setField('.wa', '628120001111');
await setField('.price', '30.000.000');
// Jam buka/tutup: TimePicker Filament (input native time) — isi lewat evaluate + event supaya state tersinkron.
for (const [f, val] of [['.open_from', '08:00'], ['.open_to', '22:00']]) {
    const el = page.locator(`input[id$="${f}"]`).first();
    await el.waitFor({ timeout: 5000 });
    await el.evaluate((e, v) => { e.value = v; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); }, val);
}
await setField('.cap_max', '300');
const setting = await sel('.setting');
await setting.el.selectOption('both');
await setField('.specs.duration_hours', '6');
// Foto wajib: satu PNG 1x1.
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

// FileUpload Filament memakai input file (FilePond) dengan id berakhiran new_photos; cari input file di field itu.
const photoInput = page.locator('input[type="file"][id*="new_photos"], input[type="file"][accept*="image"]').first();
await photoInput.setInputFiles({ name: 'depan.png', mimeType: 'image/png', buffer: png });
await page.waitForTimeout(2500);   // unggah foto sementara + FilePond selesai

let createRes = null;
page.on('response', (r) => { if (/livewire/i.test(r.url()) && r.request().method() === 'POST') createRes = r; });
await saveBtn().click();
await page.waitForURL(/\/admin\/vendors\/[^/]+\/edit/, { timeout: 25000 }).catch(() => {});
if (!/\/edit$/.test(page.url())) {
    const errs = await page.locator('.fi-fo-field-wrp-error-message, [data-validation-error], .fi-invalid').allTextContents().catch(() => []);
    ok(false, 'create: vendor tersimpan (redirect ke edit)', `url=${page.url()} status=${createRes?.status()} err=${JSON.stringify(errs.slice(0, 6))}`);
} else {
    ok(true, 'create: vendor tersimpan (redirect ke edit)', page.url());
    await page.locator(videoPanel).waitFor({ timeout: 20000 });
    ok(await page.locator(videoPanel).getAttribute('data-mode') === 'edit', 'create: halaman edit vendor baru dibuka');
    const linked = page.locator(`${rowSel}[data-id="${pendingId}"]`);
    ok(await linked.count() === 1, 'create: video yang diunggah tertaut ke vendor baru (baris muncul di halaman edit)', `id=${pendingId}`);
    ok((await linked.getAttribute('data-status')) === 'ready', 'create: video tertaut berstatus ready');
    ok(await posterLoaded(linked.locator('.kv-thumb img')), 'create: sampul video tertaut termuat di halaman edit');
    ok(/\/admin\/vendors\/\d+\/edit$/.test(page.url()), 'create: redirect ke edit vendor baru (id)', page.url());
}

console.log(errors.length ? 'console/page errors: ' + JSON.stringify(errors.slice(0, 8)) : 'ok   tanpa console error / pageerror');
if (errors.length) failures++;
await browser.close();
console.log(failures ? `\n${failures} FAIL` : '\nSEMUA OK');
process.exit(failures ? 1 : 0);
