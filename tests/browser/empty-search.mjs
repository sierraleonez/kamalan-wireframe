// Uji browser keadaan kosong pencarian di halaman daftar (card P3c-2) — Playwright 390px & 1280px.
// Mulai server dengan: scripts/test-server.sh up <wt> 8042
// Jalankan: BASE=http://127.0.0.1:8042 node tests/browser/empty-search.mjs [chromium|webkit]
// Butuh server lokal berisi demo katalog (Tests\Support\DemoCatalogSeeder) dan Playwright.
import { chromium, webkit } from 'playwright';
import { mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8042';
const OUT = process.env.SHOTS || '/tmp/opencode/p3c2-shots';
const ENGINE = (process.argv[2] || process.env.ENGINE || 'chromium').toLowerCase();
mkdirSync(OUT, { recursive: true });

let failed = 0, passed = 0;
const ok = (cond, msg) => { if (cond) { passed++; console.log('  ok   ' + msg); } else { failed++; console.log('  FAIL ' + msg); } };

const VIEWPORTS = [{ name: '390', width: 390, height: 844 }, { name: '1280', width: 1280, height: 900 }];
const Q = 'ballroom kebayoran'; // venue outdoor di Jaksel: 0 hasil di Depok+outdoor (venue), 1 tanpa filter

async function newPage(browser, vp) {
    const ctx = await browser.newContext({ viewport: { width: vp.width, height: vp.height }, deviceScaleFactor: 1 });
    const page = await ctx.newPage();
    const errors = [];
    // WebKit mencatat request /livewire/update yang dibatalkan navigasi (abort saat SPA navigate)
    // sebagai pageerror "due to access control checks" — bukan kesalahan aplikasi.
    page.on('pageerror', (e) => { if (!/due to access control checks/.test(e.message)) errors.push('pageerror: ' + e.message); });
    page.on('console', (m) => {
        if (m.type() === 'error' && !/ERR_FAILED|ERR_ABORTED|Failed to load resource|due to access control checks/.test(m.text())) errors.push('console: ' + m.text());
    });
    await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    return { ctx, page, errors };
}

const state = (page) => page.evaluate(() => {
    // Ukuran diukur dengan area layout (getClientRects), bukan getBoundingClientRect yang bisa
    // berlumur transform/animasi masuk halaman.
    const shown = (el) => el.getClientRects().length > 0 && el.offsetWidth > 0 && getComputedStyle(el).visibility !== 'hidden';
    const box = document.querySelector('[data-empty-search]');
    const vis = shown;
    const ways = box ? [...box.querySelectorAll('a[data-way]')].map((a) => ({
        key: a.getAttribute('data-way'), href: a.getAttribute('href'), inBox: a.closest('[data-empty-search]') === box,
        text: a.textContent.replace(/\s+/g, ' ').trim(),
        visible: shown(a),
    })) : [];
    const chips = box ? [...box.querySelectorAll('.pop a.chip')].map((a) => ({ href: a.getAttribute('href'), text: a.textContent.trim() })) : [];
    const title = box ? box.querySelector('h2')?.textContent.replace(/\s+/g, ' ').trim() : null;
    const filter = box ? box.querySelector('p.muted')?.textContent.replace(/\s+/g, ' ').trim() ?? null : null;
    const cards = [...document.querySelectorAll('.lresults .row > .card')].filter((c) => !c.hidden).length;
    const cari = document.querySelector('#zf-cari')?.value ?? null;
    return { box: !!box, title, filter, ways, chips, cards, cari, qAttr: box?.getAttribute('data-q') ?? null };
});

const run = async (browser) => {
    for (const vp of VIEWPORTS) {
        const tag = `[${ENGINE} ${vp.name}]`;
        const { ctx, page, errors } = await newPage(browser, vp);

        // 1. Daftar kosong dengan q + filter: keadaan kosong pencarian tampil, bukan keadaan kosong lama.
        await page.goto(`${BASE}/wedding/venue/depok?tipe=outdoor&q=${encodeURIComponent(Q)}`, { waitUntil: 'load' });
        await page.waitForSelector('[data-empty-search]', { timeout: 8000 });
        let st = await state(page);
        ok(st.box, `${tag} keadaan kosong pencarian dirender`);
        ok(st.title === `Belum ada venue pernikahan untuk “${Q}”`, `${tag} judul: ${st.title}`);
        ok(st.filter === 'dengan filter: Depok, Outdoor', `${tag} baris filter: ${st.filter}`);
        // Di 1280px header menampilkan kotak cari global (auto-buka panel saat ?q=): panel itu
        // punya tautan "Lihat semua kategori" dengan data-way yang sama — ambil milik keadaan kosong.
        ok(st.ways.length === 3 && st.ways[0].key === 'no-filter' && st.ways[1].key === 'global' && st.ways[2].key === 'no-query', `${tag} jalan keluar: ${st.ways.map((w) => w.key).join(',')} | in=${st.ways.map((w) => w.inBox).join(',')} vis=${st.ways.map((w) => w.visible).join(',')}`);
        ok(st.ways.every((w) => w.visible), `${tag} semua jalan keluar terlihat (${JSON.stringify(st.ways.map((w) => [w.key, w.visible]))})`);
        ok(/\(\d+\)/.test(st.ways[0].text) && /\(\d+\)/.test(st.ways[1].text), `${tag} jumlah di jalan keluar: ${st.ways.map((w) => w.text).join(' | ')}`);
        ok(st.chips.length >= 1 && st.chips.length <= 6 && st.chips.every((c) => /q=/.test(c.href)), `${tag} chip populer (yang cocok dengan filter aktif, maks. 6): ${st.chips.map((c) => c.text).join(', ')}`);
        ok(st.cari && st.cari.includes(`Mencari: “${Q}”`) && st.cari.includes('outdoor') && st.cari.includes('Depok'), `${tag} prefill formulir: ${st.cari}`);
        ok(st.cards === 0, `${tag} tanpa kartu hasil`);
        ok(!(await page.locator('.zero:not(.zero-search)').count()), `${tag} keadaan kosong lama tidak tampil`);
        // Overlap horizontally? tidak ada elemen yang keluar viewport pada HP.
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        ok(!overflow, `${tag} tidak ada scroll horizontal`);
        await page.screenshot({ path: `${OUT}/${ENGINE}-${vp.name}-empty.png`, fullPage: false });

        // 2. Klik jalan keluar 1 (hapus filter, tetap cari q): hasil muncul.
        const href1 = st.ways[0].href;
        await page.locator('[data-empty-search] a[data-way="no-filter"]').click();
        await page.waitForURL((u) => u.pathname === '/wedding/venue' && u.searchParams.get('q') === Q && !u.searchParams.has('tipe'), { timeout: 8000 });
        await page.waitForFunction(() => !document.querySelector('[data-empty-search]') && document.querySelectorAll('.lresults .row > .card').length > 0, null, { timeout: 8000 });
        st = await state(page);
        ok(!st.box, `${tag} jalan keluar 1: keadaan kosong hilang`);
        ok(st.cards >= 1, `${tag} jalan keluar 1: ${st.cards} kartu hasil tampil (href ${href1})`);
        ok(page.url().startsWith(BASE + href1), `${tag} jalan keluar 1 URL = ${page.url()}`);

        // 3. Kembali: chip populer → pencarian sungguhan (bukan keadaan kosong).
        await page.goto(`${BASE}/wedding/venue?tipe=outdoor&q=zzznotfound`, { waitUntil: 'load' });
        await page.waitForSelector('[data-empty-search]', { timeout: 8000 });
        st = await state(page);
        ok(st.ways.length === 1 && st.ways[0].key === 'no-query', `${tag} q tak dikenal: hanya jalan keluar 3 (${st.ways.map((w) => w.key).join(',')})`);
        // Chip hanya yang memberi ≥ 1 hasil dengan filter aktif (tipe=outdoor): urutan config
        // venue [Ballroom, Rooftop, Indoor, Outdoor, Kebun, Pendopo] → Ballroom (0, outdoor)
        // disembunyikan, Rooftop ada (rooftop yang outdoor). Semua chip membawa filter & q-nya.
        ok(st.chips.length >= 1 && st.chips.length <= 6 && st.chips.every((c) => /tipe=outdoor/.test(c.href) && /q=/.test(c.href)) && !st.chips.some((c) => c.text === 'Ballroom'), `${tag} chip populer mengikuti filter aktif (Ballroom 0 → sembunyi): ${st.chips.map((c) => c.text).join(', ')}`);
        const chip = st.chips[0];
        await page.locator('[data-empty-search] .pop a.chip').first().click();
        await page.waitForURL((u) => u.searchParams.get('q') === chip.text && u.searchParams.get('tipe') === 'outdoor', { timeout: 8000 });
        await page.waitForFunction(() => !document.querySelector('[data-empty-search]') && document.querySelectorAll('.lresults .row > .card').length > 0, null, { timeout: 8000 });
        st = await state(page);
        ok(!st.box && st.cards > 0, `${tag} chip populer: ${st.cards} hasil, keadaan kosong hilang`);

        // 4. Halaman area + semua vendor: tetap ada keadaan kosong pencarian.
        await page.goto(`${BASE}/wedding/vendor?kategori=venue&area=jakarta-selatan&tipe=outdoor&q=${encodeURIComponent(Q)}`, { waitUntil: 'load' });
        await page.waitForSelector('[data-empty-search]', { timeout: 8000 });
        st = await state(page);
        ok(st.box && st.ways.map((w) => w.key).join(',') === 'no-filter,global,no-query', `${tag} semua vendor: 3 jalan keluar (${st.ways.map((w) => w.key).join(',')})`);
        ok(st.filter === 'dengan filter: Jakarta Selatan, Outdoor', `${tag} semua vendor filter line: ${st.filter}`);
        await page.screenshot({ path: `${OUT}/${ENGINE}-${vp.name}-vendor.png`, fullPage: false });

        // 5. Keadaan kosong filter saja (tanpa q) tidak berubah.
        await page.goto(`${BASE}/wedding/venue?area=depok&kapasitas=lt150&tipe=outdoor`, { waitUntil: 'load' });
        await page.waitForSelector('.zero', { timeout: 8000 });
        ok(!(await page.locator('[data-empty-search]').count()), `${tag} filter saja: bukan keadaan kosong pencarian`);
        ok((await page.locator('.zero .relax a.sugg').count()) > 0, `${tag} filter saja: pelonggaran lama tetap ada`);

        // 6. Tanpa filter: jalan keluar "Lihat semua {noun} (N)" (q saja yang menyaring) dan
        //    jalan keluar global mengarah ke daftar HTML /{type}/vendor?q=… (bukan /cari).
        await page.goto(`${BASE}/wedding/vendor?q=zzznotfound`, { waitUntil: 'load' });
        await page.waitForSelector('[data-empty-search]', { timeout: 8000 });
        st = await state(page);
        ok(st.ways.length === 1 && st.ways[0].key === 'all' && /\(\d+\)/.test(st.ways[0].text) && st.ways[0].text.startsWith('Lihat semua vendor'), `${tag} tanpa filter: jalan keluar "Lihat semua" (${st.ways.map((w) => w.key + ': ' + w.text).join(' | ')})`);
        ok(st.ways[0].href === '/wedding/vendor', `${tag} tanpa filter: href jalan keluar "Lihat semua" = ${st.ways[0].href}`);
        await page.locator('[data-empty-search] a[data-way="all"]').click();
        await page.waitForURL((u) => u.pathname === '/wedding/vendor' && !u.searchParams.has('q'), { timeout: 8000 });
        await page.waitForFunction(() => !document.querySelector('[data-empty-search]') && document.querySelectorAll('.lresults .row > .card').length > 0, null, { timeout: 8000 });
        st = await state(page);
        ok(!st.box && st.cards > 0, `${tag} jalan keluar "Lihat semua": ${st.cards} kartu hasil tampil`);

        // Klik jalan keluar global: harus mendarat di daftar HTML /{type}/vendor?q=… dengan kartu
        // (dokumen HTML, bukan panel /cari). Evaluasi q yang benar-benar cocok dengan indeks.
        const globalQ = 'ballroom kebayoran';
        await page.goto(`${BASE}/wedding/venue/depok?tipe=outdoor&q=${encodeURIComponent(globalQ)}`, { waitUntil: 'load' });
        await page.waitForSelector('[data-empty-search]', { timeout: 8000 });
        st = await state(page);
        const globalWay = st.ways.find((w) => w.key === 'global');
        ok(!!globalWay && globalWay.href === '/wedding/vendor?q=' + encodeURIComponent(globalQ), `${tag} jalan keluar global href: ${globalWay?.href}`);
        await page.locator('[data-empty-search] a[data-way="global"]').click();
        await page.waitForURL((u) => u.pathname === '/wedding/vendor' && u.searchParams.get('q') === globalQ, { timeout: 8000 });
        await page.waitForFunction(() => document.querySelectorAll('.lresults .row > .card').length > 0, null, { timeout: 8000 });
        const landing = await page.evaluate(() => ({
            type: document.contentType,
            hasEmpty: !!document.querySelector('[data-empty-search]'),
            total: document.querySelector('[data-total]')?.getAttribute('data-total') ?? null,
            cards: document.querySelectorAll('.lresults .row > .card').length,
            way: document.querySelector('[data-empty-search] a[data-way="global"]')?.getAttribute('href') ?? null,
        }));
        ok(landing.type.startsWith('text/html') && !landing.hasEmpty && landing.cards > 0, `${tag} jalan keluar global: daftar HTML ${page.url()} — ${landing.type}, ${landing.cards} kartu, total ${landing.total}`);

        // 7. Livewire: ketik q di kotak cari daftar mengubah daftar jadi keadaan kosong pencarian.
        await page.goto(`${BASE}/wedding/venue/depok?tipe=outdoor`, { waitUntil: 'load' });
        await page.waitForSelector('.lresults .row > .card', { timeout: 8000 });
        // Kotak cari daftar (desktop #d-search / HP #m-search): salah satu terlihat.
        const searchBox = await page.evaluateHandle(() => [...document.querySelectorAll('.lv input[name="q"]')].find((el) => {
            const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0;
        }));
        const input = searchBox.asElement();
        await input.fill(Q);
        await input.press('Enter');
        await page.waitForFunction(() => !!document.querySelector('[data-empty-search]'), null, { timeout: 8000 });
        st = await state(page);
        ok(st.box && st.title === `Belum ada venue pernikahan untuk “${Q}”`, `${tag} Livewire: keadaan kosong muncul setelah cari (${st.title})`);

        ok(errors.length === 0, `${tag} tanpa error JS${errors.length ? ': ' + errors.join(' | ') : ''}`);
        await ctx.close();
    }
};

const browser = await (ENGINE === 'webkit' ? webkit : chromium).launch();
try { await run(browser); } finally { await browser.close(); }
console.log(`\n${ENGINE}: ${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
