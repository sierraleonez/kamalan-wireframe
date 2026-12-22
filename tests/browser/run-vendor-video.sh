#!/bin/sh
# Menjalankan pemeriksaan browser V2 dari host (satu perintah, tanpa jaringan/R2 sungguhan):
#  - container kamalan-php (php artisan serve --no-reload di 0.0.0.0:8023, sqlite
#    storage/framework/testing/vendor-video.sqlite di dalam worktree, admin uji admin@kamalan.local)
#  - stub S3 di container yang sama (0.0.0.0:9023, tests/browser/fake-s3.mjs; dipanggil Laravel SDK
#    lewat R2_PRIVATE_ENDPOINT)
#  - Playwright di host (node) → http://127.0.0.1:8023, PUT bagian/sampul dicegat route (ETag)
#    Dijalankan berurutan: Chromium lalu WebKit (tidak pernah bersamaan).
# Semua dihentikan setelah selesai (trap EXIT; KEEP=1 mempertahankan container untuk debugging).
set -e
WT=${WT:-/home/al/Work/kamalan/wt-v4}
# APP_KEY diambil dari .env worktree (tidak dicetak, tidak ditulis ke log).
APP_KEY=$(grep '^APP_KEY=' "$WT/.env" | cut -d= -f2-)
NAME=kamalan-video-e2e
DB=/app/storage/framework/testing/vendor-video.sqlite
APP_PORT=8023
S3PORT=9023
cleanup() { [ -n "$KEEP" ] && { echo "(container $NAME dipertahankan)"; return; }; docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT INT TERM

docker rm -f "$NAME" >/dev/null 2>&1 || true
rm -f "$WT/storage/framework/testing/vendor-video.sqlite"

docker run -d --name "$NAME" -p 127.0.0.1:$APP_PORT:$APP_PORT -p 127.0.0.1:$S3PORT:$S3PORT \
  -e APP_URL=http://127.0.0.1:$APP_PORT \
  -e APP_ENV=local -e APP_DEBUG=true -e APP_KEY="$APP_KEY" \
  -e DB_CONNECTION=sqlite -e DB_DATABASE=$DB -e DB_URL= -e PORT=$APP_PORT -e S3_PORT=$S3PORT \
  -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=sync -e FILESYSTEM_DISK=local -e MEDIA_DISK=public \
  -e R2_PRIVATE_BUCKET=private-bucket -e R2_BUCKET=public-bucket \
  -e R2_ENDPOINT=http://127.0.0.1:$S3PORT -e R2_PRIVATE_ENDPOINT=http://127.0.0.1:$S3PORT \
  -e R2_ACCESS_KEY_ID=fake -e R2_SECRET_ACCESS_KEY=fake -e R2_PUBLIC_URL= \
  -e ACCOUNTS=false -e LOGIN_EMAIL=false -e GOOGLE_CLIENT_ID= -e GOOGLE_CLIENT_SECRET= -e UMAMI_URL= -e UMAMI_WEBSITE_ID= \
  -v "$WT":/app -w /app kamalan-php:latest \
  sh tests/browser/vendor-video-entrypoint.sh >/tmp/opencode/vendor-video-container.log 2>&1

for i in $(seq 1 120); do
  code=$(curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:$APP_PORT/admin/login 2>/dev/null || true)
  if [ "$code" = "200" ]; then break; fi
  sleep 1
done
[ "$code" = "200" ] || { echo "server tidak siap"; docker logs "$NAME" 2>&1 | grep -v "Accepted\|Closing" | tail -30; exit 1; }
curl -s -o /dev/null -X POST "http://127.0.0.1:$S3PORT/private-bucket/x?uploads" || { docker logs "$NAME" | tail -30; exit 1; }

# Sampel WebM untuk mesin uji (Chromium/WebKit Linux tanpa H.264); dibuat entrypoint di worktree.
SAMPLE_HOST="$WT/storage/framework/testing/vendor-video-sample.webm"
[ -s "$SAMPLE_HOST" ] || { echo "sampel WebM tidak ada di $SAMPLE_HOST"; docker logs "$NAME" | tail -30; exit 1; }

RC=0
for ENGINE in ${ENGINES:-chromium webkit}; do
  echo "=== vendor-video ($ENGINE) ==="
  BASE=http://127.0.0.1:$APP_PORT SAMPLE="$SAMPLE_HOST" node "$WT/tests/browser/vendor-video.mjs" "$ENGINE" || RC=1
done
exit $RC
