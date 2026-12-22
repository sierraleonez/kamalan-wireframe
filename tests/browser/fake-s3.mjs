// Stub S3/R2 minimal untuk pemeriksaan browser V2 (server-side, dipanggil Laravel SDK).
// Menangani path-style: POST /bucket/key?uploads (CreateMultipartUpload), PUT ?partNumber&uploadId
// (UploadPart), PUT polos (PutObject sampul dari browser), POST ?uploadId (Complete, XML),
// GET (GetObject + Range, dipakai cadangan lokal /media/video/...), HEAD (Content-Length),
// DELETE ?uploadId (Abort), DELETE (DeleteObject). Objek/part disimpan di memori. Hanya untuk lokal/tes.
//
// Pakai: node tests/browser/fake-s3.mjs [port]   (default 9023)
import http from 'node:http';

export function startFakeS3(port = 9023) {
    const uploads = new Map();   // uploadId -> { bucket, key, parts: Map<number, {size, etag}> }
    const objects = new Map();   // bucket/key -> { size, etag }
    let seq = 0;
    const log = [];

    const xml = (res, status, body, headers = {}) => {
        res.writeHead(status, { 'Content-Type': 'application/xml', ...headers });
        res.end(body);
    };

    const server = http.createServer((req, res) => {
        const chunks = [];
        req.on('data', (c) => chunks.push(c));
        req.on('end', () => {
            const body = Buffer.concat(chunks);
            // Tanpa URL: URLSearchParams mengurai body request sebagai query (mis. JSON CompleteMultipartUpload).
            const qm = req.url.indexOf('?');
            const pathname = qm === -1 ? req.url : req.url.slice(0, qm);
            const q = new URLSearchParams(qm === -1 ? '' : req.url.slice(qm + 1));
            const url = { pathname, search: qm === -1 ? '' : req.url.slice(qm) };
            // Laravel path-style base endpoint: /<bucket>/<key>. Kalau SDK menambah prefiks bucket di path, buang.
            const seg = decodeURIComponent(url.pathname.replace(/^\/+/, '')).split('/');
            const bucket = seg.shift();
            const key = seg.join('/');
            const method = req.method;
            log.push(`${method} /${bucket}/${key}${url.search}`);

            if (method === 'POST' && q.has('uploads')) {
                const id = `up-${++seq}`;
                uploads.set(id, { bucket, key, parts: new Map() });
                return xml(res, 200, `<InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Bucket>${bucket}</Bucket><Key>${key}</Key><UploadId>${id}</UploadId></InitiateMultipartUploadResult>`);
            }
            if (method === 'PUT' && q.has('partNumber') && q.has('uploadId')) {
                const up = uploads.get(q.get('uploadId'));
                if (!up) return xml(res, 404, '<Error><Code>NoSuchUpload</Code></Error>');
                const n = Number(q.get('partNumber'));
                // ETag dari header klien kalau dikirim (browser: route Playwright), selain itu md5 isi.
                const etag = req.headers['x-fake-etag'] ? `"${req.headers['x-fake-etag']}"` : `"${createHash('md5').update(body).digest('hex')}"`;
                up.parts.set(n, { size: body.length, etag, body });
                res.writeHead(200, { ETag: etag });
                return res.end();
            }
            if (method === 'PUT' && !q.has('partNumber') && !q.has('uploadId')) {
                // PutObject polos (sampul dari browser): simpan objek utuh; HeadObject berikutnya melihat Content-Length.
                objects.set(`${bucket}/${key}`, { size: body.length, etag: `"${createHash('md5').update(body).digest('hex')}"`, type: req.headers['content-type'] || 'application/octet-stream', body });
                res.writeHead(200, { ETag: `"${createHash('md5').update(body).digest('hex')}"` });
                return res.end();
            }
            if (method === 'GET') {
                // GetObject (cadangan lokal /media/video/{id}[/poster] mengalirkan objek dari bucket privat).
                const obj = objects.get(`${bucket}/${key}`);
                if (!obj) return xml(res, 404, '<Error><Code>NoSuchKey</Code></Error>');
                const bytes = obj.body || Buffer.alloc(0);
                const range = /^bytes=(\d*)-(\d*)$/.exec(req.headers['range'] || '');
                if (range) {
                    const start = range[1] === '' ? Math.max(0, bytes.length - Number(range[2] || 0)) : Number(range[1]);
                    const end = Math.min(bytes.length - 1, range[2] === '' || range[1] === '' ? bytes.length - 1 : Number(range[2]));
                    if (start > end || start >= bytes.length) { res.writeHead(416, { 'Content-Range': `bytes */${bytes.length}` }); return res.end(); }
                    res.writeHead(206, { 'Content-Type': obj.type || 'application/octet-stream', 'Content-Length': String(end - start + 1), 'Content-Range': `bytes ${start}-${end}/${bytes.length}`, 'Accept-Ranges': 'bytes', ETag: obj.etag });
                    return res.end(bytes.subarray(start, end + 1));
                }
                res.writeHead(200, { 'Content-Type': obj.type || 'application/octet-stream', 'Content-Length': String(bytes.length), 'Accept-Ranges': 'bytes', ETag: obj.etag });
                return res.end(bytes);
            }
            if (method === 'POST' && q.has('uploadId')) {
                const up = uploads.get(q.get('uploadId'));
                if (!up) return xml(res, 404, '<Error><Code>NoSuchUpload</Code></Error>');
                // Abaikan daftar part dari klien; anggap semua part yang tersimpan ikut (seperti S3 validasi ringan).
                let size = 0;
                const chunks = [];
                for (const n of [...up.parts.keys()].sort((a, b) => a - b)) {
                    const p = up.parts.get(n);
                    size += p.size;
                    if (p.body) chunks.push(p.body);
                }
                objects.set(`${up.bucket}/${up.key}`, { size, etag: `"${seq}"`, body: Buffer.concat(chunks) });
                uploads.delete(q.get('uploadId'));
                return xml(res, 200, `<CompleteMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Location>http://127.0.0.1:${port}/${up.bucket}/${up.key}</Location><Bucket>${up.bucket}</Bucket><Key>${up.key}</Key><ETag>"complete"</ETag></CompleteMultipartUploadResult>`);
            }
            if (method === 'DELETE' && q.has('uploadId')) {
                uploads.delete(q.get('uploadId'));
                res.writeHead(204);
                return res.end();
            }
            if (method === 'HEAD') {
                const obj = objects.get(`${bucket}/${key}`);
                if (!obj) { res.writeHead(404); return res.end(); }
                res.writeHead(200, { 'Content-Length': String(obj.size), 'Content-Type': obj.type || 'video/mp4', ETag: obj.etag });
                return res.end();
            }
            if (method === 'DELETE') {
                objects.delete(`${bucket}/${key}`);
                res.writeHead(204);
                return res.end();
            }
            xml(res, 400, '<Error><Code>InvalidRequest</Code></Error>');
        });
    });

    return new Promise((resolve) => server.listen(port, '0.0.0.0', () => resolve({ server, uploads, objects, log, close: () => new Promise((r) => server.close(r)) })));
}

import { createHash } from 'node:crypto';
import { pathToFileURL } from 'node:url';

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const port = Number(process.argv[2] || 9023);
    startFakeS3(port).then(() => console.log(`fake-s3 on ${port}`));
}
