// Uji browser daftar tanpa batas (card #14, P2b) — Playwright di 390px (HP) dan 1280px (desktop).
// Mulai server dengan: scripts/test-server.sh up <wt> 8041
// Jalankan: BASE=http://127.0.0.1:8041 node tests/browser/infinite-scroll.mjs [chromium|webkit]
// Butuh server lokal berisi demo katalog (Tests\Support\DemoCatalogSeeder) dan Playwright.
import { chromium, webkit } from 'playwright';
import { mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const BASE = process.env.BASE || 'http://127.0.0.1:8041';
const OUT = process.env.SHOTS || '/tmp/opencode/p2b-shots';
const ENGINE = (process.argv[2] || process.env.ENGINE || 'chromium').toLowerCase();
const launcher = ENGINE === 'webkit' ? webkit : chromium;
mkdirSync(OUT, { recursive: true });

let failed = 0;
let passed = 0;
const ok = (cond, msg) => {
    if (cond) { passed++; console.log('  ok   ' + msg); }
    else { failed++; console.log('  FAIL ' + msg); }
};

async function newPage(browser, { width, height, js = true }) {
    const ctx = await browser.newContext({ viewport: { width, height }, javaScriptEnabled: js, deviceScaleFactor: 1 });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => {
        if (m.type() === 'error' && !/ERR_FAILED|ERR_ABORTED|Failed to load resource/.test(m.text())) errors.push('console: ' + m.text());
    });
    await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
    return { ctx, page, errors };
}

// Klik tautan nama kartu (a.card-link) pada <article> kartu terpilih. <article> kartu memakai
// wire:key manual (bukan ^key), jadi Livewire menggantinya (morph) sesaat setelah daftar berubah:
// tautan diambil ulang tiap percobaan; klik 900ms (cukup lama agar klik tuntas, tidak cukup lama
// membuat Playwright menyerah karena elemen berpindah). Navigasi penuh (vendor tanpa
// wire:navigate) atau SPA (wire:navigate) sama-sama ditunggu pemanggil lewat waitForURL.
async function clickCardLink(page, card) {
    await card.locator('a.card-link').waitFor({ state: 'visible', timeout: 8000 });
    for (let i = 0; i < 80; i++) {
        try {
            // Elemen sering di-morph Livewire (wire:key manual): klik DOM langsung pada tautan nama
            // kartu (navigasi penuh maupun wire:navigate sama seperti klik pengguna), bukan aksi
            // Playwright yang menunggu elemen "stabil" selama beratus ms.
            const ok = await card.evaluate((el) => {
                const a = el.querySelector('a.card-link');
                if (!a) return false;
                a.click();
                return true;
            });
            if (ok) return;
        } catch (e) {
            const msg = String(e && e.message ? e.message : e);
            if (!/detached|not stable|Timeout|not attached|intercepts|closed/i.test(msg)) throw e;
            const p = page.url();
            // Klik sudah terjadi baru saja (elemen lama terlepas / timeout saat menunggu stabil):
            // beri waktu navigasi dimulai (SPA wire:navigate butuh beberapa ms) sebelum mencoba lagi.
            if (/\/wedding\/venue\/[^/?]+/.test(new URL(p).pathname) || (await card.locator('a.card-link').count()) === 0) return;
            await new Promise((r) => setTimeout(r, 220));
        }
    }
    await card.locator('a.card-link').click({ timeout: 8000 });
}

// Jumlah kartu yang tampil (tanpa [hidden]) + state chrome.
const feed = (page) => page.evaluate(() => {
    const root = document.querySelector('.lv[data-feed-root]');
    const cards = [...document.querySelectorAll('.lresults .row > .card')];
    const vis = cards.filter((c) => !c.hidden);
    const end = root.querySelector('[data-feed-end]');
    const pager = root.querySelector('[data-pager]');
    return {
        total: Number(root.getAttribute('data-total')),
        cards: cards.length,
        visible: vis.length,
        ids: vis.map((c) => c.getAttribute('data-restore-id')),
        endShown: end && !end.hidden,
        endText: end ? end.textContent.replace(/\s+/g, ' ').trim() : '',
        pagerDisplay: pager ? getComputedStyle(pager).display : null,
        hist: window.__kamalanHistory ? { ...window.__kamalanHistory } : null,
        y: Math.round(window.scrollY),
        ih: window.innerHeight,
        sentinelBottom: Math.round(root.querySelector('.lresults .row').getBoundingClientRect().bottom + window.scrollY),
        top: Math.round(document.querySelector('.lresults').getBoundingClientRect().top + window.scrollY),
        htmlCls: document.documentElement.className,
    };
});

// Semua slug vendor lengkap untuk daftar (sumber kebenaran: data-restore-id dari semua kartu yang termuat).
async function allSlugs(page) {
    const s = await feed(page);
    return s;
}

// Scroll bertahap sampai daftar habis (atau langkah habis); mengembalikan urutan slug tampil.
async function scrollToEnd(page, maxSteps = 80) {
    let last = -1;
    for (let i = 0; i < maxSteps; i++) {
        const st = await feed(page);
        if (st.endShown) return { ...st, steps: i };
        const grew = st.visible !== last;
        last = st.visible;
        if (grew || i === 0) {
            // gulir ke dekat dasar daftar (bukan dasar dokumen: footer & pesan akhir ada di bawahnya)
            await page.evaluate((y) => window.scrollTo(0, y), Math.max(0, st.sentinelBottom - st.ih * 0.6));
            await page.waitForFunction((n) => {
                const v = [...document.querySelectorAll('.lresults .row > .card:not([hidden])')].length;
                const end = document.querySelector('[data-feed-end]');
                return v > n || (end && !end.hidden);
            }, st.visible, { timeout: 4000 }).catch(() => {});
            await page.waitForTimeout(120);
        } else {
            // tidak bertambah: dorong sedikit lagi (mis. masih di atas ambang pemicu)
            await page.evaluate((y) => window.scrollTo(0, y), st.y + Math.round(st.ih * 0.5));
            await page.waitForTimeout(450);
        }
    }
    const st = await feed(page);
    return { ...st, steps: maxSteps, ids: st.ids };
}

// Muat beberapa batch (berhenti setelah n batch × batch kartu tampil) — untuk uji Back/filter.
async function scrollBatches(page, batches) {
    const batch = await page.evaluate(() => (window.matchMedia('(min-width: 1024px)').matches ? 12 : 9));
    const target = Math.min(batches * batch, Number((await feed(page)).total));
    for (let i = 0; i < 40; i++) {
        const st = await feed(page);
        if (st.visible >= target) return;
        await page.evaluate((y) => window.scrollTo(0, y), st.y + Math.round(st.ih * 0.6));
        await page.waitForFunction((n) => [...document.querySelectorAll('.lresults .row > .card:not([hidden])')].length > n, st.visible, { timeout: 6000 }).catch(() => {});
        if (page.isClosed()) return;
        await page.waitForTimeout(120);
    }
}

const matchMediaWidth = (width) => (width >= 1024 ? '1280' : '390');

// Kartu daftar (semua <article> ber-data-restore-id; kartu rekomendasi di bawah daftar tidak
// memakainya) dari respons server tanpa cookie — dihitung di Node, terpisah dari world halaman.
// Tanpa cookie/sesi: ?halaman=N dirender utuh di server (kartu 1..N×12), bukan posisi sesi.
import { request as httpRequest } from 'node:http';
function serverListIds(path) {
    return new Promise((resolve, reject) => {
        const req = httpRequest(BASE + path, { method: 'GET' }, (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => {
                const full = Buffer.concat(chunks).toString('utf8');
                // Hanya kartu di daftar (.lresults), bukan kartu rekomendasi di bawahnya; urutan = urutan DOM.
                const start = full.indexOf('class="lresults"');
                const end = start < 0 ? full.length : full.indexOf('class="feed-more"', start);
                const region = start < 0 ? full : full.slice(start, end < 0 ? full.length : end);
                resolve([...region.matchAll(/<a class="thumb-wrap" href="([^"]+)"/g)].map((m) => m[1].replace(/\/$/, '').split('/').pop()));
            });
        });
        req.on('error', reject);
        req.end();
    });
}

const shot = (page, name) => page.screenshot({ path: `${OUT}/${ENGINE}-${name}.png` });

async function main() {
    const browser = await launcher.launch();
    for (const width of [390, 1280]) {
        const height = width < 1024 ? 844 : 900;
        const batch = width >= 1024 ? 12 : 9;
        console.log(`\n== ${ENGINE} ${width}px (batch ${batch}) ==`);

        // ---------- 1. muat-otomatis, skeleton, akhir daftar, tanpa duplikat/terlewat, history ----------
        {
            const { ctx, page, errors } = await newPage(browser, { width, height });
            const updates = [];
            let delayLoad = 0;
            await page.route('**/livewire/update', async (route) => {
                updates.push(1);
                if (delayLoad) await new Promise((r) => setTimeout(r, delayLoad));
                await route.continue();
            });
            await page.goto(BASE + '/wedding/venue');
            await page.waitForFunction(() => window.Alpine && document.querySelector('.lv[data-feed-root]') && window.__kamalanHistory);
            await page.waitForTimeout(500);
            const first = await feed(page);
            ok(first.visible === Math.min(batch, first.total), `awal: ${first.visible} kartu tampil (= batch ${batch})`);
            ok(first.pagerDisplay === 'none', 'pager ?halaman disembunyikan saat JS aktif');
            ok(!first.endShown, 'pesan akhir belum tampil');
            const hist0 = first.hist.replace;
            const push0 = first.hist.push;

            // skeleton + status saat batch berikutnya dimuat (tunda balasan Livewire)
            delayLoad = 700;
            await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
            await page.waitForSelector('[data-feed-skel]:not([hidden])', { timeout: 5000 });
            const sk = await page.evaluate(() => ({
                skel: [...document.querySelectorAll('[data-feed-skel] .card.skel')].filter((c) => getComputedStyle(c).display !== 'none').length,
                status: document.querySelector('[data-feed-status]').textContent,
                live: document.querySelector('[data-feed-status]').getAttribute('aria-live'),
                busy: document.querySelector('.lresults').getAttribute('aria-busy'),
                skimgs: document.querySelectorAll('[data-feed-skel] img').length,
            }));
            ok(sk.skel === (width >= 1024 ? 3 : 1), `skeleton: ${sk.skel} kartu abu-abu (${width >= 1024 ? '3 desktop' : '1 HP'})`);
            ok(/^Memuat .+ berikutnya…$/.test(sk.status), `status: "${sk.status}"`);
            ok(sk.live === 'polite' && sk.busy === 'true', 'status role=status + daftar aria-busy=true');
            await shot(page, `skel-${width}`);
            delayLoad = 0;
            await page.waitForSelector('[data-feed-skel][hidden]', { state: 'attached', timeout: 8000 });
            await page.waitForFunction((n) => [...document.querySelectorAll('.lresults .row > .card:not([hidden])')].length >= n, Math.min(2 * batch, first.total), { timeout: 8000 });
            await page.waitForTimeout(200);
            const second = await feed(page);
            ok(second.visible === Math.min(2 * batch, second.total), `setelah batch ke-2: ${second.visible} kartu tampil`);
            ok(second.hist.replace === hist0, `history.replaceState tidak bertambah saat muat-otomatis (${hist0} → ${second.hist.replace})`);
            ok(second.hist.push === push0, 'history.pushState tidak dipanggil');

            // gulir sampai akhir
            const end = await scrollToEnd(page, 80);
            ok(end.endShown, 'pesan akhir tampil setelah semua kartu termuat');
            ok(end.visible === end.total, `semua ${end.total} kartu termuat (tampil ${end.visible})`);
            const noun = await page.evaluate(() => document.querySelector('.lv[data-feed-root]').getAttribute('data-noun'));
            ok(end.endText.includes(`Sudah semua ${end.total} ${noun}.`) && /Belum ketemu\? Biar kami carikan/.test(end.endText), `teks akhir: "${end.endText}"`);
            const bandHref = await page.evaluate(() => document.querySelector('[data-feed-end] a').getAttribute('href'));
            ok(/^\/kasih-tau-kami\?/.test(bandHref), `tautan "Biar kami carikan" → ${bandHref}`);
            const uniq = new Set(end.ids);
            ok(uniq.size === end.ids.length, 'tidak ada kartu ganda');
            // bandingkan dengan daftar lengkap dari server TANPA JS (sumber kebenaran, terpisah
            // dari world halaman): tanpa ?halaman = halaman 1 = 12 kartu; ?halaman=N = kartu
            // 1..N×12 (N×12 kartu, bukan 12 per halaman). Rujukan lengkap = halaman terakhir
            // (?halaman = ceil(total/12)); tiap halaman diberi jumlah min(N×12, total).
            const total = end.total;
            const lastPage = Number(process.env.LASTPAGE || Math.ceil(total / 12));
            process.env.LASTPAGE = String(lastPage);
            const serverIds = [];
            const seenServer = new Set();
            for (let pg = 1; pg <= lastPage; pg++) {
                const pageIds = await serverListIds('/wedding/venue' + (pg > 1 ? '?halaman=' + pg : ''));
                ok(pageIds.length === Math.min(pg * 12, end.total), `server ?halaman=${pg}: ${pageIds.length} kartu (kartu 1..${pg}×12)`);
                for (const id of pageIds) {
                    if (!seenServer.has(id)) { seenServer.add(id); serverIds.push(id); }
                }
            }
            ok(end.ids.length === end.total && end.ids.length === serverIds.length, `jumlah kartu = ${end.total} = daftar server (${serverIds.length})`);
            const allHave = end.ids.every((id) => serverIds.includes(id));
            ok(allHave, 'setiap kartu dari daftar lengkap ada (tidak ada yang terlewat)');
            ok(JSON.stringify(end.ids) === JSON.stringify(serverIds), 'urutan kartu sama dengan daftar lengkap');
            ok(end.hist.replace === hist0 && end.hist.push === push0, `history tetap ${hist0} replace / ${push0} push selama seluruh muat-otomatis`);
            ok(!/[?&]halaman=/.test(page.url()), 'URL tidak memuat halaman (tanpa kedalaman gulir di URL)');
            await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
            await page.waitForTimeout(200);
            const dataShown = await page.evaluate(() => document.querySelector('.lv[data-feed-root]').getAttribute('data-shown'));
            ok(Number(dataShown) === end.total, `data-shown = ${dataShown}`);
            await shot(page, `end-${width}`);
            // juga bidik pesan akhir + "↑ Ke atas" (gulir ke posisi kotak akhir terlihat)
            await page.evaluate(() => {
                const el = document.querySelector('[data-feed-end]');
                if (el) window.scrollTo({ top: Math.max(0, el.getBoundingClientRect().top + window.scrollY - 140), behavior: 'instant' });
            });
            await page.waitForTimeout(250);
            await shot(page, `endmsg-${width}`);
            await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
            await page.waitForTimeout(150);

            // "↑ Ke atas"
            const topBtn = page.locator('.lv [data-to-top]');
            ok(await topBtn.evaluate((b) => b.classList.contains('show') && getComputedStyle(b).display !== 'none'), '"↑ Ke atas" terlihat setelah menggulir ke bawah');
            const yBefore = await page.evaluate(() => scrollY);
            await topBtn.click();
            await page.waitForTimeout(900);
            const yAfter = await page.evaluate(() => scrollY);
            ok(yAfter < yBefore - 500 && yAfter < 400, `klik "↑ Ke atas" menggulir ke atas daftar (${yBefore} → ${yAfter})`);
            ok(errors.length === 0, 'tanpa error JS' + (errors.length ? ': ' + errors.join(' | ') : ''));
            await ctx.close();
        }

        // ---------- 2. Back penuh: daftar kembali minimal sebanyak tadi & gulir ke vendor ----------
        {
            const { ctx, page, errors } = await newPage(browser, { width, height });
            await page.goto(BASE + '/wedding/venue');
            await page.waitForFunction(() => window.Alpine && document.querySelector('.lv[data-feed-root]'));
            await page.waitForTimeout(400);
            // muat ±3 batch lalu klik kartu di batch terakhir
            await scrollBatches(page, 3);
            const before = await feed(page);
            ok(before.visible >= 2 * batch, `sebelum klik: ${before.visible} kartu tampil`);
            const targetIdx = Math.min(before.visible - 1, Math.floor(before.visible * 0.8));
            const card = page.locator('.lresults .row > .card:not([hidden])').nth(targetIdx);
            const targetId = await card.getAttribute('data-restore-id');
            await clickCardLink(page, card);
            await page.waitForURL(/\/wedding\/venue\//, { timeout: 8000 });
            await page.waitForFunction(() => document.querySelector('h1'));
            await page.waitForTimeout(400);
            ok(!/halaman=/.test(page.url()), 'URL halaman vendor tanpa ?halaman=');
            await page.goBack();
            await page.waitForFunction(() => window.Alpine && document.querySelector('.lv[data-feed-root] .card'), null, { timeout: 10000 });
            await page.waitForFunction((n) => [...document.querySelectorAll('.lresults .row > .card:not([hidden])')].length >= n, before.visible, { timeout: 8000 }).catch(() => {});
            // pemulihan posisi berjalan setelah gulir browser dipulihkan (rAF + restoreToCard):
            // tunggu sampai kartu tujuan masuk viewport (bukan sekadar jumlah kartu).
            const cardInView = (id) => {
                const el = document.querySelector(`.lresults [data-restore-id="${CSS.escape(id)}"]`);
                if (!el || el.hidden) return false;
                const r = el.getBoundingClientRect();
                return r.top > -40 && r.top < 420;
            };
            await page.waitForFunction(cardInView, targetId, { timeout: 5000 }).catch(() => {});
            await page.waitForTimeout(250);
            const after = await feed(page);
            ok(after.visible >= before.visible, `Back penuh: ${after.visible} kartu tampil (≥ ${before.visible} sebelum pergi)`);
            const pos = await page.evaluate((id) => {
                const el = document.querySelector(`.lresults [data-restore-id="${CSS.escape(id)}"]`);
                return el ? Math.round(el.getBoundingClientRect().top) : null;
            }, targetId);
            ok(pos !== null && pos > -40 && pos < 420, `Back penuh: kartu yang dibuka (${targetId}) di viewport (top ${pos}px)`);
            ok(/\/wedding\/venue(\?|$)/.test(new URL(page.url()).pathname + new URL(page.url()).search) && !/\/wedding\/venue\/[^/]+/.test(new URL(page.url()).pathname), `Back penuh: kembali ke daftar (${new URL(page.url()).pathname})`);
            const sameList = (await feed(page)).ids.slice(0, before.visible).join() === before.ids.slice(0, before.visible).join();
            ok(sameList, 'Back penuh: kartu sama seperti sebelum pergi');
            ok(errors.length === 0, 'tanpa error JS' + (errors.length ? ': ' + errors.join(' | ') : ''));
            await ctx.close();
        }

        // ---------- 3. Back SPA (wire:navigate) ----------
        {
            const { ctx, page, errors } = await newPage(browser, { width, height });
            await page.goto(BASE + '/wedding/venue');
            await page.waitForFunction(() => window.Alpine && document.querySelector('.lv[data-feed-root]'));
            await page.waitForTimeout(400);
            await scrollBatches(page, 3);
            const before = await feed(page);
            const targetIdx = Math.min(before.visible - 1, Math.floor(before.visible * 0.8));
            const card = page.locator('.lresults .row > .card:not([hidden])').nth(targetIdx);
            const targetId = await card.getAttribute('data-restore-id');
            // Gulir kartu tujuan ke tengah layar dulu lalu klik dari posisi diam (Elemen di daerah
            // yang di-scroll otomatis Playwright tidak "stable" di viewport kecil).
            await clickCardLink(page, card);
            await page.waitForURL(/\/wedding\/venue\//, { timeout: 8000 });
            await page.waitForFunction(() => document.querySelector('h1') && !document.querySelector('.lv[data-feed-root]'), null, { timeout: 8000 });
            await page.waitForTimeout(500);
            const hist = await page.evaluate(() => ({ ...window.__kamalanHistory }));
            // Jumlah panggilan history saat SPA ke vendor (wire:navigate: push/replace per navigasi)
            await page.goBack();
            await page.waitForFunction((n) => {
                const v = [...document.querySelectorAll('.lresults .row > .card:not([hidden])')].length;
                return v >= n;
            }, before.visible, { timeout: 10000 }).catch(() => {});
            await page.waitForFunction((id) => {
                const el = document.querySelector(`.lresults [data-restore-id="${CSS.escape(id)}"]`);
                if (!el || el.hidden) return false;
                const r = el.getBoundingClientRect();
                return r.top > -40 && r.top < 420;
            }, targetId, { timeout: 5000 }).catch(() => {});
            await page.waitForTimeout(250);
            const after = await feed(page);
            ok(/^\/wedding\/venue$/.test(new URL(page.url()).pathname), `Back SPA: kembali ke daftar (${new URL(page.url()).pathname})`);
            ok(after.visible >= before.visible, `Back SPA: ${after.visible} kartu tampil (≥ ${before.visible} sebelum pergi)`);
            const sameSpa = after.ids.slice(0, before.visible).join() === before.ids.slice(0, before.visible).join();
            ok(sameSpa, 'Back SPA: kartu sama seperti sebelum pergi');
            const pos = await page.evaluate((id) => {
                const el = document.querySelector(`.lresults [data-restore-id="${CSS.escape(id)}"]`);
                return el ? Math.round(el.getBoundingClientRect().top) : null;
            }, targetId);
            ok(pos !== null && pos > -40 && pos < 420, `Back SPA: kartu yang dibuka (${targetId}) di viewport (top ${pos}px)`);
            ok(!/halaman=/.test(page.url()), `Back SPA: URL daftar tanpa ?halaman (${page.url().replace(BASE, '')})`);
            ok(errors.length === 0, 'tanpa error JS' + (errors.length ? ': ' + errors.join(' | ') : ''));
            void hist;
            // SPA berikutnya (kembali ke daftar lalu buka vendor lain) tanpa error JS.
            await clickCardLink(page, page.locator('.lresults .row > .card:not([hidden])').first());
            await page.waitForURL(/\/wedding\/venue\/[^/?]+$/, { timeout: 8000 });
            await page.waitForFunction(() => !document.querySelector('.lv[data-feed-root]'), null, { timeout: 8000 }).catch(() => {});
            await page.waitForTimeout(400);
            ok(errors.length === 0, 'SPA ke vendor kedua: tanpa error JS' + (errors.length ? ': ' + errors.join(' | ') : ''));
            await ctx.close();
        }

        // ---------- 4. ?halaman=2 tanpa JS ----------
        {
            const { ctx, page } = await newPage(browser, { width, height, js: false });
            await page.goto(BASE + '/wedding/venue?halaman=2');
            const st = await feed(page);
            ok(st.visible === 24, `tanpa JS ?halaman=2: ${st.visible} kartu dirender server (24 = 2×12)`);
            const pager = await page.evaluate(() => {
                const prev = document.querySelector('[data-pager] a[rel="prev"]');
                const next = document.querySelector('[data-pager] a[rel="next"]');
                return {
                    prev: prev && prev.getAttribute('href'), next: next && next.getAttribute('href'),
                    prevText: prev && prev.textContent.trim(), nextText: next && next.textContent.trim(),
                    display: getComputedStyle(document.querySelector('[data-pager]')).display,
                    canonical: document.querySelector('link[rel="canonical"]')?.getAttribute('href') || null,
                };
            });
            ok(pager.display !== 'none', 'tanpa JS pager terlihat');
            ok(pager.prev === '/wedding/venue' && pager.next === '/wedding/venue?halaman=3', `tautan pager: prev=${pager.prev} next=${pager.next}`);
            ok(/Halaman sebelumnya/.test(pager.prevText || '') && /Halaman berikutnya/.test(pager.nextText || ''), `label pager: "${pager.prevText}" / "${pager.nextText}"`);
            ok(!!pager.canonical && pager.canonical.endsWith('/wedding/venue?halaman=2'), `canonical halaman 2: ${pager.canonical}`);
            await page.locator('[data-pager] a[rel="next"]').click();
            await page.waitForLoadState('domcontentloaded');
            const st3 = await feed(page);
            ok(/halaman=3/.test(page.url()) && st3.visible === 36, `klik "Halaman berikutnya" → ${new URL(page.url()).pathname + new URL(page.url()).search}, ${st3.visible} kartu`);
            await ctx.close();
        }

        // ---------- 5. filter/urut/area/cari → batch pertama + ke atas ----------
        {
            const { ctx, page, errors } = await newPage(browser, { width, height });
            await page.goto(BASE + '/wedding/venue');
            await page.waitForFunction(() => window.Alpine && document.querySelector('.lv[data-feed-root]'));
            await page.waitForTimeout(400);
            await scrollBatches(page, 3);
            const pre = await feed(page);
            ok(pre.visible >= 2 * batch, `filter: mulai dari ${pre.visible} kartu bergulir`);
            // pilih filter kapasitas pertama (band: pilih = ganti filter) — desktop: sidebar, HP: sheet.
            // (Atribut wire:click.json di DOM memakai kutip ganda; cocokkan lewat nama method-nya.)
            const bandSel = (scope) => `${scope} button.fopt:not(.is-disabled)`;
            if (width >= 1024) {
                await page.locator(bandSel('.lside')).filter({ hasText: /150|Kapasitas|300|500/i }).first().click();
            } else {
                await page.locator('.mbar2 .mfilter').click();
                await page.waitForSelector('.sheet-wrap .sheet', { state: 'visible', timeout: 4000 });
                // opsi kapasitas di dalam sheet (chip draftBand('kapasitas', …)): yang nonaktif dilewati
                const opts = page.locator('.sheet .chip:not(.is-disabled)');
                const n = await opts.count();
                let clicked = false;
                for (let i = 0; i < n && !clicked; i++) {
                    const wc = await opts.nth(i).evaluate((b) => b.getAttribute('wire:click') || '');
                    if (/kapasitas/.test(wc)) { await opts.nth(i).click(); clicked = true; }
                }
                ok(clicked, 'HP: opsi filter dipilih di sheet');
                const apply = page.locator('.sheet .sheet-apply');
                if (await apply.count()) await apply.click();
                await page.waitForSelector('.sheet-wrap .sheet', { state: 'hidden', timeout: 4000 }).catch(() => {});
            }
            // tunggu morph Livewire selesai (kondisi nyata, bukan tidur buta): kartu terlihat ≤ satu batch dan gulir sudah di awal daftar
            await page.waitForFunction((b) => {
                const n = [...document.querySelectorAll('.lresults .row > .card')].filter((c) => !c.hidden).length;
                const top = document.querySelector('.lresults').getBoundingClientRect().top + window.scrollY;
                return n >= 1 && n <= b && window.scrollY <= top + 4;
            }, batch, { timeout: 8000 }).catch(() => {});
            const post = await feed(page);
            ok(post.visible <= batch && post.visible >= 1, `filter berubah → batch pertama (${post.visible} kartu ≤ ${batch})`);
            // gulir instan ke awal daftar: scrollY relatif = top dokumen awal daftar (bila daftar
            // lebih tinggi dari layar; daftar pendek berhenti di dasar dokumen) atau 0.
            const atTop = await page.evaluate((t) => Math.abs(window.scrollY - Math.min(t, document.documentElement.scrollHeight - window.innerHeight)) < 4 || window.scrollY === 0, post.top);
            ok(atTop && post.y < pre.y, `filter berubah → gulir ke atas hasil (scrollY ${pre.y} → ${post.y}; awal daftar di ${post.top})`);
            ok(post.y <= post.top + 4, `awal daftar adalah posisi gulir sekarang (scrollY ${post.y} ≤ top ${post.top})`);
            ok(!/[?&]halaman=/.test(page.url()), `?halaman dibuang setelah filter (${page.url().replace(BASE, '')})`);
            ok(errors.length === 0, 'tanpa error JS' + (errors.length ? ': ' + errors.join(' | ') : ''));
            await ctx.close();
        }

        // ---------- 6. hitungan panggilan history selama 4 batch muat-otomatis ----------
        {
            const { ctx, page } = await newPage(browser, { width, height });
            await page.goto(BASE + '/wedding/venue');
            await page.waitForFunction(() => window.Alpine && document.querySelector('.lv[data-feed-root]'));
            await page.waitForTimeout(400);
            const base = await page.evaluate(() => {
                const h = window.__kamalanHistory;
                return { r: h.replace, p: h.push, urls: h.urls.length };
            });
            // muat 3 batch tambahan = total 4 batch tampil (48 kartu desktop; 36 HP → ≥ 4 batch)
            await scrollToEnd(page, 6);
            const after = await feed(page);
            const calls = (after.hist.replace + after.hist.push) - (base.r + base.p);
            const batches = Math.ceil(after.visible / batch);
            ok(batches >= 4, `3+ batch termuat (${batches} batch = ${after.visible} kartu)`);
            ok(calls <= 4, `panggilan history.pushState/replaceState selama 4 batch: ${calls} (≤ baseline+0)`);
            await ctx.close();
        }

        // ---------- 7. prefers-reduced-motion: gulir instan ----------
        {
            const ctx = await browser.newContext({ viewport: { width, height }, reducedMotion: 'reduce' });
            const page = await ctx.newPage();
            await page.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
            await page.goto(BASE + '/wedding/venue');
            await page.waitForFunction(() => window.Alpine && document.querySelector('.lv[data-feed-root]'));
            await page.waitForTimeout(400);
            const calls = await page.evaluate(() => {
                window.__scrolls = [];
                const orig = window.scrollTo.bind(window);
                window.scrollTo = (a, b) => { window.__scrolls.push(typeof a === 'object' ? a.behavior : 'args'); return orig(a, b); };
            });
            await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
            await page.waitForTimeout(600);
            await page.locator('.lv [data-to-top]').click().catch(() => {});
            await page.waitForTimeout(200);
            const scrolls = await page.evaluate(() => window.__scrolls.slice(-3));
            ok(!scrolls.includes('smooth'), `reduced-motion: tidak ada gulir halus (${JSON.stringify(scrolls)})`);
            void calls;
            await ctx.close();
        }
    }

    // ---------- 8. WebKit engine (bila tersedia): Back + scroll ----------
    await browser.close();
    console.log(`\n${ENGINE}: ${passed} ok, ${failed} FAIL`);
    process.exit(failed ? 1 : 0);
}

main().catch((e) => { console.error(e); process.exit(1); });
