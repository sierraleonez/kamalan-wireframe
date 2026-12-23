// Uji perataan tautan "more" pada .sec-head — Playwright di 360/390/414px (ponsel) dan 1280px (desktop).
// Mulai server dengan: scripts/test-server.sh up <wt> && BASE=http://127.0.0.1:8042 node tests/browser/sechead-align.mjs [chromium|webkit]
// Ponsel (<=799px): tautan a.more satu baris dengan h2, pusat vertikalnya dalam 2px dari pusat baris
// terakhir h2, tidak pernah turun ke bawah judul, tidak menimpa judul, dan tinggi target sentuh >= 40px.
// Desktop 1280: hanya mencetak rect a.more dan h2 supaya bisa dibandingkan dengan base (tanpa assertion).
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

// Ukur tiap .sec-head yang punya a.more: rect h2, rect a.more, dan rect baris terakhir teks h2 (Range).
const measure = (page) => page.evaluate(() => {
    const out = [];
    for (const head of document.querySelectorAll('.sec-head')) {
        const h2 = head.querySelector('h2');
        const more = head.querySelector('a.more');
        if (!h2 || !more) continue;
        const r = (b) => ({ left: b.left, right: b.right, top: b.top, bottom: b.bottom, width: b.width, height: b.height });
        const range = document.createRange();
        range.selectNodeContents(h2);
        const rects = [...range.getClientRects()].filter((b) => b.width > 0 && b.height > 0);
        const last = rects.length ? rects[rects.length - 1] : h2.getBoundingClientRect();
        out.push({
            title: h2.textContent.trim(),
            more: more.textContent.trim(),
            h2: r(h2.getBoundingClientRect()),
            link: r(more.getBoundingClientRect()),
            lastLine: r(last),
            lines: rects.length,
        });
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
                ok(items.length > 0, `${tag}: ada .sec-head dengan a.more (${items.length})`);
                for (const [i, it] of items.entries()) {
                    seen++;
                    const lc = (it.link.top + it.link.bottom) / 2;
                    const hc = (it.lastLine.top + it.lastLine.bottom) / 2;
                    const label = `${tag} [${i}] "${it.title}" → "${it.more}"`;
                    const d = lc - hc;
                    ok(Math.abs(d) <= 2, `${label}: |pusat tautan - pusat baris terakhir h2| <= 2 (${fmt(d)})`);
                    ok(it.link.top < it.h2.bottom, `${label}: satu baris, link.top ${fmt(it.link.top)} < h2.bottom ${fmt(it.h2.bottom)}`);
                    ok(it.link.left >= it.lastLine.right, `${label}: tanpa tumpang tindih, link.left ${fmt(it.link.left)} >= baris terakhir h2 right ${fmt(it.lastLine.right)}`);
                    ok(it.link.height >= 40, `${label}: target sentuh >= 40px (${fmt(it.link.height)})`);
                    console.log(`       h2=${JSON.stringify(it.h2)}\n       lastLine=${JSON.stringify(it.lastLine)} (${it.lines} rect)\n       more=${JSON.stringify(it.link)}`);
                }
            } else {
                console.log(`\n== ${tag} (${height}px tinggi) — cetak rect untuk dibandingkan dengan base ==`);
                for (const [i, it] of items.entries()) {
                    console.log(`  ${tag} [${i}] "${it.title}" → "${it.more}"`);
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
