#!/bin/sh
# Tes serah terima video vendor V4 lewat CADDY sungguhan (bukan nginx):
#
#   klien tes ──HTTP :8030──▶ Caddy 2.11 (tests/proxy/caddy-Caddyfile, global `debug` + meng-import
#                                deploy/caddy/private-video.caddy — file yang sama dengan produksi)
#                                 │  reverse_proxy (satu-satunya panggilan ke Laravel):
#                                 │  reverse_proxy 127.0.0.1:8025 + header_up X-Kamalan-Proxy "{env.KAMALAN_PRIVATE_VIDEO_SECRET}"
#                                 ▼
#                              Laravel `php artisan serve --no-reload` 0.0.0.0:8025 di container (
#                              kamalan-php, APP_ENV=production, disk r2_private = S3 SDK dengan
#                              endpoint https://localhost:9443 — tautan R2 bertanda tangan, 60 dtk)
#                                 │  200 + X-Kamalan-Private (tautan R2) + X-Kamalan-Host/Sni/Upstream
#                                 ▼
#                              handle_response → reverse_proxy kedua {X-Kamalan-Upstream} = localhost:9443
#                              (TLS, SNI) — ke R2, BUKAN ke Laravel (handle_response tidak memanggil
#                              Laravel lagi; router artisan serve tidak di-override). Dibuktikan log
#                              debug Caddy: analyze-caddy-debug.mjs + caddy-v4.mjs.
#                                 │
#                                 ▼
#                              fake-r2 (tests/proxy/fake-r2.mjs, Node): HTTPS :9443 (presigned GET,
#                              SigV4 diverifikasi) + HTTP :9024 (API S3 untuk SDK Laravel)
#
# Container Caddy memakai network_mode:service fake-r2 (localhost bersama): Caddy mencapai
# 127.0.0.1:8025 (Laravel, container kamalan-php di jaringan yang sama) DAN 127.0.0.1:9443 (fake-r2),
# persis seperti server produksi (Caddy → 127.0.0.1:8125, Caddy → https://<account>.r2.cloudflarestorage.com).
# CA uji dipercaya Caddy: appends ke bundle sertifikat sistem container Caddy sebelum `caddy run`.
# Node (tests/proxy/caddy-v4.mjs) di host menjalankan pemeriksaan HTTP terhadap :8030.
# Semua dihentikan setelah selesai (trap EXIT; KEEP=1 mempertahankan container untuk debugging).
# SECRET_MODE=normal (default): rahasia bersama di kedua sisi; caddy-v4.mjs + analyze-caddy-debug.mjs.
# SECRET_MODE=empty: KEDUA rahasia kosong; caddy-v4-empty.mjs membuktikan tidak ada yang dianggap
#   "lewat Caddy" (media 404, tanpa presign, penanda kosong di Laravel).
set -e
WT=${WT:-/home/al/Work/kamalan/wt-v4}
APP_KEY=$(grep '^APP_KEY=' "$WT/.env" | cut -d= -f2-)
SECRET=${KAMALAN_PRIVATE_VIDEO_SECRET:-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')}
# Versi produksi (2.11.4): `rewrite` dengan placeholder berisi query membuang query di versi ini.
CADDY_IMAGE=${CADDY_IMAGE:-caddy:2.11.4-alpine}
NAME=kamalan-caddy-v4
PHP=$NAME-php
R2=$NAME-r2
CADDY=$NAME-caddy
NET=$NAME-net
DB=/app/storage/framework/testing/caddy-v4.sqlite
STORAGE=/app/storage/app/caddy-v4
LARAVEL_PORT=8025
CADDY_PORT=8030
R2_TLS_PORT=9443
R2_HTTP_PORT=9024
WORK=/tmp/opencode/caddy-v4
CERTS=.tmp/caddy-v4-certs
SECRET_MODE=${SECRET_MODE:-normal}   # normal: rahasia bersama; empty: KEDUA sisi kosong (guard)
CADDY_DEBUG_LOG=$WORK/caddy-debug.log
KEEP_CONTAINERS=${KEEP:-}
# Hentikan mock Laravel (:8025, node -e ... listen(8025)) di netns container R2. pencarian lewat
# /proc/*/cmdline (pkill -f meleset: cmdline berisi spasi/baris baru). Dipanggil di cleanup dan
# sebelum mock dipasang lagi.
stop_mock_laravel() {
  docker exec "$R2" sh -c 'for p in /proc/[0-9]*; do tr "\0" " " < "$p/cmdline" 2>/dev/null | grep -q "mock-laravel-proxy" && kill "${p#/proc/}" 2>/dev/null; done; true' >/dev/null 2>&1 || true
}
cleanup() {
  if [ -n "$KEEP_CONTAINERS" ]; then echo "(container dipertahankan: $CADDY $PHP $R2)"; return; fi
  # mock Laravel (node -e ... listen(8025)) di netns R2: hentikan lewat PID (pkill -f bisa meleset
  # karena cmdline berisi spasi/baris baru).
  stop_mock_laravel
  docker rm -f "$CADDY" "$PHP" "$R2" >/dev/null 2>&1 || true; docker network rm "$NET" >/dev/null 2>&1 || true
  [ "$SECRET_MODE" = normal ] && rm -rf "$WT/$CERTS"
  return 0
}
trap cleanup EXIT INT TERM

docker rm -f "$CADDY" "$PHP" "$R2" >/dev/null 2>&1 || true
docker network rm "$NET" >/dev/null 2>&1 || true
rm -rf "$WT/$CERTS" && mkdir -p "$WT/$CERTS" "$WORK"
sh "$WT/tests/proxy/gen-r2-certs.sh" "$WT/$CERTS"
docker network create "$NET" >/dev/null


# Fixture: 4 dtk 640x360 H.264/AAC, 4 dtk 320x180, sampul WebP — dibuat ffmpeg di container kamalan-php
# (seperti e2e vendor pages: ffmpeg dipasang bila belum ada). Disimpan di storage/app/caddy-v4 (=
# disk r2_private lokal untuk ukuran berkas di DB) DAN di $WORK/fixtures (root fake-r2): bucket
# privat "private-bucket", bucket publik "public-bucket".
# Mode empty (SECRET_MODE=empty) memakai fixture + sqlite dari run normal bila sudah ada.
if [ "$SECRET_MODE" = empty ] && [ -f "$WORK/fixtures/private-bucket/videos/104/e2e-long.mp4" ] && [ -f "$WT/storage/framework/testing/caddy-v4.sqlite" ]; then
  echo "(mode empty: pakai fixture + sqlite dari run normal)"
else
docker run --rm -v "$WT":/app -w /app kamalan-php:latest sh -c '
set -e
ffmpeg -version >/dev/null 2>&1 || apk add --no-cache ffmpeg >/dev/null 2>&1
D=/app/storage/app/caddy-v4/videos/104; mkdir -p "$D"
ffmpeg -loglevel error -y -f lavfi -i "testsrc2=size=640x360:rate=25:duration=4" -f lavfi -i "sine=frequency=440:duration=4" -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -b:a 64k -movflags +faststart "$D/e2e-long.mp4"
ffmpeg -loglevel error -y -f lavfi -i "testsrc2=size=320x180:rate=25:duration=4" -f lavfi -i "sine=frequency=660:duration=4" -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -b:a 64k -movflags +faststart "$D/e2e-short.mp4"
ffmpeg -loglevel error -y -i "$D/e2e-long.mp4" -frames:v 1 -c:v libwebp -quality 80 "$D/e2e-poster.webp"
cp "$D/e2e-poster.webp" "$D/e2e-poster2.webp"
chown -R 1000:1000 /app/storage/app/caddy-v4
'
chmod 0777 "$WORK"   # node di host memotong r2-log.jsonl (ditulis container fake-r2 sebagai root)
rm -rf "$WORK/fixtures" && mkdir -p "$WORK/fixtures" && cp -r "$WT/storage/app/caddy-v4" "$WORK/fixtures/private-bucket"
mkdir -p "$WORK/fixtures/public-bucket" && cp "$WT/storage/app/caddy-v4/videos/104/e2e-long.mp4" "$WORK/fixtures/public-bucket/public.mp4"
fi
ls -la "$WORK/fixtures/private-bucket/videos/104" | awk '{print $5, $9}' | tail -n +2 | tr '\n' ' '; echo

# fake-r2 (Node): HTTP :9024 (S3 SDK) + HTTPS :9443 (presigned GET). Container ini juga tuan rumah
# jaringan bersama (network_mode:service) untuk Caddy.
docker run -d --name "$R2" --network "$NET" \
  -p 127.0.0.1:$R2_HTTP_PORT:$R2_HTTP_PORT -p 127.0.0.1:$R2_TLS_PORT:$R2_TLS_PORT -p 127.0.0.1:$CADDY_PORT:$CADDY_PORT \
  -e R2_ACCESS_KEY_ID=test-access-key -e R2_SECRET_ACCESS_KEY=test-secret-key-0123456789abcdef \
  -e R2_TLS_CERT=/certs/server.pem -e R2_TLS_KEY=/certs/server.key -e R2_LOG_FILE=/srv/r2-log.jsonl \
  -p 127.0.0.1:$LARAVEL_PORT:$LARAVEL_PORT \
  -v "$WT/tests/proxy/fake-r2.mjs":/srv/fake-r2.mjs:ro -v "$WT/$CERTS":/certs:ro -v "$WORK/fixtures":/srv/fixtures:ro -v "$WORK":/srv \
  node:22-alpine node /srv/fake-r2.mjs $R2_HTTP_PORT $R2_TLS_PORT /srv/fixtures /certs > "$WORK/r2.log" 2>&1
for i in $(seq 1 30); do docker logs "$R2" 2>&1 | grep -q "fake-r2 s3 on" && break; sleep 0.5; done
docker logs "$R2" 2>&1 | tail -2

# Laravel NYATA (APP_ENV=production; tanpa akun, tanpa debug). Disk r2_private = S3 SDK (driver s3,
# R2_PRIVATE_DRIVER tidak diisi) ke https://localhost:9443 = fake-r2 di netns bersama; tautan
# bertanda tangan dibuat SDK dengan endpoint yang sama, lalu diambil Caddy. R2_PRIVATE_ROOT hanya
# untuk ukuran berkas fixture di DB. MEDIA_VIDEO_PROXY_SECRET = rahasia bersama dengan Caddy.
# network_mode container:$R2 (netns bersama fake-r2 + Caddy): Caddy mencapai Laravel di 127.0.0.1:8025
# dan fake-r2 di 127.0.0.1:9443; Caddy mendengarkan :8030 di netns itu, dipublikasikan ke host oleh
# -p milik container $R2 (satu-satunya container ber-network $NET, yang menerbitkan port).
# SECRET_MODE=empty: MEDIA_VIDEO_PROXY_SECRET="" dan server dijalankan lewat
# tests/proxy/proxy-empty-entrypoint.sh (env kosong dipaksa saat start).
docker run -d --name "$PHP" --network "container:$R2" \
  -e APP_URL=http://127.0.0.1:$CADDY_PORT -e APP_ENV=production -e APP_DEBUG=false -e APP_KEY="$APP_KEY" \
  -e DB_CONNECTION=sqlite -e DB_DATABASE=$DB -e DB_URL= -e PORT=$LARAVEL_PORT \
  -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=sync -e FILESYSTEM_DISK=local -e MEDIA_DISK=public \
  -e R2_BUCKET=public-bucket -e R2_PRIVATE_BUCKET=private-bucket \
  -e R2_ACCESS_KEY_ID=test-access-key -e R2_SECRET_ACCESS_KEY=test-secret-key-0123456789abcdef \
  -e R2_PRIVATE_ACCESS_KEY_ID=test-access-key -e R2_PRIVATE_SECRET_ACCESS_KEY=test-secret-key-0123456789abcdef \
  -e R2_ENDPOINT=https://localhost:$R2_TLS_PORT -e R2_PRIVATE_ENDPOINT=https://localhost:$R2_TLS_PORT -e R2_PUBLIC_URL= \
  -e R2_PRIVATE_ROOT="$STORAGE" \
  -e MEDIA_VIDEO_PROXY_SECRET="$([ "$SECRET_MODE" = empty ] && echo '' || echo "$SECRET")" \
  -e ACCOUNTS=false -e LOGIN_EMAIL=false -e GOOGLE_CLIENT_ID= -e GOOGLE_CLIENT_SECRET= -e UMAMI_URL= -e UMAMI_WEBSITE_ID= \
  -v "$WT":/app -w /app kamalan-php:latest \
  $( [ "$SECRET_MODE" = empty ] && echo 'sh tests/proxy/proxy-empty-entrypoint.sh' || echo 'sh tests/proxy/proxy-entrypoint.sh' ) > "$WORK/php.log" 2>&1
for i in $(seq 1 120); do
  code=$(curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:$LARAVEL_PORT/admin/login 2>/dev/null || true)
  [ "$code" = "200" ] && break
  sleep 1
done
[ "$code" = "200" ] || { echo "Laravel tidak siap"; tail -30 "$WORK/php.log"; exit 1; }
echo "Laravel (production) siap di 127.0.0.1:$LARAVEL_PORT"

# Caddy (image resmi, versi mayor sama dengan server: v2.11.x). CA uji fake-r2 ditambahkan ke bundle
# sistem sebelum caddy run (transport http { tls } di snippet memverifikasi sertifikat host R2).
# network_mode container:$R2 (netns bersama fake-r2): 127.0.0.1:8025 = Laravel, 127.0.0.1:9443 = fake-r2
# TLS; Caddy mendengarkan :8030 di netns itu (dipublikasikan host lewat -p milik container $R2).
docker run -d --name "$CADDY" --network "container:$R2" \
  -e XDG_CONFIG_HOME=/tmp/caddy-cfg -e XDG_DATA_HOME=/tmp/caddy-data \
  -e KAMALAN_PRIVATE_VIDEO_SECRET="$([ "$SECRET_MODE" = empty ] && echo '' || echo "$SECRET")" \
  -v "$WT/deploy/caddy/private-video.caddy":/etc/caddy/private-video.caddy:ro \
  -v "$WT/tests/proxy/caddy-Caddyfile":/etc/caddy/Caddyfile:ro \
  -v "$WT/$CERTS/ca.pem":/etc/caddy/r2-ca.pem:ro \
  "$CADDY_IMAGE" sh -c 'cat /etc/caddy/r2-ca.pem >> /etc/ssl/certs/ca-certificates.crt && caddy version && caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile && exec caddy run --config /etc/caddy/Caddyfile --adapter caddyfile' > "$WORK/caddy.log" 2>&1
for i in $(seq 1 30); do
  code=$(curl -s -o /dev/null -w "%{http_code}" -H 'Host: kamalan.eventaries.cloud' http://127.0.0.1:$CADDY_PORT/admin/login 2>/dev/null || true)
  [ "$code" = "200" ] && break
  sleep 0.5
done
docker logs "$CADDY" 2>&1 | grep -E "Valid configuration|v2\.11|error" | head -5
[ "$code" = "200" ] || { echo "Caddy tidak siap"; tail -30 "$WORK/caddy.log"; exit 1; }

# Node dijalankan lewat `docker exec -i` di dalam container R2 (netns yang sama dengan Caddy):
# - BASE/LARAVEL 127.0.0.1:8030/8025 → Caddy & Laravel (loopback netns yang sama);
# - R2_LOG/CADDY_DEBUG_LOG → file di $WORK (di-mount /srv di container R2): log fake-r2 dan
#   salinan log debug Caddy (docker logs $CADDY > caddy-debug.log) SEBELUM skrip dijalankan.
WORKDIR=/srv
if [ "$SECRET_MODE" = empty ]; then
  # Mode rahasia kosong: KEDUA sisi kosong (MEDIA_VIDEO_PROXY_SECRET="" di Laravel lewat
  # proxy-empty-entrypoint.sh, KAMALAN_PRIVATE_VIDEO_SECRET="" di Caddy).
  # Langkah 1: skrip empty terhadap Laravel NYATA + Caddy. Salinan log debug Caddy diambil SEBELUM
  #            skrip (berisi permintaan kesiapan /admin/login) dan disalin ULANG setelah skrip.
  # Langkah 2: bukti header yang benar-benar SAMPAI ke :8025 saat env Caddy kosong: container
  #            Laravel dihentikan, di netns yang sama (container R2) dijalankan mock HTTP kecil
  #            yang merekam X-Kamalan-Proxy tiap permintaan (respons 404 seperti Laravel menolak),
  #            lalu permintaan /media/video/1 lewat Caddy dengan header klien palsu.
  set +e
  docker logs "$CADDY" > "$CADDY_DEBUG_LOG" 2>&1 || true
  chmod 0644 "$CADDY_DEBUG_LOG"
  docker exec -i \
    -e BASE=http://127.0.0.1:$CADDY_PORT -e LARAVEL=http://127.0.0.1:$LARAVEL_PORT \
    -e R2_LOG=$WORKDIR/r2-log.jsonl -e CADDY_DEBUG_LOG=$WORKDIR/caddy-debug.log \
    "$R2" node --input-type=module < "$WT/tests/proxy/caddy-v4-empty.mjs"
  rc=$?
  docker logs "$CADDY" > "$CADDY_DEBUG_LOG" 2>&1 || true
  chmod 0644 "$CADDY_DEBUG_LOG"
  echo
  echo "-- mock Laravel :$LARAVEL_PORT di netns Caddy: header X-Kamalan-Proxy yang benar-benar sampai saat env Caddy kosong"
  docker stop "$PHP" >/dev/null 2>&1 || true
  stop_mock_laravel
  rm -f "$WORK/mock-laravel-proxy.log"
  docker exec -d "$R2" node -e '
    const http = require("node:http"), fs = require("node:fs");
    http.createServer((req, res) => {
      fs.appendFileSync("/srv/mock-laravel-proxy.log", JSON.stringify({ uri: req.url, method: req.method, xKamalanProxy: req.headers["x-kamalan-proxy"] ?? null, xKamalanPrivate: req.headers["x-kamalan-private"] ?? null, xKamalanHost: req.headers["x-kamalan-host"] ?? null, ua: req.headers["user-agent"] || "" }) + "\n");
      res.writeHead(404, { "Content-Type": "text/html; charset=utf-8" });
      res.end("<html><body>404</body></html>");
    }).listen(8025, "127.0.0.1"); setInterval(() => {}, 1e9);
  '
  for i in $(seq 1 20); do
    docker exec "$R2" node -e 'fetch("http://127.0.0.1:8025/__mock").then(()=>process.exit(0)).catch(()=>process.exit(1))' 2>/dev/null && break
    sleep 0.25
  done
  curl -s -o /dev/null -w "GET /media/video/1 lewat Caddy (klien kirim X-Kamalan-Proxy: rahasia-palsu) → %{http_code}\n" \
    -H 'Host: kamalan.eventaries.cloud' -H 'X-Kamalan-Proxy: rahasia-palsu' -H 'User-Agent: uji-empty-mock' http://127.0.0.1:$CADDY_PORT/media/video/1
  sleep 0.3
  cat "$WORK/mock-laravel-proxy.log" 2>/dev/null | grep uji-empty-mock || true
  node -e '
    const fs = require("node:fs");
    const lines = fs.existsSync(process.argv[1]) ? fs.readFileSync(process.argv[1], "utf8").split("\n").filter(Boolean).map((l) => JSON.parse(l)) : [];
    const seen = lines.filter((e) => e.ua === "uji-empty-mock");
    const ok = seen.length === 1 && seen[0].xKamalanProxy === "" && seen[0].xKamalanPrivate === null && seen[0].xKamalanHost === null;
    console.log((ok ? "ok   " : "FAIL ") + "mock Laravel :8025 menerima X-Kamalan-Proxy = \"\" (env Caddy kosong), nilai klien ditimpa, tanpa X-Kamalan-Private/Host — " + JSON.stringify(seen.map((e) => ({ xKamalanProxy: e.xKamalanProxy, xKamalanPrivate: e.xKamalanPrivate, xKamalanHost: e.xKamalanHost }))));
    process.exit(ok ? 0 : 1);
  ' "$WORK/mock-laravel-proxy.log"
  [ $? -ne 0 ] && rc=1
  echo
  echo "-- ringkasan log debug Caddy mode rahasia kosong (analyze-caddy-debug.mjs)"
  node "$WT/tests/proxy/analyze-caddy-debug.mjs" "$CADDY_DEBUG_LOG"
  rc2=$?
  [ $rc -eq 0 ] && [ $rc2 -ne 0 ] && rc=$rc2
  exit $rc
fi

# Mode normal: Node dijalankan lewat `docker exec -i` di dalam container R2 (netns yang sama dengan
# Caddy & Laravel): BASE/LARAVEL 127.0.0.1:8030/8025; R2_LOG/CADDY_DEBUG_LOG/DEBUG_RECORD di /srv
# (mount $WORK). Skrip dikirim lewat stdin.
#   1) jalan penuh: semua permintaan uji + respons (httpOn merekam respons ke DEBUG_RECORD);
#   2) `docker logs $CADDY` disalin ke $CADDY_DEBUG_LOG (log final — termasuk baris terakhir yang
#      belum tentu sudah keluar saat langkah 1 selesai);
#   3) REPLAY_ONLY=1: hanya pemeriksaan log debug Caddy yang dijalankan ulang terhadap log final,
#      memakai rekaman respons langkah 1 (tanpa I/O jaringan).
#   4) analyze-caddy-debug.mjs: ringkasan seluruh log (tiap transaksi klien → Laravel = 1x).
WORKDIR=/srv
DEBUG_RECORD_FILE=$WORK/caddy-v4-record.json
rm -f "$DEBUG_RECORD_FILE"
set +e
docker exec -i \
  -e BASE=http://127.0.0.1:$CADDY_PORT -e LARAVEL=http://127.0.0.1:$LARAVEL_PORT \
  -e R2_LOG=$WORKDIR/r2-log.jsonl -e CADDY_DEBUG_LOG=$WORKDIR/caddy-debug.log \
  -e DEBUG_RECORD=$WORKDIR/caddy-v4-record.json \
  -e KAMALAN_PRIVATE_VIDEO_SECRET="$SECRET" \
  "$R2" node --input-type=module < "$WT/tests/proxy/caddy-v4.mjs" > "$WORK/caddy-v4-node.out" 2>&1
rc=$?
cat "$WORK/caddy-v4-node.out"
docker logs "$CADDY" > "$CADDY_DEBUG_LOG" 2>&1 || true
chmod 0644 "$CADDY_DEBUG_LOG"
echo
echo "-- verifikasi log debug Caddy final (REPLAY_ONLY=1, log $DEBUG_RECORD_FILE -> $CADDY_DEBUG_LOG)"
docker exec -i \
  -e BASE=http://127.0.0.1:$CADDY_PORT -e LARAVEL=http://127.0.0.1:$LARAVEL_PORT \
  -e R2_LOG=$WORKDIR/r2-log.jsonl -e CADDY_DEBUG_LOG=$WORKDIR/caddy-debug.log \
  -e DEBUG_RECORD=$WORKDIR/caddy-v4-record.json -e REPLAY_ONLY=1 \
  -e KAMALAN_PRIVATE_VIDEO_SECRET="$SECRET" \
  "$R2" node --input-type=module < "$WT/tests/proxy/caddy-v4.mjs"
rc2=$?
[ $rc -eq 0 ] && [ $rc2 -ne 0 ] && rc=$rc2
echo
echo "-- ringkasan log debug Caddy (analyze-caddy-debug.mjs)"
node "$WT/tests/proxy/analyze-caddy-debug.mjs" "$CADDY_DEBUG_LOG"
rc3=$?
[ $rc -eq 0 ] && [ $rc3 -ne 0 ] && rc=$rc3
exit $rc
