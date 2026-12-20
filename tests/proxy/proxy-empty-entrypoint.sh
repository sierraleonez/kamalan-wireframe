#!/bin/sh
# Dijalankan di dalam container kamalan-php untuk mode rahasia kosong (tests/proxy/run-caddy-v4.sh
# SECRET_MODE=empty): server Laravel NYATA, APP_ENV=production, MEDIA_VIDEO_PROXY_SECRET="".
# Server diisi lewat sqlite yang sama dengan proxy-entrypoint.sh (PHP sengaja tidak menyajikan
# media di produksi tanpa penanda yang cocok, jadi isi DB disiapkan di sini lalu server dijalankan
# dengan env kosong). Argumen: <port> (default 8025).
set -e
APP_PORT="${1:-8025}"
DB="${DB_DATABASE:-/app/storage/framework/testing/caddy-v4.sqlite}"
STORAGE="${R2_PRIVATE_ROOT:-/app/storage/app/caddy-v4}"
# Bila sqlite + fixture dari run normal ada, pakai apa adanya (katalog demo + 2 video siap tayang);
# bila belum, siapkan dengan skrip yang sama (bagian penyiapan) tanpa menjalankan server.
if [ ! -f "$DB" ] || [ ! -f "$STORAGE/videos/104/e2e-long.mp4" ]; then
  mkdir -p "$(dirname "$DB")" "$STORAGE"
  rm -f "$DB"; touch "$DB"
  php artisan migrate --force -q
  php -r 'require "/app/vendor/autoload.php"; $app = require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); require_once "/app/tests/Support/DemoCatalogSeeder.php"; (new Tests\Support\DemoCatalogSeeder)->setContainer($app)->__invoke();'
  php artisan tinker --execute='$root = getenv("R2_PRIVATE_ROOT") ?: "/app/storage/app/caddy-v4"; $slug = "ballroom-kebayoran"; $v = \App\Models\Vendor::where("slug", $slug)->firstOrFail();
$v->update(["address" => "Jl. Contoh Raya No. 1, Jakarta Selatan"]);
\App\Models\VendorVideo::where("vendor_id", $v->id)->delete();
foreach ([["e2e-long.mp4","e2e-poster.webp",4,"Suasana resepsi malam",0],["e2e-short.mp4","e2e-poster2.webp",4,"",1]] as [$k,$p,$d,$c,$s]) {
  $kpath = "videos/".$v->id."/".$k; $ppath = "videos/".$v->id."/".$p;
  \App\Models\VendorVideo::create(["vendor_id"=>$v->id,"status"=>"ready","key"=>$kpath,"poster_key"=>$ppath,"duration_s"=>$d,"width"=>640,"height"=>360,"bytes"=>filesize($root."/".$kpath),"caption"=>$c,"sort"=>$s]);
}
' >/dev/null
fi
# Server dijalankan lewat `php -S` LANGSUNG (cwd public; argumen sama dengan router `artisan serve`
# bawaan Laravel) dengan MEDIA_VIDEO_PROXY_SECRET="" di container (env container sudah kosong;
# `env -i` tidak dipakai supaya environment container yang sama tetap dipakai).
# Catatan: `env VAR= php -S` tidak menimpa nilai warisan dan `unset` di shell tidak menjaga variabel
# hilang — tetapi di sini container memang hanya menerima `-e MEDIA_VIDEO_PROXY_SECRET=` (kosong).
# Bila ternyata ada nilai, server TIDAK dijalankan (gagal keras) — lihat tests/Feature untuk nilai
# env('X') = "" dari .env.
[ -z "${MEDIA_VIDEO_PROXY_SECRET:-}" ] || { echo "MEDIA_VIDEO_PROXY_SECRET harus kosong di mode ini" >&2; exit 1; }
cd /app/public
exec env -u MEDIA_VIDEO_PROXY_SECRET MEDIA_VIDEO_PROXY_SECRET= \
  php -S "0.0.0.0:$APP_PORT" -t /app/public /app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
