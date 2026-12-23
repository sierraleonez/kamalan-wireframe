// Tata letak penampil foto/video di layar HP (390x844): dialog setinggi window.innerHeight (bukan 100vh
// = viewport besar di HP asli) dan media terpusat vertikal di area antara bar dan dasar.
// Simulasi bar browser HP (viewport visual < viewport layout) tidak tersedia di Playwright; yang bisa
// diperiksa: ukuran dialog dari inset:0, tinggi maks media memakai dvh, padding safe-area.
//
// Pakai: SHOT=viewer-after ENGINE=webkit BASE=http://127.0.0.1:8024 node tests/browser/viewer-layout.mjs
//   (via SCRIPT=viewer-layout.mjs tests/browser/run-vendor-video-v4.sh)
import { chromium, webkit, devices } from 'playwright';
const ENGINE = process.env.ENGINE || 'chromium';
const BASE = process.env.BASE || 'http://127.0.0.1:8024';
const PATH = `/wedding/venue/${process.env.VENDOR_SLUG || 'ballroom-kebayoran'}`;
const SHOT = process.env.SHOT || '';
const SHOT_DIR = process.env.SHOT_DIR || '/tmp';
let failures = 0;
const ok = (c, l, x = '') => { console.log(`${c ? 'ok  ' : 'FAIL'} ${l}${x ? ' — ' + x : ''}`); if (!c) failures++; };

const browser = ENGINE === 'webkit' ? await webkit.launch() : await chromium.launch({ args: ['--no-sandbox'] });
console.log(`engine: ${ENGINE}`);
const base = ENGINE === 'webkit' ? devices['iPhone 13'] : devices['Pixel 7'];
const context = await browser.newContext({ ...base, viewport: { width: 390, height: 844 }, screen: { width: 390, height: 844 } });
const page = await context.newPage();
await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
await page.goto(BASE + PATH, { waitUntil: 'domcontentloaded' });

const measure = (sel) => page.evaluate((sel) => {
    const d = document.querySelector('dialog.viewer[open]');
    const dr = d.getBoundingClientRect();
    const bar = d.querySelector('.viewer-bar').getBoundingClientRect();
    const fig = d.querySelector('.viewer-fig');
    const fr = fig.getBoundingClientRect(), cs = getComputedStyle(fig);
    const top = Math.max(bar.bottom, fr.top + parseFloat(cs.paddingTop));
    const bottom = fr.bottom - parseFloat(cs.paddingBottom);
    const m = d.querySelector(sel).getBoundingClientRect();
    const cap = d.querySelector('figcaption');
    const capVisible = cap && getComputedStyle(cap).display !== 'none' && cap.textContent.trim() !== '';
    const group = capVisible ? { t: m.top, b: cap.getBoundingClientRect().bottom } : { t: m.top, b: m.bottom };
    return { innerHeight: window.innerHeight, dlgTop: dr.top, dlgH: dr.height, areaMid: (top + bottom) / 2, mediaMid: (group.t + group.b) / 2, mediaH: m.height, mediaBottom: m.bottom, docH: document.documentElement.clientHeight };
}, sel);

const check = async (kind, sel) => {
    const r = await measure(sel);
    console.log(JSON.stringify(r));
    ok(Math.abs(r.dlgH - r.innerHeight) < 0.01 && r.dlgTop === 0, `${kind}: tinggi dialog = window.innerHeight`, `${r.dlgH} vs ${r.innerHeight}`);
    ok(Math.abs(r.mediaMid - r.areaMid) <= 2, `${kind}: media terpusat vertikal (±2px)`, `selisih ${(r.mediaMid - r.areaMid).toFixed(2)}`);
    ok(r.mediaBottom <= r.innerHeight, `${kind}: media tidak melewati dasar layar`);
    if (SHOT) await page.screenshot({ path: `${SHOT_DIR}/${SHOT}-${kind}-${ENGINE}.png` });
};

// Penjaga regresi (bar browser HP tak bisa disimulasikan): aturan .viewer tidak boleh bergantung pada 100vh.
const vhRules = await page.evaluate(() => [...document.styleSheets].flatMap((ss) => { try { return [...ss.cssRules]; } catch (e) { return []; } }).filter((r) => ['.viewer', '.viewer-fig img', '.viewer-video'].includes(r.selectorText)).map((r) => r.cssText).filter((t) => /(?<!d)vh/.test(t)));
ok(vhRules.length === 0, 'aturan penampil tidak memakai vh (dvh dengan cadangan vh di sumber; CSSOM menyimpan yang didukung)', JSON.stringify(vhRules));
await page.locator('.gallery .shot-main').first().click();
await page.locator('dialog.viewer[open] img').waitFor({ timeout: 5000 });
await page.waitForFunction(() => { const i = document.querySelector('dialog.viewer[open] img'); return i && i.complete; }, null, { timeout: 8000 }).catch(() => {});
console.log('img', await page.evaluate(() => { const i = document.querySelector('dialog.viewer[open] img'); return [i.currentSrc, i.naturalWidth, i.width, i.height]; }));
await check('photo', 'img');
await page.locator('dialog.viewer .viewer-x').click();
await page.waitForFunction(() => !document.querySelector('dialog.viewer').open);

await page.locator('[data-testid="video-chip"]').click();
await page.locator('dialog.viewer[open] video').waitFor({ timeout: 5000 });
await page.waitForTimeout(500);
await check('video', 'video');
await page.locator('dialog.viewer .viewer-x').click();

console.log(failures ? `\n${failures} GAGAL` : '\nsemua lolos');
await browser.close();
process.exit(failures ? 1 : 0);
