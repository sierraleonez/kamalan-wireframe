#!/usr/bin/env bash
# Pasang perubahan terbaru di server ini (Caddy → kamalan.service `artisan serve` 127.0.0.1:8125).
# Catatan: `sudo systemctl reload php8.4-fpm` di bawah tidak menyentuh kamalan.service (FPM tidak
# dipakai Caddy); setelah skrip ini jalankan `sudo systemctl restart kamalan` supaya kode baru
# dipakai. Video V4 butuh `import /etc/caddy/private-video.caddy` di Caddyfile, lihat
# docs/plans/vendor-video-v4.md.
# Pakai: deploy/deploy.sh            (tanpa git pull)
#        deploy/deploy.sh --pull     (ambil dulu dari origin, hanya fast-forward)
set -euo pipefail
cd "$(dirname "$0")/.."

if [[ "${1:-}" == "--pull" ]]; then
  git pull --ff-only
fi

composer install --no-interaction --prefer-dist --optimize-autoloader
php artisan migrate --force

# Sentry: versi rilis = git sha. Server membacanya dari SENTRY_RELEASE di .env (hanya bila Sentry
# dipakai, yaitu SENTRY_LARAVEL_DSN terisi); build memakai VITE_SENTRY_RELEASE (kecuali sudah diset).
# Tanpa DSN/token semua ini tidak berpengaruh. SENTRY_AUTH_TOKEN (opsional, di .env atau environment)
# membuat build mengunggah source map; file .map di public/build selalu dihapus setelah build.
RELEASE=$(git rev-parse --short HEAD)
export VITE_SENTRY_RELEASE="${VITE_SENTRY_RELEASE:-$RELEASE}"
if [[ -f .env ]] && grep -q '^SENTRY_LARAVEL_DSN=.' .env; then
  if grep -q '^SENTRY_RELEASE=' .env; then
    sed -i "s|^SENTRY_RELEASE=.*|SENTRY_RELEASE=$RELEASE|" .env
  else
    printf '\nSENTRY_RELEASE=%s\n' "$RELEASE" >> .env
  fi
fi

npm ci --no-audit --no-fund
npm run build
# Source map tidak pernah disajikan publik: hapus selalu, terlepas dari SENTRY_AUTH_TOKEN.
find public/build -name '*.map' -type f -delete

# Cache rute, view, event, komponen Filament. Config sengaja TIDAK di-cache: dengan config:cache,
# `php artisan test` di server ini akan memakai database dan R2 asli, bukan penyimpanan tes.
php artisan optimize:clear
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan filament:optimize
rm -f bootstrap/cache/catalog.php   # katalog dibangun ulang dari database pada permintaan berikutnya

# Muat ulang worker PHP-FPM (opcache ikut bersih), tanpa memutus permintaan yang sedang berjalan.
sudo systemctl reload php8.4-fpm

# Worker antrean (kamalan-queue.service) selesai dengan job yang sedang jalan lalu mulai lagi dengan kode baru.
# Aman dijalankan walau worker belum terpasang.
php artisan queue:restart

echo "Deploy selesai: $(git log --oneline -1)"
