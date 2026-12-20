// Ringkasan log debug Caddy (global `debug` di tests/proxy/caddy-Caddyfile): dipanggil
// tests/proxy/run-caddy-v4.sh setelah caddy-v4.mjs selesai, sebelum container dihapus.
//
// Membaca file JSON per baris (stderr Caddy) lalu mencetak:
//   - jumlah roundtrip ke Laravel (127.0.0.1:8025) dan ke R2 (dial localhost:9443);
//   - per transaksi klien (client_ip, port klien, method, URI, UA): berapa kali Laravel
//     dipanggil -> harus 1 untuk semua (bukti TIDAK ADA panggilan kedua ke Laravel; handle_response
//     hanya memanggil R2);
//   - contoh baris log untuk GET /media/video/1 dan GET /admin/login.
// Exit 1 bila ada (port klien, URI) yang memanggil Laravel lebih dari sekali.
//
// Pakai: node tests/proxy/analyze-caddy-debug.mjs <caddy-debug.log>
import fs from 'node:fs';

const file = process.argv[2];
if (!file || !fs.existsSync(file)) {
    console.log(`GAGAL membaca log debug Caddy: ${file ?? '(tidak ada argumen)'}`);
    process.exit(1);
}
const lines = fs.readFileSync(file, 'utf8').split('\n').filter((l) => l.startsWith('{')).map((l) => { try { return JSON.parse(l); } catch { return null; } }).filter(Boolean);
const roundtrips = lines.filter((l) => l.msg === 'upstream roundtrip');
const toLaravel = roundtrips.filter((l) => l.upstream === '127.0.0.1:8025');
const toR2 = roundtrips.filter((l) => l.upstream === '{http.reverse_proxy.header.X-Kamalan-Upstream}');
const dialLaravel = lines.filter((l) => l.msg === 'selected upstream' && l.dial === '127.0.0.1:8025');
const dialR2 = lines.filter((l) => l.msg === 'selected upstream' && l.dial === 'localhost:9443');
const handoffs = lines.filter((l) => l.msg === 'handling response' && l.handler !== undefined);

console.log(`     debug log: ${lines.length} baris JSON; roundtrip Laravel=${toLaravel.length} (dial=${dialLaravel.length}), roundtrip R2=${toR2.length} (dial localhost:9443=${dialR2.length}), handle_response=${handoffs.length}`);

// Hitung panggilan Laravel per transaksi klien. Kunci = (remote_ip klien, remote_port, method,
// URI, User-Agent) — panggilan kedua ke Laravel untuk permintaan yang sama pasti memakai semuanya identik
// (Caddy mempertahankan remote_ip + remote_port klien lewat trusted_proxies/client_ip_headers di
// semua roundtrip dalam satu transaksi). Range sengaja TIDAK masuk kunci supaya panggilan kedua yang
// berbeda Range tetap terdeteksi.
//
// Satu port klien bisa sah dipakai beberapa permintaan berturut-turut (keep-alive Node fetch
// memakai ulang koneksi, atau browser memakai ulang koneksi untuk dokumen lalu fetch-nya).
// Yang TIDAK sah — dan yang dicari — adalah panggilan Laravel kedua untuk permintaan klien yang
// SAMA: port + method + URI + UA sama. Untuk permintaan asli klien (bukan node/playwright),
// helper curl 200 di run-caddy-v4.sh memakai UA unik `uji-curl-<n>`+Connection: close,
// sedangkan httpOn di caddy-v4.mjs selalu membuka koneksi baru (satu port = satu permintaan,
// remote_ip 127.0.0.1). Untuk kunci itu hitungan >1 langsung ditandai LIPAT.
const uaOf = (q) => (q.headers?.['User-Agent'] ?? [''])[0] ?? '';
const isUjiOneShot = (q) => q.remote_ip === '127.0.0.1' || /^uji-curl-/.test(uaOf(q));
const groups = new Map(); // baseKey → Map(port → [baris])
for (const l of toLaravel) {
    const q = l.request ?? {};
    const base = `${q.client_ip ?? '?'} ${q.method ?? '?'} ${q.uri ?? '?'} ua=${uaOf(q)}`;
    if (!groups.has(base)) groups.set(base, new Map());
    const ports = groups.get(base);
    const port = q.remote_port ?? '?';
    if (!ports.has(port)) ports.set(port, []);
    ports.get(port).push(l);
}
const dup = []; // permintaan klien yang sama → Laravel dipanggil lebih dari sekali
const reused = []; // port dipakai ulang keep-alive untuk permintaan berbeda (UA sama, URI beda)
let transaksi = 0;
for (const [base, ports] of groups) {
    for (const [port, rows] of ports) {
        transaksi++;
        const ujiSekali = isUjiOneShot(rows[0].request ?? {});
        if (rows.length > 1) {
            // Untuk klien uji (remote_ip loopback / UA uji-curl-*) satu koneksi = satu permintaan →
            // baris kedua dengan port+method+URI+UA sama = Laravel dipanggil dua kali.
            // Untuk Node fetch/Playwright (keep-alive), port sama dengan URI sama tetap tidak normal
            // (satu halaman tidak memuat URL yang sama dua kali) → tetap dihitung LIPAT.
            dup.push({ base, port, n: rows.length, ujiSekali, ts: rows.map((r) => r.ts) });
        }
    }
}
// Kelompokkan port yang dipakai ulang (keep-alive) untuk info.
const byUa = new Map();
for (const [base, ports] of groups) {
    if (ports.size > 1) {
        const ua = base.split(' ua=')[1];
        byUa.set(ua, (byUa.get(ua) ?? 0) + 1);
    }
}
for (const [ua, n] of byUa) reused.push({ ua, n });
console.log(`     transaksi klien unik (client_ip, port, method, URI, UA) → Laravel: ${transaksi}; dipanggil >1 kali: ${dup.length}`);
if (reused.length) console.log(`     info: port keep-alive dipakai ulang untuk URI berbeda (bukan panggilan kedua): ${reused.map((r) => `ua=${r.ua} (${r.n} port)`).join(', ')}`);
for (const d of dup.slice(0, 10)) console.log(`       LIPAT ${d.n}x: ${d.base} port=${d.port}${d.ujiSekali ? '' : ' (keep-alive)'}`);

const sample = (pred) => toLaravel.find(pred);
const fmt = (l) => l ? `ts=${l.ts} upstream=${l.upstream} method=${l.request?.method} uri=${l.request?.uri} client_port=${l.request?.remote_port} X-Kamalan-Proxy=${JSON.stringify((l.request?.headers?.['X-Kamalan-Proxy'] ?? []).map((v) => (v.length > 10 ? v.slice(0, 8) + '…(' + v.length + ')' : v)))} status=${l.status} X-Kamalan-Private=${String((l.headers ?? {})['X-Kamalan-Private']?.[0] ?? '').slice(0, 32)}…` : '(tidak ada)';
console.log('     contoh Laravel roundtrip GET /media/video/1: ' + fmt(sample((l) => l.request?.uri === '/media/video/1')));
const r2sample = toR2[0];
console.log('     contoh R2 roundtrip: ' + (r2sample ? `ts=${r2sample.ts} upstream=${r2sample.upstream} host=${r2sample.request?.host} uri=${String(r2sample.request?.uri ?? '').slice(0, 60)}… status=${r2sample.status}` : '(tidak ada)'));
console.log('     contoh Laravel roundtrip GET /admin/login: ' + fmt(sample((l) => l.request?.uri === '/admin/login')));

process.exit(dup.length === 0 ? 0 : 1);
