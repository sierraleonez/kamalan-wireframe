#!/bin/sh
# Dijalankan di dalam container kamalan-php (lihat run-vendor-video.sh): siapkan DB sqlite,
# seed katalog, buat akun admin uji, jalankan stub S3 (9023) dan server PHP (8023).
set -e
DB="${DB_DATABASE:-/app/storage/framework/testing/vendor-video.sqlite}"
mkdir -p "$(dirname "$DB")"
rm -f "$DB"
touch "$DB"
apk add --no-cache nodejs ffmpeg >/dev/null
command -v ffmpeg >/dev/null || { echo 'ffmpeg tidak terpasang'; exit 1; }
# Sampel video yang benar-benar bisa diputar browser (WebM VP8+Opus, 2 dtk 640x360 25 fps).
# Chromium/WebKit resmi Linux tidak punya dekoder H.264; WebM diputar di kedua mesin.
mkdir -p /app/storage/framework/testing
ffmpeg -loglevel error -y -f lavfi -i "testsrc2=size=640x360:rate=25:duration=2" -f lavfi -i "sine=frequency=440:duration=2" \
  -c:v libvpx -b:v 300k -c:a libopus /app/storage/framework/testing/vendor-video-sample.webm
# Video hitam penuh (sampul kosong harus terdeteksi) dan MP4 H.264 nyata (diputar WebKit; Chromium uji tidak punya dekoder).
ffmpeg -loglevel error -y -f lavfi -i "color=c=black:size=640x360:rate=25:duration=2" -c:v libvpx -b:v 100k /app/storage/framework/testing/vendor-video-black.webm
ffmpeg -loglevel error -y -f lavfi -i "testsrc2=size=640x360:rate=25:duration=3" -c:v libx264 -preset veryfast -pix_fmt yuv420p -movflags +faststart /app/storage/framework/testing/vendor-video-h264.mp4
php artisan filament:assets >/dev/null 2>&1 || true
php artisan migrate --force -q
php artisan db:seed --force -q
php artisan tinker --execute='$u = \App\Models\User::updateOrCreate(["email"=>"admin@kamalan.local"],["name"=>"Admin Uji","password"=>\Illuminate\Support\Facades\Hash::make("rahasia-uji-123")]); $u->forceFill(["is_admin"=>true])->save();' >/dev/null
node tests/browser/start-fake-s3.mjs >/tmp/fake-s3.log 2>&1 &
exec php artisan serve --no-reload --host 0.0.0.0 --port "${PORT:-8023}"
