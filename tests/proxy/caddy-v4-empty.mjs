// Pemeriksaan rahasia KOSONG (tests/proxy/run-caddy-v4.sh SECRET_MODE=empty):
//   - MEDIA_VIDEO_PROXY_SECRET="" di Laravel DAN KAMALAN_PRIVATE_VIDEO_SECRET="" di Caddy.
//   - Laravel: penanda kosong == rahasia kosong TIDAK BOLEH dianggap "lewat Caddy": media → 404,
//     tanpa header serah terima, tanpa presign. Halaman biasa tetap 200.
//   - Caddy tetap memasang header_up X-Kamalan-Proxy "{env.KAMALAN_PRIVATE_VIDEO_SECRET}" (kosong),
//     jadi Laravel menerima X-Kamalan-Proxy: "" — dan tetap menolak.
//
// Env: BASE, LARAVEL, CADDY_DEBUG_LOG, R2_LOG.
import fs from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8030';
const LARAVEL = process.env.LARAVEL || 'http://127.0.0.1:8025';
const CADDY_DEBUG_LOG = process.env.CADDY_DEBUG_LOG || '/tmp/opencode/caddy-v4/caddy-debug.log';
const R2_LOG = process.env.R2_LOG || '/tmp/opencode/caddy-v4/r2-log.jsonl';
const HOST = 'kamalan.eventaries.cloud';
const ID = 1;

let failures = 0;
let passes = 0;
const ok = (cond, label, extra = '') => {
    console.log(`${cond ? 'ok  ' : 'FAIL'} ${label}${extra ? ' — ' + extra : ''}`);
    if (cond) passes++; else failures++;
};
const step = (label) => console.log(`\n-- ${label}`);
const lower = (h) => Object.fromEntries(Object.entries(h).map(([k, v]) => [k.toLowerCase(), v]));
let reqSeq = 0;
const req = async (url, { headers = {}, method = 'GET' } = {}) => {
    // User-Agent unik per permintaan: Node fetch memakai ulang koneksi keep-alive (port TCP sama)
    // untuk banyak permintaan, sehingga analyze-caddy-debug.mjs bisa salah mengira satu transaksi
    // dipanggil beberapa kali. UA unik → tiap permintaan = transaksi sendiri.
    const ua = headers['User-Agent'] ?? `uji-empty-${++reqSeq}`;
    const res = await fetch(url, { method, headers: { Host: HOST, 'User-Agent': ua, ...headers }, redirect: 'manual' });
    const buf = Buffer.from(await res.arrayBuffer());
    return { status: res.status, headers: Object.fromEntries(res.headers.entries()), buf };
};
const readDebug = () => fs.existsSync(CADDY_DEBUG_LOG)
    ? fs.readFileSync(CADDY_DEBUG_LOG, 'utf8').split('\n').filter((l) => l.startsWith('{')).map((l) => { try { return JSON.parse(l); } catch { return null; } }).filter(Boolean)
    : [];
const r2Lines = () => fs.existsSync(R2_LOG) ? fs.readFileSync(R2_LOG, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l)) : [];

step('rahasia kosong di kedua sisi: tidak ada yang dianggap "lewat Caddy"');
for (const p of [`/media/video/${ID}`, `/media/video/${ID}/poster`]) {
    const r = await req(`${BASE}${p}`);
    const h = lower(r.headers);
    ok(r.status === 404, `GET ${p} lewat Caddy (penanda kosong) → 404`, String(r.status));
    ok(!('x-kamalan-private' in h) && !('x-amz-id-2' in h), `${p}: tanpa header serah terima X-Kamalan-Private / X-Amz-*`, JSON.stringify(Object.keys(h).filter((k) => k.startsWith('x-kamalan') || k.startsWith('x-amz'))));
    ok(!/video\/mp4|image\/webp|ftyp|RIFF/.test(h['content-type'] || '') || (h['content-type'] || '').includes('text/html'), `${p}: bukan respons media`, h['content-type']);
}
// Klien mencoba mengirim penanda kosong / spasi / rahasia palsu: Caddy menimpa dengan env kosong → 404.
for (const [name, val] of [['kosong', ''], ['spasi', ' '], ['palsu', 'rahasia-palsu'], ['spasi-sekali', '   ']]) {
    const r = await req(`${BASE}/media/video/${ID}`, { headers: { 'X-Kamalan-Proxy': val } });
    ok(r.status === 404, `klien mengirim X-Kamalan-Proxy "${name}" lewat Caddy (env kosong) → 404`, String(r.status));
}
// Langsung ke Laravel: header kosong / spasi / tidak ada → 404.
for (const [name, headers] of [
    ['tanpa header', {}],
    ['penanda kosong', { 'X-Kamalan-Proxy': '' }],
    ['penanda spasi', { 'X-Kamalan-Proxy': ' ' }],
    ['penanda palsu', { 'X-Kamalan-Proxy': 'rahasia-palsu' }],
]) {
    const r = await req(`${LARAVEL}/media/video/${ID}`, { headers: { Host: '127.0.0.1:8025', ...headers } });
    ok(r.status === 404, `Laravel langsung dengan rahasia kosong (${name}) → 404`, String(r.status));
}
ok(r2Lines().filter((e) => e.mode === 'presign').length === 0, 'fake-r2 tidak pernah menerima permintaan presign (tidak ada tautan R2 dibuat)', String(r2Lines().filter((e) => e.mode === 'presign').length));

step('log debug Caddy: permintaan media lewat Caddy tetap ke Laravel (1x) dengan penanda kosong');
// Catatan: `docker logs` diambil setelah skrip ini selesai (run-caddy-v4.sh) — jadi di sini
// hanya respons + log fake-r2; salinan log debug Caddy untuk pernyataan header ada di langkah
// `analyze-caddy-debug.mjs` sesudahnya (analyze-caddy-debug.mjs mencatat X-Kamalan-Proxy yang
// dikirim Caddy = "" pada tiap transaksi media) dan di mock Laravel :8025 (di bawah).
const presignCount = r2Lines().filter((e) => e.mode === 'presign').length;
ok(presignCount === 0, 'fake-r2 tetap tidak menerima permintaan presign (diperiksa ulang)', String(presignCount));

step('halaman biasa tetap normal saat rahasia kosong');
for (const p of ['/', '/admin/login']) {
    const r = await req(`${BASE}${p}`);
    const h = lower(r.headers);
    ok(r.status === 200 && r.buf.length > 500 && /text\/html/.test(h['content-type'] || ''), `GET ${p} lewat Caddy → 200 text/html dengan body`, `status=${r.status} len=${r.buf.length}`);
}

console.log(`\n${failures === 0 ? 'LULUS' : 'GAGAL'}: ${passes} ok, ${failures} gagal`);
process.exit(failures === 0 ? 0 : 1);
