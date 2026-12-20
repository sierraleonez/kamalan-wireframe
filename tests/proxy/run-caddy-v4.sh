#!/bin/sh
# Tes serah terima video vendor V4 lewat CADDY sungguhan (bukan nginx):
#
#   klien tes ──HTTP :8030──▶ Caddy 2.11 (tests/proxy/caddy-Caddyfile meng-import
#                                deploy/caddy/private-video.caddy — file yang sama dengan produksi)
#                                 │  hop 1: reverse_proxy 127.0.0.1:8025 + header_up X-Kamalan-Proxy <rahasia>
#                                 ▼
#                              Laravel `php artisan serve --no-reload` 0.0.0.0:8025 di container (
#                              kamalan-php, APP_ENV=production, disk r2_private = S3 SDK dengan
#                              endpoint https://localhost:9443 — tautan R2 bertanda tangan, 60 dtk)
#                                 │  200 + X-Kamalan-Private (tautan R2) + X-Kamalan-Host
#                                 ▼
#                              handle_response → hop 2: reverse_proxy https://localhost:9443/... (TLS, SNI)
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
set -e
WT=${WT:-/home/al/Work/kamalan/wt-v4}
APP_KEY=$(grep '^APP_KEY=' "$WT/.env" | cut -d= -f2-)
SECRET=${KAMALAN_PRIVATE_VIDEO_SECRET:-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')}
CADDY_IMAGE=${CADDY_IMAGE:-caddy:2-alpine}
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
cleanup() { [ -n "$KEEP" ] && { echo "(container dipertahankan: $CADDY $PHP $R2)"; return; }; docker rm -f "$CADDY" "$PHP" "$R2" >/dev/null 2>&1 || true; docker network rm "$NET" >/dev/null 2>&1 || true; rm -rf "$WT/$CERTS"; }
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
docker run -d --name "$PHP" --network "container:$R2" \
  -e APP_URL=http://127.0.0.1:$CADDY_PORT -e APP_ENV=production -e APP_DEBUG=false -e APP_KEY="$APP_KEY" \
  -e DB_CONNECTION=sqlite -e DB_DATABASE=$DB -e DB_URL= -e PORT=$LARAVEL_PORT \
  -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=sync -e FILESYSTEM_DISK=local -e MEDIA_DISK=public \
  -e R2_BUCKET=public-bucket -e R2_PRIVATE_BUCKET=private-bucket \
  -e R2_ACCESS_KEY_ID=test-access-key -e R2_SECRET_ACCESS_KEY=test-secret-key-0123456789abcdef \
  -e R2_PRIVATE_ACCESS_KEY_ID=test-access-key -e R2_PRIVATE_SECRET_ACCESS_KEY=test-secret-key-0123456789abcdef \
  -e R2_ENDPOINT=https://localhost:$R2_TLS_PORT -e R2_PRIVATE_ENDPOINT=https://localhost:$R2_TLS_PORT -e R2_PUBLIC_URL= \
  -e R2_PRIVATE_ROOT="$STORAGE" \
  -e MEDIA_VIDEO_PROXY_SECRET="$SECRET" \
  -e ACCOUNTS=false -e LOGIN_EMAIL=false -e GOOGLE_CLIENT_ID= -e GOOGLE_CLIENT_SECRET= -e UMAMI_URL= -e UMAMI_WEBSITE_ID= \
  -v "$WT":/app -w /app kamalan-php:latest \
  sh tests/proxy/proxy-entrypoint.sh > "$WORK/php.log" 2>&1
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
  -e KAMALAN_PRIVATE_VIDEO_SECRET="$SECRET" \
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

BASE=http://127.0.0.1:$CADDY_PORT LARAVEL=http://127.0.0.1:$LARAVEL_PORT R2_LOG="$WORK/r2-log.jsonl" \
  node "$WT/tests/proxy/caddy-v4.mjs"
