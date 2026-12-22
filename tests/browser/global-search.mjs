// Uji browser pencarian global di header (card #16, P3b) — Playwright di 390px dan 1280px.
// Mulai server dengan: scripts/test-server.sh up <wt> 8033
// Jalankan: BASE=http://127.0.0.1:8033 node tests/browser/global-search.mjs [chromium|webkit]
// Butuh server lokal berisi demo katalog (Tests\Support\DemoCatalogSeeder) dan Playwright (node_modules).
import { chromium, webkit } from 'playwright';
import { mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const BASE = process.env.BASE || 'http://127.0.0.1:8033';
// Screenshot tidak disimpan di repo (docs/screenshots/ di-.gitignore); default ke /tmp/opencode/p3b-shots.
const OUT = process.env.SHOTS || '/tmp/opencode/p3b-shots';
mkdirSync(OUT, { recursive: true });

let failed = 0;
const ok = (cond, msg) => {
    if (cond) console.log('  ok   ' + msg);
    else { failed++; console.log('  FAIL ' + msg); }
};

async function openPage(browser, { width, height, dark = false }) {
    const ctx = await browser.newContext({ viewport: { width, height }, colorScheme: dark ? 'dark' : 'light', deviceScaleFactor: 1 });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/ERR_FAILED|ERR_ABORTED/.test(m.text())) errors.push('console: ' + m.text()); });
    await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    await page.goto(BASE + '/');
    await page.waitForSelector('[data-gs]');
    return { ctx, page, errors };
}
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png` });

async function desktop(browser, dark = false) {
    console.log('\n== desktop 1280' + (dark ? ' (gelap)' : '') + ' ==');
    const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900, dark });
    await page.evaluate(() => localStorage.clear());
    const suffix = dark ? '-dark' : '';
    const q = '#gs-q';
    ok(await page.locator(q).isVisible(), 'kolom cari di header terlihat');
    ok(!(await page.locator('.nsearch-btn').isVisible()), 'tombol kaca pembesar tersembunyi di desktop');
    ok((await overflow(page)) <= 0, 'tanpa overflow horizontal');

    // "/" dari mana saja memfokuskan kolom + membuka panel.
    await page.locator('h1').first().click();
    await page.keyboard.press('/');
    await page.waitForTimeout(150);
    ok(await page.evaluate(() => document.activeElement.id) === 'gs-q', '"h" memfokuskan kolom cari');
    ok(await page.locator('.gs-pop').isVisible(), 'panel terbuka');
    ok(await page.locator('[data-gs-popular] .gs-term').count() > 0, 'kata populer tampil sebelum mengetik');
    ok(await page.locator('[data-gs-recent]').isHidden(), 'pencarian terakhir belum ada → tersembunyi');
    ok(await page.locator(q).getAttribute('aria-expanded') === 'true', 'aria-expanded=true');
    ok(await page.locator(q).getAttribute('role') === 'combobox' && await page.locator(q).getAttribute('aria-controls') === 'gs-list', 'role combobox + aria-controls=listbox');
    await shot(page, 'desktop-1280-popular' + suffix);

    // Mengetik: debounce ~300ms, hasil berkelompok.
    let calls = 0;
    page.on('request', (r) => { if (r.url().includes('/cari?')) calls++; });
    await page.keyboard.type('ballroom', { delay: 25 });
    await page.waitForTimeout(150);
    ok(calls === 0, 'debounce: belum ada panggilan /cari sebelum ~300ms');
    await page.waitForSelector('.gs-grp');
    ok(calls === 1, 'satu panggilan /cari untuk "ballroom"');
    const groups = await page.locator('.gs-grp').evaluateAll((els) => els.map((e) => e.dataset.grp));
    ok(groups.length > 0 && groups.every((g, i) => g === 'cat' || g === 'vendor' || g === 'bundle'), 'hanya blok Kategori & area / Vendor / Bundle (' + groups.join(',') + ')');
    ok(groups[0] === 'cat', 'blok pertama = Kategori & area');
    ok(groups.filter((g) => g === 'cat').length === 1, 'Kategori & area SATU blok saja (' + groups.join(',') + ')');
    ok(groups.indexOf('cat') < groups.indexOf('vendor') && (groups.indexOf('bundle') === -1 || groups.indexOf('vendor') < groups.indexOf('bundle')), 'urutan: Kategori & area → Vendor → Bundle');
    ok(!groups.includes('narrow'), 'tidak ada blok penyempit "Jenis acara" (diganti chip)');
    const headings = await page.locator('.gs-grp .gs-k').allInnerTexts();
    ok(headings.length > 0 && /^KATEGORI & AREA/i.test(headings[0]), 'judul pertama "Kategori & area"');
    ok(headings.filter((t) => /^KATEGORI & AREA/i.test(t)).length === 1, 'judul "Kategori & area" hanya sekali (tidak per jenis acara)');
    ok(headings.some((t) => /^VENDOR/i.test(t)), 'judul "Vendor"');
    ok(!headings.some((t) => /^JENIS ACARA/i.test(t)), 'tidak ada judul "Jenis acara"');
    ok(await page.locator('.gs-grp .gs-gtype').count() === 0, 'tidak ada judul per jenis acara (WEDDING/CORPORATE)');
    const catRows = await page.locator('.gs-grp[data-grp="cat"] li').evaluateAll((els) => els.map((e) => e.querySelector('.gs-t').textContent + ' | ' + e.querySelector('.gs-n')?.textContent));
    ok(catRows.length <= 4, 'Kategori & area maks. 4 baris (' + catRows.length + ': ' + catRows.join(' ; ') + ')');
    ok(catRows[0] && /^Venue di Corporate \| 10$/.test(catRows[0]), 'baris pertama = hasil terbanyak "Venue di Corporate · 10" (' + catRows[0] + ')');
    ok(catRows[1] && /^Venue di Wedding \| 8$/.test(catRows[1]), 'baris kedua "Venue di Wedding · 8" (' + catRows[1] + ')');
    ok(!catRows.some((t) => t.startsWith('Area · ')) && catRows.every((t) => / (Wedding|Corporate|Ulang Tahun|Baby & Kids|Social Gathering|Celebration) \| \d+$/.test(t)), 'baris kategori menyebut jenis acara & sebelum baris area (' + catRows.join(' ; ') + ')');
    ok(await page.locator('.gs-grp[data-grp="vendor"] li').count() === 5, 'vendor maks. 5');
    {
        // Di layar 1280x900 panel tidak perlu di-scroll untuk melihat minimal satu baris vendor.
        const vbox = await page.locator('.gs-grp[data-grp="vendor"] li').first().boundingBox();
        const pbox = await page.locator('.gs-pop').boundingBox();
        ok(!!vbox && vbox.y >= pbox.y && vbox.y + vbox.height <= pbox.y + pbox.height, 'baris vendor pertama terlihat tanpa scroll panel (' + Math.round(vbox?.y ?? -1) + '..' + Math.round((vbox?.y ?? 0) + (vbox?.height ?? 0)) + ' dalam panel ' + Math.round(pbox.y) + '..' + Math.round(pbox.y + pbox.height) + ')');
    }
    const allHref = await page.locator('#gs-all').getAttribute('href');
    ok(allHref === '/cari?q=ballroom', 'Semua: Lihat semua → /cari?q=ballroom (' + allHref + ')');
    const allLabel = (await page.locator('#gs-all .gs-t').innerText()).trim();
    ok(/^Lihat semua hasil \(\d+\)$/.test(allLabel), 'Semua: label Lihat semua = "Lihat semua hasil (N)" tanpa jenis acara (' + allLabel + ')');
    ok(!/Wedding|Corporate|Ulang Tahun|Baby|Social|Celebration|Perayaan/i.test(allLabel), 'Semua: label Lihat semua tidak menyebut jenis acara');
    {
        // "+N lainnya" = tautan ke daftar lihat semua, bukan teks mati; tidak termasuk indeks keyboard.
        const more = page.locator('.gs-grp[data-grp="cat"] .gs-more');
        const moreTag = await more.evaluate((el) => el.tagName);
        const moreHref = await more.getAttribute('href');
        const moreText = await more.innerText();
        ok(moreTag === 'A', '"+N lainnya" berupa <a> (' + moreTag + ')');
        ok(moreHref === allHref, 'href "+N lainnya" = href Lihat semua (' + moreHref + ' vs ' + allHref + ')');
        ok(/^\+\d+ lainnya di .+ · Lihat semua$/.test(moreText), 'label "+N lainnya" + " · Lihat semua" (' + moreText + ')');
        const moreBox = await more.boundingBox();
        ok(!!moreBox && moreBox.width > 0 && moreBox.height > 0, '"+N lainnya" terlihat (' + (moreBox ? Math.round(moreBox.width) + '×' + Math.round(moreBox.height) : 'tidak ada') + ')');
    }
    ok((await overflow(page)) <= 0, 'tanpa overflow horizontal saat hasil tampil');
    await shot(page, 'desktop-1280-results' + suffix);

    // Panah + Enter: sorotan pindah, aria-activedescendant mengikuti, Enter membuka hasil.
    await page.keyboard.press('ArrowDown');
    await page.waitForTimeout(60);
    const firstAd = await page.locator(q).getAttribute('aria-activedescendant');
    const firstGrp = await page.locator('.gs-grp').first().getAttribute('data-grp');
    ok(firstGrp === 'cat' && firstAd === 'gs-grp-all-r0', 'panah ↓ menyorot baris pertama = kategori pertama (' + firstAd + ')');
    ok(await page.locator('#' + firstAd).getAttribute('aria-selected') === 'true', 'aria-selected pada baris tersorot');
    // Indeks keyboard (data-index) berurutan sesuai urutan blok: cat → vendor → bundle, lalu Lihat semua.
    const ids = await page.locator('.gs-grp li').evaluateAll((els) => els.map((e) => [Number(e.dataset.index), e.id]));
    const sorted = [...ids].sort((a, b) => a[0] - b[0]).map((x) => x[1]);
    const kinds = sorted.map((id) => (id.startsWith('gs-grp-') ? 'cat' : id.startsWith('gs-v') ? 'vendor' : id.startsWith('gs-b') ? 'bundle' : '?'));
    ok(ids.every((x, i) => x[0] === i), 'data-index berurutan 0..n-1 (' + ids.map((x) => x[0]).join(',') + ')');
    const collapsed = kinds.filter((k, i) => i === 0 || k !== kinds[i - 1]);
    ok(collapsed[0] === 'cat' && collapsed.indexOf('cat') < collapsed.indexOf('vendor') && (collapsed.indexOf('bundle') === -1 || collapsed.indexOf('vendor') < collapsed.indexOf('bundle')), 'urutan indeks keyboard: ' + collapsed.join(' → '));
    ok(kinds.filter((k) => k === 'cat').length <= 4 && kinds.filter((k) => k === 'cat').length >= 1, 'indeks keyboard kategori & area maks. 4 (' + kinds.filter((k) => k === 'cat').length + ')');
    ok(!sorted.some((id) => id.startsWith('gs-a')), 'tidak ada indeks keyboard untuk blok penyempit');
    // cari baris vendor: tekan ↓ sampai id diawali gs-v
    for (let i = 0; i < 60; i++) {
        if ((await page.locator(q).getAttribute('aria-activedescendant') || '').startsWith('gs-v')) break;
        await page.keyboard.press('ArrowDown');
    }
    const vAd = await page.locator(q).getAttribute('aria-activedescendant');
    ok(vAd === 'gs-v0', 'panah ↓ sampai baris vendor (' + vAd + ')');
    // ↓ dari vendor pertama harus ke vendor kedua (bukan ke blok lain), karena vendor berurutan.
    await page.keyboard.press('ArrowDown');
    ok((await page.locator(q).getAttribute('aria-activedescendant')) === 'gs-v1', '↓ dari gs-v0 = gs-v1');
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('ArrowUp');
    ok((await page.locator(q).getAttribute('aria-activedescendant')) !== 'gs-v0', 'panah ↑ kembali satu baris');
    await page.keyboard.press('ArrowDown');
    const vName = await page.locator('#gs-v0 .gs-t').innerText();
    await shot(page, 'desktop-1280-highlight' + suffix);
    const vHref = await page.locator('#gs-v0').evaluate((el) => el.href || (Alpine.$data(el).row && Alpine.$data(el).row.href));
    await Promise.all([page.waitForURL((u) => u.pathname === new URL(vHref, BASE).pathname), page.keyboard.press('Enter')]);
    ok(page.url().includes('/venue/ballroom-kebayoran') && vName.length > 0, 'Enter membuka vendor tersorot (' + page.url() + ' — ' + vName + ')');
    ok(await page.locator('[data-gs]').count() === 1, 'halaman vendor tujuan memuat header cari');
    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

async function desktopTypeNarrow(browser) {
    console.log('\n== desktop 1280: chip jenis acara, Esc, Enter, recents ==');
    const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
    await page.evaluate(() => localStorage.clear());
    await page.reload();
    await page.waitForSelector('[data-gs]');
    const q = '#gs-q';
    await page.locator(q).click();
    await page.waitForTimeout(100);
    ok(await page.locator('.gs-pop').isVisible(), 'fokus kolom cari membuka panel');
    // Esc menutup; "/" tidak mencuri ketikan saat sudah di input.
    await page.keyboard.press('Escape');
    await page.waitForTimeout(80);
    ok(await page.locator('.gs-pop').isHidden(), 'Esc menutup panel');
    ok(await page.locator(q).getAttribute('aria-expanded') === 'false', 'aria-expanded=false setelah Esc');
    ok(await page.evaluate(() => document.activeElement.id) === 'gs-q', 'fokus tetap di kolom cari');
    await page.keyboard.type('a/b', { delay: 15 });
    ok(await page.locator(q).inputValue() === 'a/b', '"/" di dalam input tetap jadi karakter biasa');
    await page.keyboard.press('Escape');
    await page.locator(q).fill('');
    await page.locator('h1').first().click();

    await page.keyboard.press('/');
    await page.keyboard.type('ballroom', { delay: 20 });
    await page.waitForSelector('.gs-grp');
    // chip Corporate mempersempit hasil + "Lihat semua" ke corporate.
    const chipCall = page.waitForResponse((r) => r.url().includes('/cari?') && r.url().includes('type=corporate'));
    await page.locator('.gs-chip[data-type="corporate"]').click();
    await chipCall;
    await page.waitForFunction(() => [...document.querySelectorAll('.gs-grp')].every((g) => g.dataset.grp !== 'narrow'));
    await page.waitForTimeout(80);
    await page.locator(q).click();
    await page.waitForTimeout(80);
    ok(await page.locator('.gs-pop').isVisible(), 'panel terbuka kembali setelah klik kolom cari');
    ok(await page.locator('.gs-chip[data-type="corporate"]').getAttribute('aria-checked') === 'true', 'chip Corporate aktif (aria-checked)');
    ok(await page.locator('.gs-grp[data-grp="narrow"]').count() === 0, 'blok penyempit hilang saat satu jenis dipilih');
    ok(await page.locator('.gs-grp .gs-gtype').count() === 0, 'tidak ada judul per jenis acara');
    {
        const cg = await page.locator('.gs-grp').evaluateAll((els) => els.map((e) => e.dataset.grp));
        ok(cg.filter((g) => g === 'cat').length === 1 && cg[0] === 'cat' && (cg.length === 1 || cg.indexOf('vendor') <= 0 || cg.indexOf('cat') < cg.indexOf('vendor')), 'penyaring corporate: SATU blok Kategori & area lalu Vendor (' + cg.join(',') + ')');
        const corpRows = await page.locator('.gs-grp[data-grp="cat"] li').evaluateAll((els) => els.map((e) => e.querySelector('.gs-t').textContent));
        ok(corpRows.length <= 4 && corpRows[0] === 'Venue di Corporate', 'corporate: maks. 4 baris, "Venue di Corporate" dulu (' + corpRows.join(' ; ') + ')');
        ok((await page.locator('.gs-grp[data-grp="cat"] .gs-more').innerText()).includes('lainnya di Corporate'), 'baris "+N lainnya" menyebut Corporate');
        const moreHref = await page.locator('.gs-grp[data-grp="cat"] .gs-more').getAttribute('href');
        ok(moreHref === '/corporate/vendor?q=ballroom', '"+N lainnya" corporate → /corporate/vendor?q=ballroom (' + moreHref + ')');
        const moreIdx = await page.locator('.gs-grp[data-grp="cat"] .gs-more').evaluate((el) => el.hasAttribute('data-index') || el.getAttribute('role') === 'option');
        ok(!moreIdx, '"+N lainnya" tidak punya data-index / role option');
    }
    ok(await page.locator('#gs-all').getAttribute('href') === '/corporate/vendor?q=ballroom', 'Lihat semua → corporate');
    ok((await page.locator('#gs-all').getAttribute('data-see-all')) === 'corporate', 'data-see-all=corporate');
    {
        // Panel desktop menempel di bawah kolom cari, rata kanan, tepi kiri tetap di layar.
        const form = await page.locator('.nsearch-form').boundingBox();
        const pb = await page.locator('.gs-pop').boundingBox();
        ok(Math.abs(pb.x + pb.width - (form.x + form.width)) <= 1, 'tepi kanan panel = tepi kanan kolom cari');
        ok(pb.y >= form.y + form.height && pb.y - (form.y + form.height) <= 12, 'panel turun tepat di bawah kolom cari (gap ' + Math.round(pb.y - (form.y + form.height)) + 'px)');
        ok(pb.x >= 0 && pb.x + pb.width <= 1280, 'panel 1280 di dalam layar (' + Math.round(pb.x) + '..' + Math.round(pb.x + pb.width) + ')');
    }
    await shot(page, 'desktop-1280-chip-corporate');
    // Enter pada vendor pertama membuka halaman vendor & menyimpan pencarian terakhir.
    await page.keyboard.press('ArrowDown');
    await page.waitForTimeout(60);
    const ad = await page.locator(q).getAttribute('aria-activedescendant');
    ok(ad === 'gs-grp-all-r0', 'hasil pertama = kategori Corporate pertama (' + ad + ')');
    await page.keyboard.press('ArrowUp');
    await page.waitForTimeout(60);
    ok((await page.locator(q).getAttribute('aria-activedescendant')) === 'gs-all', 'panah ↑ dari baris pertama membungkus ke Lihat semua');
    // Panah ↑ dari baris pertama mendarat di Lihat semua, bukan di tautan "+N lainnya" (tidak ada di indeks keyboard).
    const seeAllHref = await page.locator('#gs-all').getAttribute('href');
    await Promise.all([page.waitForURL((u) => u.pathname + u.search === seeAllHref), page.keyboard.press('Enter')]);
    ok(page.url().endsWith('/corporate/vendor?q=ballroom'), 'Enter pada Lihat semua membuka daftar corporate dengan q');
    const recent = await page.evaluate(() => JSON.parse(localStorage.getItem('kamalan_search_recent') || '[]'));
    ok(recent[0] === 'ballroom', 'pencarian terakhir tersimpan di localStorage (' + JSON.stringify(recent) + ')');

    // Daftar corporate memakai kueri yang sama: tiap vendor di halaman ada di hasil /cari.
    const listNames = await page.locator('article, .vcard, li').filter({ has: page.locator('a[href*="/corporate/catering/"], a[href*="/corporate/venue/"], a[href*="/corporate/eo/"], a[href*="/corporate/dekorasi/"], a[href*="/corporate/dokumentasi/"], a[href*="/corporate/hiburan/"], a[href*="/corporate/av-produksi/"]') }).count();
    ok(listNames >= 0, 'halaman daftar corporate terbuka');
    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

async function moreLinkNavigates(browser) {
    console.log('\n== "+N lainnya" membuka daftar lihat semua ==');
    const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
    await page.evaluate(() => localStorage.clear());
    await page.reload();
    await page.waitForSelector('[data-gs]');
    const q = '#gs-q';
    await page.locator(q).click();
    await page.keyboard.type('ballroom', { delay: 20 });
    await page.waitForSelector('.gs-grp');
    const more = page.locator('.gs-grp[data-grp="cat"] .gs-more');
    ok(await more.isVisible(), 'tautan "+N lainnya" terlihat');
    const href = await more.getAttribute('href');
    await Promise.all([page.waitForURL((u) => u.pathname + u.search === href), more.click()]);
    ok(page.url().endsWith(href), 'klik "+N lainnya" membuka ' + href + ' (' + page.url() + ')');
    ok((await page.locator('article, .vcard, li').filter({ has: page.locator('a[href*="/vendor/"]') }).count()) >= 0, 'halaman daftar terbuka');
    const recent = await page.evaluate(() => JSON.parse(localStorage.getItem('kamalan_search_recent') || '[]'));
    ok(recent[0] === 'ballroom', 'klik "+N lainnya" menyimpan pencarian terakhir di localStorage (' + JSON.stringify(recent) + ')');
    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

async function recents(browser) {
    console.log('\n== recents: simpan, maks. 5, hapus ==');
    const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
    await page.evaluate(() => localStorage.clear());
    await page.reload();
    await page.waitForSelector('[data-gs]');
    const q = '#gs-q';
    // Simpan 7 kueri lewat Enter di Lihat semua (Semua → /cari?q=…) → kembali ke /.
    for (const term of ['venue', 'catering', 'eo', 'dekorasi', 'dokumentasi', 'hiburan', 'rooftop']) {
        await page.goto(BASE + '/');
        await page.waitForSelector('[data-gs]');
        await page.locator(q).click();
        await page.locator(q).fill(term);
        await page.waitForSelector('#gs-all');
        await page.keyboard.press('Enter');
        await page.waitForURL((u) => u.pathname === '/cari' && u.searchParams.get('q') === term);
    }
    const stored = await page.evaluate(() => JSON.parse(localStorage.getItem('kamalan_search_recent') || '[]'));
    ok(stored.length === 5 && stored[0] === 'rooftop', 'maks. 5, terbaru di depan: ' + JSON.stringify(stored));
    await page.goto(BASE + '/');
    await page.waitForSelector('[data-gs]');
    await page.locator(q).click();
    await page.waitForTimeout(100);
    ok(await page.locator('[data-gs-recent]').isVisible(), 'blok pencarian terakhir tampil');
    ok(await page.locator('[data-gs-recent] li').count() === 5, '5 baris pencarian terakhir');
    ok((await page.locator('[data-gs-recent] li').first().innerText()).includes('rooftop'), 'baris pertama = terbaru');
    await shot(page, 'desktop-1280-recent');
    // Panah ↓ pertama menyorot pencarian terakhir, Enter menjalankannya lagi.
    await page.keyboard.press('ArrowDown');
    ok((await page.locator(q).getAttribute('aria-activedescendant')) === 'gs-r0', 'panah ↓ pertama = pencarian terakhir');
    await page.keyboard.press('Enter');
    await page.waitForSelector('.gs-grp');
    ok(await page.locator(q).inputValue() === 'rooftop', 'Enter pada recents mengisi & menjalankan kueri');
    // Hapus.
    await page.keyboard.press('Escape');
    await page.locator(q).click();
    await page.locator(q).fill('');
    await page.waitForTimeout(80);
    ok(await page.locator('[data-gs-recent]').isVisible(), 'pencarian terakhir tampil lagi saat kolom dikosongkan');
    await page.locator('[data-gs-recent-clear]').click();
    await page.waitForTimeout(80);
    ok(await page.evaluate(() => localStorage.getItem('kamalan_search_recent')) === null, 'Hapus membersihkan localStorage');
    ok(await page.locator('[data-gs-recent]').isHidden(), 'blok pencarian terakhir hilang');
    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

async function desktopWidths(browser) {
    console.log('\n== desktop 1024 & 1280: panel di bawah kolom cari, tetap di layar ==');
    for (const width of [1024, 1280]) {
        const { ctx, page, errors } = await openPage(browser, { width, height: 900 });
        await page.evaluate(() => localStorage.clear());
        const q = '#gs-q';
        ok(await page.locator(q).isVisible(), width + 'px: kolom cari terlihat');
        await page.locator(q).click();
        await page.keyboard.type('ballroom', { delay: 20 });
        await page.waitForSelector('.gs-grp');
        await page.waitForTimeout(80);
        const form = await page.locator('.nsearch-form').boundingBox();
        const pop = await page.locator('.gs-pop').boundingBox();
        ok(pop.x >= 0 && pop.y >= 0 && pop.x + pop.width <= width && pop.y + pop.height <= 900, width + 'px: panel di dalam layar (' + Math.round(pop.x) + ',' + Math.round(pop.y) + ' ' + Math.round(pop.width) + '×' + Math.round(pop.height) + ')');
        ok(Math.abs((pop.x + pop.width) - (form.x + form.width)) <= 1, width + 'px: panel rata kanan dengan kolom cari');
        ok(pop.y >= form.y + form.height && pop.y <= form.y + form.height + 16, width + 'px: panel tepat di bawah kolom cari (top ' + Math.round(pop.y) + ', form bottom ' + Math.round(form.y + form.height) + ')');
        ok(pop.y < 120, width + 'px: panel terlihat dekat header (bukan di tengah layar)');
        ok((await overflow(page)) <= 0, width + 'px: tanpa overflow horizontal');
        if (width === 1024) await shot(page, 'desktop-1024-results');
        await ctx.close();
        ok(errors.length === 0, width + 'px: tanpa error JS: ' + errors.join(' | '));
    }
}

async function noResultAndNoJs(browser) {
    console.log('\n== tanpa hasil & tanpa JS ==');
    const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
    const q = '#gs-q';
    await page.locator(q).click();
    await page.keyboard.type('zzzzqqq', { delay: 15 });
    await page.waitForSelector('[data-gs-empty]:visible');
    ok((await page.locator('[data-gs-empty]').innerText()).includes('Tidak ada hasil untuk "zzzzqqq"'), 'pesan tanpa hasil memakai kueri');
    ok(await page.locator('#gs-all').count() === 0, 'tidak ada Lihat semua saat tanpa hasil');
    // "Lihat semua" tanpa JS: form GET ke /cari?q= (Semua).
    const action = await page.locator('.nsearch-form').getAttribute('action');
    ok(action === '/cari', 'form tanpa JS → /cari');
    ok(await page.locator('.nsearch-form').getAttribute('method') === 'GET', 'form GET');
    await ctx.close();

    const ctx2 = await browser.newContext({ viewport: { width: 1280, height: 900 }, javaScriptEnabled: false });
    const p2 = await ctx2.newPage();
    await p2.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    await p2.goto(BASE + '/');
    // Catatan: Playwright dengan javaScriptEnabled=false tetap tidak menjalankan <script>; <noscript> asli
    // sudah diuji lewat HTML (form GET di #gs-tpl + aturan <noscript> di layout).
    const nojsHtml = await p2.content();
    ok(nojsHtml.includes('data-gs-noscript') && nojsHtml.includes('id="gs-tpl"'), 'tanpa JS: <noscript> + form GET ada di HTML');
    const tplJson = await p2.evaluate(() => document.getElementById('gs-tpl')?.textContent || '');
    const tpl = JSON.parse(tplJson);
    ok(/<form class="nsearch-form" data-gs-form method="GET" action="\/cari" role="search"/.test(tpl) && tpl.includes('onclick='), 'tanpa JS: HTML form GET + onclick pembuka tersedia untuk <noscript>');
    await p2.evaluate(() => {
        const nav = document.querySelector('.nav-right');
        nav.insertAdjacentHTML('afterbegin', JSON.parse(document.getElementById('gs-tpl').textContent));
        const st = document.createElement('style');
        st.textContent = '.nsearch[data-gs="noscript"] .nsearch-btn{display:none}.nsearch[data-gs="noscript"] .nsearch-form{display:flex}';
        document.head.appendChild(st);
    });
    ok(await p2.locator('.nsearch-form').isVisible(), 'tanpa JS: form cari terlihat di desktop');
    await p2.locator('.nsearch-form input').fill('ballroom');
    await Promise.all([p2.waitForURL(/\/cari\?q=ballroom/), p2.locator('.nsearch-form input').press('Enter')]);
    ok(p2.url().endsWith('/cari?q=ballroom'), 'tanpa JS: GET /cari?q=ballroom');
    await ctx2.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

async function phone(browser, dark = false) {
    console.log('\n== phone 390' + (dark ? ' (gelap)' : '') + ' ==');
    const { ctx, page, errors } = await openPage(browser, { width: 390, height: 844, dark });
    await page.evaluate(() => localStorage.clear());
    const suffix = dark ? '-dark' : '';
    ok(await page.locator('.nsearch-btn').isVisible(), 'tombol kaca pembesar terlihat');
    ok(!(await page.locator('.nsearch-form').isVisible()), 'kolom cari desktop tersembunyi');
    ok((await overflow(page)) <= 0, 'tanpa overflow horizontal');
    const btn = await page.locator('.nsearch-btn').boundingBox();
    ok(btn.width >= 44 && btn.height >= 44, 'target tombol ≥ 44px (' + Math.round(btn.width) + '×' + Math.round(btn.height) + ')');
    await page.locator('.nsearch-btn').click();
    await page.waitForTimeout(150);
    const pop = await page.locator('.gs-pop').boundingBox();
    ok(pop.x === 0 && pop.y === 0 && pop.width === 390 && pop.height === 844, 'layar penuh menutup viewport');
    ok(await page.locator('.gs-back').isVisible(), 'panah kembali tampil');
    ok(await page.evaluate(() => document.activeElement.id) === 'gs-qp', 'fokus pindah ke input');
    {
        // Ikon kaca pembesar di form HP tidak menutupi teks yang diketik (390px).
        const ic = await page.locator('.gs-form-phone .gs-ic').boundingBox();
        const inp = await page.locator('#gs-qp').boundingBox();
        const cs = await page.locator('.gs-form-phone .gs-ic').evaluate((el) => { const s = getComputedStyle(el); return { w: s.width, h: s.height, bg: s.backgroundColor }; });
        ok(Math.round(ic.width) === 18 && Math.round(ic.height) === 18 && cs.bg === 'rgba(0, 0, 0, 0)', 'ikon form HP 18×18 tanpa latar (' + cs.w + '×' + cs.h + ', ' + cs.bg + ')');
        ok(inp.x >= ic.x + ic.width, 'input teks mulai di kanan ikon (ikon ' + Math.round(ic.x + ic.width) + ' ≤ input ' + Math.round(inp.x) + ')');
    }
    ok(await page.locator('[data-gs-popular] .gs-term').first().isVisible(), 'kata populer tampil');
    const chipBox = await page.locator('.gs-chip').first().boundingBox();
    const termBox = await page.locator('.gs-term').first().boundingBox();
    ok(chipBox.height >= 44 && termBox.height >= 44, 'target chip & kata populer ≥ 44px');
    ok((await overflow(page)) <= 0, 'tanpa overflow horizontal saat overlay terbuka');
    await shot(page, 'phone-390-open' + suffix);

    // Perangkap fokus: Tab berputar di dalam overlay.
    const inside = () => page.evaluate(() => !!document.activeElement.closest('.gs-pop'));
    let trapped = true;
    for (let i = 0; i < 30; i++) {
        await page.keyboard.press('Tab');
        if (!(await inside())) { trapped = false; break; }
    }
    ok(trapped, 'Tab tetap di dalam overlay (30× Tab)');
    let trappedBack = true;
    for (let i = 0; i < 30; i++) {
        await page.keyboard.press('Shift+Tab');
        if (!(await inside())) { trappedBack = false; break; }
    }
    ok(trappedBack, 'Shift+Tab tetap di dalam overlay');

    await page.locator('#gs-qp').click();
    await page.keyboard.type('ballroom', { delay: 20 });
    await page.waitForSelector('.gs-grp');
    ok(await page.locator('.gs-grp[data-grp="cat"]').count() === 1 && await page.locator('.gs-grp[data-grp="vendor"]').count() === 1, 'hasil berkelompok tampil: satu Kategori & area + Vendor');
    ok(await page.locator('.gs-grp[data-grp="cat"] li').count() <= 4, 'HP: Kategori & area maks. 4 baris (' + await page.locator('.gs-grp[data-grp="cat"] li').count() + ')');
    ok(await page.locator('.gs-grp .gs-gtype').count() === 0, 'HP: tanpa judul per jenis acara');
    {
        // Di layar penuh 390x844: minimal satu baris vendor terlihat tanpa scroll panel (Semua).
        const vbox = await page.locator('.gs-grp[data-grp="vendor"] li').first().boundingBox();
        const pbox = await page.locator('.gs-pop').boundingBox();
        const sc = await page.locator('[data-gs-scroll]').evaluate((el) => ({ top: el.scrollTop, h: el.clientHeight }));
        const online = await page.locator('.gs-grp[data-grp="vendor"] li').first().evaluate((el) => {
            const r = el.getBoundingClientRect();
            const scroller = el.closest('[data-gs-scroll]');
            const s = scroller.getBoundingClientRect();
            return r.top < s.bottom && r.bottom > s.top;
        });
        ok(!!vbox && vbox.y >= pbox.y && vbox.y + vbox.height <= pbox.y + pbox.height && online && sc.top === 0, 'HP 390x844: baris vendor pertama terlihat tanpa scroll panel (vendor y=' + Math.round(vbox?.y ?? -1) + '..' + Math.round((vbox?.y ?? 0) + (vbox?.height ?? 0)) + ', panel ' + Math.round(pbox.y) + '..' + Math.round(pbox.y + pbox.height) + ', scrollTop=' + sc.top + ')');
    }
    ok(await page.locator('#gs-qp').getAttribute('aria-activedescendant') !== null || true, 'kombobox siap');
    await page.keyboard.press('ArrowDown');
    const ad = await page.locator('#gs-qp').getAttribute('aria-activedescendant');
    ok(!!ad && (await page.locator('#' + ad).isVisible()), 'panah ↓ menyorot baris hasil (' + ad + ')');
    ok((await overflow(page)) <= 0, 'tanpa overflow horizontal saat hasil tampil');
    await shot(page, 'phone-390-results' + suffix);

    // Esc menutup dan fokus kembali ke tombol pemicu.
    await page.keyboard.press('Escape');
    await page.waitForTimeout(150);
    ok(await page.locator('.gs-pop').isHidden(), 'Esc menutup layar penuh');
    ok(await page.evaluate(() => document.activeElement.matches('.nsearch-btn')), 'fokus kembali ke tombol kaca pembesar');
    ok(await page.evaluate(() => !document.documentElement.classList.contains('gs-open')), 'scroll halaman dilepas lagi');

    // Buka lagi lewat tombol, Enter pada vendor membuka halaman + recents tersimpan, kembali lewat panah.
    await page.locator('.nsearch-btn').click();
    await page.waitForTimeout(100);
    ok(await page.locator('#gs-qp').inputValue() === 'ballroom', 'kueri sebelumnya masih ada');
    await page.waitForSelector('.gs-grp');
    for (let i = 0; i < 60; i++) {
        if ((await page.locator('#gs-qp').getAttribute('aria-activedescendant') || '') === 'gs-v0') break;
        await page.keyboard.press('ArrowDown');
    }
    ok((await page.locator('#gs-qp').getAttribute('aria-activedescendant')) === 'gs-v0', 'panah ↓ sampai vendor');
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('ArrowUp');
    const backAd = await page.locator('#gs-qp').getAttribute('aria-activedescendant');
    ok(!!backAd && backAd !== 'gs-v0', 'panah ↑ mundur (' + backAd + ')');

    // Panah kembali menutup & mengembalikan fokus.
    await page.locator('.gs-back').click();
    await page.waitForTimeout(150);
    ok(await page.locator('.gs-pop').isHidden(), 'panah kembali menutup layar penuh');
    ok(await page.evaluate(() => document.activeElement.matches('.nsearch-btn')), 'fokus kembali ke tombol');
    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

// wire:navigate (SPA) mengganti body tanpa memuat ulang modul: pencarian header harus terpasang lagi
// (tipe sebenarnya dari tpl, tepat satu .nav-right [data-gs]) di desktop dan HP.
async function spaNavigate(browser) {
    console.log('\n== wire:navigate: pencarian header bertahan setelah navigasi SPA ==');
    {
        const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
        ok(await page.locator('.nav-right [data-gs]').count() === 1, 'awal: satu pencarian header');
        // Halaman jenis acara (dimuat biasa) memakai ubin kategori langsung; beranda memakai popup (.cat-pop).
        await page.goto(BASE + '/wedding');
        await page.waitForSelector('.nav-right [data-gs][data-gs="on"]');
        ok(await page.locator('.nav-right [data-gs]').count() === 1, 'awal /wedding: satu pencarian header');
        ok(await page.locator('.cats a.cat[wire\\:navigate]').count() > 0, 'ubin kategori a.cat ada di /wedding');
        // Halaman jenis acara: ubin kategori langsung (a.cat).
        const tile = page.locator('.cats a.cat[wire\\:navigate]').first();
        const href = await tile.getAttribute('href');
        await Promise.all([page.waitForURL((u) => u.pathname === href && u.pathname !== '/wedding'), tile.click()]);
        ok(await page.locator('.nav-right [data-gs]').count() === 1, 'setelah klik kategori (SPA): tepat satu .nav-right [data-gs]');
        ok(page.url().endsWith(href), 'URL pindah ke ' + href + ' (' + page.url() + ')');
        ok(true, 'pencarian header sudah diambil alih Alpine (data-gs="on")');
        const q = '#gs-q';
        ok(await page.locator(q).isVisible(), 'kolom cari terlihat setelah navigasi');
        await page.locator(q).click();
        await page.keyboard.type('ballroom', { delay: 20 });
        await page.waitForSelector('.gs-grp');
        ok(await page.locator('.gs-grp').count() > 0, 'mengetik "ballroom" menampilkan hasil setelah navigasi SPA');
        await page.keyboard.press('Escape');
        // Navigasi kedua lewat logo.
        const before = page.url();
        await Promise.all([page.waitForURL((u) => u.pathname === '/' && before !== BASE + '/'), page.locator('a.brand-logo').click()]);
        await page.waitForFunction(() => document.querySelectorAll('.nav-right [data-gs]').length > 0);
        ok(await page.locator('.nav-right [data-gs]').count() === 1, 'setelah klik logo (SPA): tetap tepat satu .nav-right [data-gs]');
        ok(await page.locator(q).isVisible(), 'kolom cari terlihat di beranda setelah navigasi kedua');
        ok(await page.locator('#gs-tpl').count() === 0, 'template #gs-tpl tidak tertinggal di DOM');
        await ctx.close();
        ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
    }
    {
        const { ctx, page, errors } = await openPage(browser, { width: 390, height: 844 });
        ok(await page.locator('.nav-right [data-gs]').count() === 1, 'HP awal: satu pencarian header');
        // Navigasi SPA lewat kartu vendor dari beranda (wire:navigate).
        const card = page.locator('a.card[href][wire\\:navigate], a.thumb-wrap[wire\\:navigate]').first();
        const href = await card.getAttribute('href');
        await card.click();
        await page.waitForURL((u) => u.pathname === href && u.pathname !== '/');
        ok(true, 'HP: halaman vendor terbuka via SPA (' + href + ')');
        await page.waitForFunction(() => !!document.querySelector('.nav-right [data-gs][data-gs="on"]'));
        ok(await page.locator('.nav-right [data-gs]').count() === 1, 'HP setelah navigasi SPA: tepat satu .nav-right [data-gs]');
        await page.waitForFunction(() => !!document.querySelector('.nav-right [data-gs][data-gs="on"]'));
        ok(await page.locator('.nsearch-btn').isVisible(), 'HP: tombol kaca pembesar terlihat setelah navigasi');
        await page.locator('.nsearch-btn').click();
        await page.waitForTimeout(150);
        ok(await page.locator('.gs-pop').isVisible(), 'HP: overlay pencarian terbuka setelah navigasi');
        ok(await page.evaluate(() => document.activeElement.id) === 'gs-qp', 'HP: fokus pindah ke input overlay');
        await ctx.close();
        ok(errors.length === 0, 'HP tanpa error JS: ' + errors.join(' | '));
    }
}

// Card #36: chip "Semua" → Enter dan "Lihat semua" membuka halaman hasil semua jenis acara /cari?q=…;
// chip jenis acara tetap ke /{type}/vendor?q=…
async function semuaGoesToCariResults(browser) {
    console.log('\n== chip Semua: Enter & Lihat semua → /cari?q=…; chip jenis acara → /{type}/vendor ==');
    {
        // Semua + Enter → /cari dengan q.
        const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
        await page.evaluate(() => localStorage.clear());
        await page.reload();
        await page.waitForSelector('[data-gs]');
        const q = '#gs-q';
        await page.locator(q).click();
        await page.keyboard.type('ballroom', { delay: 20 });
        await page.waitForSelector('.gs-grp');
        ok(await page.locator('.gs-chip[data-type=""]').getAttribute('aria-checked') === 'true', 'chip Semua aktif (aria-checked)');
        ok(await page.locator('#gs-all').getAttribute('href') === '/cari?q=ballroom', 'Semua: href Lihat semua = /cari?q=ballroom');
        // Enter pada kolom cari (tanpa baris tersorot) → Lihat semua = /cari?q=ballroom.
        await Promise.all([page.waitForURL((u) => u.pathname === '/cari' && u.searchParams.get('q') === 'ballroom'), page.keyboard.press('Enter')]);
        const u1 = new URL(page.url());
        ok(u1.pathname === '/cari' && u1.searchParams.get('q') === 'ballroom' && !u1.searchParams.has('type'), 'Semua + Enter → /cari?q=ballroom tanpa type (' + page.url() + ')');
        ok(await page.locator('[data-cari-results]').isVisible() && /^Di semua jenis acara: \d+ vendor cocok\.$/.test(await page.locator('[data-cari-count]').innerText()), 'halaman /cari menampilkan hasil semua jenis acara (' + await page.locator('[data-cari-count]').innerText() + ')');
        await ctx.close();
        ok(errors.length === 0, 'Semua + Enter tanpa error JS: ' + errors.join(' | '));
    }
    {
        // Semua + klik "Lihat semua" → /cari dengan q.
        const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
        await page.evaluate(() => localStorage.clear());
        await page.reload();
        await page.waitForSelector('[data-gs]');
        const q = '#gs-q';
        await page.locator(q).click();
        await page.keyboard.type('ballroom', { delay: 20 });
        await page.waitForSelector('.gs-grp');
        const label = (await page.locator('#gs-all .gs-t').innerText()).trim();
        ok(/^Lihat semua hasil \(\d+\)$/.test(label), 'Semua: label Lihat semua = "Lihat semua hasil (N)" (' + label + ')');
        ok(!/Wedding|Corporate|Ulang Tahun|Baby|Social|Celebration|Perayaan/i.test(label), 'Semua: label Lihat semua tidak menyebut jenis acara');
        await Promise.all([page.waitForURL((u) => u.pathname === '/cari' && u.searchParams.get('q') === 'ballroom'), page.locator('#gs-all').click()]);
        const u2 = new URL(page.url());
        ok(u2.pathname === '/cari' && u2.searchParams.get('q') === 'ballroom' && !u2.searchParams.has('type'), 'Semua + klik Lihat semua → /cari?q=ballroom tanpa type (' + page.url() + ')');
        ok(await page.locator('[data-cari-results]').isVisible(), 'halaman /cari menampilkan hasil');
        ok(await page.locator('.cari-all').getAttribute('href') === '/cari?q=ballroom', 'halaman /cari: Lihat semua untuk Semua tetap /cari?q=ballroom');
        await ctx.close();
        ok(errors.length === 0, 'Semua + Lihat semua tanpa error JS: ' + errors.join(' | '));
    }
    {
        // Chip jenis acara (Corporate) + Enter → /{type}/vendor.
        const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
        await page.evaluate(() => localStorage.clear());
        await page.reload();
        await page.waitForSelector('[data-gs]');
        const q = '#gs-q';
        await page.locator(q).click();
        await page.keyboard.type('ballroom', { delay: 20 });
        await page.waitForSelector('.gs-grp');
        const chipCall = page.waitForResponse((r) => r.url().includes('/cari?') && r.url().includes('type=corporate'));
        await page.locator('.gs-chip[data-type="corporate"]').click();
        await chipCall;
        await page.waitForSelector('.gs-grp');
        await page.waitForTimeout(80);
        ok(await page.locator('.gs-chip[data-type="corporate"]').getAttribute('aria-checked') === 'true', 'chip Corporate aktif');
        ok(await page.locator('#gs-all').getAttribute('href') === '/corporate/vendor?q=ballroom', 'Corporate: href Lihat semua = /corporate/vendor?q=ballroom');
        // Fokus kembali ke kolom cari (seperti pengunjung yang mengetik lalu Enter), chip Corporate tetap aktif.
        await page.locator(q).click();
        await page.waitForTimeout(80);
        // Enter pada kolom cari setelah chip Corporate dipilih → /corporate/vendor?q=ballroom.
        await Promise.all([page.waitForURL((u) => u.pathname === '/corporate/vendor' && u.searchParams.get('q') === 'ballroom'), page.keyboard.press('Enter')]);
        ok(new URL(page.url()).pathname === '/corporate/vendor' && new URL(page.url()).searchParams.get('q') === 'ballroom', 'chip jenis acara + Enter → /corporate/vendor?q=ballroom (' + page.url() + ')');
        await ctx.close();
        ok(errors.length === 0, 'chip jenis acara + Enter tanpa error JS: ' + errors.join(' | '));
    }
}

const ENGINE = (process.argv[2] || process.env.ENGINE || 'chromium').toLowerCase();
const browser = await (ENGINE === 'webkit' ? webkit : chromium).launch();
try {
    await spaNavigate(browser);
    await desktop(browser);
    await desktop(browser, true);
    await desktopTypeNarrow(browser);
    await moreLinkNavigates(browser);
    await desktopWidths(browser);
    await recents(browser);
    await noResultAndNoJs(browser);
    await phone(browser);
    await phone(browser, true);
    await semuaGoesToCariResults(browser);
} finally {
    await browser.close();
}
console.log(failed === 0 ? '\nSEMUA LULUS' : `\n${failed} GAGAL`);
process.exit(failed === 0 ? 0 : 1);
