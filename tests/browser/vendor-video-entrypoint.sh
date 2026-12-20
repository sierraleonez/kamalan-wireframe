#!/bin/sh
# Dijalankan di dalam container kamalan-php (lihat run-vendor-video.sh): siapkan DB sqlite,
# seed katalog, buat akun admin uji, jalankan stub S3 (9023) dan server PHP (8023).
set -e
DB="${DB_DATABASE:-/app/storage/framework/testing/vendor-video.sqlite}"
mkdir -p "$(dirname "$DB")"
rm -f "$DB"
touch "$DB"
apk add --no-cache nodejs >/dev/null
php artisan filament:assets >/dev/null 2>&1 || true
php artisan migrate --force -q
php artisan db:seed --force -q
php artisan tinker --execute='$u = \App\Models\User::updateOrCreate(["email"=>"admin@kamalan.local"],["name"=>"Admin Uji","password"=>\Illuminate\Support\Facades\Hash::make("rahasia-uji-123")]); $u->forceFill(["is_admin"=>true])->save();' >/dev/null
node tests/browser/start-fake-s3.mjs >/tmp/fake-s3.log 2>&1 &
exec php artisan serve --no-reload --host 0.0.0.0 --port "${PORT:-8023}"
