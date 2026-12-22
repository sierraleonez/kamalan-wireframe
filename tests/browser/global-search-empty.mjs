// Uji browser status kosong pencarian global (card P3c-3) — Playwright di 390px dan 1280px,
// panel header dan halaman /cari, termasuk setelah satu navigasi SPA (wire:navigate).
// Mulai server dengan: scripts/test-server.sh up <wt> 8041
// Jalankan: BASE=http://127.0.0.1:8041 node tests/browser/global-search-empty.mjs [chromium|webkit]
// Butuh server lokal berisi demo katalog (Tests\Support\DemoCatalogSeeder) dan Playwright.
import { chromium, webkit } from 'playwright';
import { mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8041';
const OUT = process.env.SHOTS || '/tmp/opencode/p3c3-shots';
const ENGINE = (process.argv[2] || process.env.ENGINE || 'chromium').toLowerCase();
const launcher = ENGINE === 'webkit' ? webkit : chromium;
mkdirSync(OUT, { recursive: true });

let failed = 0;
let passed = 0;
const ok = (cond, msg) => {
    if (cond) { passed++; console.log('  ok   ' + msg); }
    else { failed++; console.log('  FAIL ' + msg); }
};

async function openPage(browser, { width, height }) {
    const ctx = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 1 });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/ERR_FAILED|ERR_ABORTED|Failed to load resource/.test(m.text())) errors.push('console: ' + m.text()); });
    await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    return { ctx, page, errors };
}
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
const shot = (page, name) => page.screenshot({ path: `${OUT}/${ENGINE}-${name}.png`, fullPage: false });

async function closePanel(page, width) {
    // Desktop: klik di luar panel (fokus bisa saja sudah pindah ke tombol di dalam panel, jadi Esc
    // dari input tidak selalu sampai ke @keydown.escape). HP: tombol kembali.
    if (width >= 1024) await page.mouse.click(5, 5);
    else await page.locator('[data-gs-back]').click();
    await page.waitForFunction(() => {
        const pop = document.querySelector('.gs-pop');
        return !pop || pop.getClientRects().length === 0;
    });
}
async function openPanel(page, width) {
    if (width >= 1024) {
        await page.locator('#gs-q').click();
    } else {
        await page.locator('.nsearch-btn').click();
    }
    await page.waitForSelector('.gs-pop:visible');
}
async function typeInPanel(page, width, text) {
    await openPanel(page, width);
    const sel = width >= 1024 ? '#gs-q' : '#gs-qp';
    await page.locator(sel).fill(text);
    await page.locator(sel).dispatchEvent('input');
}

// Panel header: saran → klik menjalankan pencarian; tips + grid + CTA; "Ada N hasil di …" → pindah chip.
async function panel(browser, width, height, label, afterSpa = false) {
    console.log(`\n== ${ENGINE} ${label}: panel header ${width}${afterSpa ? ' (setelah SPA)' : ''} ==`);
    const { ctx, page, errors } = await openPage(browser, { width, height });
    await page.goto(BASE + '/');
    await page.waitForSelector('.nav-right [data-gs][data-gs="on"]');
    await page.evaluate(() => localStorage.clear());
    if (afterSpa) {
        // Satu navigasi SPA: beranda → halaman vendor lewat kartu (wire:navigate). Panel dipasang ulang
        // dari salinan HTML #gs-tpl oleh blade.js (template asli sudah dihapus dari DOM).
        const card = page.locator('a.card[href][wire\\:navigate], a.thumb-wrap[wire\\:navigate]').first();
        const href = await card.getAttribute('href');
        await Promise.all([page.waitForURL((u) => u.pathname === href && u.pathname !== '/'), card.click()]);
        await page.waitForFunction(() => !!document.querySelector('.nav-right [data-gs][data-gs="on"]'));
        ok(await page.locator('.nav-right [data-gs]').count() === 1, 'satu panel header setelah SPA');
        ok(await page.locator('#gs-tpl').count() === 0, '#gs-tpl tidak tertinggal di DOM setelah SPA');
    }

    // a) Tanpa hasil, ada saran: "ballrom" → "ballroom".
    await typeInPanel(page, width, 'ballrom');
    await page.waitForSelector('[data-gs-empty]:visible');
    const empty = page.locator('[data-gs-empty]');
    const txt = await empty.innerText();
    ok(txt.includes('Tidak ada hasil untuk "ballrom"'), 'sapaan "Tidak ada hasil untuk \\"ballrom\\""');
    ok(await page.locator('[data-gs-suggest]:visible').count() === 1, 'baris "Maksud kamu:" tampil');
    ok((await page.locator('[data-gs-suggest]').innerText()).replace(/\s+/g, ' ').trim() === 'Maksud kamu: ballroom?', 'teks saran = "Maksud kamu: ballroom?"');
    ok(await page.locator('[data-gs-suggest] b [data-gs-suggest-link]').innerText() === 'ballroom', 'saran di dalam <b>');
    ok(await page.locator('[data-gs-tips] li').count() === 3, '3 tips');
    ok(txt.includes('Periksa ejaan') && txt.includes('lebih sedikit') && txt.includes('kategori atau area'), 'isi 3 tips');
    ok(await page.locator('[data-gs-elsewhere]:visible').count() === 0, 'tanpa "Ada N hasil" saat tidak ada jenis acara lain');
    const gridWedding = await page.locator('[data-gs-grid="wedding"]:visible .gs-cat').evaluateAll((els) => els.map((e) => e.getAttribute('href')));
    ok(gridWedding.length > 0 && gridWedding.every((h) => /^\/wedding\//.test(h)), 'grid kategori Wedding tampil (' + gridWedding.length + ' ubin)');
    ok(gridWedding.includes('/wedding/venue') && gridWedding.includes('/wedding/catering'), 'ubin memakai tautan kategori Wedding');
    ok(await page.locator('[data-gs-grid]:not([data-gs-grid="wedding"]):visible').count() === 0, 'grid jenis acara lain tersembunyi');
    const demand = page.locator('a[data-gs-demand]:visible');
    ok(await demand.innerText() === 'Biar kami carikan →' && (await demand.getAttribute('href')) === '/kasih-tau-kami?cari=ballrom', 'CTA "Biar kami carikan" terisi q');
    ok(await overflow(page) <= 0, 'tanpa overflow horizontal');
    await shot(page, `${width}-panel-suggest${afterSpa ? '-spa' : ''}`);

    // Klik saran → pencarian "ballroom" dijalankan di panel yang sama (chip tetap).
    await page.locator('[data-gs-suggest-link]').click();
    await page.waitForSelector('.gs-grp');
    ok(await page.locator('[data-gs-empty]:visible').count() === 0, 'setelah klik saran: hasil tampil, status kosong hilang');
    ok(await page.locator('[data-gs-suggest]:visible').count() === 0, 'saran hilang setelah kueri punya hasil');
    const inpVal = await page.locator(width >= 1024 ? '#gs-q' : '#gs-qp').inputValue();
    ok(inpVal === 'ballroom', 'kolom cari berisi "ballroom" setelah klik saran');
    ok((await page.locator('.gs-grp').first().innerText()).length > 0, 'hasil "ballroom" dirender');
    ok(await page.locator('#gs-all').getAttribute('href') === '/cari?q=ballroom', 'Semua: Lihat semua → /cari?q=ballroom (' + (await page.locator('#gs-all').getAttribute('href')) + ')');
    ok(await page.locator('[data-gs-tips]:visible').count() === 0, 'tips/grid tidak tampil saat ada hasil');
    await closePanel(page, width);

    // b) "Ada N hasil di {Type} →": "dokumentasi" + chip Social Gathering (0 hasil di sana, ada di Wedding).
    // Pertama pilih chip Social Gathering lalu cari "dokumentasi".
    await typeInPanel(page, width, 'dokumentasi');
    await page.waitForSelector('.gs-grp, [data-gs-empty]:visible');
    // Pilih chip Social Gathering, lalu tunggu keadaan selesai: di chip ini "dokumentasi" tidak punya hasil
    // (status kosong + "Ada N hasil"); kalau chip sudah aktif (mis. dari ?type=), langsung cari ulang.
    await page.waitForFunction(() => {
        const pop = document.querySelector('.gs-pop');
        return pop && pop.querySelector('.gs-chips [data-type="social-gathering"]')?.getAttribute('aria-checked') === 'true';
    }).catch(() => {});
    if (await page.locator('.gs-chips [data-type="social-gathering"]').getAttribute('aria-checked') !== 'true') {
        // Chip bisa terklip di HP (scroll horizontal); klik lewat evaluate di overlay.
        await page.locator('.gs-chips [data-type="social-gathering"]').evaluate((el) => el.click());
    }
    await page.waitForSelector('[data-gs-empty]:visible');
    const elseEl = page.locator('[data-gs-elsewhere]:visible');
    ok(await elseEl.count() === 1, '"Ada N hasil di {Type} →" tampil');
    ok((await elseEl.innerText()) === 'Ada 30 hasil di Wedding →', 'teks "Ada 30 hasil di Wedding →" (' + (await elseEl.innerText()) + ')');
    ok(await page.locator('[data-gs-empty-h]').innerText() === 'Tidak ada hasil untuk "dokumentasi"', 'sapaan tanpa hasil');
    const gridKeys = await page.locator('[data-gs-grid]:visible').evaluateAll((els) => els.map((e) => e.dataset.gsGrid));
    ok(gridKeys.length === 1 && gridKeys[0] === 'social-gathering', 'grid kategori = jenis acara aktif (Social Gathering)');
    ok((await page.locator('[data-gs-grid="social-gathering"]:visible .gs-cat').first().getAttribute('href')) === '/social-gathering/venue', 'ubin memakai /social-gathering/venue');
    await shot(page, `${width}-panel-elsewhere${afterSpa ? '-spa' : ''}`);

    // Klik "Ada 30 hasil di Wedding →" → chip pindah ke Wedding + pencarian ulang menampilkan hasil.
    await elseEl.click();
    await page.waitForSelector('.gs-grp');
    ok(await page.locator('[data-gs-empty]:visible').count() === 0, 'setelah klik "Ada N hasil": hasil tampil');
    ok(await page.locator('.gs-chips [data-type="wedding"]').getAttribute('aria-checked') === 'true', 'chip pindah ke Wedding');
    const grpCount = await page.locator('.gs-grp').count();
    ok(grpCount > 0, 'hasil "dokumentasi" di Wedding dirender (' + grpCount + ' blok)');
    await closePanel(page, width);

    // c) Kueri dengan hasil → tidak ada saran/status kosong.
    await typeInPanel(page, width, 'ballroom');
    await page.waitForSelector('.gs-grp');
    ok(await page.locator('[data-gs-empty]:visible').count() === 0 && await page.locator('[data-gs-suggest]:visible').count() === 0, 'kueri berhasil: tanpa saran/status kosong');
    await closePanel(page, width);

    // d) q berisi HTML tidak pernah jadi HTML di panel (x-text).
    await page.evaluate(() => window.__xss = 0);
    await typeInPanel(page, width, '<img src=x onerror="window.__xss=1">');
    await page.waitForSelector('[data-gs-empty]:visible');
    ok(await page.locator('[data-gs-empty] img').count() === 0, 'q berisi HTML tidak menjadi elemen <img>');
    ok((await page.locator('[data-gs-empty-h]').innerText()).startsWith('Tidak ada hasil untuk "<img src=x'), 'q tampil sebagai teks biasa');
    ok(await page.evaluate(() => window.__xss === 0), 'handler onerror tidak jalan');
    await shot(page, `${width}-panel-xss${afterSpa ? '-spa' : ''}`);

    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

// Halaman /cari: status kosong, saran, "Ada N hasil", tips, grid, CTA, chip, q ber-HTML.
// Dimuat sekali per lebar (satu permintaan /cari per halaman); perpindahan antar-keadaan memakai
// klik tautan/chip/saran seperti pengunjung — juga menghemat jatah 60 permintaan/menit rute /cari
// yang dipakai bersama seluruh rangkaian uji (panel + /cari + alur SPA).
async function cari(browser, width, height, label) {
    console.log(`\n== ${ENGINE} ${label}: /cari ${width} ==`);
    const { ctx, page, errors } = await openPage(browser, { width, height });
    await page.evaluate(() => localStorage.clear()).catch(() => {});

    // a) "ballrom" → saran "Maksud kamu: ballroom?" + tips + grid Wedding + CTA terisi q.
    await page.goto(BASE + '/cari?q=ballrom');
    await page.waitForSelector('[data-cari-empty]');
    const empty = page.locator('[data-cari-empty]');
    const txt = await empty.innerText();
    ok(txt.includes('Tidak ada hasil untuk "ballrom"'), 'sapaan tanpa hasil di /cari');
    const sugLink = page.locator('[data-cari-suggest-link]');
    ok(await sugLink.count() === 1 && (await sugLink.innerText()) === 'ballroom', 'saran "ballroom" tertaut');
    ok((await page.locator('[data-cari-suggest-line]').innerText()).replace(/\s+/g, ' ').trim() === 'Maksud kamu: ballroom?', 'baris "Maksud kamu: ballroom?"');
    ok(await page.locator('.cari-empty .cari-tips li').count() === 3, '3 tips di /cari');
    ok(await page.locator('.cari-empty .cari-tips li').nth(0).innerText() === 'Periksa ejaan kata kuncinya.' && await page.locator('.cari-empty .cari-tips li').nth(1).innerText() === 'Coba kata yang lebih sedikit.' && await page.locator('.cari-empty .cari-tips li').nth(2).innerText() === 'Gunakan nama kategori atau area.', 'isi 3 tips');
    const cats = page.locator('[data-cari-empty] .cats .cat');
    ok(await cats.count() === 7, 'grid ubin kategori tampil (7 ubin Wedding)');
    const catHrefs = await cats.evaluateAll((els) => els.map((e) => e.getAttribute('href')));
    ok(catHrefs.every((h) => /^\/wedding\//.test(h)) && catHrefs.includes('/wedding/venue'), 'ubin grid = kategori Wedding');
    const demand = page.locator('[data-cari-demand]');
    ok((await demand.innerText()) === 'Biar kami carikan →' && (await demand.getAttribute('href')) === '/kasih-tau-kami?cari=ballrom', 'CTA "Biar kami carikan" ke /kasih-tau-kami?cari=ballrom');
    ok(await page.locator('.cari-chips .gs-chip.on').innerText() === 'Semua', 'chip aktif = Semua');
    ok(await overflow(page) <= 0, 'tanpa overflow horizontal');
    await shot(page, `${width}-cari-empty-suggest`);

    // Klik saran → halaman /cari?q=ballroom dengan hasil.
    await sugLink.click();
    await page.waitForSelector('[data-cari-results]');
    ok(page.url().includes('/cari?q=ballroom'), 'klik saran → /cari?q=ballroom (' + page.url() + ')');
    ok(await page.locator('[data-cari-empty]').count() === 0 && await page.locator('[data-cari-results]').isVisible(), 'hasil "ballroom" tampil, status kosong hilang');
    ok(await page.locator('.cari-all').count() === 0, 'Semua: tanpa tautan Lihat semua (halaman ini sendiri, card #36)');
    ok(await page.locator('.cari-chips .gs-chip.on').innerText() === 'Semua', 'chip tetap Semua di hasil');
    await shot(page, `${width}-cari-results`);

    // b) "dokumentasi" + chip Social Gathering → "Ada 30 hasil di Wedding →" + grid Social Gathering.
    // Dimuat dari /cari?q=ballrom lewat satu permintaan lagi (total 2 per /cari()).
    await page.goto(BASE + '/cari?q=dokumentasi&type=social-gathering');
    await page.waitForSelector('[data-cari-empty]');
    const elseEl = page.locator('[data-cari-elsewhere]');
    ok(await elseEl.count() === 1 && (await elseEl.innerText()) === 'Ada 30 hasil di Wedding →', '"Ada 30 hasil di Wedding →" di /cari');
    ok((await page.locator('.cari-chips .gs-chip.on').innerText()) === 'Social Gathering', 'chip Social Gathering aktif');
    ok(await page.locator('.cari-empty .cari-tips li').count() === 3 && await page.locator('[data-cari-empty] .cats .cat').count() === 5, 'tips + grid tetap tampil (5 kategori Social Gathering)');
    const sg = await page.locator('[data-cari-empty] .cats .cat').evaluateAll((els) => els.map((e) => e.getAttribute('href')));
    ok(sg.length === 5 && sg.every((h) => /^\/social-gathering\//.test(h)), 'ubin grid = kategori Social Gathering (' + sg.join(' ') + ')');
    // Klik "Ada 30 hasil di Wedding →" → /cari?q=dokumentasi&type=wedding dengan hasil.
    await elseEl.click();
    await page.waitForSelector('[data-cari-results]');
    ok(page.url().includes('q=dokumentasi') && page.url().includes('type=wedding'), 'klik → /cari?q=dokumentasi&type=wedding');
    ok(await page.locator('.cari-chips .gs-chip.on').innerText() === 'Wedding', 'chip Wedding aktif setelah klik');
    ok(await page.locator('[data-cari-count]').innerText() === 'Di Wedding: 30 vendor cocok.', 'jumlah hasil "Di Wedding: 30 vendor cocok."');
    ok(await page.locator('.cari-all').getAttribute('href') === '/wedding/vendor?q=dokumentasi', 'Lihat semua → /wedding/vendor?q=dokumentasi');

    // c) Chip Semua → kueri "dokumentasi" punya hasil (tanpa saran / tanpa "Ada N hasil").
    await page.locator('.cari-chips a.gs-chip', { hasText: 'Semua' }).click();
    await page.waitForSelector('[data-cari-results]');
    ok(page.url().includes('q=dokumentasi') && !page.url().includes('type='), 'klik chip Semua → /cari?q=dokumentasi');
    ok(await page.locator('.cari-empty').count() === 0 && await page.locator('[data-cari-suggest], [data-cari-elsewhere]').count() === 0, 'kueri berhasil di Semua: tanpa status kosong, saran, atau "Ada N hasil"');

    // d) Klik CTA → /kasih-tau-kami?cari=<q> dengan textarea terisi.
    await page.goto(BASE + '/cari?q=ballrom');
    await page.waitForSelector('[data-cari-demand]');
    await Promise.all([page.waitForURL(/\/kasih-tau-kami/), page.locator('[data-cari-demand]').click()]);
    ok(page.url().includes('/kasih-tau-kami?cari=ballrom'), 'CTA → /kasih-tau-kami?cari=ballrom');
    const area = page.locator('textarea').first();
    ok((await area.inputValue()) === 'ballrom', 'textarea "Yang kamu cari" terisi q ("ballrom")');

    // e) Tanpa hasil & tanpa saran: "zzzzqqqq" → tips + grid Wedding + CTA, tanpa saran / "Ada N hasil".
    // (q berisi HTML di /cari diverifikasi di GlobalSuggestTest — halaman /cari sudah meng-escape q;
    // di browser cukup lewat panel header, lihat panel().)
    await page.goto(BASE + '/cari?q=zzzzqqqq');
    await page.waitForSelector('[data-cari-empty]');
    ok(await page.locator('[data-cari-suggest]').count() === 0, 'tanpa saran untuk "zzzzqqqq"');
    ok(await page.locator('.cari-empty .cari-tips li').count() === 3 && await page.locator('[data-cari-empty] .cats .cat').count() === 7, 'tips + grid Wedding tetap tampil');
    ok(await page.locator('[data-cari-elsewhere]').count() === 0, 'tanpa "Ada N hasil"');
    await shot(page, `${width}-cari-empty-plain`);

    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

// Satu alur penuh: beranda → ketik "ballrom" di panel → navigasi SPA ke /cari lewat "Lihat semua"? Tidak:
// status kosong tidak punya "Lihat semua". Alur: /cari?q=ballrom → klik saran → hasil → klik kartu vendor (SPA)
// → panel header tetap jalan dan status kosongnya (setelah SPA) bekerja.
async function spaFlow(browser, width, height, label) {
    console.log(`\n== ${ENGINE} ${label}: alur SPA ${width} ==`);
    const { ctx, page, errors } = await openPage(browser, { width, height });
    await page.goto(BASE + '/cari?q=ballrom');
    await page.waitForSelector('[data-cari-empty]');
    await page.locator('[data-cari-suggest-link]').click();
    await page.waitForSelector('[data-cari-results]');
    ok(page.url().includes('/cari?q=ballroom'), 'saran → hasil di /cari');
    // Klik baris hasil pertama yang menaut ke halaman vendor (SPA wire:navigate) bila ada; kalau tidak, logo ke beranda.
    const spaLink = page.locator('a.brand-logo').first();
    ok(await spaLink.count() > 0, 'ada tautan wire:navigate di halaman hasil');
    const href = await spaLink.getAttribute('href');
    await Promise.all([page.waitForURL((u) => u.pathname === href), spaLink.click()]);
    await page.waitForFunction(() => !!document.querySelector('.nav-right [data-gs][data-gs="on"]'));
    ok(await page.locator('.nav-right [data-gs]').count() === 1, 'setelah navigasi SPA: satu panel header');
    ok(await page.locator('#gs-tpl').count() === 0, '#gs-tpl tidak tertinggal');
    await typeInPanel(page, width, 'ballrom');
    await page.waitForSelector('[data-gs-empty]:visible');
    ok((await page.locator('[data-gs-suggest]').innerText()).replace(/\s+/g, ' ').trim() === 'Maksud kamu: ballroom?', 'saran tampil di panel setelah SPA');
    ok(await page.locator('[data-gs-grid="wedding"]:visible .gs-cat').count() > 0, 'grid kategori tersalin utuh setelah SPA');
    await page.locator('[data-gs-suggest-link]').click();
    await page.waitForSelector('.gs-grp');
    ok(await page.locator('.gs-grp').count() > 0, 'klik saran setelah SPA menampilkan hasil');
    await shot(page, `${width}-spa-after-suggest`);
    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}

// Card #38: panel desktop 1366x768 tanpa hasil — chip jenis acara tampak utuh (membungkus, tanpa geser horizontal),
// badan panel bisa di-scroll (roda mouse + keyboard) sampai tile kategori terakhir dan CTA, dan dasar panel tidak melewati layar.
async function overflowDesktop(browser) {
    console.log(`\n== ${ENGINE} desktop 1366x768: panel tidak meluap ==`);
    const { ctx, page, errors } = await openPage(browser, { width: 1366, height: 768 });
    await page.goto(BASE + '/');
    await page.waitForSelector('.nav-right [data-gs][data-gs="on"]');
    await page.evaluate(() => localStorage.clear());
    await typeInPanel(page, 1366, 'zzqx');
    await page.waitForSelector('[data-gs-empty]:visible');
    await page.waitForSelector('[data-gs-grid] .gs-cat');
    const popBox = async () => page.locator('.gs-pop').evaluate((el) => { const r = el.getBoundingClientRect(); return { top: r.top, bottom: r.bottom, left: r.left, right: r.right }; });
    const box = await popBox();
    ok(box.bottom <= 768, `dasar panel (${Math.round(box.bottom)}) <= tinggi layar 768`);
    const chips = await page.locator('.gs-chip').evaluateAll((els) => els.map((el) => { const r = el.getBoundingClientRect(); const p = el.parentElement.getBoundingClientRect(); return { l: r.left >= p.left - 0.5, r: r.right <= p.right + 0.5, vis: r.width > 0 && r.height > 0 }; }));
    ok(chips.length > 1 && chips.every((c) => c.l && c.r && c.vis), `semua ${chips.length} chip jenis acara tampak utuh di baris chip`);
    ok(await page.locator('.gs-chips').evaluate((el) => el.scrollWidth <= el.clientWidth), 'baris chip tanpa geser horizontal');
    const scr = page.locator('.gs-scroll');
    ok(await scr.evaluate((el) => el.scrollHeight > el.clientHeight), 'badan panel lebih tinggi dari area tampil (perlu scroll)');
    const inside = (loc) => loc.evaluate((el) => { const r = el.getBoundingClientRect(); const s = document.querySelector('.gs-scroll').getBoundingClientRect(); return r.top >= s.top - 0.5 && r.bottom <= s.bottom + 0.5; });
    const lastTile = page.locator('[data-gs-grid] .gs-cat').last();
    const cta = page.locator('[data-gs-demand]');
    // Roda mouse di atas badan panel menggulir badan panel (bukan halaman).
    const pageY0 = await page.evaluate(() => window.scrollY);
    await scr.hover();
    await page.mouse.wheel(0, 2000);
    await page.waitForTimeout(400);
    ok(await scr.evaluate((el) => el.scrollTop > 0), 'roda mouse menggulir badan panel');
    ok(await page.evaluate(() => window.scrollY) === pageY0, 'halaman di belakang tidak ikut tergulir');
    ok(await inside(lastTile), 'tile kategori terakhir tampak penuh di dalam panel setelah digulir');
    ok(await inside(cta), 'CTA "Biar kami carikan" tampak penuh di dalam panel setelah digulir');
    // Keyboard: gulir balik ke atas, lalu fokus ke CTA lewat Tab/scrollIntoView bawaan fokus.
    await scr.evaluate((el) => { el.scrollTop = 0; });
    await cta.focus();
    await page.waitForTimeout(200);
    ok(await inside(cta), 'fokus keyboard ke CTA membawanya ke dalam area tampil');
    // Tiap chip dipilih: dasar panel tetap di dalam layar dan chip tetap utuh.
    const n = await page.locator('.gs-chip').count();
    for (let i = 1; i < n; i++) {
        await page.locator('.gs-chip').nth(i).click();
        await page.waitForTimeout(500);
        const b = await popBox();
        const name = (await page.locator('.gs-chip').nth(i).innerText()).trim();
        ok(b.bottom <= 768, `chip "${name}": dasar panel ${Math.round(b.bottom)} <= 768`);
    }
    await shot(page, '1366-overflow');
    await ctx.close();
    ok(errors.length === 0, 'tanpa error JS: ' + errors.join(' | '));
}
const browser = await launcher.launch();
try {
    if (process.env.ONLY === 'overflow') { await overflowDesktop(browser); } else {
    await panel(browser, 1280, 900, 'desktop');
    await panel(browser, 390, 844, 'hp');
    await panel(browser, 1280, 900, 'desktop', true);
    await panel(browser, 390, 844, 'hp', true);
    await cari(browser, 1280, 900, 'desktop');
    await cari(browser, 390, 844, 'hp');
    await spaFlow(browser, 1280, 900, 'desktop');
    await spaFlow(browser, 390, 844, 'hp');
    await overflowDesktop(browser);
    }
} catch (e) {
    failed++;
    console.log('  FAIL exception: ' + (e && e.stack ? e.stack : e));
} finally {
    await browser.close();
}
console.log(`\n${ENGINE}: ${passed} lulus, ${failed} gagal`);
process.exit(failed ? 1 : 0);
