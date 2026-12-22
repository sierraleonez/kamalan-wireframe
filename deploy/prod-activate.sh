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
healthy() {
  local want got i
  want=$(cat "$root/current/public/version.txt")
  for i in 1 2 3 4 5 6; do
    got=$(curl -fsS --max-time 10 "$url/version.txt?$RANDOM$i" 2>/dev/null || true)
    if [[ "$got" == "$want" ]] && curl -fsS --max-time 15 -o /dev/null "$url/up" && curl -fsS --max-time 15 -o /dev/null "$url/"; then return 0; fi
    sleep 5
  done
  return 1
}

previous=$(readlink "$root/current" 2>/dev/null || true)

if (( rollback )); then
  point "$rel"
  (cd "$rel" && rm -f bootstrap/cache/catalog.php && php artisan up)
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
point "$rel"
if [[ ! -L "$web" ]]; then
  # First release only: the old site directory is kept next to the new link.
  mv "$web" "$web.before-pipeline"
  ln -s "$root/current/public" "$web"
fi
php artisan up
trap - ERR

if ! healthy; then
  if [[ "$pending" == 0 && -n "$previous" ]]; then
    point "$previous"
    echo "Health check failed; switched back to $previous" >&2
  else
    echo "Health check failed. Migrations ran, so it was NOT rolled back automatically. Backup: $backup" >&2
  fi
  exit 1
fi

# Keep the newest releases and never remove the live or previous one.
# shellcheck disable=SC2012  # names are checked above
ls -1dt "$root"/releases/*/ | sed 's#/$##' | tail -n +$((keep + 1)) | while IFS= read -r old; do
  [[ "$old" == "$rel" || "$old" == "$previous" ]] || rm -rf -- "$old"
done
echo "Production now runs $name"
