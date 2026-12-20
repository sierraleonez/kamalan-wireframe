// Stub R2/S3 privat untuk tes serah terima Caddy (V4).
//
// Dua pendengar di satu proses:
//   - HTTP  :9024  → API S3 untuk aws-sdk-php (Laravel): HeadObject/GetObject/PutObject dengan
//                    Authorization: AWS4-HMAC-SHA256 (dicek access key-nya). TIDAK melayani presigned GET.
//   - HTTPS :9443  → hanya presigned GET (query X-Amz-Signature) — INILAH yang dipanggil Caddy.
//                    Tanda tangan SigV4 diverifikasi sungguhan (aws-sdk-php yang membuatnya);
//                    Authorization/Cookie kiriman Caddy diabaikan (harus dibuang Caddy);
//                    tautan rusak/kedaluwarsa → 403.
// Setiap respons membawa header khas R2/S3 yang TIDAK boleh terlihat browser: x-amz-*, Set-Cookie,
// Server, Via, Content-Type objek sendiri (application/octet-stream), Cache-Control/Content-Disposition/
// Expires milik R2, X-Kamalan-Internal. Mendukung Range (206/416). Semua permintaan dicatat.
//
// Pakai: node tests/proxy/fake-r2.mjs [httpPort] [tlsPort] [rootDir] [certDir]
//        (default 9024 9443 ./fixtures  (env R2_TLS_CERT / R2_TLS_KEY))
import http from 'node:http';
import https from 'node:https';
import tls from 'node:tls';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ACCESS_KEY = process.env.R2_ACCESS_KEY_ID || 'test-access-key';
const SECRET_KEY = process.env.R2_SECRET_ACCESS_KEY || 'test-secret-key-0123456789abcdef';
const REGION = 'auto';

const sha256hex = (buf) => crypto.createHash('sha256').update(buf).digest('hex');
const hmac = (key, data) => crypto.createHmac('sha256', key).update(data).digest();
const rfc3986 = (s) => encodeURIComponent(s).replace(/[!'()*]/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase());

/** Verifikasi presigned URL SigV4 (query string). null = sah, selain itu = alasan gagal. */
export function verifyPresign(method, host, rawTarget, now = Date.now()) {
    const qm = rawTarget.indexOf('?');
    const rawPath = qm === -1 ? rawTarget : rawTarget.slice(0, qm);
    const q = new URLSearchParams(qm === -1 ? '' : rawTarget.slice(qm + 1));
    if (q.get('X-Amz-Algorithm') !== 'AWS4-HMAC-SHA256') return 'algorithm';
    const cred = (q.get('X-Amz-Credential') || '').split('/');
    if (cred.length !== 5 || cred[0] !== ACCESS_KEY) return 'credential';
    const [date, region, service] = [cred[1], cred[2], cred[3]];
    if (service !== 's3') return 'service';
    const amzDate = q.get('X-Amz-Date') || '';
    if (!/^\d{8}T\d{6}Z$/.test(amzDate) || amzDate.slice(0, 8) !== date) return 'date';
    const t = Date.UTC(+amzDate.slice(0, 4), +amzDate.slice(4, 6) - 1, +amzDate.slice(6, 8), +amzDate.slice(9, 11), +amzDate.slice(11, 13), +amzDate.slice(13, 15));
    const expires = Number(q.get('X-Amz-Expires') || '0');
    if (!(expires > 0) || now > t + expires * 1000) return 'expired';
    const signed = (q.get('X-Amz-SignedHeaders') || '').split(';').filter(Boolean);
    if (!signed.includes('host')) return 'signed-headers';
    const pairs = [];
    for (const [k, v] of q.entries()) {
        if (k.toLowerCase() === 'x-amz-signature') continue;
        pairs.push([rfc3986(k), rfc3986(v)]);
    }
    pairs.sort((a, b) => (a[0] < b[0] ? -1 : a[0] > b[0] ? 1 : 0));
    const canonicalQuery = pairs.map(([k, v]) => `${k}=${v}`).join('&');
    const canonicalUri = rawPath.split('/').map((s) => rfc3986(decodeURIComponent(s))).join('/');
    const canonicalRequest = [method, canonicalUri, canonicalQuery, 'host:' + host.toLowerCase() + '\n', 'host', 'UNSIGNED-PAYLOAD'].join('\n');
    const scope = `${date}/${region}/s3/aws4_request`;
    const stringToSign = ['AWS4-HMAC-SHA256', amzDate, scope, sha256hex(canonicalRequest)].join('\n');
    let k = hmac('AWS4' + SECRET_KEY, date);
    k = hmac(k, region);
    k = hmac(k, 's3');
    k = hmac(k, 'aws4_request');
    const expected = hmac(k, stringToSign).toString('hex');
    const given = q.get('X-Amz-Signature') || '';
    if (expected.length !== given.length || !crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(given))) return 'signature';
    return null;
}

/**
 * @param {{httpPort?: number, tlsPort?: number, root?: string, cert?: string, key?: string}} opts
 */
export function startFakeR2({ httpPort = 9024, tlsPort = 9443, root = path.join(__dirname, 'fixtures'), cert = process.env.R2_TLS_CERT, key = process.env.R2_TLS_KEY, logFile = process.env.R2_LOG_FILE || '' } = {}) {
    const log = [];
    if (logFile) { try { fs.unlinkSync(logFile); } catch { /* belum ada */ } }

    const makeHandler = (mode) => (req, res) => {
        const chunks = [];
        req.on('data', (c) => chunks.push(c));
        req.on('end', () => {
            const target = req.url || '/';
            const qm = target.indexOf('?');
            const pathname = qm === -1 ? target : target.slice(0, qm);
            const query = qm === -1 ? '' : target.slice(qm + 1);
            const seg = decodeURIComponent(pathname.replace(/^\/+/, '')).split('/');
            const bucket = seg.shift();
            const objKey = seg.join('/');
            const host = req.headers.host || '';
            const entry = {
                mode, method: req.method, path: `${bucket}/${objKey}`, query, host,
                sni: req.socket.servername || null, encrypted: !!req.socket.encrypted,
                range: req.headers.range || '', ifRange: req.headers['if-range'] || '',
                headers: { ...req.headers }, signed: false, sigError: null, status: 0, bytes: 0, contentRange: '', contentType: '',
            };
            log.push(entry);

            // Header khas R2/S3: utuh di sini; banyak yang tidak boleh sampai ke browser.
            const decoy = {
                'x-amz-id-2': 'r2-id-2-abcdef',
                'x-amz-request-id': 'r2-request-id-123456',
                'x-amz-version-id': 'null',
                'x-amz-storage-class': 'STANDARD',
                'x-amz-meta-leak': '1',
                'Set-Cookie': 'r2-internal=1; Path=/; HttpOnly',
                Server: 'AmazonS3',
                Via: '1.1 r2.internal (R2)',
                'Content-Type': 'application/octet-stream',
                'Content-Disposition': 'attachment; filename="r2-attachment.bin"',
                'Cache-Control': 'no-store, private',
                Expires: 'Thu, 01 Jan 1970 00:00:00 GMT',
                'X-Kamalan-Internal': 'leak',
                'X-Kamalan-Private': 'leak',
                'X-Kamalan-Host': 'leak.example',
                'X-Kamalan-Proxy': 'leak',
            };
            const flush = () => { if (logFile) fs.appendFileSync(logFile, JSON.stringify(entry) + '\n'); };
            const reply = (status, headers, body = null) => { entry.status = status; flush(); res.writeHead(status, headers); res.end(body); };

            // Autentikasi per mode.
            let sigError = null;
            if (mode === 'presign') {
                // Hanya tautan presigned yang diterima; Authorization dari klien tidak dihormati.
                sigError = query.includes('X-Amz-Signature=') ? verifyPresign(req.method, host, target) : 'not-presigned';
            } else {
                // API S3 (SDK): tolak presigned GET di sini supaya byte lewat Caddy tidak bisa lewat sini.
                const m = /^AWS4-HMAC-SHA256 Credential=([^/]+)\//.exec(req.headers.authorization || '');
                sigError = m && m[1] === ACCESS_KEY ? null : 'sdk-auth';
            }
            if (sigError) {
                entry.sigError = sigError;
                return reply(403, { ...decoy, 'Content-Type': 'application/xml', 'Content-Length': '0' });
            }
            entry.signed = true;

            const file = path.join(root, bucket, objKey);
            if (!/^[A-Za-z0-9._\/-]+$/.test(objKey) || objKey.includes('..') || !fs.existsSync(file) || !fs.statSync(file).isFile()) {
                return reply(404, { ...decoy, 'Content-Type': 'application/xml', 'Content-Length': '0' });
            }
            const stat = fs.statSync(file);
            const size = stat.size;
            const etag = '"' + crypto.createHash('md5').update(fs.readFileSync(file)).digest('hex') + '"';
            const contentType = objKey.endsWith('.webp') ? 'image/webp' : objKey.endsWith('.mp4') ? 'video/mp4' : 'application/octet-stream';
            const base = { 'Accept-Ranges': 'bytes', ETag: etag, 'Last-Modified': stat.mtime.toUTCString() };
            const readBody = req.method === 'PUT' ? Buffer.concat(chunks) : null;

            if (req.method === 'PUT') {
                fs.mkdirSync(path.dirname(file), { recursive: true });
                fs.writeFileSync(file, readBody || Buffer.alloc(0));
                return reply(200, { ...decoy, ETag: etag, 'Content-Length': '0' });
            }
            if (req.method !== 'GET' && req.method !== 'HEAD') {
                return reply(405, { ...decoy, 'Content-Length': '0' });
            }

            let start = 0, end = size - 1, status = 200;
            const range = req.headers.range;
            const ifRange = req.headers['if-range'];
            if (range && (!ifRange || ifRange === etag)) {
                const m = /^bytes=(\d*)-(\d*)$/.exec(range.trim());
                if (m && (m[1] !== '' || m[2] !== '')) {
                    if (m[1] === '') {
                        start = Math.max(0, size - Number(m[2])); end = size - 1;
                    } else {
                        start = Number(m[1]);
                        end = m[2] === '' ? size - 1 : Math.min(Number(m[2]), size - 1);
                    }
                    if (Number.isNaN(start) || start > end || start >= size) {
                        return reply(416, { ...decoy, ...base, 'Content-Range': `bytes */${size}`, 'Content-Length': '0' });
                    }
                    status = 206;
                }
            }
            const length = end - start + 1;
            const headers = { ...decoy, ...base, 'Content-Type': contentType, 'Content-Length': String(length) };
            if (status === 206) headers['Content-Range'] = `bytes ${start}-${end}/${size}`;
            entry.bytes = length;
            entry.contentRange = headers['Content-Range'] || '';
            entry.contentType = contentType;
            entry.status = status;
            flush();
            res.writeHead(status, headers);
            if (req.method === 'HEAD') return res.end();
            fs.createReadStream(file, { start, end }).pipe(res);
        });
    };

    const plain = http.createServer(makeHandler('s3'));
    // SNICallback wajib agar req.socket.servername terisi (Node tidak menyimpannya tanpa callback):
    // dipakai untuk membuktikan Caddy mengirim SNI = host R2.
    const ctx = tls.createSecureContext({ cert: fs.readFileSync(cert), key: fs.readFileSync(key) });
    const tlsServer = https.createServer({
        cert: fs.readFileSync(cert), key: fs.readFileSync(key), ALPNProtocols: ['http/1.1'],
        SNICallback: (servername, cb) => { cb(null, ctx); },
    }, makeHandler('presign'));

    return new Promise((resolve, reject) => {
        plain.once('error', reject);
        tlsServer.once('error', reject);
        plain.listen(httpPort, '0.0.0.0', () => {
            tlsServer.listen(tlsPort, '0.0.0.0', () => resolve({
                log, httpPort, tlsPort, root,
                close: () => Promise.all([plain, tlsServer].map((s) => new Promise((r) => { s.closeAllConnections?.(); s.close(r); }))),
            }));
        });
    });
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const httpPort = Number(process.argv[2] || process.env.R2_HTTP_PORT || 9024);
    const tlsPort = Number(process.argv[3] || process.env.R2_TLS_PORT || 9443);
    const root = process.argv[4] || process.env.R2_ROOT || path.join(__dirname, 'fixtures');
    const certDir = process.argv[5] || process.env.R2_CERT_DIR || '';
    const cert = process.env.R2_TLS_CERT || (certDir ? path.join(certDir, 'server.pem') : undefined);
    const key = process.env.R2_TLS_KEY || (certDir ? path.join(certDir, 'server.key') : undefined);
    startFakeR2({ httpPort, tlsPort, root, cert, key, logFile: process.env.R2_LOG_FILE || process.argv[6] || '' }).then((r) => console.log(`fake-r2 s3 on http://0.0.0.0:${r.httpPort}, presign on https://0.0.0.0:${r.tlsPort}, root=${r.root}`));
}
