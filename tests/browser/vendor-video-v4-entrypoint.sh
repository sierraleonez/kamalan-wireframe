#!/bin/sh
# Dijalankan di dalam container kamalan-php (lihat run-vendor-video-v4.sh): siapkan DB sqlite,
# seed katalog, buat akun admin uji, video siap tayang (mp4 asli + sampul WebP dari ffmpeg) di
# disk r2_private LOKAL (disk 'local' berakar /app/storage/app/private), lalu jalankan server PHP
# di 8024. Cadangan lokal (stream dari disk + Range) aktif karena APP_ENV=local dan tidak ada
# penanda Caddy X-Kamalan-Proxy.
set -e
DB="${DB_DATABASE:-/app/storage/framework/testing/vendor-video-v4.sqlite}"
mkdir -p "$(dirname "$DB")"
rm -f "$DB"
touch "$DB"
# ffmpeg (mp4 x264 + WebP asli) untuk fixture video uji; dicoba sekali lagi bila ekstrak paket gagal.
ffmpeg -version >/dev/null 2>&1 || apk add --no-cache ffmpeg >/dev/null || apk add --no-cache ffmpeg >/dev/null
command -v ffmpeg >/dev/null || { echo 'ffmpeg tidak terpasang'; exit 1; }
php artisan migrate --force -q
# Katalog demo (tests/fixtures/demo-catalog.json): kelas seeder tes tidak di-autoload di env local
# (psr-4 tidak memuat tests/), dimuat langsung lalu dipanggil.
php -r 'require "/app/vendor/autoload.php"; $app = require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); require_once "/app/tests/Support/DemoCatalogSeeder.php"; (new Tests\Support\DemoCatalogSeeder)->setContainer($app)->__invoke();'
php artisan tinker --execute='$u = \App\Models\User::updateOrCreate(["email"=>"admin@kamalan.local"],["name"=>"Admin Uji","password"=>\Illuminate\Support\Facades\Hash::make("rahasia-uji-123")]); $u->forceFill(["is_admin"=>true])->save();' >/dev/null

# Video uji: 4 detik 640x360 H.264/AAC (profil) + potongan 2 detik (klip), sampul WebP dari frame 1 dtk.
WORK=/tmp/v4-fixtures
rm -rf "$WORK" && mkdir -p "$WORK"
ffmpeg -loglevel error -y -f lavfi -i "testsrc2=size=640x360:rate=25:duration=4" -f lavfi -i "sine=frequency=440:duration=4" \
  -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -b:a 64k -movflags +faststart "$WORK/long.mp4"
ffmpeg -loglevel error -y -f lavfi -i "testsrc2=size=640x360:rate=25:duration=2" -f lavfi -i "sine=frequency=660:duration=2" \
  -c:v libx264 -preset veryfast -pix_fmt yuv420p -c:a aac -b:a 64k -movflags +faststart "$WORK/short.mp4"
# Salinan WebM (VP8+Opus) untuk cadangan lokal /media/video/{id}/webm: Chromium resmi (codec
# proprietary nonaktif) tidak bisa memutar H.264/AAC; berkas .webm dipakai browser uji untuk
# benar-benar memutar & seek, sedangkan MP4 tetap yang dirender halaman & diuji lewat Range 206.
ffmpeg -loglevel error -y -i "$WORK/long.mp4" -c:v libvpx -b:v 400k -c:a libopus "$WORK/long.webm"
ffmpeg -loglevel error -y -i "$WORK/short.mp4" -c:v libvpx -b:v 300k -c:a libopus "$WORK/short.webm"
ffmpeg -loglevel error -y -i "$WORK/long.mp4" -frames:v 1 -c:v libwebp -quality 80 "$WORK/poster.webp"
mkdir -p /app/storage/app/private/videos/104
cp "$WORK/long.mp4" /app/storage/app/private/videos/104/e2e-long.mp4
cp "$WORK/short.mp4" /app/storage/app/private/videos/104/e2e-short.mp4
cp "$WORK/long.webm" /app/storage/app/private/videos/104/e2e-long.webm
cp "$WORK/short.webm" /app/storage/app/private/videos/104/e2e-short.webm
cp "$WORK/poster.webp" /app/storage/app/private/videos/104/e2e-poster.webp
cp "$WORK/poster.webp" /app/storage/app/private/videos/104/e2e-poster2.webp

php artisan tinker --execute='$slug = "ballroom-kebayoran"; $v = \App\Models\Vendor::where("slug", $slug)->firstOrFail();
$v->update(["address" => "Jl. Contoh Raya No. 1, Jakarta Selatan"]);
if (! $v->vendorPhotos()->exists()) {
  // Sampul foto vendor (galeri: foto dulu, video menyusul). Berkas gambar sudah ada di public/storage.
  \App\Models\VendorPhoto::create(["vendor_id"=>$v->id,"path"=>"content/vendors/".$v->id."/seed","width"=>900,"height"=>600,"sort"=>1]);
}
\App\Models\VendorVideo::where("vendor_id", $v->id)->delete();
foreach ([["e2e-long.mp4","e2e-poster.webp",4,"Suasana resepsi malam",0],["e2e-short.mp4","e2e-poster2.webp",2,"",1]] as [$k,$p,$d,$c,$s]) {
  \App\Models\VendorVideo::create(["vendor_id"=>$v->id,"status"=>"ready","key"=>"videos/".$v->id."/".$k,"poster_key"=>"videos/".$v->id."/".$p,"duration_s"=>$d,"width"=>640,"height"=>360,"bytes"=>filesize("/app/storage/app/private/videos/".$v->id."/".$k),"caption"=>$c,"sort"=>$s]);
}
' >/dev/null

# Vendor uji tata letak galeri (tests/browser/gallery-layout.mjs): N foto + M video, salinan vendor di atas.
php artisan tinker --execute='$src = \App\Models\Vendor::where("slug", "ballroom-kebayoran")->firstOrFail();
foreach ([[1,1],[2,0],[1,2],[3,0],[2,1],[3,2],[5,0],[0,1],[1,0],[7,0],[4,3]] as [$np,$nv]) {
  $slug = "gal-{$np}p{$nv}v";
  $v = \App\Models\Vendor::where("slug", $slug)->first() ?: $src->replicate();
  $v->slug = $slug; $v->ref = "GAL".$np.$nv; $v->name = "Galeri {$np}F{$nv}V"; $v->save(); $v->occasions()->sync($src->occasions()->pluck("occasions.id")->all());
  \App\Models\VendorPhoto::where("vendor_id", $v->id)->delete();
  \App\Models\VendorVideo::where("vendor_id", $v->id)->delete();
  for ($i = 1; $i <= $np; $i++) \App\Models\VendorPhoto::create(["vendor_id"=>$v->id,"path"=>"content/vendors/104/seed","width"=>900,"height"=>600,"sort"=>$i]);
  for ($j = 0; $j < $nv; $j++) { $k = $j % 2 ? "e2e-short.mp4" : "e2e-long.mp4"; $pk = $j % 2 ? "e2e-poster2.webp" : "e2e-poster.webp";
    \App\Models\VendorVideo::create(["vendor_id"=>$v->id,"status"=>"ready","key"=>"videos/104/".$k,"poster_key"=>"videos/104/".$pk,"duration_s"=>4,"width"=>640,"height"=>360,"bytes"=>1000,"caption"=>"","sort"=>$j]); }
}
\App\Catalog\Catalog::flush();' >/dev/null

exec php artisan serve --no-reload --host 0.0.0.0 --port "${PORT:-8024}"
