#!/usr/bin/env bash
# Activate an uploaded release on Hostinger. Called by .github/workflows/deploy.yml.
#   prod-activate.sh <release>              back up, migrate, switch
#   prod-activate.sh --rollback <release>   switch code only; the database is not changed
set -euo pipefail

root=${KAMALAN_ROOT:-$HOME/deploy/kamalan}
web=${KAMALAN_WEB:-$HOME/domains/kamalan.co.id/public_html}
url=${KAMALAN_URL:-https://kamalan.co.id}
keep=5

rollback=0
if [[ "${1:-}" == --rollback ]]; then rollback=1; shift; fi
name=${1:?release name required}
[[ "$name" =~ ^v[0-9A-Za-z.-]+$ ]] || { echo "Bad release name: $name" >&2; exit 1; }
rel=$root/releases/$name
[[ -f "$rel/artisan" ]] || { echo "No release at $rel" >&2; exit 1; }

exec 9>"$root/lock"
flock -n 9 || { echo "Another deploy is running" >&2; exit 1; }

point() { ln -sfn "$1" "$root/current.new" && mv -Tf "$root/current.new" "$root/current"; }
# PHP caches where a path leads (realpath cache: 120 s; opcache: until the worker restarts), so switching
# a symlink alone can leave it running the old release. The site root is therefore a real directory, web/,
# whose small index.php names the release directly. Rewriting that file is noticed within seconds.
publish() {
  local dir=$root/releases/$1/public front=index.php item base
  [[ ! -f "$dir/front.php" ]] || front=front.php
  mkdir -p "$root/web"
  for item in "$dir"/*; do
    base=$(basename "$item")
    case $base in index.php | front.php) ;; *) ln -sfn "$root/current/public/$base" "$root/web/$base" ;; esac
  done
  cp "$dir/.htaccess" "$root/web/.htaccess.new" && mv -f "$root/web/.htaccess.new" "$root/web/.htaccess"
  printf "<?php\nheader('X-Release: %s');\nrequire '%s';\n" "$1" "$dir/$front" > "$root/web/index.php.new"
  point "$root/releases/$1"
  mv -f "$root/web/index.php.new" "$root/web/index.php"
}
running() { curl -sS --max-time 10 -o /dev/null -D - "$url/up?$RANDOM$RANDOM" 2>/dev/null | tr -d '\r' | sed -n 's/^[Xx]-[Rr]elease: //p'; }
# Several matches in a row, because requests are spread over several workers.
wait_for_php() {
  local ok=0 end=$((SECONDS + ${KAMALAN_WAIT:-150}))
  while (( SECONDS < end )); do
    if [[ "$(running)" == "$1" ]]; then ok=$((ok + 1)); else ok=0; fi
    (( ok < 12 )) || return 0
    sleep 0.5
  done
  return 1
}
healthy() {
  local i
  for i in 1 2 3 4 5 6; do
    if curl -fsS --max-time 15 -o /dev/null "$url/up?$RANDOM$i" && curl -fsS --max-time 15 -o /dev/null "$url/?$RANDOM$i"; then return 0; fi
    sleep 5
  done
  return 1
}

previous=$(readlink "$root/current" 2>/dev/null || true)

if (( rollback )); then
  cd "$rel"
  php artisan down --retry=30
  rm -f bootstrap/cache/catalog.php
  publish "$name"
  wait_for_php "$name" || echo "PHP did not confirm $name in time" >&2
  php artisan up
  healthy || { echo "Rolled back to $name, but the site is not healthy" >&2; exit 1; }
  echo "Rolled back to $name. The database was not changed."
  exit 0
fi

[[ -f "$root/shared/.env" ]] || { echo "Run deploy/prod-setup.sh first" >&2; exit 1; }
ln -sfn "$root/shared/.env" "$rel/.env"
ln -sfn "$root/shared/storage" "$rel/storage"
ln -sfn "$root/shared/storage/app/public" "$rel/public/storage"
mkdir -p "$rel/bootstrap/cache"
cd "$rel"

php artisan package:discover --quiet
app_url=$(php -r 'require "vendor/autoload.php"; echo Dotenv\Dotenv::createArrayBacked(getcwd())->load()["APP_URL"] ?? "";')
[[ "$app_url" == "$url" ]] \
  || { echo "APP_URL in shared/.env is not $url; nothing was changed" >&2; exit 1; }
php artisan filament:assets
php artisan route:cache
php artisan view:cache
php artisan event:cache
php artisan filament:optimize

pending=$(php artisan migrate:status --pending --no-ansi | grep -c Pending || true)
trap 'php artisan up || true; echo "Failed before migrating; the old release is still live" >&2' ERR
php artisan down --retry=30

# Back up while the site is down, so nothing written during the deploy is missed.
stamp=$(date +%Y%m%d-%H%M%S)
backup=$root/backups/$stamp-before-$name.sql.gz
cnf=$(mktemp)
trap 'rm -f "$cnf"' EXIT
# shellcheck disable=SC2016  # PHP variables, not shell ones
php -r '
  require "vendor/autoload.php";
  $e = Dotenv\Dotenv::createArrayBacked(getcwd())->load();
  $q = fn ($v) => "\"".addcslashes((string) $v, "\\\"")."\"";
  file_put_contents($argv[1], "[client]\nhost=".$q($e["DB_HOST"])."\nport=".$q($e["DB_PORT"] ?? 3306)."\nuser=".$q($e["DB_USERNAME"])."\npassword=".$q($e["DB_PASSWORD"])."\n");
  file_put_contents($argv[1].".db", $e["DB_DATABASE"]);
' "$cnf"
db=$(cat "$cnf.db"); rm -f "$cnf.db"
(umask 077; mysqldump --defaults-extra-file="$cnf" --single-transaction --no-tablespaces "$db" | gzip > "$backup")
gzip -t "$backup"
echo "Database backup: $backup"

trap 'echo "MIGRATION FAILED. The site is in maintenance mode on the old release. Backup: $backup" >&2' ERR
php artisan migrate --force

trap 'echo "Switching releases failed; the site may be in maintenance mode. Backup: $backup" >&2' ERR
rm -f bootstrap/cache/catalog.php
publish "$name"
if [[ ! -L "$web" ]]; then
  # First release only: the old site directory is kept next to the new link.
  mv "$web" "$web.before-pipeline"
  ln -s "$root/web" "$web"
elif [[ "$(readlink "$web")" != "$root/web" ]]; then
  # v1.0.1 linked straight to its release. PHP may remember that path, so make the old file forward here.
  if [[ -n "$previous" && ! -f "$previous/public/front.php" ]]; then
    cp "$previous/public/index.php" "$previous/public/front.php"
    printf "<?php\nrequire '%s';\n" "$root/web/index.php" > "$previous/public/index.php.new"
    mv -f "$previous/public/index.php.new" "$previous/public/index.php"
  fi
  ln -sfn "$root/web" "$web.new" && mv -Tf "$web.new" "$web"
fi
trap - ERR

# Still in maintenance mode: old code must not serve visitors on the new database.
good=1
wait_for_php "$name" || { good=0; echo "PHP is still not running $name" >&2; }
if (( good )); then
  php artisan up
  healthy || good=0
fi

if (( ! good )); then
  if [[ "$pending" == 0 && -n "$previous" ]]; then
    php artisan down --retry=30
    publish "$(basename "$previous")"
    wait_for_php "$(basename "$previous")" || true
    php artisan up
    echo "Health check failed; switched back to $previous" >&2
  else
    echo "Health check failed. Migrations ran, so it was NOT rolled back automatically; the site may be in maintenance mode. Backup: $backup" >&2
  fi
  exit 1
fi

# Keep the newest releases and never remove the live or previous one.
# shellcheck disable=SC2012  # names are checked above
ls -1dt "$root"/releases/*/ | sed 's#/$##' | tail -n +$((keep + 1)) | while IFS= read -r old; do
  [[ "$old" == "$rel" || "$old" == "$previous" ]] || rm -rf -- "$old"
done
echo "Production now runs $name"
