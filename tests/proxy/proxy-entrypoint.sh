#!/bin/sh
# Dijalankan di dalam container kamalan-php (lihat run-caddy-v4.sh): app NYATA, APP_ENV=production,
# SQLite + katalog demo, 2 video siap tayang (objek di R2_PRIVATE_ROOT; disk r2_private memakai S3
# SDK ke fake-r2 https://127.0.0.1:9443), lalu `php artisan serve --no-reload` di 127.0.0.1:8025
# (perintah sama dengan kamalan.service produksi yang mendengarkan 127.0.0.1:8125: router bawaan
# Laravel — `php artisan serve` tidak di-override; Caddy memanggil Laravel tepat satu kali per
# permintaan klien, lihat bukti log debug di caddy-v4.mjs).
set -e
APP_PORT="${PORT:-8025}"
DB="${DB_DATABASE:-/app/storage/framework/testing/caddy-v4.sqlite}"
STORAGE="${R2_PRIVATE_ROOT:-/app/storage/app/caddy-v4}"
mkdir -p "$(dirname "$DB")" "$STORAGE"
rm -f "$DB"
touch "$DB"

php artisan migrate --force -q
php -r 'require "/app/vendor/autoload.php"; $app = require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); require_once "/app/tests/Support/DemoCatalogSeeder.php"; (new Tests\Support\DemoCatalogSeeder)->setContainer($app)->__invoke();'
php artisan tinker --execute='$u = \App\Models\User::updateOrCreate(["email"=>"admin@kamalan.local"],["name"=>"Admin Uji","password"=>\Illuminate\Support\Facades\Hash::make("rahasia-uji-123")]); $u->forceFill(["is_admin"=>true])->save();' >/dev/null

php artisan tinker --execute='$root = getenv("R2_PRIVATE_ROOT") ?: "/app/storage/app/caddy-v4"; $slug = "ballroom-kebayoran"; $v = \App\Models\Vendor::where("slug", $slug)->firstOrFail();
$v->update(["address" => "Jl. Contoh Raya No. 1, Jakarta Selatan"]);
if (! $v->vendorPhotos()->exists()) {
  \App\Models\VendorPhoto::create(["vendor_id"=>$v->id,"path"=>"content/vendors/".$v->id."/seed","width"=>900,"height"=>600,"sort"=>1]);
}
\App\Models\VendorVideo::where("vendor_id", $v->id)->delete();
foreach ([["e2e-long.mp4","e2e-poster.webp",4,"Suasana resepsi malam",0],["e2e-short.mp4","e2e-poster2.webp",4,"",1]] as [$k,$p,$d,$c,$s]) {
  $kpath = "videos/".$v->id."/".$k; $ppath = "videos/".$v->id."/".$p;
  \App\Models\VendorVideo::create(["vendor_id"=>$v->id,"status"=>"ready","key"=>$kpath,"poster_key"=>$ppath,"duration_s"=>$d,"width"=>640,"height"=>360,"bytes"=>filesize($root."/".$kpath),"caption"=>$c,"sort"=>$s]);
}
' >/dev/null

exec php artisan serve --no-reload --host=0.0.0.0 --port="$APP_PORT"
