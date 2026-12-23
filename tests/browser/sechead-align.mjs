// Uji perataan tautan "more" pada .sec-head — Playwright di 360/390/414px (ponsel) dan 1280px (desktop).
// Mulai server dengan: scripts/test-server.sh up <wt> && BASE=http://127.0.0.1:8042 node tests/browser/sechead-align.mjs [chromium|webkit]
// Ponsel (<=799px): tautan a.more satu baris dengan h2 (link.top < h2.bottom dan link.bottom > h2.top),
// pusat vertikalnya dalam 2px dari pusat kotak penuh h2, tidak menimpa judul secara horizontal
// (link.left >= h2.right - 0.5), dan tinggi target sentuh >= 40px.
// Semua lebar: tidak ada anak .sec-head yang menjorok keluar bawah .sec-head (bottom <= bottom + 0.5),
// dan .sec-head tidak menimpa elemen sibling sesudahnya (bottom <= top sibling berikutnya).
// Desktop 1280: mencetak rect a.more dan h2 supaya bisa dibandingkan dengan base (tanpa assertion).
import { chromium, webkit } from 'playwright';

const BASE = process.env.BASE || 'http://127.0.0.1:8042';
const PHONES = [360, 390, 414];
const DESKTOP = 1280;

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
const measure = (page) => page.evaluate(() => {
    const out = [];
    const r = (b) => ({ left: b.left, right: b.right, top: b.top, bottom: b.bottom, width: b.width, height: b.height });
    for (const head of document.querySelectorAll('.sec-head')) {
        const h2 = head.querySelector('h2');
        const more = head.querySelector('a.more');
        if (!h2) continue;
        const hb = head.getBoundingClientRect();
        const item = {
            title: h2.textContent.trim(),
            more: more ? more.textContent.trim() : '',
            head: r(hb),
            hasMore: Boolean(more),
            childBottoms: [],
            nextTop: null,
        };
        if (more) {
            const range = document.createRange();
            range.selectNodeContents(h2);
            const rects = [...range.getClientRects()].filter((b) => b.width > 0 && b.height > 0);
            item.h2 = r(h2.getBoundingClientRect());
            item.link = r(more.getBoundingClientRect());
            item.lines = rects.length;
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
});

const ENGINE = (process.argv[2] || process.env.ENGINE || 'chromium').toLowerCase();
const browser = await (ENGINE === 'webkit' ? webkit : chromium).launch();
let seen = 0;
try {
    console.log(`engine: ${ENGINE}  base: ${BASE}`);
    for (const width of [...PHONES, DESKTOP]) {
        const phone = width < 800;
        const height = phone ? 800 : 900;
        const ctx = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 1 });
        const page = await ctx.newPage();
        await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
        for (const path of ['/', '/wedding']) {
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
                // Anak-anak .sec-head tidak boleh menjorok keluar bawah header (mis. .intro absolut).
                const worst = it.childBottoms.reduce((m, c) => (c.bottom > m.bottom ? c : m), { tag: '-', bottom: -Infinity });
                ok(worst.bottom <= it.head.bottom + 0.5, `${label}: semua anak di dalam .sec-head, anak terbawah ${worst.tag} bottom ${fmt(worst.bottom)} <= head.bottom ${fmt(it.head.bottom)} + 0.5`);
                // Header tidak boleh menimpa elemen sibling berikutnya (konten di bawahnya).
                if (it.nextTop !== null) {
                    ok(it.head.bottom <= it.nextTop + 0.5, `${label}: .sec-head bottom ${fmt(it.head.bottom)} <= top sibling berikutnya ${fmt(it.nextTop)} (+0.5)`);
                }
                if (phone && it.hasMore) {
                    seen++;
                    const lc = (it.link.top + it.link.bottom) / 2;
                    const hc = (it.h2.top + it.h2.bottom) / 2;
                    const d = lc - hc;
                    ok(Math.abs(d) <= 2, `${label}: |pusat tautan - pusat kotak h2| <= 2 (${fmt(d)})`);
                    ok(it.link.top < it.h2.bottom && it.link.bottom > it.h2.top, `${label}: satu baris, link.top ${fmt(it.link.top)} < h2.bottom ${fmt(it.h2.bottom)} dan link.bottom ${fmt(it.link.bottom)} > h2.top ${fmt(it.h2.top)}`);
                    ok(it.link.left >= it.h2.right - 0.5, `${label}: tanpa tumpang tindih horizontal, link.left ${fmt(it.link.left)} >= h2.right ${fmt(it.h2.right)} - 0.5`);
                    ok(it.link.height >= 40, `${label}: target sentuh >= 40px (${fmt(it.link.height)})`);
                    console.log(`       h2=${JSON.stringify(it.h2)} (${it.lines} rect)\n       more=${JSON.stringify(it.link)}`);
                } else if (!phone && it.hasMore) {
                    console.log(`  ${label}`);
                    console.log(`    h2   = ${JSON.stringify(it.h2)}`);
                    console.log(`    more = ${JSON.stringify(it.link)}`);
                }
            }
        }
        await ctx.close();
    }
} finally {
    await browser.close();
}
console.log(`\n${okCount} ok, ${failCount} FAIL`);
process.exit(failCount === 0 ? 0 : 1);
