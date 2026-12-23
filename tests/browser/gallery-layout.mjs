// Tata letak galeri vendor: N foto + M video harus identik (kotak tile, ±1px) dengan vendor N+M foto.
// Video = tile samping biasa (foto lalu video, maks. 4 tile samping) di ponsel (360/414) dan desktop (1280).
// Pakai: SCRIPT=gallery-layout.mjs WT=... tests/browser/run-vendor-video-v4.sh  (vendor uji dibuat entrypoint)
import { chromium, webkit } from 'playwright';
const ENGINE = process.env.ENGINE || 'chromium';
const BASE = process.env.BASE || 'http://127.0.0.1:8024';
const SHOT_DIR = process.env.SHOT_DIR || '';
let failures = 0;
const ok = (c, l, x = '') => { console.log(`${c ? 'ok  ' : 'FAIL'} ${l}${x ? ' — ' + x : ''}`); if (!c) failures++; };
const browser = ENGINE === 'webkit' ? await webkit.launch() : await chromium.launch({ args: ['--no-sandbox'] });
console.log(`engine: ${ENGINE}`);
// [campuran, pembanding foto saja]
const CASES = [['1p1v', '2p0v'], ['1p2v', '3p0v'], ['2p1v', '3p0v'], ['3p2v', '5p0v']];
const measure = async (pg, slug) => {
    await pg.goto(`${BASE}/wedding/venue/gal-${slug}`, { waitUntil: 'load' });
    await pg.waitForTimeout(700);
    return pg.evaluate(() => {
        const g = document.querySelector('.gallery');
        const r = (e) => { const b = e.getBoundingClientRect(); return [b.x, b.y, b.width, b.height].map((n) => +n.toFixed(2)); };
        return { cls: g.className, boxes: [...g.querySelectorAll('.shot')].map(r), tiles: [...g.querySelectorAll('.shot-s')].map((t) => ({ box: r(t), video: t.matches('.shot-video'), more: t.querySelector('.more-shot')?.textContent || '' })), overflowX: document.documentElement.scrollWidth > window.innerWidth };
    });
};
for (const w of [360, 414, 1280]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: 900 } });
    const pg = await ctx.newPage();
    await pg.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    for (const [mixed, plain] of CASES) {
        const a = await measure(pg, mixed), b = await measure(pg, plain);
        const sameLen = a.boxes.length === b.boxes.length;
        const maxDiff = sameLen ? Math.max(...a.boxes.flatMap((bx, i) => bx.map((n, k) => Math.abs(n - b.boxes[i][k])))) : 99;
        ok(sameLen && maxDiff <= 1, `${w}px ${mixed} = ${plain}: kotak tile sama (±1px)`, `maxDiff=${maxDiff} cls=${a.cls.match(/side-\d/)} vs ${b.cls.match(/side-\d/)}`);
        ok(a.tiles.some((t) => t.video), `${w}px ${mixed}: ada tile video`);
        ok(!a.overflowX, `${w}px ${mixed}: tanpa scroll horizontal`);
        if (SHOT_DIR) { await pg.goto(`${BASE}/wedding/venue/gal-${mixed}`, { waitUntil: 'load' }); await pg.waitForTimeout(500); await pg.locator('.gallery').screenshot({ path: `${SHOT_DIR}/gallery-${mixed}-${ENGINE}-${w}.png` }); await pg.goto(`${BASE}/wedding/venue/gal-${plain}`, { waitUntil: 'load' }); await pg.waitForTimeout(500); await pg.locator('.gallery').screenshot({ path: `${SHOT_DIR}/gallery-${plain}-${ENGINE}-${w}.png` }); }
    }
    const solo = await measure(pg, '0p1v');
    ok(solo.tiles.length === 1 && solo.tiles[0].video, `${w}px 0p1v: satu tile video samping`);
    const one = await measure(pg, '1p0v');
    ok(one.tiles.length === 0, `${w}px 1p0v: tanpa tile samping (golden tanpa video tak berubah)`);
    if (SHOT_DIR) { await pg.goto(`${BASE}/wedding/venue/gal-0p1v`, { waitUntil: 'load' }); await pg.waitForTimeout(500); await pg.locator('.gallery').screenshot({ path: `${SHOT_DIR}/gallery-0p1v-${ENGINE}-${w}.png` }); }
    // Tile video mutakhir: ▶ di tengah, durasi muat di dalam tile.
    await pg.goto(`${BASE}/wedding/venue/gal-3p2v`, { waitUntil: 'load' });
    await pg.waitForTimeout(500);
    const t = await pg.evaluate(() => [...document.querySelectorAll('.gallery .shot-video')].map((e) => { const b = e.getBoundingClientRect(), bd = e.querySelector('.play-badge').getBoundingClientRect(), d = e.querySelector('.video-dur')?.getBoundingClientRect(); return { cx: bd.x + bd.width / 2 - (b.x + b.width / 2), cy: bd.y + bd.height / 2 - (b.y + b.height / 2), durIn: d && d.width ? d.left >= b.left && d.right <= b.right && d.top >= b.top && d.bottom <= b.bottom : true, badgeIn: bd.width < b.width && bd.height < b.height }; }));
    ok(t.length > 0 && t.every((x) => Math.abs(x.cx) < 1.5 && Math.abs(x.cy) < 1.5 && x.durIn && x.badgeIn), `${w}px: ▶ di tengah, durasi muat di tile`, JSON.stringify(t));
    // #49: durasi disembunyikan di ponsel (<800px), tampil di desktop; label sisa = "+N" saja.
    const vis = await pg.evaluate(() => [...document.querySelectorAll('.gallery .shot-video .video-dur')].map((e) => e.getClientRects().length > 0 && getComputedStyle(e).display !== 'none'));
    ok(vis.length > 0 && vis.every((v) => v === (w >= 800)), `${w}px: .video-dur ${w >= 800 ? 'tampil' : 'tersembunyi'}`, JSON.stringify(vis));
    for (const slug of ['7p0v', '4p3v']) {
        const m = await measure(pg, slug);
        const labels = m.tiles.map((t) => t.more).filter(Boolean);
        ok(labels.length === 1 && /^\+\d+$/.test(labels[0].trim()), `${w}px ${slug}: label sisa hanya "+N"`, JSON.stringify(labels));
    }
    await ctx.close();
}
console.log(failures ? `\n${failures} GAGAL` : '\nsemua lolos');
await browser.close();
process.exit(failures ? 1 : 0);
