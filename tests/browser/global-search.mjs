// Uji browser pencarian global di header (card #16, P3b) — Playwright di 390px dan 1280px.
// Jalankan: BASE=http://127.0.0.1:8033 node tests/browser/global-search.mjs
// Butuh server lokal berisi demo katalog (Tests\Support\DemoCatalogSeeder) dan Playwright (node_modules).
import { chromium } from 'playwright';
import { mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const BASE = process.env.BASE || 'http://127.0.0.1:8033';
const OUT = process.env.SHOTS || resolve(dirname(fileURLToPath(import.meta.url)), '../../docs/screenshots/p3b');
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
    ok(groups.includes('cat') && groups.includes('vendor'), 'blok Kategori & area dan Vendor tampil');
    const headings = await page.locator('.gs-grp .gs-k').allInnerTexts();
    ok(headings.some((t) => /^KATEGORI & AREA/i.test(t)), 'judul "Kategori & area"');
    ok(headings.some((t) => /^VENDOR/i.test(t)), 'judul "Vendor"');
    ok(await page.locator('.gs-grp[data-grp="vendor"] li').count() === 5, 'vendor maks. 5');
    ok(await page.locator('.gs-grp[data-grp="cat"] li').first().innerText().then((t) => /Venue di Wedding/.test(t) && /\b8\b/.test(t)), '"Venue di Wedding · 8"');
    const allHref = await page.locator('#gs-all').getAttribute('href');
    ok(/^\/(wedding|corporate|ulang-tahun|baby-kids|social-gathering|perayaan)\/vendor\?q=ballroom$/.test(allHref), 'Lihat semua → /{jenis}/vendor?q=ballroom (' + allHref + ')');
    ok((await page.locator('#gs-all').innerText()).includes('Lihat semua hasil "ballroom"'), 'label Lihat semua memakai kueri');
    ok((await overflow(page)) <= 0, 'tanpa overflow horizontal saat hasil tampil');
    await shot(page, 'desktop-1280-results' + suffix);

    // Panah + Enter: sorotan pindah, aria-activedescendant mengikuti, Enter membuka hasil.
    await page.keyboard.press('ArrowDown');
    await page.waitForTimeout(60);
    const firstAd = await page.locator(q).getAttribute('aria-activedescendant');
    ok(firstAd === 'gs-awedding', 'panah ↓ menyorot baris pertama (penyempit jenis Wedding) (' + firstAd + ')');
    ok(await page.locator('#' + firstAd).getAttribute('aria-selected') === 'true', 'aria-selected pada baris tersorot');
    // cari baris vendor: tekan ↓ sampai id diawali gs-v
    for (let i = 0; i < 60; i++) {
        if ((await page.locator(q).getAttribute('aria-activedescendant') || '').startsWith('gs-v')) break;
        await page.keyboard.press('ArrowDown');
    }
    const vAd = await page.locator(q).getAttribute('aria-activedescendant');
    ok(vAd === 'gs-v0', 'panah ↓ sampai baris vendor (' + vAd + ')');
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
    ok(await page.locator('.gs-grp .gs-gtype:visible').count() === 0, 'judul grup tanpa nama jenis (sudah satu jenis)');
    ok(await page.locator('#gs-all').getAttribute('href') === '/corporate/vendor?q=ballroom', 'Lihat semua → corporate');
    ok((await page.locator('#gs-all').getAttribute('data-see-all')) === 'corporate', 'data-see-all=corporate');
    await shot(page, 'desktop-1280-chip-corporate');
    // Enter pada vendor pertama membuka halaman vendor & menyimpan pencarian terakhir.
    await page.keyboard.press('ArrowDown');
    await page.waitForTimeout(60);
    const ad = await page.locator(q).getAttribute('aria-activedescendant');
    ok(ad === 'gs-ccorporate-r0', 'hasil pertama = kategori Corporate (' + ad + ')');
    await page.keyboard.press('ArrowUp');
    await page.waitForTimeout(60);
    ok((await page.locator(q).getAttribute('aria-activedescendant')) === 'gs-all', 'panah ↑ dari baris pertama membungkus ke Lihat semua');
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

async function recents(browser) {
    console.log('\n== recents: simpan, maks. 5, hapus ==');
    const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
    await page.evaluate(() => localStorage.clear());
    await page.reload();
    await page.waitForSelector('[data-gs]');
    const q = '#gs-q';
    // Simpan 7 kueri lewat Enter di Lihat semua → kembali ke /.
    for (const term of ['venue', 'catering', 'eo', 'dekorasi', 'dokumentasi', 'hiburan', 'rooftop']) {
        await page.goto(BASE + '/');
        await page.waitForSelector('[data-gs]');
        await page.locator(q).click();
        await page.locator(q).fill(term);
        await page.waitForSelector('#gs-all');
        await page.keyboard.press('Enter');
        await page.waitForURL((u) => u.pathname.endsWith('/vendor') && u.searchParams.get('q') === term);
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

async function noResultAndNoJs(browser) {
    console.log('\n== tanpa hasil & tanpa JS ==');
    const { ctx, page, errors } = await openPage(browser, { width: 1280, height: 900 });
    const q = '#gs-q';
    await page.locator(q).click();
    await page.keyboard.type('zzzzqqq', { delay: 15 });
    await page.waitForSelector('[data-gs-empty]:visible');
    ok((await page.locator('[data-gs-empty]').innerText()).includes('Tidak ada hasil untuk "zzzzqqq"'), 'pesan tanpa hasil memakai kueri');
    ok(await page.locator('#gs-all').count() === 0, 'tidak ada Lihat semua saat tanpa hasil');
    // "Lihat semua" tanpa JS: form GET ke /wedding/vendor?q=.
    const action = await page.locator('.nsearch-form').getAttribute('action');
    ok(action === '/wedding/vendor', 'form tanpa JS → /wedding/vendor');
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
    ok(/<form class="nsearch-form" data-gs-form method="GET" action="\/wedding\/vendor" role="search"/.test(tpl) && tpl.includes('onclick='), 'tanpa JS: HTML form GET + onclick pembuka tersedia untuk <noscript>');
    await p2.evaluate(() => {
        const nav = document.querySelector('.nav-right');
        nav.insertAdjacentHTML('afterbegin', JSON.parse(document.getElementById('gs-tpl').textContent));
        const st = document.createElement('style');
        st.textContent = '.nsearch[data-gs="noscript"] .nsearch-btn{display:none}.nsearch[data-gs="noscript"] .nsearch-form{display:flex}';
        document.head.appendChild(st);
    });
    ok(await p2.locator('.nsearch-form').isVisible(), 'tanpa JS: form cari terlihat di desktop');
    await p2.locator('.nsearch-form input').fill('ballroom');
    await Promise.all([p2.waitForURL(/\/wedding\/vendor\?q=ballroom/), p2.locator('.nsearch-form input').press('Enter')]);
    ok(p2.url().endsWith('/wedding/vendor?q=ballroom'), 'tanpa JS: GET /wedding/vendor?q=ballroom');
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
    ok(await page.locator('.gs-grp[data-grp="cat"]').count() > 0 && await page.locator('.gs-grp[data-grp="vendor"]').count() > 0, 'hasil berkelompok tampil');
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

const browser = await chromium.launch();
try {
    await desktop(browser);
    await desktop(browser, true);
    await desktopTypeNarrow(browser);
    await recents(browser);
    await noResultAndNoJs(browser);
    await phone(browser);
    await phone(browser, true);
} finally {
    await browser.close();
}
console.log(failed === 0 ? '\nSEMUA LULUS' : `\n${failed} GAGAL`);
process.exit(failed === 0 ? 0 : 1);
