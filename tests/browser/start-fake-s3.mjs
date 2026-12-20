// Menjalankan stub S3 di 0.0.0.0:$S3_PORT (default 9023). Untuk docker; browser host mengakses lewat 127.0.0.1.
import { startFakeS3 } from './fake-s3.mjs';
const port = Number(process.env.S3_PORT || 9023);
const s3 = await startFakeS3(port);
console.log('fake-s3 on ' + port);
process.on('SIGTERM', async () => { await s3.close(); process.exit(0); });
