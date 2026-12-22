#!/usr/bin/env bash
# Server tes browser untuk satu worktree (container kamalan-php:latest, sqlite di /tmp).
# Pakai: scripts/test-server.sh up|down|status <worktree-path> [port, default 8042]
#
#   up     jalankan container ktest-<basename>, migrasi + seed katalog demo, tunggu GET / = 200,
#          lalu cetak "BASE=http://127.0.0.1:<port>". Kalau container worktree ini sudah jalan,
#          langsung cetak BASE-nya. Kalau ada ktest-* lain yang jalan, menolak dan menyebut namanya.
#   down   hapus container ktest-<basename> dan /tmp/ktest-<basename>.
#   status cetak status container + BASE.
#
# Database sqlite dan views hasil kompilasi ada di /tmp/ktest-<basename>/ di host (di-mount
# ke dalam container), jadi worktree tidak kotor. Container berjalan sebagai user host
# (--user id:gid); root tidak dibutuhkan di sini.
#
# .env worktree ikut ter-mount bersama /app dan berisi kredensial R2/mail asli. Berkas env
# untuk container dibuat dari APP_KEY worktree lalu menimpa kredensial R2_*/MAIL_PASSWORD
# dengan nilai kosong dan MAIL_MAILER=log, jadi server tes tidak pernah memakai kredensial
# asli. Nama bucket diisi nilai dummy yang non-kosong dan berbeda satu sama lain
# (R2_PRIVATE_BUCKET=ktest-private, R2_BUCKET=ktest-public) karena VendorVideo::disk()
# menolak bucket kosong atau bucket privat yang sama dengan bucket publik. R2_PRIVATE_ENDPOINT
# dibiarkan kosong (kosong berarti ikut R2_ENDPOINT). Berkas env itu dihapus begitu container
# jalan; nilainya tetap terlihat di docker inspect (Config.Env) — --env-file hanya menjaganya
# dari command line dan ps. Nilai .env tidak pernah dicetak oleh skrip ini.
set -euo pipefail

if [[ $# -lt 2 ]]; then
    echo "Pakai: $0 up|down|status <worktree-path> [port]" >&2
    exit 2
fi

ACTION=$1
WT_ARG=$2
PORT=${3:-8042}

if ! WT=$(cd "$WT_ARG" && pwd); then
    echo "test-server: worktree tidak ada: $WT_ARG" >&2
    exit 1
fi
BASE_NAME=$(basename "$WT")
# Basename dipakai di nama container dan path state/lock; tolak karakter aneh sebelum dipakai.
if [[ ! "$BASE_NAME" =~ ^[A-Za-z0-9._-]+$ ]]; then
    echo "test-server: nama worktree tidak valid: '$BASE_NAME' (hanya boleh [A-Za-z0-9._-])" >&2
    exit 2
fi
NAME="ktest-$BASE_NAME"
STATE="/tmp/ktest-$BASE_NAME"
LOCK="/tmp/ktest-$BASE_NAME.lock"
BASE="http://127.0.0.1:$PORT"
IMAGE=kamalan-php:latest
UID_HOST=$(id -u)
GID_HOST=$(id -g)

case "$PORT" in
    ''|*[!0-9]*) echo "test-server: port tidak valid: $PORT" >&2; exit 2 ;;
esac
if (( PORT < 1 || PORT > 65535 )); then
    echo "test-server: port tidak valid: $PORT" >&2; exit 2
fi

container_state() {
    # running | exited | absent
    local st
    st=$(docker inspect -f '{{.State.Status}}' "$NAME" 2>/dev/null || true)
    printf '%s' "${st:-absent}"
}

container_port() {
    docker port "$NAME" 2>/dev/null | head -n1 | sed -E 's/.*:([0-9]+)$/\1/' || true
}

cmd_up() {
    local st
    st=$(container_state)
    if [[ "$st" == "running" ]]; then
        local p
        p=$(container_port)
        p=${p:-$PORT}
        echo "test-server: $NAME sudah jalan ($WT)"
        echo "BASE=http://127.0.0.1:$p"
        return 0
    fi
    if [[ "$st" != "absent" ]]; then
        echo "test-server: $NAME ada tapi $st; jalankan '$0 down $WT_ARG' dulu" >&2
        exit 1
    fi

    # Satu server ktest-* saja supaya memori cukup. Container yang bukan ktest-* tidak disentuh.
    local other
    other=$(docker ps --filter 'name=^/ktest-' --format '{{.Names}}' | grep -vx "$NAME" || true)
    if [[ -n "$other" ]]; then
        echo "test-server: container tes lain sedang jalan: $(echo "$other" | tr '\n' ' ')" >&2
        echo "test-server: matikan dulu dengan 'scripts/test-server.sh down <worktree-nya>'" >&2
        exit 1
    fi

    if [[ ! -f "$WT/artisan" ]]; then
        echo "test-server: $WT bukan checkout Laravel (artisan tidak ada)" >&2
        exit 1
    fi
    if [[ ! -d "$WT/vendor" ]]; then
        echo "test-server: $WT belum disiapkan; jalankan scripts/wt-setup.sh $WT" >&2
        exit 1
    fi
    if [[ ! -f "$WT/.env" ]]; then
        echo "test-server: $WT/.env tidak ada; jalankan scripts/wt-setup.sh $WT" >&2
        exit 1
    fi
    if [[ ! -f "$WT/public/build/manifest.json" ]]; then
        echo "test-server: $WT/public/build belum di-build; jalankan scripts/wt-setup.sh $WT" >&2
        exit 1
    fi

    # Lock per worktree, sama dengan scripts/test-suite.sh: suite dan server tidak boleh jalan
    # bersamaan di worktree yang sama. Diambil tanpa menunggu; dilepas saat skrip ini selesai.
    if ! command -v flock >/dev/null 2>&1; then
        echo "test-server: flock tidak ada (paket util-linux); tidak bisa mengunci $WT" >&2
        exit 1
    fi
    exec 9>"$LOCK"
    if ! flock -n 9; then
        exec 9>&-
        echo "test-server: $WT sedang dipakai (suite tes jalan atau worktree lain di lock $LOCK)" >&2
        exit 1
    fi

    # APP_KEY dari .env worktree, tidak pernah dicetak. Diteruskan lewat berkas env ke docker
    # (--env-file) supaya tidak terlihat di command line / ps. Nilainya tetap terlihat di
    # docker inspect (Config.Env); berkasnya dihapus begitu container jalan.
    local envfile="$STATE/docker.env"
    mkdir -p "$STATE/views"
    chmod 700 "$STATE"
    {
        grep -E '^APP_KEY=' "$WT/.env" | head -n1 || true
        echo "APP_ENV=local"
        echo "APP_DEBUG=true"
        # HOME + psysh config di /state supaya tinker/psysh tidak menulis ke /.config.
        echo "HOME=/state"
        echo "APP_URL=$BASE"
        echo "DB_CONNECTION=sqlite"
        echo "DB_DATABASE=/state/database.sqlite"
        echo "SESSION_DRIVER=file"
        echo "CACHE_STORE=file"
        echo "QUEUE_CONNECTION=sync"
        echo "CATALOG_FILE_CACHE=false"
        echo "VIEW_COMPILED_PATH=/state/views"
        # Jangan ikut membaca kredensial MySQL/R2/Mail asli dari .env worktree. Nama bucket
        # harus tetap terisi (dummy, dan privat != publik): VendorVideo::disk() menolak
        # bucket kosong atau bucket privat yang sama dengan bucket publik.
        echo "DB_HOST=127.0.0.1"
        echo "MAIL_MAILER=log"
        echo "MAIL_PASSWORD="
        echo "R2_PRIVATE_BUCKET=ktest-private"
        echo "R2_PRIVATE_ACCESS_KEY_ID="
        echo "R2_PRIVATE_SECRET_ACCESS_KEY="
        echo "R2_PRIVATE_ENDPOINT="
        echo "R2_ACCESS_KEY_ID="
        echo "R2_SECRET_ACCESS_KEY="
        echo "R2_BUCKET=ktest-public"
        echo "ACCOUNTS=false"
        echo "LOGIN_EMAIL=false"
    } > "$envfile"
    chmod 600 "$envfile"
    if ! grep -q '^APP_KEY=.' "$envfile"; then
        rm -f "$envfile"
        echo "test-server: APP_KEY tidak ditemukan di $WT/.env" >&2
        exit 1
    fi
    # Satu server ktest-* saja: cek lagi setelah memegang lock, sebelum membuat container.
    other=$(docker ps --filter 'name=^/ktest-' --format '{{.Names}}' | grep -vx "$NAME" || true)
    if [[ -n "$other" ]]; then
        echo "test-server: container tes lain sedang jalan: $(echo "$other" | tr '\n' ' ')" >&2
        exit 1
    fi

    : > "$STATE/database.sqlite"

    if ! docker run -d --name "$NAME" \
        --user "$UID_HOST:$GID_HOST" \
        -p "127.0.0.1:$PORT:$PORT" \
        -v "$WT:/app" \
        -v "$STATE:/state" \
        --env-file "$envfile" \
        -w /app \
        "$IMAGE" \
        sh -c 'set -e
            php artisan migrate --force
            # DemoCatalogSeeder ada di tests/ (autoload-dev, namespace Tests\Support); tetap
            # bisa dipanggil lewat db:seed --class dengan nama kelas lengkapnya.
            php artisan db:seed --class="Tests\\Support\\DemoCatalogSeeder" --force --no-interaction
            rm -f bootstrap/cache/catalog.php
            exec php -S 0.0.0.0:'"$PORT"' -t public' >/dev/null; then
        rm -f "$envfile"
        echo "test-server: docker run gagal untuk $NAME" >&2
        exit 1
    fi
    # Container sudah jalan; berkas env sementara tidak diperlukan lagi.
    rm -f "$envfile"

    # Wait until GET / = 200 (max 60s). The seeder inserts 280 vendors plus text, a few seconds.
    local code=000 deadline=$((SECONDS + 60))
    while (( SECONDS < deadline )); do
        if [[ "$(container_state)" != "running" ]]; then
            echo "test-server: container $NAME berhenti sebelum siap (log terakhir):" >&2
            docker logs --tail 25 "$NAME" 2>&1 | grep -v -i -E 'APP_KEY|SECRET|PASSWORD' >&2 || true
            docker rm -f "$NAME" >/dev/null 2>&1 || true
            exit 1
        fi
        # Container boleh masih memasang migrate/seed (belum mendengarkan); jangan blokir 5 dtk.
        code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 1 "$BASE/" 2>/dev/null || true)
        if [[ "$code" == "200" ]]; then
            echo "BASE=$BASE"
            return 0
        fi
        sleep 0.5
    done

    echo "test-server: $BASE tidak menjawab 200 dalam 60 detik (kode terakhir: $code; log terakhir):" >&2
    docker logs --tail 25 "$NAME" 2>&1 | grep -v -i -E 'APP_KEY|SECRET|PASSWORD' >&2 || true
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    exit 1
}

cmd_down() {
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    rm -rf "$STATE"
    echo "test-server: $NAME dihapus"
}

cmd_status() {
    local st
    st=$(container_state)
    if [[ "$st" == "running" ]]; then
        local p
        p=$(container_port)
        p=${p:-$PORT}
        echo "$NAME: running"
        echo "BASE=http://127.0.0.1:$p"
    elif [[ "$st" == "absent" ]]; then
        echo "$NAME: not running"
    else
        echo "$NAME: not running ($st)"
    fi
}

case "$ACTION" in
    up) cmd_up ;;
    down) cmd_down ;;
    status) cmd_status ;;
    *) echo "Pakai: $0 up|down|status <worktree-path> [port]" >&2; exit 2 ;;
esac
