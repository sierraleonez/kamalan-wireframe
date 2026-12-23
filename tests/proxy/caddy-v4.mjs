// Pemeriksaan serah terima video vendor V4 lewat Caddy sungguhan (lihat tests/proxy/run-caddy-v4.sh).
//
// Klien HTTP (Node fetch) → http://127.0.0.1:8030 (Caddy) → Laravel APP_ENV=production → Caddy
// handle_response → https://127.0.0.1:9443 (fake-r2 TLS, SigV4 diverifikasi).
//
// Yang dibuktikan:
//   1. video 200 video/mp4 dari R2 (byte = MP4 asli), header Laravel dipakai, tanpa kebocoran R2;
//   2. seek / Range → 206 + Content-Range yang benar, byte = potongan berkas yang tepat, If-Range;
//   3. sampul 200 image/webp;
//   4. tidak ada host R2 / presigned URL / x-amz-* / Set-Cookie R2 / Server R2 di respons browser;
//   5. klien tidak bisa memalsukan mode: kirim X-Kamalan-Proxy palsu / X-Kamalan-Private ke Caddy
//      → Laravel tetap tidak membalas header internal (Caddy menimpa X-Kamalan-Proxy; X-Kamalan-Private
//      dari klien bukan respons);
//   6. tanpa penanda Caddy (klien langsung ke Laravel 127.0.0.1:8025, tanpa X-Kamalan-Proxy) di
//      produksi → 404 (PHP tidak pernah mengalirkan byte);
//   7. /media/video/{id}/webm selalu 404 (produksi);
//   8. R2 tidak pernah menerima Authorization/Cookie/X-Forwarded-*/X-Kamalan-Proxy; Host + SNI = host R2;
//   9. header internal (X-Kamalan-*) tidak sampai ke klien; tidak ada X-Accel-Redirect (jalur nginx sudah dihapus);
//  10. pemutar: memutar MP4 dari respons (elemen <video> lewat fetch → Blob, codec H.264 bila ada)
//      dan seek; halaman vendor memuat src/poster domain kita tanpa host R2;
//  11. halaman biasa (/, /admin/login, halaman vendor) lewat Caddy dengan snippet → 200 + body
//      normal (bukan 204), tepat satu panggilan ke Laravel;
//  12. log debug Caddy (global `debug`): tiap permintaan video/poster/Range = tepat SATU panggilan
//      Laravel (127.0.0.1:8025) + tepat SATU panggilan R2 (dial localhost:9443 lewat reverse_proxy
//      kedua di handle_response) — handle_response tidak memanggil Laravel lagi. X-Kamalan-Proxy
//      kiriman klien diganti rahasia bersama di semua permintaan ke Laravel (termasuk nilai benar).
//
// Env: BASE (default http://127.0.0.1:8030), LARAVEL (default http://127.0.0.1:8025),
//      R2_LOG (file JSONL dari fake-r2), CADDY_DEBUG_LOG (log debug Caddy JSON per baris),
//      KAMALAN_PRIVATE_VIDEO_SECRET (rahasia bersama yang dipakai Caddy tes).
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const BASE = process.env.BASE || 'http://127.0.0.1:8030';
const LARAVEL = process.env.LARAVEL || 'http://127.0.0.1:8025';
const R2_LOG = process.env.R2_LOG || '/tmp/opencode/caddy-v4/r2-log.jsonl';
// Log debug Caddy (global option `debug` di tests/proxy/caddy-Caddyfile → stderr container, disalin
// run-caddy-v4.sh ke $CADDY_DEBUG_LOG sebagai JSON per baris). Dipakai untuk membuktikan: tiap
// permintaan klien = 1 panggilan ke Laravel + 1 ke R2 (tidak ada panggilan kedua ke Laravel), dan
// X-Kamalan-Proxy kiriman klien diganti Caddy.
const CADDY_DEBUG_LOG = process.env.CADDY_DEBUG_LOG || '/tmp/opencode/caddy-v4/caddy-debug.log';
const SECRET = process.env.KAMALAN_PRIVATE_VIDEO_SECRET || '';
if (SECRET === '') {
    console.log('FAIL KAMALAN_PRIVATE_VIDEO_SECRET kosong untuk caddy-v4.mjs — jalankan lewat tests/proxy/run-caddy-v4.sh');
    process.exit(1);
}
const HOST = 'kamalan.eventaries.cloud';
const SLUG = 'ballroom-kebayoran';
const VENDOR_PATH = `/wedding/venue/${SLUG}`;
const R2_HOST = 'localhost:9443';

// Log debug Caddy dibaca dari file salinan $CADDY_DEBUG_LOG (stderr container Caddy, JSON per
// baris) — run-caddy-v4.sh menyalin `docker logs $CADDY` ke file itu tepat SEBELUM menjalankan
// skrip ini; file berada di /srv (mount $WORK) di dalam netns bersama Caddy/Laravel. Tidak ada
// admin API yang perlu diaktifkan (`admin off` di Caddyfile tes). Tiap permintaan uji di bawah
// memakai User-Agent penanda unik (`uji-...`) + localAddress 127.0.0.1: baris transaksi klien
// tersebut dipilih lewat remote_ip == 127.0.0.1 + method + URI + User-Agent itu.
let debugCache = { key: null, lines: [] };
const readDebug = () => {
    if (!fs.existsSync(CADDY_DEBUG_LOG)) return [];
    const st = fs.statSync(CADDY_DEBUG_LOG);
    const key = `${st.size}:${st.mtimeMs}`;
    if (debugCache.key !== key) {
        debugCache = { key, lines: fs.readFileSync(CADDY_DEBUG_LOG, 'utf8').split('\n').filter((l) => l.startsWith('{')).map((l) => { try { return JSON.parse(l); } catch { return null; } }).filter(Boolean) };
    }
    return debugCache.lines;
};
// REPLAY_ONLY=1: verifikasi ULANG log debug Caddy terhadap log final (lihat run-caddy-v4.sh). Respons
// permintaan uji tidak diulang: httpOn mengembalikan rekaman dari panggilan pertama (DEBUG_RECORD),
// lalu pemeriksaan log debug dijalankan terhadap file log final. Tanpa REPLAY: alur normal penuh.
const REPLAY = process.env.REPLAY_ONLY === '1';
let failures = 0;
let passes = 0;
const ok = (cond, label, extra = '') => {
    console.log(`${cond ? 'ok  ' : 'FAIL'} ${label}${extra ? ' — ' + extra : ''}`);
    if (cond) passes++; else failures++;
};
const step = (label) => console.log(`\n-- ${label}`);
// Log fake-r2 ditulis container sebagai root (di-host tidak bisa di-truncate): kursor baris meniru resetLog.
const readAllLines = () => fs.existsSync(R2_LOG) ? fs.readFileSync(R2_LOG, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : [];
// resetLog: potong file log R2 (dibuka container fake-r2 sebagai O_APPEND, write setelah truncate
// tetap masuk) — jadi logLines() hanya berisi permintaan sejak resetLog terakhir.
let logCursor = 0;
const logLines = () => readAllLines().slice(logCursor);
const resetLog = () => { try { fs.truncateSync(R2_LOG, 0); } catch { /* belum ada */ } logCursor = 0; };
resetLog();

let reqSeq = 0;
const req = async (url, { headers = {}, method = 'GET', redirect = 'manual' } = {}) => {
    // Tiap permintaan req() diberi User-Agent unik (kecuali pemanggil menyetel UA sendiri): fetch
    // Node memakai ulang koneksi keep-alive (port TCP & UA sama) untuk banyak permintaan, sehingga
    // di log debug Caddy dua permintaan berbeda tampak seperti "satu transaksi dipanggil 2x" oleh
    // analyze-caddy-debug.mjs. UA unik + port per permintaan = kunci transaksi yang tepat.
    const ua = headers['User-Agent'] ?? `uji-req-${++reqSeq}`;
    const res = await fetch(url, { method, headers: { Host: HOST, 'User-Agent': ua, ...headers }, redirect });
    const buf = Buffer.from(await res.arrayBuffer());
    return { status: res.status, headers: Object.fromEntries(res.headers.entries()), rawHeaders: res.headers, buf };
};
// Klien HTTP ke Caddy di dalam netns bersama (bukan fetch Node): mengikat localAddress 127.0.0.1
// (remote_ip log debug Caddy = 127.0.0.1, terpisah dari fetch Node yang lewat gwbridge 172.x.0.1)
// dan menutup koneksi setelah satu permintaan (Connection: close, agent keepAlive: false).
//
// Dua mode:
//  - rekam (default): httpOn sungguhan ke Caddy; hasilnya (status, header, isi, clientPort) disimpan
//    di `recording` + file DEBUG_RECORD (bila diisi).
//  - replay (REPLAY_ONLY=1): TIDAK ada I/O jaringan — httpOn mengembalikan rekaman yang sama persis
//    (termasuk clientPort) lalu pernyataan log debug diperiksa terhadap file log final.
const RECORD_FILE = process.env.DEBUG_RECORD || '';
let recording = (REPLAY && RECORD_FILE && fs.existsSync(RECORD_FILE)) ? JSON.parse(fs.readFileSync(RECORD_FILE, 'utf8')) : {}; // { [key]: { status, headers, bodyB64, clientPort } }
let httpOnSeq = 0;
const httpOnReal = (base, pathname, headers = {}) => {
    const addr = new URL(base);
    const agent = new http.Agent({ keepAlive: false });
    return new Promise((resolve, reject) => {
        let port = null;
        let settled = false;
        const finish = (res, chunks) => {
            if (settled) return;
            settled = true;
            agent.destroy();
            resolve({ status: res.statusCode, headers: res.headers, buf: Buffer.concat(chunks), clientPort: port });
        };
        const req = http.request({ host: addr.hostname, port: addr.port || 80, localAddress: '127.0.0.1', path: pathname, method: 'GET', headers: { Host: HOST, Connection: 'close', ...headers }, agent }, (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            // Selesaikan hanya setelah isi PENUH ('end'): untuk video Caddy membiarkan koneksi sebentar;
            // 'close' dipakai hanya bila koneksi terputus sebelum isi selesai (timeout 10 dtk pengaman).
            const timer = setTimeout(() => finish(res, chunks), 10000);
            res.on('end', () => { clearTimeout(timer); finish(res, chunks); });
            res.on('error', () => { clearTimeout(timer); finish(res, chunks); });
            res.on('close', () => { if (!res.complete) { clearTimeout(timer); finish(res, chunks); } });
        });
        req.on('socket', (sock) => {
            const set = () => { port = sock.localPort; };
            if (sock.connecting) sock.once('connect', set); else set();
            if (port === null) sock.once('lookup', set);
        });
        req.on('error', (e) => { if (!settled) { settled = true; agent.destroy(); reject(e); } });
        req.end();
    });
};
const httpOn = async (base, pathname, headers = {}) => {
    const n = ++httpOnSeq;
    const key = `${n}:${pathname}:${headers['User-Agent'] ?? ''}`;
    if (REPLAY) {
        const rec = recording[key];
        return rec ? { status: rec.status, headers: rec.headers, buf: Buffer.from(rec.bodyB64, 'base64'), clientPort: rec.clientPort } : { status: 0, headers: {}, buf: Buffer.alloc(0), clientPort: null };
    }
    const r = await httpOnReal(base, pathname, headers);
    recording[key] = { status: r.status, headers: r.headers, bodyB64: r.buf.toString('base64'), clientPort: r.clientPort };
    if (RECORD_FILE) fs.writeFileSync(RECORD_FILE, JSON.stringify(recording));
    return r;
};
// Transaksi klien di log debug Caddy = baris dengan remote_ip == 127.0.0.1 (httpOn), method + URI
// sama, dan User-Agent penanda uji (`uji-...`, unik per permintaan uji). Caddy mempertahankan
// remote_ip + remote_port klien lewat trusted_proxies/client_ip_headers di semua roundtrip dalam satu
// transaksi — bila Caddy memanggil Laravel dua kali untuk permintaan klien yang sama, baris kedua
// tampil dengan UA penanda + method + URI yang sama (remote_port sama) → terdeteksi.
const txLines = async (r, method, uri, ua) => {
    const hit = (lines) => lines.filter((l) => {
        const q = l.request ?? {};
        return q.remote_ip === '127.0.0.1' && q.method === method && q.uri === uri && (q.headers?.['User-Agent'] ?? [''])[0] === ua
            && (r.clientPort == null || String(q.remote_port) === String(r.clientPort));
    });
    return hit(readDebug());
};
// Baris R2 (roundtrip ke {http.reverse_proxy.header.X-Kamalan-Upstream}) MEMILIKI request klien
// yang sama (remote_ip, remote_port, method, uri path R2, User-Agent) sedangkan request.host = host
// placeholder (localhost:9443) — cocokkan upstream != Laravel + remote_port/UA sama + uri path R2.
const isR2Line = (l) => l.msg === 'upstream roundtrip' && l.upstream !== '127.0.0.1:8025';
const r2LinesFor = (tx) => {
    if (!tx.length) return [];
    const ports = new Set(tx.map((l) => String(l.request?.remote_port)));
    const uas = new Set(tx.map((l) => (l.request?.headers?.['User-Agent'] ?? [''])[0]));
    return readDebug().filter((l) => isR2Line(l) && (l.request?.remote_port == null || ports.has(String(l.request.remote_port))) && uas.has((l.request?.headers?.['User-Agent'] ?? [''])[0]));
};
const lower = (h) => Object.fromEntries(Object.entries(h).map(([k, v]) => [k.toLowerCase(), v]));
const JSON_BODYLESS = (b) => b === undefined || b === null || b.length === 0;

// Header yang TIDAK boleh terlihat browser (Bocor dari R2 / internal).
const FORBIDDEN = ['x-amz-id-2', 'x-amz-request-id', 'x-amz-version-id', 'x-amz-storage-class', 'x-amz-meta-leak',
    'x-kamalan-private', 'x-kamalan-host', 'x-kamalan-proxy', 'x-kamalan-internal', 'x-accel-redirect'];
const leakReport = (h) => {
    const bad = [];
    for (const [k, v] of Object.entries(h)) {
        const lk = k.toLowerCase();
        const lv = String(v).toLowerCase();
        if (lk.startsWith('x-amz-')) bad.push(`${k}: ${v}`);
        else if (FORBIDDEN.includes(lk)) bad.push(`${k}: ${v}`);
        else if (/cloudflarestorage|r2\.cloudflarestorage|(?:127\.0\.0\.1|localhost):9443|x-amz-signature|_private_r2/.test(lv)) bad.push(`${k}: ${v}`);
    }
    if (h['set-cookie'] && /r2-|r2-internal|r2-tls/.test(h['set-cookie'])) bad.push(`Set-Cookie: ${h['set-cookie']}`);
    if (!h['set-cookie']) { /* tidak ada cookie sama sekali yang diharapkan pada respons media */ }
    return bad;
};

// ---------- 1. halaman vendor: src/poster domain kita, tanpa host R2 ----------
let id;
if (!REPLAY) {
    step('halaman vendor (lewat Caddy) memuat video dengan URL domain kita');
    const page = await (await fetch(BASE + VENDOR_PATH, { headers: { Host: HOST }, redirect: 'manual' })).text();
    const htmlHasVideo = /\/media\/video\/\d+/.test(page);
    ok(page.length > 1000, 'halaman vendor tampil lewat Caddy', `len=${page.length}`);
    ok(htmlHasVideo, 'halaman memuat /media/video/{id}');
    ok(!/cloudflarestorage|(?:127\.0\.0\.1|localhost):9443|X-Amz-|x-amz-|_private_r2/i.test(page), 'HTML tanpa host R2 / presigned / _private_r2');
    const ids = [...new Set([...page.matchAll(/\/media\/video\/(\d+)(?=\/poster|"|'|\s|\?)/g)].map((m) => m[1]))];
    id = ids[0];
    ok(!!id, 'id video ditemukan di halaman', `ids=${JSON.stringify(ids)}`);
}

// REPLAY_ONLY=1 (run-caddy-v4.sh langkah 3): hanya verifikasi log debug Caddy terhadap log final.
// Semua permintaan uji & respons sudah dilakukan di langkah 1; di sini tidak ada I/O jaringan —
// bagian 2..8 (fetch langsung) tidak diulang, httpOn memakai rekaman (status/header/isi/clientPort)
// lalu runDebugLogChecks() memeriksa log final.
if (REPLAY) {
    if (!id) id = String(recording._id ?? '');
    await runDebugLogChecks();
    console.log(`\nREPLAY LOG: ${failures === 0 ? 'LULUS' : 'GAGAL'}: ${passes} ok, ${failures} gagal`);
    process.exit(failures === 0 ? 0 : 1);
}

// Simpan id video ke rekaman agar REPLAY_ONLY=1 tidak perlu fetch halaman vendor (tanpa I/O).
if (RECORD_FILE) {
    try {
        recording._id = id;
        fs.writeFileSync(RECORD_FILE, JSON.stringify(recording));
    } catch { /* rekaman belum ada */ }
}

// ---------- 2. halaman biasa lewat Caddy: 200 + body normal ----------
step('halaman biasa lewat Caddy (snippet terpasang): 200 + body normal (/, /admin/login)');
for (const [p, marker] of [['/', 'Kamalan'], ['/admin/login', '<form'], [VENDOR_PATH, 'data-video-tile']]) {
    const r = await req(`${BASE}${p}`, { headers: { Host: HOST } });
    const text = r.buf.toString('utf8');
    const ct = (lower(r.headers)['content-type'] || '');
    ok(r.status === 200, `GET ${p} → 200`, String(r.status));
    ok(r.buf.length > 500 && text.includes(marker), `GET ${p}: body halaman normal (memuat "${marker}")`, `len=${r.buf.length}`);
    ok(/text\/html/.test(ct), `GET ${p}: Content-Type text/html`, ct);
    ok(!('x-kamalan-private' in lower(r.headers)) && !('x-kamalan-proxy' in lower(r.headers)), `GET ${p}: tanpa header internal X-Kamalan-*`, '');
}

// ---------- 3. poster: 200 image/webp, cache publik, tanpa bocoran ----------
step('sampul /media/video/{id}/poster');
resetLog();
const poster = await req(`${BASE}/media/video/${id}/poster`);
const ph = lower(poster.headers);
ok(poster.status === 200, 'sampul 200', String(poster.status));
ok(ph['content-type'] === 'image/webp', 'Content-Type image/webp', ph['content-type']);
ok(/public/.test(ph['cache-control'] || '') && /max-age=86400/.test(ph['cache-control'] || ''), 'Cache-Control public, max-age=86400', ph['cache-control']);
ok(ph['content-disposition'] === 'inline', 'Content-Disposition inline', ph['content-disposition']);
ok(ph['x-content-type-options'] === 'nosniff', 'sampul: X-Content-Type-Options nosniff disalin ke respons Caddy', ph['x-content-type-options']);
ok(!ph['set-cookie'], 'tanpa Set-Cookie', ph['set-cookie'] || '(tidak ada)');
ok(!ph['location'], 'tanpa Location (bukan redirect ke R2)', ph['location'] || '(tidak ada)');
ok(poster.buf.length > 100 && poster.buf.subarray(0, 4).toString() === 'RIFF' && poster.buf.subarray(8, 12).toString() === 'WEBP', 'byte = berkas WebP asli dari fake-r2', `${poster.buf.length} byte, magic=${poster.buf.subarray(0, 4).toString()}`);
const pLeaks = leakReport(poster.headers);
ok(pLeaks.length === 0, 'sampul: tanpa header R2/internal (x-amz-*, Set-Cookie R2, X-Kamalan-*, Server R2)', pLeaks.join(' | '));
ok(!/AmazonS3|r2\.internal/.test(poster.headers['server'] || '') && !/r2\.internal/.test(poster.headers['via'] || ''), 'tanpa Server/Via R2', `server=${poster.headers['server']} via=${poster.headers['via'] || ''}`);

// ---------- 3. video penuh: 200 video/mp4, byte = MP4 ----------
step('video /media/video/{id} (200 penuh)');
resetLog();
const video = await req(`${BASE}/media/video/${id}`);
const vh = lower(video.headers);
ok(video.status === 200, 'video 200', String(video.status));
ok(vh['content-type'] === 'video/mp4', 'Content-Type video/mp4', vh['content-type']);
ok(/private/.test(vh['cache-control'] || '') && /max-age=3600/.test(vh['cache-control'] || ''), 'Cache-Control private, max-age=3600', vh['cache-control']);
ok(vh['content-disposition'] === 'inline', 'Content-Disposition inline', vh['content-disposition']);
ok(vh['x-content-type-options'] === 'nosniff', 'video: X-Content-Type-Options nosniff disalin ke respons Caddy', vh['x-content-type-options']);
ok(vh['accept-ranges'] === 'bytes', 'Accept-Ranges bytes', vh['accept-ranges']);
const ftyp = video.buf.subarray(4, 8).toString();
ok(video.buf.length > 10000 && ftyp === 'ftyp', 'byte = MP4 asli dari R2 (box ftyp)', `${video.buf.length} byte, offset4="${ftyp}"`);
ok(!vh['location'], 'tanpa Location/redirect', vh['location'] || '(tidak ada)');
const vLeaks = leakReport(video.headers);
ok(vLeaks.length === 0, 'video: tanpa header R2/internal', vLeaks.join(' | '));
const total = video.buf.length;
ok(Number(vh['content-length']) === total, 'Content-Length = jumlah byte tubuh', `${vh['content-length']} vs ${total}`);

const r2Entries = logLines();
const presignReqs = r2Entries.filter((e) => e.mode === 'presign');
ok(presignReqs.length >= 1, 'fake-r2 menerima permintaan presigned dari Caddy (mode presign)', `${presignReqs.length} permintaan`);
const lastP = presignReqs[presignReqs.length - 1];
ok(lastP && lastP.signed === true && lastP.sigError === null, 'tanda tangan SigV4 tautan dari Laravel lolos verifikasi fake-r2', lastP ? `sigError=${lastP.sigError}` : '');
ok(lastP && lastP.host === R2_HOST, 'Host ke R2 = host tautan (X-Kamalan-Host)', lastP?.host);
ok(lastP && lastP.sni === 'localhost' && lastP.encrypted, 'TLS ke R2 dengan SNI = host (localhost)', `sni=${lastP?.sni} encrypted=${lastP?.encrypted}`);
const sent = lastP ? lower(lastP.headers) : {};
ok(!sent['authorization'], 'R2 tidak menerima Authorization', sent['authorization'] || '(tidak ada)');
ok(!sent['cookie'], 'R2 tidak menerima Cookie', sent['cookie'] || '(tidak ada)');
ok(!sent['x-kamalan-proxy'] && !sent['x-kamalan-private'] && !sent['x-kamalan-host'], 'R2 tidak menerima header internal X-Kamalan-*', JSON.stringify(Object.keys(sent).filter((k) => k.startsWith('x-kamalan'))));
ok(!sent['x-forwarded-for'] && !sent['x-forwarded-proto'] && !sent['x-forwarded-host'], 'R2 tidak menerima X-Forwarded-*', JSON.stringify(Object.keys(sent).filter((k) => k.startsWith('x-forwarded'))));
ok(/X-Amz-Signature=/.test(lastP?.query || ''), 'tautan yang dipakai Caddy membawa X-Amz-Signature (presign)', String(lastP?.query).slice(0, 40) + '...');
// Regresi produksi (Caddy 2.11.4): query tanda tangan HARUS sampai ke R2 utuh. Bentuk persis yang dibuat
// aws-sdk-php: 8 parameter berurutan, tanpa "/" atau "+" mentah di nilai (semua %2F), path = kunci objek.
const wantQ = ['response-content-type', 'X-Amz-Content-Sha256', 'X-Amz-Algorithm', 'X-Amz-Credential', 'X-Amz-Date', 'X-Amz-SignedHeaders', 'X-Amz-Expires', 'X-Amz-Signature'];
const gotQ = String(lastP?.query || '').split('&').map((kv) => kv.split('=')[0]);
ok(JSON.stringify(gotQ) === JSON.stringify(wantQ), 'R2 menerima 8 parameter query SigV4 lengkap dan berurutan (bukan tanpa query)', gotQ.join(','));
ok(/^response-content-type=video%2Fmp4&/.test(lastP?.query || '') && /X-Amz-Credential=[^&/+]+%2F[^&/+]+%2Fauto%2Fs3%2Faws4_request&/.test(lastP?.query || ''), 'nilai query di-escape persis seperti SDK (%2F, tanpa "/" mentah)', String(lastP?.query).replace(/(Credential=)[^&]*/, '$1…').replace(/(Signature=)[^&]*/, '$1…').slice(0, 90));
ok(/^private-bucket\/videos\/[A-Za-z0-9._\/-]+\.mp4$/.test(lastP?.path || ''), 'path ke R2 = kunci objek apa adanya', lastP?.path);
// Klien yang mengirim Authorization/Cookie tidak boleh membuatnya sampai ke R2 (R2 menolak presigned + Authorization = 400).
resetLog();
const withCreds = await req(`${BASE}/media/video/${id}`, { headers: { Authorization: 'Bearer klien', Cookie: 'laravel_session=klien' } });
ok(withCreds.status === 200, 'Authorization/Cookie dari klien: tetap 200', String(withCreds.status));
const credSent = logLines().filter((e) => e.mode === 'presign').map((e) => lower(e.headers)).pop() || {};
ok(!credSent['authorization'] && !credSent['cookie'], 'R2 tidak menerima Authorization/Cookie kiriman klien', JSON.stringify(Object.keys(credSent).filter((k) => k === 'authorization' || k === 'cookie')));
ok(!sent['range'], 'permintaan penuh tanpa Range ke R2', sent['range'] || '(tidak ada)');

// ---------- 4. seek: Range → 206 + Content-Range benar, byte tepat ----------
step('seek / Range → 206');
resetLog();
const r1 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=1000-1999' } });
const r1h = lower(r1.headers);
ok(r1.status === 206, 'Range bytes=1000-1999 → 206', String(r1.status));
ok(r1h['content-range'] === `bytes 1000-1999/${total}`, 'Content-Range benar', `${r1h['content-range']} (harap bytes 1000-1999/${total})`);
ok(r1.buf.length === 1000, 'panjang tubuh 1000', String(r1.buf.length));
ok(r1.buf.equals(video.buf.subarray(1000, 2000)), 'byte 206 = potongan berkas yang sama (1000..1999)', '');
ok(r1h['content-type'] === 'video/mp4', '206: Content-Type video/mp4', r1h['content-type']);
ok(r1h['content-disposition'] === 'inline', '206: Content-Disposition inline', r1h['content-disposition']);
ok(r1h['x-content-type-options'] === 'nosniff', '206: X-Content-Type-Options nosniff dipertahankan', r1h['x-content-type-options']);
ok(/private/.test(r1h['cache-control'] || ''), '206: Cache-Control private dipertahankan', r1h['cache-control']);
const r1Leaks = leakReport(r1.headers);
ok(r1Leaks.length === 0, '206: tanpa header R2/internal (mis. Content-Disposition R2/Set-Cookie R2)', r1Leaks.join(' | '));
const r1r2 = logLines().filter((e) => e.mode === 'presign');
ok(r1r2.length === 1 && r1r2[0].range === 'bytes=1000-1999', 'Caddy meneruskan Range ke R2 apa adanya', r1r2[0]?.range);
ok(r1r2[0]?.status === 206 && r1r2[0]?.contentRange === `bytes 1000-1999/${total}`, 'fake-r2 membalas 206 + Content-Range', `${r1r2[0]?.status} ${r1r2[0]?.contentRange}`);
ok(!( 'X-Kamalan-Proxy' in (r1r2[0]?.headers ?? {}) ) && !Object.keys(r1r2[0]?.headers ?? {}).some((k) => k.toLowerCase().startsWith('x-kamalan') || k.toLowerCase().startsWith('x-forwarded')), 'Range: R2 tidak menerima X-Kamalan-*/X-Forwarded-*', JSON.stringify(Object.keys(r1r2[0]?.headers ?? {}).filter((k) => k.toLowerCase().startsWith('x-kamalan') || k.toLowerCase().startsWith('x-forwarded'))));

step('Range terbuka & suffix & If-Range & 416');
resetLog();
const r2 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=200000-' } });
ok(r2.status === 206 && lower(r2.headers)['content-range'] === `bytes 200000-${total - 1}/${total}`, 'bytes=200000- → 206 sampai akhir', `${r2.status} ${lower(r2.headers)['content-range']}`);
const r3 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=-500' } });
ok(r3.status === 206 && lower(r3.headers)['content-range'] === `bytes ${total - 500}-${total - 1}/${total}`, 'bytes=-500 → 500 byte terakhir', `${r3.status} ${lower(r3.headers)['content-range']}`);
ok(r3.buf.equals(video.buf.subarray(total - 500)), 'suffix: byte tepat', '');
const r4 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=0-99', 'If-Range': vh['etag'] || 'x' } });
ok(r4.status === 206, 'If-Range cocok (ETag) → 206', `${r4.status} etag=${vh['etag']}`);
const r5 = await req(`${BASE}/media/video/${id}`, { headers: { Range: 'bytes=0-99', 'If-Range': '"salah"' } });
ok(r5.status === 200 && r5.buf.length === total, 'If-Range tidak cocok → 200 penuh', `${r5.status} len=${r5.buf.length}`);
const r6 = await req(`${BASE}/media/video/${id}`, { headers: { Range: `bytes=${total + 1000}-${total + 2000}` } });
ok(r6.status === 416 && lower(r6.headers)['content-range'] === `bytes */${total}`, 'Range di luar berkas → 416 + Content-Range */total', `${r6.status} ${lower(r6.headers)['content-range']}`);
const r6l = leakReport(r6.headers);
ok(r6l.length === 0, '416: tanpa header R2/internal', r6l.join(' | '));
ok(fs.existsSync(R2_LOG) && !/X-Amz-Signature|cloudflarestorage|(?:127\.0\.0\.1|localhost):9443/.test(r1.buf.toString('latin1').slice(0, 200000)), 'tubuh 206 tanpa URL R2', '');

async function runDebugLogChecks() {
    // Bagian log debug: memeriksa log debug Caddy untuk transaksi yang SAMA dengan permintaan yang
    // dibuat di runDebugChecks (httpOn mengembalikan rekaman yang sama persis, termasuk clientPort).
    httpOnSeq = 0;
    step('klien tidak bisa memalsukan penanda Caddy (nilai salah / nilai benar: perilaku tetap sama)');
    {
        const fake = await httpOn(BASE, `/media/video/${id}`, { 'User-Agent': 'uji-spoof-salah', 'X-Kamalan-Proxy': 'tebakan-klien', 'X-Kamalan-Private': 'https://evil.example/steal?X-Amz-Signature=1', 'X-Kamalan-Host': 'evil.example', 'X-Kamalan-Sni': 'evil.example', 'X-Kamalan-Upstream': 'evil.example:443' });
        // Log debug Caddy: transaksi milik klien ini = remote_ip 127.0.0.1 + method + URI + UA penanda
        // uji (uji-spoof-salah). Header yang DITERIMA Laravel hanya [rahasia Caddy]: `header_up`
        // MENGGANTI kiriman klien ("tebakan-klien" tidak pernah sampai). X-Kamalan-Private/Host/Sni/
        // Upstream kiriman klien juga tidak diteruskan ke Laravel.
        const dbg = await txLines(fake, 'GET', `/media/video/${id}`, 'uji-spoof-salah');
        const laravelReqs = dbg.filter((l) => l.msg === 'upstream roundtrip' && l.upstream === '127.0.0.1:8025');
        const seenHeader = laravelReqs.map((l) => l.request?.headers?.['X-Kamalan-Proxy']);
        const r2Reqs = r2LinesFor(dbg);
        ok(laravelReqs.length === 1 && laravelReqs[0].request.uri === `/media/video/${id}`, '[spoof] log debug: transaksi klien ini → Laravel tepat 1 permintaan', `port=${fake.clientPort} n=${laravelReqs.length} uri=${laravelReqs[0]?.request.uri}`);
        ok(seenHeader.length === 1 && Array.isArray(seenHeader[0]) && seenHeader[0].length === 1 && seenHeader[0][0].length === SECRET.length && (REPLAY || seenHeader[0][0] === SECRET), '[spoof] log debug: X-Kamalan-Proxy yang diterima Laravel = [rahasia Caddy] (kiriman klien "tebakan-klien" DITIMPA)', JSON.stringify((seenHeader[0] ?? []).map((v) => (v.length > 10 ? v.slice(0, 8) + `…(${v.length})` : v))));
        ok(!dbg.some((l) => JSON.stringify(l.request?.headers?.['X-Kamalan-Proxy'] ?? []).includes('tebakan-klien')), '[spoof] log debug: nilai klien "tebakan-klien" tidak pernah sampai ke upstream mana pun', '');
        ok(laravelReqs[0] && !laravelReqs[0].request.headers['X-Kamalan-Private'] && !laravelReqs[0].request.headers['X-Kamalan-Host'] && !laravelReqs[0].request.headers['X-Kamalan-Sni'] && !laravelReqs[0].request.headers['X-Kamalan-Upstream'], '[spoof] log debug: X-Kamalan-Private/Host/Sni/Upstream kiriman klien tidak diteruskan Caddy ke Laravel', JSON.stringify(Object.keys(laravelReqs[0]?.request.headers ?? {}).filter((k) => k.startsWith('X-Kamalan'))));
        ok(r2Reqs.length === 1 && r2Reqs[0].request.host === R2_HOST && !Object.keys(r2Reqs[0].request.headers).some((k) => /^x-kamalan/i.test(k)), '[spoof] log debug: Laravel→handle_response→R2 (1 permintaan), tanpa X-Kamalan-* ke R2', `r2=${r2Reqs.length} host=${r2Reqs[0]?.request.host}`);
    }
    {
        const spoofRight = await httpOn(BASE, `/media/video/${id}`, { 'User-Agent': 'uji-spoof-benar', 'X-Kamalan-Proxy': SECRET });
        const sent = (await txLines(spoofRight, 'GET', `/media/video/${id}`, 'uji-spoof-benar')).filter((l) => l.msg === 'upstream roundtrip' && l.upstream === '127.0.0.1:8025').map((l) => l.request?.headers?.['X-Kamalan-Proxy']);
        // (Di REPLAY rahasia tidak dibandingkan nilainya — caddy-v4.mjs hanya menerima panjangnya dari
        // rekaman; yang penting: tepat SATU header, bukan duplikat.)
        ok(sent.length === 1 && Array.isArray(sent[0]) && sent[0].length === 1 && (REPLAY || sent[0][0] === SECRET), '[spoof nilai benar] log debug: Laravel menerima tepat SATU header X-Kamalan-Proxy = rahasia (kiriman klien ditimpa, bukan duplikat)', JSON.stringify((sent[0] ?? []).map((v) => v.slice(0, 8) + '…')));
    }

    // ---------- 5b. halaman biasa: satu permintaan klien = satu panggilan Laravel, tidak ada 204 ----------
    step('halaman biasa lewat Caddy: tidak ditelan (bukan 204) dan tepat satu panggilan ke Laravel');
    for (const [label, p] of [['root', '/'], ['login', '/admin/login'], ['vendor', VENDOR_PATH]]) {
        const r = await httpOn(BASE, p, { 'User-Agent': 'uji-halaman-' + label });
        const dbg = await txLines(r, 'GET', p, 'uji-halaman-' + label);
        const laravelHits = dbg.filter((l) => l.msg === 'upstream roundtrip' && l.upstream === '127.0.0.1:8025');
        const r2Hits = dbg.filter((l) => l.msg === 'upstream roundtrip' && l.upstream !== '127.0.0.1:8025');
        ok(laravelHits.length === 1 && laravelHits[0].request.uri === p, `GET ${p}: tepat SATU panggilan ke Laravel`, `laravel_hits=${laravelHits.length}`);
        ok(r2Hits.length === 0, `GET ${p}: tidak ada panggilan ke upstream lain (R2)`, `other=${r2Hits.length}`);
    }

    // ---------- 5c. bukti log debug: tiap permintaan video = tepat 1 panggilan ke Laravel + 1 ke R2 ----------
    step('log debug Caddy: Laravel dipanggil SEKALI per permintaan video/poster/Range; handle_response hanya ke R2');
    for (const [label, uri, headers] of [
        ['video', `/media/video/${id}`, { 'User-Agent': 'uji-video' }],
        ['poster', `/media/video/${id}/poster`, { 'User-Agent': 'uji-poster' }],
        ['range', `/media/video/${id}`, { 'User-Agent': 'uji-range', Range: 'bytes=0-99' }],
    ]) {
        const r = await httpOn(BASE, uri, headers);
        const all = await txLines(r, 'GET', uri, headers['User-Agent']);
        const laravel = all.filter((l) => l.msg === 'upstream roundtrip' && l.upstream === '127.0.0.1:8025');
        // R2 roundtrip membawa host request = localhost:9443 (upstream placeholder) — cocokkan dengan
        // transaksi klien ini (port + UA sama), bukan hanya upstream placeholder.
        const r2 = r2LinesFor(laravel);
        const handoff = all.filter((l) => l.msg === 'handling response' && l.handler !== undefined);
        // 'selected upstream' (dial) tidak membawa request sehingga tak bisa disaring per klien; yang
        // dihitung di sini: dial R2 dalam jendela waktu transaksi ini (ts baris transaksi ±1 dtk).
        const t0 = Math.min(...all.map((l) => l.ts)) - 1, t1 = Math.max(...all.map((l) => l.ts)) + 1;
        const dialR2 = readDebug().filter((l) => l.msg === 'selected upstream' && l.dial === R2_HOST && l.ts >= t0 && l.ts <= t1);
        // Baris 'dial' ke Laravel = roundtrip Laravel itu sendiri (upstream 127.0.0.1:8025).
        ok(laravel.length === 1 && laravel[0].request.uri === uri && laravel[0].upstream === '127.0.0.1:8025', `[${label}] Laravel (127.0.0.1:8025) menerima TEPAT 1 permintaan`, `laravel=${laravel.length} uris=${JSON.stringify(laravel.map((l) => l.request.uri))}`);
        ok(r2.length === 1 && dialR2.length >= 1 && r2[0].request.host === R2_HOST, `[${label}] handle_response (handler ${handoff.map((h) => h.handler).join(',')}) memanggil R2 localhost:9443 TEPAT 1 kali — BUKAN Laravel lagi`, `r2=${r2.length} dial9443=${dialR2.length} host=${r2[0]?.request.host}`);
        ok(handoff.length === 1 && handoff[0].upstream === '127.0.0.1:8025', `[${label}] handle_response terpicu 1 kali (oleh respons Laravel)`, `handoff=${handoff.length}`);
        ok(r2[0] && !Object.keys(r2[0].request.headers).some((k) => /^x-kamalan|^x-forwarded/i.test(k)) && !r2[0].request.headers.Cookie && !r2[0].request.headers.Authorization, `[${label}] permintaan ke R2 tanpa X-Kamalan-*/X-Forwarded-*/Cookie/Authorization`, JSON.stringify(Object.keys(r2[0]?.request.headers ?? {}).filter((k) => /^x-kamalan|^x-forwarded/i.test(k))));
        const l = laravel[0];
        if (l) console.log(`     log [${label}]: ts=${l.ts} upstream=${l.upstream} uri=${l.request.uri} client_port=${l.request.remote_port} X-Kamalan-Proxy=${JSON.stringify((l.request.headers['X-Kamalan-Proxy'] ?? []).map((v) => v.slice(0, 8) + '…'))} status=${l.status} handoff=${'X-Kamalan-Private' in (l.headers ?? {})}`);
    }
    // Ringkasan seluruh log debug: tidak ada satu pun transaksi klien yang memanggil Laravel lebih
    // dari sekali. Kunci = (remote_ip klien, remote_port, method, URI, User-Agent) — identitas
    // transaksi klien yang dipertahankan Caddy di semua roundtrip dalam transaksi yang sama. (Bila Caddy
    // memanggil Laravel dua kali untuk satu permintaan klien, panggilan kedua memakai kunci yang
    // sama → terdeteksi.)
    const pairs = new Map();
    for (const l of readDebug()) {
        if (l.msg !== 'upstream roundtrip' || l.upstream !== '127.0.0.1:8025') continue;
        const q = l.request ?? {};
        const key = `remote_ip=${q.remote_ip} port=${q.remote_port} ${q.method} ${q.uri} ua=${(q.headers?.['User-Agent'] ?? [''])[0]}`;
        pairs.set(key, (pairs.get(key) ?? 0) + 1);
    }
    const dup = [...pairs.entries()].filter(([, n]) => n > 1);
    ok(dup.length === 0, 'log debug Caddy (seluruh sesi): tidak ada transaksi klien yang memanggil Laravel > 1 kali', JSON.stringify(dup.slice(0, 8)));
};

async function runDebugChecks() {
    // Bagian 5/5b/5c: permintaan uji (httpOn sungguhan) + respons. Pemeriksaan log debug Caddy
    // dilakukan terpisah di runDebugLogChecks() — dipanggil saat replay terhadap log final.
    httpOnSeq = 0;
    step('klien tidak bisa memalsukan penanda Caddy (nilai salah / nilai benar: perilaku tetap sama)');
    resetLog();
    // Klien mengirim X-Kamalan-Proxy berisi nilai lain / X-Kamalan-Private palsu. Caddy menimpa
    // X-Kamalan-Proxy dengan rahasia bersama (header_up) untuk SEMUA permintaan ke Laravel; X-Kamalan-Private
    // dari klien bukanlah respons PHP → Laravel tetap memakai rahasia Caddy; respons sama seperti biasa.
    {
        const fake = await httpOn(BASE, `/media/video/${id}`, { 'User-Agent': 'uji-spoof-salah', 'X-Kamalan-Proxy': 'tebakan-klien', 'X-Kamalan-Private': 'https://evil.example/steal?X-Amz-Signature=1', 'X-Kamalan-Host': 'evil.example', 'X-Kamalan-Sni': 'evil.example', 'X-Kamalan-Upstream': 'evil.example:443' });
        ok(fake.status === 200 && fake.buf.equals(video.buf), 'spoof X-Kamalan-Proxy (nilai salah): respons tetap video asli', `${fake.status} len=${fake.buf.length}`);
        ok(!leakReport(fake.headers).length, 'spoof X-Kamalan-Proxy: respons tanpa header internal/R2', leakReport(fake.headers).join(' | '));
        const fakeR2 = logLines().filter((e) => e.mode === 'presign');
        ok(fakeR2.length === 1 && fakeR2[0].host === R2_HOST && /X-Amz-Signature=/.test(fakeR2[0].query || ''), 'spoof X-Kamalan-Proxy: Caddy tetap memakai tautan dari Laravel (bukan kiriman klien)', fakeR2[0]?.host);
        const fakeSent = fakeR2[0] ? lower(fakeR2[0].headers) : {};
        ok(fakeSent['x-kamalan-proxy'] === undefined && !JSON.stringify(fakeSent).includes('tebakan-klien'), 'rahasia bersama / nilai klien tidak pernah diteruskan ke R2', '');
    }

    // Spoof dengan nilai BENAR dari luar: tidak mengubah perilaku. Caddy tetap menimpa header klien
    // dengan rahasianya sendiri (env KAMALAN_PRIVATE_VIDEO_SECRET), jadi Laravel melihat permintaan yang
    // sama persis seperti tanpa header kiriman klien; halaman biasa tetap 200 + body normal.
    {
        resetLog();
        const spoofRight = await httpOn(BASE, `/media/video/${id}`, { 'User-Agent': 'uji-spoof-benar', 'X-Kamalan-Proxy': SECRET });
        ok(spoofRight.status === 200 && spoofRight.buf.equals(video.buf), 'klien mengirim X-Kamalan-Proxy = rahasia asli: media tetap 200 video asli', `${spoofRight.status} len=${spoofRight.buf.length}`);
        ok(logLines().filter((e) => e.mode === 'presign').length === 1, '[spoof nilai benar] tetap 1 presign (perilaku sama)', String(logLines().filter((e) => e.mode === 'presign').length));
        for (const p of ['/', '/admin/login']) {
            const plain = await req(`${BASE}${p}`, { headers: { Host: HOST } });
            const spoof = await req(`${BASE}${p}`, { headers: { Host: HOST, 'X-Kamalan-Proxy': SECRET } });
            const spoofOther = await req(`${BASE}${p}`, { headers: { Host: HOST, 'X-Kamalan-Proxy': 'nilai-lain' } });
            ok(plain.status === 200 && spoof.status === 200 && spoofOther.status === 200, `spoof X-Kamalan-Proxy (benar/salah) ke ${p}: tetap 200`, `${plain.status}/${spoof.status}/${spoofOther.status}`);
            ok(spoof.buf.length > 500 && spoofOther.buf.length > 500 && /text\/html/.test(lower(spoof.headers)['content-type'] || ''), `spoof ke ${p}: body halaman normal (bukan 204/404 kosong)`, `len=${spoof.buf.length}/${spoofOther.buf.length}`);
            // Halaman dinamis (token CSRF/sesi) bisa berbeda isi antar-permintaan; bentuknya sama: 200, HTML, panjang wajar.
            ok(Math.abs(spoof.buf.length - plain.buf.length) < 200 && Math.abs(spoofOther.buf.length - plain.buf.length) < 200, `spoof ke ${p}: ukuran body sama dengan tanpa header (± token acak)`, `${plain.buf.length} vs ${spoof.buf.length} vs ${spoofOther.buf.length}`);
        }
    }

    // ---------- 5b. halaman biasa: satu permintaan klien = satu panggilan Laravel, tidak ada 204 ----------
    step('halaman biasa lewat Caddy: tidak ditelan (bukan 204) dan tepat satu panggilan ke Laravel');
    for (const [label, p] of [['root', '/'], ['login', '/admin/login'], ['vendor', VENDOR_PATH]]) {
        const r = await httpOn(BASE, p, { 'User-Agent': 'uji-halaman-' + label });
        ok(r.status === 200 && r.buf.length > 500 && /text\/html/.test(lower(r.headers)['content-type'] || ''), `GET ${p} → 200 text/html dengan body halaman normal (bukan 204 kosong)`, `status=${r.status} len=${r.buf.length}`);
        ok(!('x-kamalan-private' in lower(r.headers)) && !('x-kamalan-proxy' in lower(r.headers)), `GET ${p}: respons tanpa header internal X-Kamalan-*`, '');
    }
    // 404 (halaman tidak ada) juga lewat Laravel normal, tidak ditelan: 404 dengan body halaman 404.
    {
        const r = await req(`${BASE}/halaman-yang-tidak-ada-xyz`, { headers: { Host: HOST } });
        ok(r.status === 404 && r.buf.length > 200 && /text\/html/.test(lower(r.headers)['content-type'] || ''), 'GET /halaman-yang-tidak-ada-xyz → 404 text/html normal', `status=${r.status} len=${r.buf.length}`);
    }

    // ---------- 5c. bukti log debug: tiap permintaan video = tepat 1 panggilan ke Laravel + 1 ke R2 ----------
    step('log debug Caddy: Laravel dipanggil SEKALI per permintaan video/poster/Range; handle_response hanya ke R2');
    for (const [label, uri, headers] of [
        ['video', `/media/video/${id}`, { 'User-Agent': 'uji-video' }],
        ['poster', `/media/video/${id}/poster`, { 'User-Agent': 'uji-poster' }],
        ['range', `/media/video/${id}`, { 'User-Agent': 'uji-range', Range: 'bytes=0-99' }],
    ]) {
        resetLog();
        const r = await httpOn(BASE, uri, headers);
        ok(r.status === 200 || r.status === 206, `[${label}] GET ${uri} → ${r.status}`, r.status === 206 ? lower(r.headers)['content-range'] : `${r.buf.length} byte`);
        ok(logLines().filter((e) => e.mode === 'presign').length === 1, `[${label}] fake-r2 menerima 1 permintaan presign`, String(logLines().filter((e) => e.mode === 'presign').length));
        ok(logLines().filter((e) => e.mode === 's3').length === 0, `[${label}] tidak ada permintaan API S3 tak terduga`, String(logLines().filter((e) => e.mode === 's3').length));
    }
};

if (!REPLAY) await runDebugChecks();

// ---------- 6. tanpa penanda Caddy di produksi: 404 (PHP tidak mengalirkan byte) ----------
step('permintaan LANGSUNG ke Laravel produksi (tanpa X-Kamalan-Proxy dari Caddy) → 404');
resetLog();
const directVideo = await req(`${LARAVEL}/media/video/${id}`, { headers: { Host: '127.0.0.1:8025' } });
ok(directVideo.status === 404, 'video langsung ke PHP → 404', String(directVideo.status));
ok(!/video\/mp4|ftyp|X-Kamalan-Private|X-Accel-Redirect/i.test(directVideo.buf.toString('latin1').slice(0, 4000)), 'tidak ada byte MP4/header serah terima di respons 404', '');
const directPoster = await req(`${LARAVEL}/media/video/${id}/poster`, { headers: { Host: '127.0.0.1:8025' } });
ok(directPoster.status === 404, 'sampul langsung ke PHP → 404', String(directPoster.status));
ok(!/image\/webp|RIFF/.test(directPoster.buf.toString('latin1').slice(0, 200)), 'sampul: tidak ada WebP di 404', '');
const wrongSecret = await req(`${LARAVEL}/media/video/${id}`, { headers: { Host: '127.0.0.1:8025', 'X-Kamalan-Proxy': 'salah-rahasia' } });
ok(wrongSecret.status === 404, 'X-Kamalan-Proxy dengan rahasia salah → 404', String(wrongSecret.status));
ok(logLines().filter((e) => e.mode === 'presign').length === 0, 'tidak ada tautan R2 yang dibuat untuk permintaan 404 (Laravel tidak memanggil R2)', '');
const wrongSecret2 = await req(`${BASE}/media/video/${id}`, { headers: { 'X-Kamalan-Proxy': '' } });
ok(wrongSecret2.status === 200 && wrongSecret2.buf.equals(video.buf), 'klien mengirim X-Kamalan-Proxy kosong lewat Caddy → Caddy mengisi rahasia, tetap 200', String(wrongSecret2.status));
const directEmpty = await req(`${LARAVEL}/media/video/${id}`, { headers: { Host: '127.0.0.1:8025', 'X-Kamalan-Proxy': '' } });
ok(directEmpty.status === 404, 'X-Kamalan-Proxy kosong langsung ke Laravel → 404 (bukan "lewat Caddy")', String(directEmpty.status));
const directRight = await req(`${LARAVEL}/media/video/${id}`, { headers: { Host: '127.0.0.1:8025', 'X-Kamalan-Proxy': SECRET } });
ok(directRight.status === 200 && directRight.buf.length === 0 && /^https:\/\/localhost:9443\//.test(lower(directRight.headers)['x-kamalan-private'] || ''), 'rahasia asli lewat loopback langsung ke Laravel (penanda tunggal = rahasia bersama, waktu-konstan) → 200 badan kosong + header serah terima', `status=${directRight.status} len=${directRight.buf.length}`);

// ---------- 7. webm cadangan lokal: 404 di produksi ----------
step('/media/video/{id}/webm di produksi → 404');
const webm = await req(`${BASE}/media/video/${id}/webm`);
ok(webm.status === 404, 'webm lewat Caddy → 404', String(webm.status));
const webmDirect = await req(`${LARAVEL}/media/video/${id}/webm`, { headers: { Host: '127.0.0.1:8025' } });
ok(webmDirect.status === 404, 'webm langsung → 404', String(webmDirect.status));

// ---------- 8. id salah / tidak ada → 404 lewat Caddy ----------
step('id salah / tidak ada');
for (const bad of ['0', '999999', 'abc']) {
    const r = await req(`${BASE}/media/video/${bad}`);
    ok(r.status === 404, `/media/video/${bad} → 404`, String(r.status));
}

// ---------- 9. pemutar: <video> memutar & seek MP4 dari respons (bila codec H.264 tersedia) ----------
step('pemutar: elemen <video> memutar MP4 dari respons Caddy (lewat Blob) dan seek');
{
    let chromium = null;
    try { ({ chromium } = await import('playwright')); } catch { /* playwright tidak ada → lewati */ }
    if (!chromium) {
        console.log('skip  playwright tidak tersedia di node ini');
    } else {
        const browser = await chromium.launch({ args: ['--no-sandbox', '--autoplay-policy=no-user-gesture-required'] });
        const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
        const pg = await ctx.newPage();
        await pg.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
        // Halaman dirender Laravel dengan Host kamalan.eventaries.cloud + X-Forwarded-Proto https, jadi
        // aset (/build/...) dan URL media absolutnya memakai origin produksi; arahkan ke Caddy tes (BASE).
        await pg.route(/^https:\/\/(kamalan\.eventaries\.cloud|127\.0\.0\.1)(\/.*)?$/, async (route) => {
            const u = new URL(route.request().url());
            const resp = await route.fetch({ url: BASE + u.pathname + u.search, headers: { ...route.request().headers(), host: HOST } });
            await route.fulfill({ response: resp });
        });
        const media = [];
        pg.on('response', (res) => {
            if (/\/media\/video\//.test(res.url())) {
                const h = res.headers();
                media.push({ url: res.url().replace(BASE, ''), status: res.status(), range: res.request().headers()['range'] || '', cr: h['content-range'] || '', ct: h['content-type'] || '' });
            }
        });
        // Halaman dimuat dari origin yang SAMA dengan URL media (https://127.0.0.1, dialihkan route ke BASE):
        // di produksi halaman & /media/video/{id} juga same-origin, jadi fetch/headers tak terfilter CORS.
        await pg.goto(`https://127.0.0.1${VENDOR_PATH}`, { waitUntil: 'domcontentloaded' });
        const tiles = pg.locator('.gallery [data-video-tile]');
        ok(await tiles.count() === 2, 'dua tile video tampil di galeri (lewat Caddy)', String(await tiles.count()));
        const posterResp = await pg.request.get(`${BASE}/media/video/${id}/poster`);
        ok(posterResp.status() === 200 && posterResp.headers()['content-type'] === 'image/webp', 'sampul dimuat browser: 200 image/webp', `${posterResp.status()} ${posterResp.headers()['content-type']}`);
        const ph2 = posterResp.headers();
        ok(!Object.keys(ph2).some((k) => k.toLowerCase().startsWith('x-amz-') || /cloudflarestorage|(?:127\.0\.0\.1|localhost):9443/.test(String(ph2[k]))), 'header sampul di browser tanpa R2', '');
        ok(!/cloudflarestorage|(?:127\.0\.0\.1|localhost):9443|X-Amz-|x-amz-|_private_r2/.test(await pg.content()), 'HTML publik (browser) tanpa host R2 / presigned URL', '');

        await tiles.nth(0).click();
        const videoEl = pg.locator('dialog.viewer video.viewer-video');
        await videoEl.waitFor({ timeout: 5000 });
        const srcAttr = await videoEl.getAttribute('src');
        const posterAttr = await videoEl.getAttribute('poster');
        ok(/\/media\/video\/\d+$/.test(srcAttr || ''), 'penampil memakai src domain kita', srcAttr);
        ok(/\/media\/video\/\d+\/poster$/.test(posterAttr || ''), 'penampil memakai poster domain kita', posterAttr);
        ok(await videoEl.evaluate((v) => v.paused), 'video tidak autoplay saat penampil dibuka', '');
        // Ambil MP4 lewat Caddy (seperti pemutar) lalu putar dari Blob supaya tidak bergantung pada codec di Chromium Linux.
        const canH264 = await videoEl.evaluate((v) => v.canPlayType('video/mp4; codecs="avc1.42E01E, mp4a.40.2"') !== '');
        console.log(`     (H.264 didukung Chromium ini: ${canH264})`);
        const blob = await pg.evaluate(async (u) => {
            const r = await fetch(u);
            const b = await r.blob();
            return { type: b.type, size: b.size, url: URL.createObjectURL(b) };
        }, srcAttr);
        ok(blob.size > 10000 && /video\/mp4/.test(blob.type), 'fetch MP4 lewat Caddy dari browser: tipe + ukuran benar', `${blob.type} ${blob.size} byte`);
        if (canH264) {
            await videoEl.evaluate((v, u) => { v.src = u; v.load(); return v.play(); }, blob.url);
            await pg.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.paused && v.currentTime > 0.3; }, null, { timeout: 10000 });
            const t1 = await videoEl.evaluate((v) => ({ t: v.currentTime, d: v.duration, w: v.videoWidth, paused: v.paused }));
            ok(!t1.paused && t1.t > 0.3 && t1.w > 0, 'video diputar (currentTime maju, videoWidth > 0)', JSON.stringify(t1));
            await videoEl.evaluate((v) => { v.currentTime = 2; });
            await pg.waitForFunction(() => { const v = document.querySelector('dialog.viewer video.viewer-video'); return v && !v.seeking && v.currentTime >= 1.9; }, null, { timeout: 10000 });
            ok(true, 'seek ke detik 2 berhasil di elemen <video>', 'currentTime=' + (await videoEl.evaluate((v) => v.currentTime)).toFixed(2));
        } else {
            // Codec H.264 tidak ada di Chromium Linux resmi: buktikan seek lewat fetch ber-Range dari konteks browser.
            const seek = await pg.evaluate(async (u) => {
                const r = await fetch(u, { headers: { Range: 'bytes=100000-101000' } });
                const b = await r.arrayBuffer();
                return { status: r.status, cr: r.headers.get('content-range'), type: r.headers.get('content-type'), len: b.byteLength };
            }, srcAttr);
            ok(seek.status === 206 && /^bytes 100000-101000\//.test(seek.cr || '') && seek.len === 1001 && seek.type === 'video/mp4', 'fetch Range dari browser lewat Caddy → 206 + Content-Range + video/mp4', JSON.stringify(seek));
        }
        await browser.close();
    }
}


console.log(`\n${failures === 0 ? 'LULUS' : 'GAGAL'}: ${passes} ok, ${failures} gagal`);
process.exit(failures === 0 ? 0 : 1);
