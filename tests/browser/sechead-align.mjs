// Uji perataan tautan "more" pada .sec-head — Playwright di 320/360/390/414px (ponsel) dan 1280px (desktop).
// Mulai server dengan: scripts/test-server.sh up <wt> && BASE=http://127.0.0.1:8042 node tests/browser/sechead-align.mjs [chromium|webkit]
// Halaman: '/' dan tiap halaman jenis acara (slug dibaca dari database/data/catalog.json).
// Ponsel (<=799px): tautan a.more satu baris dengan h2 (link.top < h2.bottom dan link.bottom > h2.top),
// pusat vertikalnya dalam 2px dari pusat kotak penuh h2, tidak menimpa judul secara horizontal
// (link.left >= h2.right - 0.5), tinggi target sentuh >= 40px, dan h2 tetap >= 50% lebar konten .sec-head.
// Tautan "more" boleh membungkus ke 2 baris (label panjang, max-width 44%): lebar tautan <= 44% + 1px.
// Tanpa .intro, jarak dari tepi bawah .sec-head (termasuk padding) ke sibling berikutnya harus sama
// dengan base c14519a +-1px (nilai base dicatat di BASE_GAPS; lihat scripts/record di komentar atas).
// Di tiap halaman jenis acara, tiap tombol .vtab di bagian vendor diklik bergantian dan header bagian
// itu diukur ulang setelah teks a.more berubah.
// Semua lebar: tidak ada anak .sec-head yang menjorok keluar bawah .sec-head (bottom <= bottom + 0.5),
// dan .sec-head tidak menimpa elemen sibling sesudahnya (bottom <= top sibling berikutnya).
// Desktop 1280: mencetak rect a.more dan h2 supaya bisa dibandingkan dengan base (tanpa assertion).
import { readFileSync } from 'node:fs';
import { chromium, webkit } from 'playwright';

const BASE = process.env.BASE || 'http://127.0.0.1:8042';
const PHONES = [320, 360, 390, 414];
const DESKTOP = 1280;

// Slug jenis acara dari katalog (sama dengan tabel occasions hasil seeder).
const TYPES = JSON.parse(readFileSync(new URL('../../database/data/catalog.json', import.meta.url), 'utf8'))
    .occasions.map((o) => o.slug);
const PAGES = ['/', ...TYPES.map((t) => '/' + t)];

// Jarak (px) tepi bawah .sec-head (termasuk padding) ke top sibling berikutnya pada base c14519a,
// diukur di Chromium pada 320/360/390/414 (tinggi 800), per halaman. Kunci: `${width} ${path} [${i}]`.
// Hanya header tanpa .intro yang dicatat; head ber-.intro tidak berubah dan tidak dibandingkan.
const BASE_GAPS = {
    '320 / [3]': 20,
    '320 / [4]': 20,
    '320 /wedding [0]': 20,
    '320 /wedding [2]': 20,
    '320 /wedding [3]': 20,
    '320 /corporate [0]': 20,
    '320 /corporate [2]': 20,
    '320 /corporate [3]': 20,
    '320 /ulang-tahun [0]': 20,
    '320 /ulang-tahun [1]': 20,
    '320 /baby-kids [0]': 20,
    '320 /baby-kids [1]': 20,
    '320 /social-gathering [0]': 20,
    '320 /social-gathering [1]': 20,
    '320 /perayaan [0]': 20,
    '320 /perayaan [1]': 20,
    '360 / [3]': 20,
    '360 / [4]': 20,
    '360 /wedding [0]': 20,
    '360 /wedding [2]': 20,
    '360 /wedding [3]': 20,
    '360 /corporate [0]': 20,
    '360 /corporate [2]': 20,
    '360 /corporate [3]': 20,
    '360 /ulang-tahun [0]': 20,
    '360 /ulang-tahun [1]': 20,
    '360 /baby-kids [0]': 20,
    '360 /baby-kids [1]': 20,
    '360 /social-gathering [0]': 20,
    '360 /social-gathering [1]': 20,
    '360 /perayaan [0]': 20,
    '360 /perayaan [1]': 20,
    '390 / [3]': 20,
    '390 / [4]': 20,
    '390 /wedding [0]': 20,
    '390 /wedding [2]': 20,
    '390 /wedding [3]': 20,
    '390 /corporate [0]': 20,
    '390 /corporate [2]': 20,
    '390 /corporate [3]': 20,
    '390 /ulang-tahun [0]': 20,
    '390 /ulang-tahun [1]': 20,
    '390 /baby-kids [0]': 20,
    '390 /baby-kids [1]': 20,
    '390 /social-gathering [0]': 20,
    '390 /social-gathering [1]': 20,
    '390 /perayaan [0]': 20,
    '390 /perayaan [1]': 20,
    '414 / [3]': 20,
    '414 / [4]': 20,
    '414 /wedding [0]': 20,
    '414 /wedding [2]': 20,
    '414 /wedding [3]': 20,
    '414 /corporate [0]': 20,
    '414 /corporate [2]': 20,
    '414 /corporate [3]': 20,
    '414 /ulang-tahun [0]': 20,
    '414 /ulang-tahun [1]': 20,
    '414 /baby-kids [0]': 20,
    '414 /baby-kids [1]': 20,
    '414 /social-gathering [0]': 20,
    '414 /social-gathering [1]': 20,
    '414 /perayaan [0]': 20,
    '414 /perayaan [1]': 20,
};

// Header tanpa .intro (hanya ini yang jaraknya dibandingkan dengan base).
const gapKey = (width, path, i) => `${width} ${path} [${i}]`;

// Ukur tiap .sec-head: rect kotak penuh h2, rect a.more (kalau ada), dan batas vertikal header vs
// anak-anaknya / sibling berikutnya. `childBottoms` = bottom tiap elemen anak .sec-head (termasuk
// yang di dalam >div), `nextTop` = top elemen sibling sesudah .sec-head (null kalau tidak ada).
// `contentWidth` = lebar konten .sec-head (tanpa padding), `intro` = ada .intro.

let okCount = 0;
let failCount = 0;
const ok = (cond, msg) => {
    if (cond) { okCount++; console.log('  ok   ' + msg); }
    else { failCount++; console.log('  FAIL ' + msg); }
};
const fmt = (n) => +n.toFixed(2);

// Ukur tiap .sec-head: rect kotak penuh h2, rect a.more (kalau ada), dan batas vertikal header vs
// anak-anaknya / sibling berikutnya. `childBottoms` = bottom tiap elemen anak .sec-head (termasuk
// yang di dalam >div), `nextTop` = top elemen sibling sesudah .sec-head (null kalau tidak ada).
const measure = (page, vendorOnly = false) => page.evaluate((vendorOnly) => {
    const out = [];
    const r = (b) => ({ left: b.left, right: b.right, top: b.top, bottom: b.bottom, width: b.width, height: b.height });
    for (const head of document.querySelectorAll(vendorOnly ? '#vendor .sec-head' : '.sec-head')) {
        const h2 = head.querySelector('h2');
        const more = head.querySelector('a.more');
        if (!h2) continue;
        const hb = head.getBoundingClientRect();
        const item = {
            title: h2.textContent.trim(),
            more: more ? more.textContent.trim() : '',
            head: r(hb),
            hasMore: Boolean(more),
            intro: Boolean(head.querySelector('.intro')),
            contentWidth: (() => { const cs = getComputedStyle(head); return hb.width - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight); })(),
            childBottoms: [],
            nextTop: null,
        };
        if (more) {
            const range = document.createRange();
            range.selectNodeContents(h2);
            const rects = [...range.getClientRects()].filter((b) => b.width > 0 && b.height > 0);
            const lrects = [...range.getClientRects()].filter((b) => b.width > 0 && b.height > 0);
            item.h2 = r(h2.getBoundingClientRect());
            item.link = r(more.getBoundingClientRect());
            item.lines = rects.length;
            // Baris-baris teks tautan (kotak teks via Range). Range per node teks supaya panah "→"
            // (node terpisah) tidak dihitung sebagai baris tambahan; rentang yang top-nya sama digabung.
            item.linkTextRects = [];
            const walker = document.createTreeWalker(more, NodeFilter.SHOW_TEXT);
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
                if (!node.textContent.trim()) continue;
                const nr = document.createRange();
                nr.selectNodeContents(node);
                for (const b of nr.getClientRects()) {
                    if (b.width <= 0 || b.height <= 0) continue;
                    const rr = r(b);
                    const sameLine = item.linkTextRects.find((q) => Math.abs(q.top - rr.top) < 2);
                    if (sameLine) {
                        sameLine.left = Math.min(sameLine.left, rr.left);
                        sameLine.right = Math.max(sameLine.right, rr.right);
                        sameLine.top = Math.min(sameLine.top, rr.top);
                        sameLine.bottom = Math.max(sameLine.bottom, rr.bottom);
                    } else {
                        item.linkTextRects.push(rr);
                    }
                }
            }
        }
        // Semua elemen anak .sec-head (termasuk >div, h2, a.more, p.eyebrow, p.intro).
        // Catatan: kotak teks (Range) tidak dipakai di sini — di WebKit rect baris teks memakai
        // font ascent/descent font pengganti (33-37px) yang lebih tinggi dari line-height kotak
        // elemen (25-27.5px), jadi rect itu melewati bottom elemen di bawah .5px secara normal.
        for (const el of head.querySelectorAll('*')) {
            const b = el.getBoundingClientRect();
            item.childBottoms.push({ tag: el.tagName.toLowerCase() + (el.className ? '.' + String(el.className).trim().split(/\s+/).join('.') : ''), bottom: b.bottom });
        }
        // Sibling elemen berikutnya dari .sec-head (elemen yang benar-benar terlihat).
        let next = head.nextElementSibling;
        while (next && getComputedStyle(next).display === 'none') next = next.nextElementSibling;
        if (next) item.nextTop = next.getBoundingClientRect().top;
        out.push(item);
    }
    return out;
}, vendorOnly);

// Klik tiap tombol .vtab di bagian #vendor bergantian; setelah tiap klik tunggu teks a.more berubah,
// lalu ukur ulang header bagian itu. Mengembalikan [{ click, label, item }] untuk tiap tab.
const vendorTabHeaders = async (page) => {
    const count = await page.locator('#vendor .vtab').count();
    if (count === 0) return [];
    const moreText = () => page.evaluate(() => document.querySelector('#vendor .sec-head a.more')?.textContent.trim() ?? '');
    const out = [];
    for (let n = 0; n < count; n++) {
        const before = await moreText();
        const button = page.locator('#vendor .vtab').nth(n);
        await button.click();
        // Tab yang sudah aktif (tab pertama saat muat) tidak mengubah teks; tunggu perubahan hanya bila teks berbeda.
        await page.waitForFunction((prev) => {
            const el = document.querySelector('#vendor .sec-head a.more');
            return el && el.textContent.trim() !== prev;
        }, before, { timeout: 5000 }).catch(() => {});
        await page.waitForTimeout(100);
        out.push({ click: n, label: (await button.textContent()).trim(), item: (await measure(page, true))[0] });
    }
    return out;
};

// Label a.more terpanjang yang tampil di 320px (menurut jumlah karakter) + lebar kotak tautannya yang dirender.
let longest = { text: '', width: 0, where: '' };
const noteLongest = (it, where) => {
    if (it.more.length > longest.text.length) longest = { text: it.more, width: it.link.width, where };
};

// Batas lebar tautan: max-width 44% dari baris grid (konten .sec-head), toleransi 1px.
const LINK_MAX_PCT = 44;

const checkHeader = (it, label, phone, width, path, idx, vendorIndex = -1) => {
    // Anak-anak .sec-head tidak boleh menjorok keluar bawah header (mis. .intro absolut).
    const worst = it.childBottoms.reduce((m, c) => (c.bottom > m.bottom ? c : m), { tag: '-', bottom: -Infinity });
    ok(worst.bottom <= it.head.bottom + 0.5, `${label}: semua anak di dalam .sec-head, anak terbawah ${worst.tag} bottom ${fmt(worst.bottom)} <= head.bottom ${fmt(it.head.bottom)} + 0.5`);
    // Header tidak boleh menimpa elemen sibling berikutnya (konten di bawahnya).
    if (it.nextTop !== null) {
        ok(it.head.bottom <= it.nextTop + 0.5, `${label}: .sec-head bottom ${fmt(it.head.bottom)} <= top sibling berikutnya ${fmt(it.nextTop)} (+0.5)`);
    }
    // Jarak ke sibling berikutnya (tepi bawah .sec-head termasuk padding) sama dengan base +-1px.
    if (phone && it.hasMore && !it.intro && it.nextTop !== null) {
        const g = it.nextTop - it.head.bottom;
        // idx < 0: header vendor diukur ulang setelah klik tab; jarak & ukuran baris sama dengan tab pertama.
        const baseGap = BASE_GAPS[gapKey(width, path, idx < 0 ? vendorIndex : idx)];
        if (baseGap !== undefined) {
            ok(Math.abs(g - baseGap) <= 1, `${label}: jarak ke sibling berikutnya ${fmt(g)} == base ${fmt(baseGap)} +-1`);
        } else {
            ok(false, `${label}: jarak ke sibling berikutnya ${fmt(g)} — tidak ada nilai base untuk ${gapKey(width, path, idx)}`);
        }
    }
    if (phone && it.hasMore) {
        seen++;
        const lc = (it.link.top + it.link.bottom) / 2;
        const hc = (it.h2.top + it.h2.bottom) / 2;
        const d = lc - hc;
        ok(Math.abs(d) <= 2, `${label}: |pusat tautan - pusat kotak h2| <= 2 (${fmt(d)})`);
        ok(it.link.top < it.h2.bottom && it.link.bottom > it.h2.top, `${label}: satu baris dengan h2, link.top ${fmt(it.link.top)} < h2.bottom ${fmt(it.h2.bottom)} dan link.bottom ${fmt(it.link.bottom)} > h2.top ${fmt(it.h2.top)}`);
        ok(it.link.left >= it.h2.right - 0.5, `${label}: tanpa tumpang tindih horizontal, link.left ${fmt(it.link.left)} >= h2.right ${fmt(it.h2.right)} - 0.5`);
        ok(it.link.height >= 40, `${label}: target sentuh >= 40px (${fmt(it.link.height)})`);
        // Tautan boleh membungkus dan lebarnya <= 44% lebar baris grid (max-width 44% - column-gap).
        ok(it.link.width <= (LINK_MAX_PCT / 100) * it.contentWidth + 1, `${label}: lebar tautan ${fmt(it.link.width)} <= ${LINK_MAX_PCT}% lebar konten ${fmt(it.contentWidth)} (${fmt((LINK_MAX_PCT / 100) * it.contentWidth)}) + 1`);
        // Teks tautan tidak menjorok keluar kotaknya (kiri/kanan/atas/bawah).
        const lx0 = Math.min(...it.linkTextRects.map((b) => b.left));
        const lx1 = Math.max(...it.linkTextRects.map((b) => b.right));
        const ly0 = Math.min(...it.linkTextRects.map((b) => b.top));
        const ly1 = Math.max(...it.linkTextRects.map((b) => b.bottom));
        ok(lx0 >= it.link.left - 0.5 && lx1 <= it.link.right + 0.5, `${label}: teks tautan horizontal di dalam kotak (${fmt(lx0)}..${fmt(lx1)} vs ${fmt(it.link.left)}..${fmt(it.link.right)})`);
        ok(ly0 >= it.link.top - 0.5 && ly1 <= it.link.bottom + 0.5, `${label}: teks tautan vertikal di dalam kotak (${fmt(ly0)}..${fmt(ly1)} vs ${fmt(it.link.top)}..${fmt(it.link.bottom)})`);
        // h2 tetap mendapat >= 50% lebar konten .sec-head.
        ok(it.h2.width >= 0.5 * it.contentWidth, `${label}: h2 lebar ${fmt(it.h2.width)} >= 50% lebar konten ${fmt(it.contentWidth)} (${fmt(0.5 * it.contentWidth)})`);
        // Tidak ada yang menggantung keluar .sec-head (kiri/kanan/atas).
        ok(it.link.left >= it.head.left - 0.5 && it.link.right <= it.head.right + 0.5 && it.link.top >= it.head.top - 0.5, `${label}: tautan di dalam .sec-head (${fmt(it.link.left)}..${fmt(it.link.right)} x ${fmt(it.link.top)}..${fmt(it.link.bottom)} vs ${fmt(it.head.left)}..${fmt(it.head.right)})`);
        ok(it.h2.left >= it.head.left - 0.5 && it.h2.right <= it.head.right + 0.5, `${label}: h2 di dalam .sec-head`);
        console.log(`       h2=${JSON.stringify(it.h2)} (${it.lines} rect)\n       more=${JSON.stringify(it.link)} (${it.linkTextRects.length} baris teks)`);
    } else if (!phone && it.hasMore) {
        console.log(`  ${label}`);
        console.log(`    h2   = ${JSON.stringify(it.h2)}`);
        console.log(`    more = ${JSON.stringify(it.link)}`);
    }
};

const ENGINE = (process.argv[2] || process.env.ENGINE || 'chromium').toLowerCase();
const browser = await (ENGINE === 'webkit' ? webkit : chromium).launch();
let seen = 0;
try {
    console.log(`engine: ${ENGINE}  base: ${BASE}  pages: ${PAGES.join(' ')}`);
    const recorded = {};
    for (const width of [...PHONES, DESKTOP]) {
        const phone = width < 800;
        const height = phone ? 800 : 900;
        const ctx = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 1 });
        const page = await ctx.newPage();
        await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
        for (const path of PAGES) {
            await page.goto(BASE + path, { waitUntil: 'load' });
            await page.evaluate(() => document.fonts && document.fonts.ready);
            const items = await measure(page);
            const tag = `${width}px ${path}`;
            if (phone) {
                console.log(`\n== ${tag} (${height}px tinggi) ==`);
                ok(items.length > 0, `${tag}: ada .sec-head dengan h2 (${items.length})`);
            } else {
                console.log(`\n== ${tag} (${height}px tinggi) — cetak rect untuk dibandingkan dengan base ==`);
            }
            for (const [i, it] of items.entries()) {
                const label = `${tag} [${i}] "${it.title}"${it.hasMore ? ` → "${it.more}"` : ''}`;
                checkHeader(it, label, phone, width, path, i);
                if (phone && it.hasMore && !it.intro && it.nextTop !== null) {
                    recorded[gapKey(width, path, i)] = +(it.nextTop - it.head.bottom).toFixed(2);
                }
                if (phone && it.hasMore && width === 320) noteLongest(it, label);
            }
            // Halaman jenis acara: klik tiap tab vendor bergantian dan ukur ulang header bagian itu.
            if (TYPES.some((t) => path === '/' + t)) {
                const allHeads = await page.evaluate(() => [...document.querySelectorAll('.sec-head')].map((h) => Boolean(h.closest('#vendor'))));
                const vendorIdx = allHeads.indexOf(true);
                const tabs = await vendorTabHeaders(page);
                for (const { click, label: tabLabel, item } of tabs) {
                    const tl = `${tag} vendor→tab#${click} "${tabLabel}" → "${item.more}"`;
                    console.log(`  ${tl}`);
                    checkHeader(item, tl, phone, width, path, -1, vendorIdx);
                    if (phone && width === 320) noteLongest(item, tl);
                }
                if (phone) ok(tabs.length > 0, `${tag}: bagian vendor punya tombol .vtab yang bisa diklik (${tabs.length})`);
            }
        }
        await ctx.close();
    }
    if (process.env.RECORD_GAPS) console.log('\nRECORDED GAPS ' + JSON.stringify(recorded));
} finally {
    await browser.close();
}
console.log(`\nTautan a.more terpanjang di 320px: "${longest.text}" (${longest.text.length} karakter) lebar dirender ${fmt(longest.width)}px (${longest.where})`);
console.log(`\n${okCount} ok, ${failCount} FAIL`);
process.exit(failCount === 0 ? 0 : 1);
