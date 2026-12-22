#!/usr/bin/env bash
# Run once on Hostinger, before the first release. Only copies; the live site is not changed.
set -euo pipefail
root=${KAMALAN_ROOT:-$HOME/deploy/kamalan}
web=${KAMALAN_WEB:-$HOME/domains/kamalan.co.id/public_html}

[[ ! -e "$root/shared" ]] || { echo "$root/shared already exists; nothing changed" >&2; exit 1; }
mkdir -p "$root/releases" "$root/backups" "$root/shared"
chmod 700 "$root/backups"
cp -a "$web/storage" "$root/shared/storage"
# public/storage may point at another checkout: bring those uploads along too.
if [[ -d "$web/public/storage/" ]]; then
  cp -an "$web/public/storage/." "$root/shared/storage/app/public/"
fi
install -m 600 "$web/.env" "$root/shared/.env"
echo "Ready. Now edit $root/shared/.env (APP_URL must be https://kamalan.co.id)."
