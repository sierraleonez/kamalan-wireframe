// Uji kartu #23: jumlah history.replaceState / pushState di halaman daftar (Chromium + WebKit).
// Dulu tiap properti #[Url] di App\Livewire\Listing memicu Livewire (supportQueryString.js)
// memanggil replaceState dua kali saat mount → 14 properti = 28 per muat halaman / tiap kedatangan
// wire:navigate; Safari/WebKit melempar SecurityError setelah 100 push/replace dalam 30 detik dan
// navigasi putus. Di sini: tiap muat halaman / kedatangan SPA ≤ 3 panggilan history, dan 10
// navigasi SPA cepat + centang filter di WebKit selesai tanpa error.
//
// Mulai server dengan: scripts/test-server.sh up <wt> 8039
// Jalankan: BASE=http://127.0.0.1:8039 node tests/browser/listing-history.mjs
// Butuh server lokal berisi demo katalog (Tests\Support\DemoCatalogSeeder) dan Playwright
// (Chromium + WebKit; PLAYWRIGHT_BROWSERS_PATH atau ~/.cache/ms-playwright).
import { chromium, webkit } from 'playwright';

const BASE = process.env.BASE || 'http://127.0.0.1:8039';
const MAX_PER_LOAD = 3;
const QUICK_NAVS = 10;

let failed = 0;
const ok = (cond, msg) => {
    if (cond) console.log('  ok   ' + msg);
    else { failed++; console.log('  FAIL ' + msg); }
};

// Bungkus history.replaceState/pushState sebelum skrip halaman jalan: hitung panggilan dan
// catat stack panggilan yang gagal (SecurityError) tanpa memutus navigasi.
const INSTRUMENT = `(() => {
    if (window.__histWrapped) return;
    window.__histWrapped = true;
    window.__hist = [];
    for (const m of ['replaceState', 'pushState']) {
        const orig = history[m].bind(history);
        history[m] = function (...args) {
            const entry = { m, url: String(args[2]), stack: (new Error().stack || '').split('\\n').slice(1, 6).map((s) => s.trim()) };
            try {
                const r = orig(...args);
                window.__hist.push(entry);
                return r;
            } catch (e) {
                entry.error = String(e);
                window.__hist.push(entry);
                throw e;
            }
        };
    }
})();`;

const counts = (list) => ({
    replace: list.filter((x) => x.m === 'replaceState').length,
    push: list.filter((x) => x.m === 'pushState').length,
    errors: list.filter((x) => x.error),
});

async function openPage(browser) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => {
        if (m.type() === 'error' && !/ERR_FAILED|ERR_ABORTED/.test(m.text())) errors.push('console: ' + m.text());
    });
    await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    await page.addInitScript(INSTRUMENT);
    return { ctx, page, errors };
}

const settle = async (page, ms = 500) => {
    await page.waitForFunction(() => window.Livewire, null, { timeout: 15000 }).catch(() => {});
    await page.waitForTimeout(ms);
};
const hist = (page) => page.evaluate(() => window.__hist || []);
const resetHist = (page) => page.evaluate(() => { window.__hist.length = 0; });

// 1. Muat langsung: tiap halaman daftar ≤ 3 panggilan history (idealnya 0).
async function directLoads(browser, name) {
    console.log(`\n== ${name}: muat langsung halaman daftar ==`);
    const { ctx, page, errors } = await openPage(browser);
    const urls = [
        '/wedding/venue',
        '/wedding/venue?tipe=ballroom&halal=1&urut=termurah&q=garden',
        '/wedding/venue?area=jakarta-selatan,jakarta-pusat',
        '/wedding/venue/jakarta-selatan',
        '/wedding/venue/jakarta-selatan?area=jakarta-pusat&q=akad',
        '/wedding/vendor',
        '/wedding/vendor?kategori=venue&area=jakarta-selatan',
        '/wedding/venue?q=garden',
    ];
    for (const u of urls) {
        await page.goto(BASE + u, { waitUntil: 'networkidle' });
        await settle(page, 1200);
        const c = counts(await hist(page));
        const final = await page.evaluate(() => location.pathname + location.search);
        ok(c.replace + c.push <= MAX_PER_LOAD && c.errors.length === 0, `muat ${u}: ${c.replace + c.push} panggilan history (${c.replace} replace, ${c.push} push), alamat tetap ${final}`);
        if (c.errors.length) console.log('       ' + c.errors[0].error + ' @ ' + c.errors[0].stack.join(' <- '));
    }
    ok(errors.length === 0, `${name}: muat langsung tanpa error JS` + (errors.length ? ': ' + errors.slice(0, 3).join(' | ') : ''));
    await ctx.close();
}

// 2. Kedatangan SPA (wire:navigate): ≤ 3 panggilan history per kedatangan.
async function spaArrivals(browser, name) {
    console.log(`\n== ${name}: kedatangan SPA (wire:navigate) ==`);
    const { ctx, page, errors } = await openPage(browser);
    await page.goto(BASE + '/wedding/venue', { waitUntil: 'networkidle' });
    await settle(page, 600);
    const navs = [['/wedding/eo', 'eo'], ['/wedding/dekorasi', 'dekorasi'], ['/wedding/catering', 'catering'], ['/wedding/venue', 'venue']];
    for (const [path, label] of navs) {
        await resetHist(page);
        await page.locator(`a[wire\\:navigate][href="${path}"]`).first().click();
        await page.waitForFunction((want) => location.pathname === want, path, { timeout: 10000 });
        await settle(page, 900);
        const c = counts(await hist(page));
        ok(c.replace + c.push <= MAX_PER_LOAD && c.errors.length === 0, `SPA → ${label}: ${c.replace + c.push} panggilan history (${c.replace} replace, ${c.push} push)`);
    }
    ok(errors.length === 0, `${name}: kedatangan SPA tanpa error JS` + (errors.length ? ': ' + errors.slice(0, 3).join(' | ') : ''));
    await ctx.close();
}

// 3. Keadaan URL: centang filter menulis ?key=; muat ulang mempertahankan; kotak cari → ?q=;
//    Back/Forward antar halaman SPA.
async function urlState(browser, name) {
    console.log(`\n== ${name}: keadaan URL (filter, q, Back/Forward) ==`);
    const { ctx, page, errors } = await openPage(browser);
    const url = () => page.evaluate(() => location.pathname + location.search);

    await page.goto(BASE + '/wedding/venue/jakarta-selatan', { waitUntil: 'networkidle' });
    await settle(page, 600);
    const labels = (await page.locator('.lside button.fopt').allInnerTexts()).map((t) => t.replace(/\s+/g, ' '));
    const band = labels.findIndex((t) => /^150–300/.test(t));
    ok(band >= 0, 'sidebar punya pilihan kapasitas 150–300');
    await resetHist(page);
    await page.locator('.lside button.fopt').nth(band).click();
    await settle(page, 800);
    const withFilter = await url();
    ok(/[?&]kapasitas=150-300/.test(withFilter), `centang filter → URL ${withFilter}`);
    const c1 = counts(await hist(page));
    ok(c1.replace + c1.push <= 2, `centang filter: ${c1.replace + c1.push} panggilan history (${c1.replace} replace, ${c1.push} push)`);
    const count = await page.locator('.dbar-count b').innerText();
    await page.reload({ waitUntil: 'networkidle' });
    await settle(page, 600);
    ok((await url()) === withFilter && (await page.locator('.dbar-count b').innerText()) === count, `muat ulang mempertahankan URL & hasil (${count})`);
    await page.locator('.lside button.fopt.on', { hasText: '150–300' }).first().click();
    await settle(page, 800);
    ok((await url()) === '/wedding/venue/jakarta-selatan', 'lepas centang → URL bersih');

    await page.locator('#d-search').fill('ballroom');
    await page.waitForTimeout(1300);
    await settle(page, 700);
    ok(/[?&]q=ballroom/.test(await url()), `kotak cari → URL ${await url()}`);
    await page.locator('.sx-clear:visible').first().click();
    await settle(page, 800);
    ok(!/[?&]q=/.test(await url()), 'hapus pencarian → q hilang dari URL');

    // Back/Forward antar halaman SPA.
    await page.locator('a[wire\\:navigate][href="/wedding/eo"]').first().click();
    await page.waitForFunction(() => location.pathname === '/wedding/eo', null, { timeout: 10000 });
    await settle(page, 500);
    await page.goBack();
    await page.waitForFunction(() => location.pathname === '/wedding/venue/jakarta-selatan', null, { timeout: 10000 }).catch(() => {});
    await settle(page, 500);
    ok((await url()) === '/wedding/venue/jakarta-selatan', `Back → ${await url()}`);
    await page.goForward();
    await page.waitForFunction(() => location.pathname === '/wedding/eo', null, { timeout: 10000 }).catch(() => {});
    await settle(page, 500);
    ok((await url()) === '/wedding/eo', `Forward → ${await url()}`);
    ok(errors.length === 0, `${name}: keadaan URL tanpa error JS` + (errors.length ? ': ' + errors.slice(0, 3).join(' | ') : ''));
    await ctx.close();
}

// 4. WebKit: 10 navigasi SPA cepat (venue ↔ eo/dekorasi/catering) + centang filter di tiap
//    halaman, selesai < 30 detik, tanpa SecurityError / error JS, navigasi tidak putus.
async function quickWebKitRun(browser) {
    console.log(`\n== WebKit: ${QUICK_NAVS} navigasi SPA cepat + centang filter ==`);
    const { ctx, page, errors } = await openPage(browser);
    const t0 = Date.now();
    await page.goto(BASE + '/wedding/venue', { waitUntil: 'networkidle' });
    await settle(page, 500);
    await resetHist(page);
    const cats = ['/wedding/eo', '/wedding/dekorasi', '/wedding/catering', '/wedding/venue'];
    let broken = false;
    for (let i = 0; i < QUICK_NAVS; i++) {
        const target = cats[i % cats.length];
        try {
            await page.locator(`a[wire\\:navigate][href="${target}"]`).first().click();
            await page.waitForFunction((want) => location.pathname === want, target, { timeout: 10000 });
            await page.waitForFunction(() => window.Livewire && document.querySelector('.lside'), null, { timeout: 10000 });
            // centang 2 filter (band) di sidebar — tiap centang memperbarui alamat
            const opts = page.locator('.lside button.fopt:not(.on)');
            for (let k = 0; k < 2; k++) {
                if (await opts.count() > k) {
                    await opts.nth(k).click({ timeout: 5000 }).catch((e) => errors.push('tick: ' + e.message.split('\n')[0]));
                    await page.waitForTimeout(300);
                }
            }
        } catch (e) {
            broken = true;
            console.log(`       putus di navigasi ${i + 1} (${target}): ${e.message.split('\n')[0]} — di ${await page.evaluate(() => location.pathname + location.search).catch(() => '?')}`);
            break;
        }
    }
    const elapsed = ((Date.now() - t0) / 1000).toFixed(1);
    const c = counts(await hist(page));
    const sec = errors.filter((e) => /SecurityError|replaceState|pushState|history/i.test(e));
    ok(!broken, `${QUICK_NAVS} navigasi SPA + filter selesai tanpa putus (${elapsed} dtk)`);
    ok(sec.length === 0 && c.errors.length === 0, `tanpa SecurityError history (${c.errors.length} error history, ${sec.length} error console)`);
    if (sec.length) console.log('       ' + sec.slice(0, 3).join('\n       '));
    ok(errors.length === 0, `tanpa error JS` + (errors.length ? ': ' + errors.slice(0, 4).join(' | ') : ''));
    // Tiap kedatangan SPA = 2 (1 replace snapshot + 1 push), tiap centang area (navigasi) = 2.
    ok(c.replace + c.push <= QUICK_NAVS * (3 + 2 * 2), `total ${c.replace + c.push} panggilan history untuk ${QUICK_NAVS} kedatangan + ${QUICK_NAVS * 2} centang (${c.replace} replace, ${c.push} push)`);
    await ctx.close();
}

for (const [name, type] of [['Chromium', chromium], ['WebKit', webkit]]) {
    const browser = await type.launch();
    try {
        await directLoads(browser, name);
        await spaArrivals(browser, name);
        await urlState(browser, name);
        if (name === 'WebKit') await quickWebKitRun(browser);
    } finally {
        await browser.close();
    }
}
console.log(failed === 0 ? '\nSEMUA LULUS' : `\n${failed} GAGAL`);
process.exit(failed === 0 ? 0 : 1);
