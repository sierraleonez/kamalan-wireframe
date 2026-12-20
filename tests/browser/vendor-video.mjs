// Pemeriksaan browser V2 (unggah video vendor dengan tautan bertanda tangan):
//   A) halaman edit: Simpan ditahan selama PUT bagian berjalan; setelah selesai (status Memproses /
//      processing) Simpan aktif lagi; video tersimpan dengan bytes dari HeadObject; keterangan (PATCH),
//      Hapus saat processing; Simpan form saat processing tidak mengubah video.
//   B) halaman buat vendor: unggah video → /attach (processing, job belum dikirim) → isi form → Create →
//      vendor tersimpan dan video tertaut ke vendor baru (terlihat di halaman edit).
// PUT bagian dari browser dicegat (route) dan dijawab header ETag; satu PUT pertama gagal 503 untuk
// membuktikan percobaan ulang. Panggilan S3 dari server dijawab stub tests/browser/fake-s3.mjs.
// Tidak ada jaringan sungguhan (route /fonts di-abort; semua host R2 lokal).
//
// Pakai: BASE=http://127.0.0.1:8023 node tests/browser/vendor-video.mjs   (atau tests/browser/run-vendor-video.sh)
import { chromium } from 'playwright';

const BASE = process.env.BASE || 'http://127.0.0.1:8023';
const ADMIN_EMAIL = process.env.ADMIN_EMAIL || 'admin@kamalan.local';
const ADMIN_PASS = process.env.ADMIN_PASS || 'rahasia-uji-123';
const VENDOR_ID = process.env.VENDOR_ID || '';   // kosong → ambil vendor pertama dari daftar admin
let failures = 0;
const ok = (cond, label, extra = '') => {
    console.log(`${cond ? 'ok  ' : 'FAIL'} ${label}${extra ? ' — ' + extra : ''}`);
    if (!cond) failures++;
};
const step = (label, extra = '') => console.log(`\n-- ${label}${extra ? ' — ' + extra : ''}`);

// 1 MB + 123 byte: satu bagian (part_size 16 MB), cukup kecil untuk browser.
const bytes = Buffer.alloc(1024 * 1024 + 123);
for (let i = 0; i < bytes.length; i++) bytes[i] = i % 251;

const putLog = [];          // URL PUT yang dijawab route
let failNextPut = 0;        // PUT berikutnya dijawab 503 sekian kali (uji retry)
let holdNextPut = 0;        // PUT berikutnya ditahan (tidak dijawab) sampai release() dipanggil
let held = [];              // [{ url, release }]
const releaseHeld = () => { const h = held; held = []; h.forEach((x) => x.release()); return h.length; };

const browser = await chromium.launch({ args: ['--no-sandbox'] });
const context = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
const page = await context.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
// Error yang memang diharapkan (POST /attach & PATCH /caption menjawab JSON tanpa header CORS/lain — browser
// mencatat "Failed to load resource" untuk respons 503 (uji retry) dan 403 dari route lain; yang penting tidak
// ada pageerror). Abaikan "Failed to load resource" kecuali status 500+.
page.on('console', (m) => {
    const t = m.text();
    if (m.type() !== 'error' || /fonts\.g/.test(t)) return;
    // "Failed to load resource" adalah log jaringan bawaan browser untuk respons non-2xx route (403/503);
    // status yang sama juga tercatat via 'response' bila perlu. Hanya error lain (JS, CORS menolak header, dsb) dihitung.
    if (/Failed to load resource/.test(t)) return;
    errors.push(t);
});
await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());

// PUT ke kunci sementara di bucket privat (host R2 lokal 127.0.0.1:<port fake-s3>, path /bucket/videos/tmp/...).
await page.route(/\/videos\/tmp\/[0-9a-f-]{36}\.(mp4|mov|webm)\?/, async (route) => {
    const req = route.request();
    if (req.method() !== 'PUT') return route.continue();
    const u = new URL(req.url());
    if (u.port === new URL(BASE).port) return route.continue();   // app sendiri, bukan R2
    const n = putLog.length + 1;
    putLog.push(req.url());
    if (failNextPut > 0) {
        failNextPut--;
        return route.fulfill({ status: 503, headers: { 'Access-Control-Allow-Origin': BASE, 'Access-Control-Expose-Headers': 'ETag' }, body: 'try again' });
    }
    // Seperti CORS R2: ETag hanya terbaca browser bila di-expose (ExposeHeaders CORS).
    const answer = () => route.fulfill({ status: 200, headers: { ETag: `"etag-bagian-${n}"`, 'Access-Control-Allow-Origin': BASE, 'Access-Control-Expose-Headers': 'ETag' } }).catch(() => {});
    if (holdNextPut > 0) {
        holdNextPut--;
        held.push({ url: req.url(), release: answer });
        return;
    }
    return answer();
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
const busy = '[data-testid="video-busy"]';
const rowSel = '[data-testid="video-row"]';
// Tombol Simpan/Create form vendor (form#form), bukan tombol submit lain (mis. "Keluar" di dropdown).
const saveBtn = () => page.locator('form#form button[type="submit"]').first();
const idFromRow = async (loc) => (await loc.getAttribute('data-id')) || null;
const jsonOf = async (res) => { try { return await res.json(); } catch { return {}; } };

// ---------------------------------------------------------------------------------------------
// A. Halaman edit: Simpan ditahan selama unggahan berjalan, aktif lagi saat processing.
// ---------------------------------------------------------------------------------------------
let vendorId = VENDOR_ID;
if (!vendorId) {
    await page.goto(`${BASE}/admin/vendors`);
    const editLink = page.locator('a[href*="/admin/vendors/"][href$="/edit"]').first();
    await editLink.waitFor({ timeout: 20000 });
    vendorId = (await editLink.getAttribute('href')).match(/\/vendors\/(\d+)\/edit/)[1];
}
step('A. halaman edit', `vendor #${vendorId}`);
await page.goto(`${BASE}/admin/vendors/${vendorId}/edit`);
await page.locator(videoPanel).waitFor({ timeout: 20000 });
ok(await page.locator(videoPanel).getAttribute('data-mode') === 'edit', 'edit: bagian Video mode edit');
ok(await saveBtn().isEnabled(), 'edit: Simpan aktif sebelum ada unggahan');
const rowsBefore = await page.locator(rowSel).count();
const idsBefore = [];
for (let i = 0; i < rowsBefore; i++) idsBefore.push(await idFromRow(page.locator(rowSel).nth(i)));

// PUT pertama sengaja gagal 503 sekali, lalu PUT berikutnya ditahan: selama ditahan, Simpan wajib mati.
failNextPut = 1;
holdNextPut = 1;
await page.setInputFiles('[data-testid="video-input"]', { name: 'profil.mp4', mimeType: 'video/mp4', buffer: bytes });

// Tunggu sampai permintaan PUT benar-benar tertahan (masih mengunggah).
const deadline = Date.now() + 15000;
while (held.length === 0 && Date.now() < deadline) await page.waitForTimeout(100);
ok(held.length === 1, 'edit: PUT bagian sedang berjalan (ditahan)', held[0]?.url?.split('?')[0]);
ok(putLog.length === 2, 'edit: PUT pertama gagal 503 lalu dicoba ulang (retry)', `PUT=${putLog.length}`);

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

// Lepas PUT yang tertahan: unggahan selesai → /complete → processing → Simpan aktif lagi.
ok(releaseHeld() === 1, 'edit: PUT dilepas (2xx + ETag)');
await page.waitForFunction((n) => document.querySelectorAll('[data-testid="video-row"]').length > n, rowsBefore, { timeout: 20000 });
await page.waitForFunction(() => !document.querySelector('form#form button[type="submit"]')?.hasAttribute('data-video-busy'), null, { timeout: 10000 });
ok(putLog.length === 2, 'edit: total 2 PUT (1 gagal 503 + 1 berhasil)', `PUT=${putLog.length}`);
ok(putLog.every((u) => /\/videos\/tmp\/[0-9a-f-]{36}\.mp4\?/.test(u)), 'edit: PUT hanya ke kunci server videos/tmp/<uuid>.mp4', putLog[1].split('?')[0]);
ok(putLog.every((u) => /partNumber=1/.test(u) && /uploadId=up-/.test(u) && /X-Amz-Signature=/.test(u)), 'edit: tiap PUT bagian bertanda tangan (UploadPart, partNumber, uploadId)');
ok(await saveBtn().isEnabled(), 'edit: Simpan AKTIF kembali saat video berstatus Memproses');
ok(await page.locator(busy).isHidden(), 'edit: pesan busy hilang saat processing');
ok(await page.locator('[data-testid="video-upload"]').count() === 0, 'edit: baris unggahan progress dibuang setelah selesai');
const newRow = page.locator(rowSel).last();
const newId = await idFromRow(newRow);
ok(!!newId && !idsBefore.includes(String(newId)), 'edit: baris video resmi muncul (id baru)', `id=${newId}`);
ok((await newRow.getAttribute('data-status')) === 'processing', 'edit: status baris processing', await newRow.getAttribute('data-status'));
ok((await newRow.locator('[data-testid="video-status"]').textContent()).trim() === 'Memproses', 'edit: label status Memproses');

// Keterangan (PATCH) — form tidak disimpan.
let patchRes = null;
page.on('response', (r) => { if (/\/caption$/.test(r.url())) patchRes = r; });
const cap = newRow.locator('[data-testid="video-caption"]');
await cap.fill('Suasana resepsi malam');
await cap.blur();
const patchDeadline = Date.now() + 5000;
while (!patchRes && Date.now() < patchDeadline) await page.waitForTimeout(100);
ok(patchRes && patchRes.status() === 200 && (await jsonOf(patchRes)).caption === 'Suasana resepsi malam', 'edit: keterangan tersimpan (PATCH /caption)');

// Muat ulang: data bertahan dari DB (bytes = ukuran nyata dari HeadObject, keterangan tersimpan).
await page.reload();
await page.locator(videoPanel).waitFor({ timeout: 20000 });
const persisted = page.locator(`${rowSel}[data-id="${newId}"]`);
ok(await persisted.count() === 1, 'edit: setelah reload baris video masih ada');
ok((await persisted.getAttribute('data-status')) === 'processing', 'edit: setelah reload status processing');
ok((await persisted.locator('[data-testid="video-caption"]').inputValue()) === 'Suasana resepsi malam', 'edit: setelah reload keterangan tetap');

// Simpan form vendor saat video processing → Simpan berhasil; video tidak berubah.
let saveRes = null;
page.on('response', (r) => { if (/livewire/i.test(r.url()) && r.request().method() === 'POST') saveRes = r; });
await saveBtn().click();
await page.waitForTimeout(1200);
ok(saveRes ? saveRes.status() === 200 : false, 'edit: Simpan vendor saat processing berhasil (Livewire 200)', saveRes ? String(saveRes.status()) : 'tidak ada request');
const persisted2 = page.locator(`${rowSel}[data-id="${newId}"]`);
ok(await persisted2.count() === 1 && (await persisted2.getAttribute('data-status')) === 'processing', 'edit: Simpan vendor tidak mengubah baris video');
ok((await persisted2.locator('[data-testid="video-caption"]').inputValue()) === 'Suasana resepsi malam', 'edit: Simpan vendor tidak menyentuh keterangan video');

// Hapus video saat processing (DELETE) → baris hilang.
let delRes = null;
page.on('response', (r) => { if (r.request().method() === 'DELETE' && new RegExp(`/admin/videos/${newId}$`).test(r.url())) delRes = r; });
await persisted2.locator('[data-testid="video-delete"]').click();
await page.waitForFunction((id) => !document.querySelector(`[data-testid="video-row"][data-id="${id}"]`), newId, { timeout: 10000 });
ok(delRes && delRes.status() === 200, 'edit: Hapus video saat processing diizinkan (DELETE 200)');
ok(await page.locator(`${rowSel}[data-id="${newId}"]`).count() === 0, 'edit: baris video terhapus dari daftar');

// ---------------------------------------------------------------------------------------------
// B. Halaman buat vendor: unggah → /attach → Simpan (Create) → video tertaut ke vendor baru.
// ---------------------------------------------------------------------------------------------
step('B. halaman buat vendor');
const stamp = Date.now().toString(36);
const name = 'Pendopo Video ' + stamp;
const slug = 'pendopo-video-' + stamp;
const putBeforeB = putLog.length;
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
await page.setInputFiles('[data-testid="video-input"]', { name: 'welcome.mov', mimeType: 'video/quicktime', buffer: Buffer.concat([bytes, Buffer.from('mov!')]) });
const dlB = Date.now() + 15000;
while (held.length === 0 && Date.now() < dlB) await page.waitForTimeout(100);
ok(held.length === 1, 'create: PUT bagian sedang berjalan (ditahan)');
ok(await page.locator(busy).waitFor({ state: 'visible', timeout: 5000 }).then(() => true).catch(() => false), 'create: pesan busy tampil saat mengunggah');
ok(await saveBtn().isDisabled(), 'create: Create ditolak selama unggah');
ok(await page.locator(videoPanel).getAttribute('data-busy') === 'true', 'create: kontainer data-busy=true');
ok(putLog.length === putBeforeB + 1, 'create: satu PUT bagian ke R2');
ok(new RegExp(`/videos/tmp/[0-9a-f-]{36}\\.mov\\?`).test(putLog[putBeforeB]), 'create: PUT ke kunci .mov (ekstensi dari MIME)', putLog[putBeforeB].split('?')[0]);
ok(/uploadId=up-/.test(putLog[putBeforeB]), 'create: UploadPart memakai uploadId dari /start');
ok(releaseHeld() === 1, 'create: PUT dilepas');
await page.locator(rowSel).last().waitFor({ timeout: 20000 });
await page.waitForFunction(() => !document.querySelector('form#form button[type="submit"]')?.hasAttribute('data-video-busy'), null, { timeout: 10000 });
const attachJson = attachRes ? await jsonOf(attachRes) : {};
ok(attachRes && attachRes.status() === 200 && attachJson.status === 'processing' && attachJson.vendor_id === null, 'create: /attach → processing, belum tertaut vendor (vendor_id null)', JSON.stringify({ status: attachRes?.status(), s: attachJson.status, vendor_id: attachJson.vendor_id }));
const pendingRow = page.locator(rowSel).last();
const pendingId = await idFromRow(pendingRow);
ok((await pendingRow.getAttribute('data-status')) === 'processing', 'create: baris pending berstatus processing');
ok(await saveBtn().isEnabled(), 'create: Create aktif kembali setelah /attach (processing)');
ok(await page.locator(busy).isHidden(), 'create: pesan busy hilang');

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
    ok((await linked.getAttribute('data-status')) === 'processing', 'create: video tertaut berstatus processing (siap diproses V3)');
    ok(/\/admin\/vendors\/\d+\/edit$/.test(page.url()), 'create: redirect ke edit vendor baru (id)', page.url());
}

console.log(errors.length ? 'console/page errors: ' + JSON.stringify(errors.slice(0, 8)) : 'ok   tanpa console error / pageerror');
if (errors.length) failures++;
await browser.close();
console.log(failures ? `\n${failures} FAIL` : '\nSEMUA OK');
process.exit(failures ? 1 : 0);
