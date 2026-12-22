// Uji kartu #37: halaman daftar (4 bentuk: /wedding/venue, /wedding/venue/jakarta-selatan,
// /wedding/venue?area=jakarta-selatan,bekasi, /wedding/vendor) di desktop 1280px dan HP 390px:
// - memilih opsi urut mengubah kartu pertama (bukan hanya URL), URL memuat ?urut=<nilai>,
//   "Pilihan editor" menghapus ?urut=, urutan bertahan setelah muat ulang dan Back (kembali
//   dari halaman vendor lewat tautan wire:navigate);
// - tidak ada "Hasil untuk" di baris jumlah walau ?q= aktif (desktop & HP);
// - opsi filter nonaktif (0 hasil, belum tercentang) tidak bisa diklik: klik tidak mengubah
//   URL maupun jumlah kartu.
//
// Mulai server dengan: scripts/test-server.sh up <wt> 8042
// Jalankan satu engine pada satu waktu: node tests/browser/list-fixes.mjs [chromium|webkit]
// (tanpa argumen: chromium lalu webkit). Butuh demo katalog (Tests\Support\DemoCatalogSeeder).
import { chromium, webkit } from 'playwright';

const BASE = process.env.BASE || 'http://127.0.0.1:8042';
const only = (process.argv[2] || '').toLowerCase();

let failed = 0;
const ok = (cond, msg) => {
    if (cond) console.log('  ok   ' + msg);
    else { failed++; console.log('  FAIL ' + msg); }
};

async function openPage(browser, viewport) {
    const ctx = await browser.newContext({ viewport });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => {
        if (m.type() === 'error' && !/ERR_FAILED|ERR_ABORTED/.test(m.text())) errors.push('console: ' + m.text());
    });
    await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    return { ctx, page, errors };
}

const url = (page) => page.evaluate(() => location.pathname + location.search);
const firstCard = (page) => page.evaluate(() => {
    const a = document.querySelector('.lresults .card a.thumb-wrap[href]');
    return a ? a.getAttribute('href').split('/').pop() : '';
});
const cardCount = (page) => page.locator('.lresults .card').count();
const settle = async (page, ms = 600) => {
    await page.waitForFunction(() => window.Livewire, null, { timeout: 15000 }).catch(() => {});
    await page.waitForTimeout(ms);
};
// Select urut yang tampil di viewport ini: desktop ≥1024px (.dbar) atau HP (<1024px, .mline).
const sortSelect = (page, phone) => page.locator(phone ? '.mline .sortwrap select' : '.dbar .sortwrap select');

async function waitFor(page, fn, arg, timeout = 8000) {
    try {
        await page.waitForFunction(fn, arg, { timeout, polling: 150 });
        return true;
    } catch { return false; }
}

// Empat bentuk halaman + nilai urut yang (pada katalog demo) mengubah kartu pertama:
// - /wedding/venue: promo ballroom-kebayoran (45 jt) vs villa-grogol (12 jt) → harga.
// - pendarat area: semua urutan memaku promo ballroom-kebayoran di depan; dengan ?tipe=outdoor
//   (bentuk alamat pendarat yang sama) harga → kebun-jagakarsa vs editor taman-cilandak.
// - multi-area jakarta-selatan,bekasi: harga tetap memaku promo di depan; kapasitas → gedung-jatiasih.
// - semua vendor: harga → villa-grogol.
const SHAPES = [
    { name: 'kategori', path: '/wedding/venue', sort: 'harga', first: 'villa-grogol' },
    { name: 'pendarat area', path: '/wedding/venue/jakarta-selatan?tipe=outdoor', sort: 'harga', first: 'kebun-jagakarsa' },
    { name: 'pendarat area (dengan promo)', path: '/wedding/venue/jakarta-selatan', sort: 'harga', first: null, second: 'hall-senopati' },
    { name: 'multi-area', path: '/wedding/venue?area=jakarta-selatan,bekasi', sort: 'kapasitas', first: 'gedung-jatiasih' },
    { name: 'semua vendor', path: '/wedding/vendor', sort: 'harga', first: 'villa-grogol' },
];

// 1. Urut: pilih urut → kartu pertama berubah & URL ?urut=; kembali ke editor → ?urut= hilang &
//    urutan pulih; muat ulang mempertahankan; buka kartu lalu Back mempertahankan urutan.
async function sortFlow(browser, name, viewport, phone) {
    const label = phone ? 'HP 390px' : 'desktop 1280px';
    console.log(`\n== ${name} ${label}: urut di 4 bentuk halaman ==`);
    const allErrors = [];
    for (const shape of SHAPES) {
        // Konteks baru per bentuk halaman (WebKit crash bila satu halaman dipakai ber-puluh reload/back).
        const { ctx, page, errors } = await openPage(browser, viewport);
        await page.goto(BASE + shape.path, { waitUntil: 'domcontentloaded' });
        await settle(page);
        const sel = sortSelect(page, phone);
        const baseFirst = await firstCard(page);
        const baseUrl = await url(page);
        const baseSecond = await page.evaluate(() => {
            const as = document.querySelectorAll('.lresults .card a.thumb-wrap[href]');
            return as.length > 1 ? as[1].getAttribute('href').split('/').pop() : '';
        });
        ok(baseFirst !== '', `${shape.name}: kartu pertama awal ${baseFirst}`);
        ok(await sel.count() === 1 && await sel.isVisible(), `${shape.name}: select urut terlihat (${phone ? 'HP' : 'desktop'})`);
        ok((await sel.inputValue()) === '', `${shape.name}: nilai awal = Pilihan editor`);

        await sel.selectOption(shape.sort);
        const changed = await waitFor(page, (b) => {
            const a = document.querySelector('.lresults .card a.thumb-wrap[href]');
            return a && a.getAttribute('href').split('/').pop() !== b;
        }, baseFirst, shape.first ? 8000 : 300);
        await waitFor(page, (s) => new RegExp('[?&]urut=' + s + '(&|$)').test(location.search), shape.sort, 5000);
        const sortedFirst = await firstCard(page);
        const sortedUrl = await url(page);
        if (shape.first) {
            ok(changed, `${shape.name}: pilih "${shape.sort}" → kartu pertama ${baseFirst} → ${sortedFirst}`);
            ok(sortedFirst === shape.first, `${shape.name}: kartu pertama urut "${shape.sort}" = ${shape.first}`);
        } else {
            // Promo tetap paling atas; kartu kedua berubah (urutan benar-benar berubah).
            const second = await page.evaluate(() => {
                const as = document.querySelectorAll('.lresults .card a.thumb-wrap[href]');
                return as.length > 1 ? as[1].getAttribute('href').split('/').pop() : '';
            });
            ok(second === shape.second && second !== baseSecond, `${shape.name}: kartu kedua ${baseSecond} → ${second} (promo tetap ${sortedFirst})`);
        }
        ok(new RegExp('[?&]urut=' + shape.sort + '(&|$)').test(sortedUrl), `${shape.name}: URL memuat ?urut=${shape.sort} (${sortedUrl})`);
        ok((await sel.inputValue()) === shape.sort, `${shape.name}: select menampilkan urutan terpilih`);
        const countSorted = await cardCount(page);

        // Muat ulang (halaman penuh): urutan & URL sama.
        await page.reload({ waitUntil: 'domcontentloaded' });
        await settle(page);
        ok((await firstCard(page)) === sortedFirst, `${shape.name}: muat ulang mempertahankan kartu pertama ${sortedFirst}`);
        ok((await url(page)) === sortedUrl, `${shape.name}: muat ulang mempertahankan URL ${sortedUrl}`);
        ok((await sortSelect(page, phone).inputValue()) === shape.sort, `${shape.name}: muat ulang mempertahankan select`);

        // Kembali ke "Pilihan editor": ?urut= hilang, urutan pulih.
        await sortSelect(page, phone).selectOption('');
        const backToEditor = await waitFor(page, (b) => {
            const a = document.querySelector('.lresults .card a.thumb-wrap[href]');
            return a && a.getAttribute('href').split('/').pop() === b;
        }, baseFirst, 8000);
        await waitFor(page, (u) => location.pathname + location.search === u, baseUrl, 5000);
        ok(backToEditor && (await firstCard(page)) === baseFirst, `${shape.name}: pilih "Pilihan editor" → kartu pertama kembali ${baseFirst}`);
        ok(!/[?&]urut=/.test(await url(page)), `${shape.name}: "Pilihan editor" menghapus ?urut= (${await url(page)})`);

        // Kembali ke urutan terpilih, buka kartu pertama (wire:navigate), lalu Back: urutan tetap.
        await sortSelect(page, phone).selectOption(shape.sort);
        await waitFor(page, (f) => {
            const a = document.querySelector('.lresults .card a.thumb-wrap[href]');
            return a && a.getAttribute('href').split('/').pop() === f;
        }, sortedFirst, 8000);
        await waitFor(page, (s) => new RegExp('[?&]urut=' + s + '(&|$)').test(location.search), shape.sort, 5000);
        await page.locator('.lresults .card a.nm').first().click();
        await waitFor(page, (c) => location.pathname.split('/').pop() === c, sortedFirst, 8000);
        ok((await url(page)).includes('/' + sortedFirst), `${shape.name}: kartu pertama ${sortedFirst} terbuka`);
        await page.goBack();
        const restored = await waitFor(page, (f) => {
            const a = document.querySelector('.lresults .card a.thumb-wrap[href]');
            return location.search.includes('urut=' + f[0]) && a && a.getAttribute('href').split('/').pop() === f[1];
        }, [shape.sort, sortedFirst], 8000);
        ok(restored && (await firstCard(page)) === sortedFirst, `${shape.name}: Back mempertahankan urutan ${sortedFirst}`);
        ok(new RegExp('[?&]urut=' + shape.sort + '(&|$)').test(await url(page)), `${shape.name}: Back mempertahankan URL ${await url(page)}`);
        ok(countSorted === await cardCount(page), `${shape.name}: jumlah kartu konsisten (${countSorted})`);
        allErrors.push(...errors);
        await ctx.close();
    }
    ok(allErrors.length === 0, `${name} ${label}: urut tanpa error JS` + (allErrors.length ? ': ' + allErrors.slice(0, 3).join(' | ') : ''));
}

// 2. ?q= aktif: tidak ada "Hasil untuk" di baris jumlah (desktop .dbar-count dan HP .rcount),
//    hitungan tetap tampil.
async function noSearchNote(browser, name, viewport, phone) {
    const label = phone ? 'HP 390px' : 'desktop 1280px';
    console.log(`\n== ${name} ${label}: tanpa "Hasil untuk" saat ?q= ==`);
    const { ctx, page, errors } = await openPage(browser, viewport);
    for (const path of ['/wedding/venue?q=kebayoran', '/wedding/venue/jakarta-selatan?q=kebayoran', '/wedding/vendor?q=ballroom']) {
        await page.goto(BASE + path, { waitUntil: 'domcontentloaded' });
        await settle(page, 400);
        const html = await page.evaluate(() => document.body.innerText);
        ok(!/Hasil untuk/.test(html), `${path}: teks "Hasil untuk" tidak tampil`);
        ok(await page.locator('.snote').count() === 0, `${path}: tidak ada elemen .snote`);
        if (phone) {
            const txt = (await page.locator('.mline .rcount').innerText()).replace(/\s+/g, ' ').trim();
            ok(/^\d+ \S+/.test(txt), `${path}: hitungan HP tetap tampil ("${txt}")`);
        } else {
            const txt = (await page.locator('.dbar-count').innerText()).replace(/\s+/g, ' ').trim();
            ok(/^\d+ \S+/.test(txt), `${path}: hitungan desktop tetap tampil ("${txt}")`);
        }
    }
    ok(errors.length === 0, `${name} ${label}: tanpa teks "Hasil untuk" tanpa error JS` + (errors.length ? ': ' + errors.slice(0, 3).join(' | ') : ''));
    await ctx.close();
}

// 3. Opsi nonaktif tidak bisa diklik: klik pada opsi 0-hasil tidak mengubah URL maupun jumlah kartu.
//    (Pendarat jakarta-selatan + q=kebayoran: area lain 0, beberapa band 0.)
async function disabledUnclickable(browser, name, viewport, phone) {
    const label = phone ? 'HP 390px' : 'desktop 1280px';
    console.log(`\n== ${name} ${label}: opsi nonaktif tidak bisa diklik ==`);
    const { ctx, page, errors } = await openPage(browser, viewport);
    const path = '/wedding/venue/jakarta-selatan?q=kebayoran';
    await page.goto(BASE + path, { waitUntil: 'domcontentloaded' });
    await settle(page, 500);
    const beforeUrl = await url(page);
    const beforeCount = await cardCount(page);
    ok(beforeCount > 0, `awal: ${beforeCount} kartu, URL ${beforeUrl}`);

    if (!phone) {
        // Sidebar desktop: tombol area 0-hasil memakai atribut disabled asli (bukan wire:click).
        const dis = page.locator('.lside button.fopt.is-disabled').first();
        ok(await dis.count() === 1, 'sidebar: ada opsi is-disabled');
        if (await dis.count()) {
            const st = await dis.evaluate((el) => ({ tag: el.tagName, disabled: el.disabled, click: el.hasAttribute('wire:click'), aria: el.getAttribute('aria-disabled'), href: el.getAttribute('href'), cursor: getComputedStyle(el).cursor }));
            ok(st.tag === 'BUTTON' && st.disabled === true && st.click === false && st.aria === 'true' && st.href === null, `sidebar nonaktif: <button disabled> tanpa wire:click/href (${JSON.stringify(st)})`);
            ok(st.cursor === 'default', `sidebar nonaktif: cursor default (${st.cursor})`);
            await dis.click({ force: true }).catch(() => {});
            await page.waitForTimeout(500);
            ok((await url(page)) === beforeUrl && (await cardCount(page)) === beforeCount, `sidebar: klik opsi nonaktif → URL & ${beforeCount} kartu tetap`);
        }
        // Band 0-hasil di sidebar juga disabled & tidak mengubah apa pun saat diklik.
        const bandDis = page.locator('.lside button.fopt.is-disabled').filter({ hasText: /^di bawah 30 jt/ }).first();
        if (await bandDis.count()) {
            await bandDis.click({ force: true }).catch(() => {});
            await page.waitForTimeout(400);
            ok((await url(page)) === beforeUrl && (await cardCount(page)) === beforeCount, 'sidebar: klik band 0-hasil → URL & kartu tetap');
        }

        // Multi-area desktop: opsi area nonaktif adalah <span is-disabled> tanpa href.
        await page.goto(BASE + '/wedding/venue?area=jakarta-selatan,bekasi&q=kebayoran', { waitUntil: 'domcontentloaded' });
        await settle(page, 500);
        const mUrl = await url(page);
        const mCount = await cardCount(page);
        const spans = page.locator('.lside span.fopt.is-disabled');
        const anchors = page.locator('.lside a.fopt.is-disabled');
        ok(await anchors.count() === 0, 'multi-area: tidak ada <a> nonaktif');
        ok(await spans.count() > 0, `multi-area: ada <span is-disabled> (${await spans.count()})`);
        if (await spans.count()) {
            const st = await spans.first().evaluate((el) => ({ tag: el.tagName, href: el.getAttribute('href'), aria: el.getAttribute('aria-disabled'), tab: el.getAttribute('tabindex'), cursor: getComputedStyle(el).cursor }));
            ok(st.tag === 'SPAN' && st.href === null && st.aria === 'true' && st.tab === '-1' && st.cursor === 'default', `multi-area nonaktif: <span> tanpa href (${JSON.stringify(st)})`);
            await spans.first().click({ force: true }).catch(() => {});
            await page.waitForTimeout(500);
            ok((await url(page)) === mUrl && (await cardCount(page)) === mCount, 'multi-area: klik opsi nonaktif → URL & kartu tetap');
        }
    } else {
        // HP: buka sheet Filter → area 0-hasil & band 0-hasil: <button disabled> tanpa wire:click.
        await page.locator('.mfilter').click();
        await page.waitForSelector('.sheet', { timeout: 5000 });
        await page.waitForTimeout(400);
        const sUrl = await url(page);
        const sCount = await cardCount(page);
        const disBtn = page.locator('.sheet button.chip.is-disabled').first();
        ok(await disBtn.count() === 1, 'sheet HP: ada opsi is-disabled');
        if (await disBtn.count()) {
            const st = await disBtn.evaluate((el) => ({ tag: el.tagName, disabled: el.disabled, click: el.hasAttribute('wire:click'), aria: el.getAttribute('aria-disabled'), cursor: getComputedStyle(el).cursor }));
            ok(st.tag === 'BUTTON' && st.disabled === true && st.click === false && st.aria === 'true', `sheet HP nonaktif: <button disabled> tanpa wire:click (${JSON.stringify(st)})`);
            ok(st.cursor === 'default', `sheet HP nonaktif: cursor default (${st.cursor})`);
            await disBtn.click({ force: true }).catch(() => {});
            await page.waitForTimeout(500);
            ok((await url(page)) === sUrl && (await cardCount(page)) === sCount, 'sheet HP: klik opsi nonaktif → URL & kartu tetap');
        }
        // Tutup sheet tanpa menerapkan, lalu uji picker cepat (chip area).
        await page.locator('.scrim').click({ position: { x: 10, y: 10 } });
        await page.waitForTimeout(700);
        const pUrl = await url(page);
        const pCount = await cardCount(page);
        await page.locator('.qchip').first().click();
        await page.waitForTimeout(500);
        const pdis = page.locator('.qpick button.chip.is-disabled').first();
        ok(await pdis.count() === 1, 'picker cepat HP: ada opsi is-disabled');
        if (await pdis.count()) {
            const st = await pdis.evaluate((el) => ({ tag: el.tagName, disabled: el.disabled, click: el.hasAttribute('wire:click'), aria: el.getAttribute('aria-disabled'), cursor: getComputedStyle(el).cursor }));
            ok(st.tag === 'BUTTON' && st.disabled === true && st.click === false && st.aria === 'true' && st.cursor === 'default', `picker cepat nonaktif: <button disabled> tanpa wire:click, cursor default (${JSON.stringify(st)})`);
            await pdis.click({ force: true }).catch(() => {});
            await page.waitForTimeout(500);
            ok((await url(page)) === pUrl && (await cardCount(page)) === pCount, 'picker cepat HP: klik opsi nonaktif → URL & kartu tetap');
        }
    }
    ok(errors.length === 0, `${name} ${label}: opsi nonaktif tanpa error JS` + (errors.length ? ': ' + errors.slice(0, 3).join(' | ') : ''));
    await ctx.close();
}

for (const [name, type] of [['Chromium', chromium], ['WebKit', webkit]]) {
    if (only && only !== name.toLowerCase()) continue;
    const browser = await type.launch();
    try {
        await sortFlow(browser, name, { width: 1280, height: 900 }, false);
        await sortFlow(browser, name, { width: 390, height: 844 }, true);
        await noSearchNote(browser, name, { width: 1280, height: 900 }, false);
        await noSearchNote(browser, name, { width: 390, height: 844 }, true);
        await disabledUnclickable(browser, name, { width: 1280, height: 900 }, false);
        await disabledUnclickable(browser, name, { width: 390, height: 844 }, true);
    } finally {
        await browser.close();
    }
}
console.log(failed === 0 ? '\nSEMUA LULUS' : `\n${failed} GAGAL`);
process.exit(failed === 0 ? 0 : 1);
