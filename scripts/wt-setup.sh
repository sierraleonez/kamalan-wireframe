#!/usr/bin/env bash
# Siapkan worktree git supaya bisa menjalankan tes (server browser / suite docker).
# Pakai: scripts/wt-setup.sh <worktree-path>
# Menyalin vendor dari checkout utama (cp -a, bukan symlink: bind mount docker tidak bisa
# mengikuti symlink), menautkan node_modules, menyalin .env, lalu npm run build.
# Langkah yang sudah selesai dilewati, jadi aman dijalankan berulang.
set -euo pipefail

if [[ $# -ne 1 ]]; then
    echo "Pakai: $0 <worktree-path>" >&2
    exit 2
fi

WT=$(cd "$1" && pwd)
MAIN=${MAIN_REPO:-/home/al/Work/kamalan/kamalan-wireframe}

if [[ ! -f "$WT/artisan" ]]; then
    echo "wt-setup: $WT bukan checkout Laravel (artisan tidak ada)" >&2
    exit 1
fi
if [[ "$WT" == "$(cd "$MAIN" && pwd)" ]]; then
    echo "wt-setup: $WT adalah checkout utama; tidak ada yang perlu disiapkan" >&2
    exit 1
fi

# vendor: salinan sungguhan, dilewati kalau sudah ada.
if [[ -f "$WT/vendor/autoload.php" ]]; then
    echo "wt-setup: vendor sudah ada, dilewati"
else
    echo "wt-setup: cp -a $MAIN/vendor -> $WT/vendor"
    rm -rf "$WT/vendor"
    cp -a "$MAIN/vendor" "$WT/vendor"
fi

# node_modules: symlink ke checkout utama (node + Playwright jalan di host).
if [[ -e "$WT/node_modules" || -L "$WT/node_modules" ]]; then
    echo "wt-setup: node_modules sudah ada, dilewati"
else
    echo "wt-setup: ln -s $MAIN/node_modules -> $WT/node_modules"
    ln -s "$MAIN/node_modules" "$WT/node_modules"
fi

# .env: salinan dari checkout utama (isinya APP_KEY dkk. tidak pernah dicetak).
if [[ -e "$WT/.env" ]]; then
    echo "wt-setup: .env sudah ada, dilewati"
else
    if [[ ! -f "$MAIN/.env" ]]; then
        echo "wt-setup: $MAIN/.env tidak ada" >&2
        exit 1
    fi
    echo "wt-setup: cp $MAIN/.env -> $WT/.env"
    cp "$MAIN/.env" "$WT/.env"
    chmod 600 "$WT/.env"
fi

# public/build: hasil Vite. Dilewati kalau manifest sudah ada.
if [[ -f "$WT/public/build/manifest.json" ]]; then
    echo "wt-setup: public/build sudah ada, dilewati"
else
    echo "wt-setup: npm run build"
    (cd "$WT" && npm run build)
fi

echo "wt-setup: selesai untuk $WT"
