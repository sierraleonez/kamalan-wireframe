#!/bin/sh
# Pemeriksaan browser V4 (pemutar video vendor lewat domain kita) dari host, satu perintah:
#  - container kamalan-php (php artisan serve --no-reload di 0.0.0.0:8024, sqlite di dalam
#    worktree, admin uji, 2 video siap tayang + sampul WebP asli di disk r2_private lokal)
#  - Cadangan lokal (APP_ENV=local, tanpa Caddy): /media/video/{id} mengalirkan mp4 dari disk
#    dengan Range (206); /media/video/{id}/poster mengalirkan WebP. Di produksi rute yang sama
#    menyerahkan ke Caddy lewat header internal X-Kamalan-Private (deploy/caddy/private-video.caddy;
#    bukti Caddy sungguhan: tests/proxy/run-caddy-v4.sh).
#  - Playwright di host → http://127.0.0.1:8024 (node + chromium).
# Semua dihentikan setelah selesai (trap EXIT; KEEP=1 mempertahankan container untuk debugging).
set -e
WT=${WT:-/home/al/Work/kamalan/wt-v4}
APP_KEY=$(grep '^APP_KEY=' "$WT/.env" | cut -d= -f2-)
NAME=kamalan-video-v4-e2e
DB=/app/storage/framework/testing/vendor-video-v4.sqlite
APP_PORT=8024
cleanup() { [ -n "$KEEP" ] && { echo "(container $NAME dipertahankan)"; return; }; docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT INT TERM

docker rm -f "$NAME" >/dev/null 2>&1 || true
rm -f "$WT/storage/framework/testing/vendor-video-v4.sqlite"

# Disk r2_private untuk lokal: driver 'local' berakar storage/app/private (berkas uji ditulis ke
# storage/app/private/videos/{vendor_id}/ oleh entrypoint). Di produksi disk r2_private tetap S3/R2.
docker run -d --name "$NAME" -p 127.0.0.1:$APP_PORT:$APP_PORT \
  -e APP_URL=http://127.0.0.1:$APP_PORT \
  -e APP_ENV=local -e APP_DEBUG=true -e APP_KEY="$APP_KEY" \
  -e DB_CONNECTION=sqlite -e DB_DATABASE=$DB -e DB_URL= -e PORT=$APP_PORT \
  -e SESSION_DRIVER=file -e CACHE_STORE=file -e QUEUE_CONNECTION=sync -e FILESYSTEM_DISK=local -e MEDIA_DISK=public \
  -e R2_PRIVATE_BUCKET=private-bucket -e R2_BUCKET=public-bucket \
  -e R2_PRIVATE_DRIVER=local -e R2_PRIVATE_ROOT=/app/storage/app/private -e R2_PRIVATE_ENDPOINT= \
  -e R2_ENDPOINT= -e R2_PUBLIC_URL= -e R2_ACCESS_KEY_ID= -e R2_SECRET_ACCESS_KEY= \
  -e ACCOUNTS=false -e LOGIN_EMAIL=false -e GOOGLE_CLIENT_ID= -e GOOGLE_CLIENT_SECRET= -e UMAMI_URL= -e UMAMI_WEBSITE_ID= \
  -v "$WT":/app -w /app kamalan-php:latest \
  sh tests/browser/vendor-video-v4-entrypoint.sh >/tmp/opencode/vendor-video-v4-container.log 2>&1

for i in $(seq 1 120); do
  code=$(curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:$APP_PORT/admin/login 2>/dev/null || true)
  if [ "$code" = "200" ]; then break; fi
  sleep 1
done
[ "$code" = "200" ] || { echo "server tidak siap"; docker logs "$NAME" 2>&1 | grep -v "Accepted\|Closing" | tail -30; exit 1; }

BASE=http://127.0.0.1:$APP_PORT node "$WT/tests/browser/${SCRIPT:-vendor-video-v4.mjs}"
