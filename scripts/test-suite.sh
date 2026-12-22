#!/usr/bin/env bash
# Jalankan seluruh suite tes (php artisan test) untuk satu worktree di container kamalan-php.
# Pakai: scripts/test-suite.sh <worktree-path> [--filter X]
#
#   docker run --rm --init --name ktest-suite-<basename> \
#       -e APP_URL=https://kamalan.eventaries.cloud -e TEST_FILTER=X -v <wt>:/app -w /app \
#       kamalan-php:latest sh -c 'apk add --no-cache nodejs >/dev/null && php artisan test'
#
# --filter diteruskan ke dalam container lewat env TEST_FILTER (-e "TEST_FILTER=..."), bukan
# disisipkan ke string sh -c.
#
# Container suite bernama ktest-suite-<basename> (--init supaya sinyal diteruskan dan zombie
# di-reap). Kalau run macet, hapus dengan `docker rm -f ktest-suite-<basename>`; lock
# (/tmp/ktest-<basename>.lock) dipegang selama suite berjalan dan dilepas saat docker run
# selesai. Suite dan server tes tidak boleh memakai worktree yang sama bersamaan (keduanya
# memakai storage/framework/testing dan saling merusak). Sebelum menjalankan suite, skrip
# menolak kalau server tes ktest-<basename> sedang jalan: lock server dilepas begitu `up`
# selesai, jadi lock saja tidak mencegah tabrakan. Kalau lock dipegang proses lain, tunggu
# sampai 10 menit lalu gagal dengan pesan yang jelas.
#
# Container berjalan sebagai root karena `apk add nodejs` butuh root; supaya tidak ada file
# milik root di worktree, setelah suite selesai (lewat trap ... EXIT INT TERM di dalam
# container) storage/, bootstrap/cache/, public/, dan .phpunit.result.cache di-chown -hR
# balik ke user host (tanpa mengikuti symlink).
#
# .env worktree ikut ter-mount bersama /app. Supaya server tes/suite tidak pernah memakai
# kredensial asli, variabel R2_*/MAIL_* di-override kosong lewat -e (lebih kuat dari .env)
# dan MAIL_MAILER=log. Nilai .env tidak pernah dicetak oleh skrip ini.
set -euo pipefail

if [[ $# -lt 1 ]]; then
    echo "Pakai: $0 <worktree-path> [--filter X]" >&2
    exit 2
fi

WT_ARG=$1
shift

FILTER_ARGS=()
if [[ $# -gt 0 ]]; then
    if [[ "$1" != "--filter" || $# -ne 2 ]]; then
        echo "test-suite: argumen tidak dikenal: $*" >&2
        echo "Pakai: $0 <worktree-path> [--filter X]" >&2
        exit 2
    fi
    FILTER_ARGS=(--filter "$2")
fi
TEST_FILTER=${FILTER_ARGS[1]-}

if ! WT=$(cd "$WT_ARG" && pwd); then
    echo "test-suite: worktree tidak ada: $WT_ARG" >&2
    exit 1
fi
if [[ ! -f "$WT/artisan" ]]; then
    echo "test-suite: $WT bukan checkout Laravel (artisan tidak ada)" >&2
    exit 1
fi
if [[ ! -d "$WT/vendor" ]]; then
    echo "test-suite: $WT belum disiapkan; jalankan scripts/wt-setup.sh $WT" >&2
    exit 1
fi

BASE_NAME=$(basename "$WT")
# Basename dipakai di nama container dan path lock; tolak karakter aneh sebelum dipakai.
if [[ ! "$BASE_NAME" =~ ^[A-Za-z0-9._-]+$ ]]; then
    echo "test-suite: nama worktree tidak valid: '$BASE_NAME' (hanya boleh [A-Za-z0-9._-])" >&2
    exit 2
fi
NAME="ktest-suite-$BASE_NAME"
SERVER_NAME="ktest-$BASE_NAME"
LOCK="/tmp/ktest-$BASE_NAME.lock"
WAIT_SECONDS=${TEST_SUITE_LOCK_WAIT:-600}
IMAGE=kamalan-php:latest
UID_HOST=$(id -u)
GID_HOST=$(id -g)

# Server tes worktree ini tidak boleh jalan bersamaan dengan suite. Lock server dilepas
# saat `up` selesai, jadi cek nama container-nya langsung.
if [[ "$(docker inspect -f '{{.State.Status}}' "$SERVER_NAME" 2>/dev/null || true)" == "running" ]]; then
    echo "test-suite: server tes $SERVER_NAME sedang jalan untuk $WT" >&2
    echo "test-suite: matikan dulu dengan 'scripts/test-server.sh down $WT_ARG' lalu ulangi." >&2
    exit 1
fi

exec 9>"$LOCK"
if ! flock -n 9; then
    echo "test-suite: menunggu lock $LOCK (worktree $WT sedang dipakai server tes atau suite lain)..." >&2
    if ! flock -w "$WAIT_SECONDS" 9; then
        if (( WAIT_SECONDS >= 60 )); then
            echo "test-suite: $WT tetap sibuk setelah $((WAIT_SECONDS / 60)) menit (lock $LOCK)." >&2
        else
            echo "test-suite: $WT tetap sibuk setelah ${WAIT_SECONDS} detik (lock $LOCK)." >&2
        fi
        echo "test-suite: matikan server tesnya (scripts/test-server.sh down $WT_ARG) atau tunggu suite lain selesai." >&2
        exit 1
    fi
fi
# Cek lagi setelah memegang lock: server bisa saja baru saja dijalankan.
if [[ "$(docker inspect -f '{{.State.Status}}' "$SERVER_NAME" 2>/dev/null || true)" == "running" ]]; then
    echo "test-suite: server tes $SERVER_NAME sedang jalan untuk $WT" >&2
    echo "test-suite: matikan dulu dengan 'scripts/test-server.sh down $WT_ARG' lalu ulangi." >&2
    exit 1
fi

# Filter dan override kredensial dikirim lewat env, bukan disisipkan ke string sh -c.
# -e menang atas .env worktree, jadi kredensial R2/mail asli tidak ikut terpakai.
set +e
docker run --rm \
    --init \
    --name "$NAME" \
    --user 0:0 \
    -e APP_URL=https://kamalan.eventaries.cloud \
    -e "TEST_FILTER=$TEST_FILTER" \
    -e "HOST_UID=$UID_HOST" \
    -e "HOST_GID=$GID_HOST" \
    -e R2_PRIVATE_BUCKET= \
    -e R2_PRIVATE_ACCESS_KEY_ID= \
    -e R2_PRIVATE_SECRET_ACCESS_KEY= \
    -e R2_PRIVATE_ENDPOINT= \
    -e R2_ACCESS_KEY_ID= \
    -e R2_SECRET_ACCESS_KEY= \
    -e R2_BUCKET= \
    -e MAIL_PASSWORD= \
    -e MAIL_MAILER=log \
    -v "$WT:/app" \
    -w /app \
    "$IMAGE" \
    sh -c 'fix_owner() {
            # File yang dibuat root di worktree (cache view, session, log, hasil phpunit, build
            # aset Filament) -> user host, supaya tidak ada milik root di worktree.
            # -h: jangan ikuti symlink (mis. node_modules -> checkout utama).
            chown -hR "$1:$2" /app/storage /app/bootstrap/cache /app/public /app/.phpunit.result.cache 2>/dev/null || true
        }
        trap "fix_owner $HOST_UID $HOST_GID" EXIT INT TERM
        set -e
        apk add --no-cache nodejs >/dev/null
        if [ -n "${TEST_FILTER:-}" ]; then
            php artisan test --filter "$TEST_FILTER"
        else
            php artisan test
        fi'
STATUS=$?
set -e

exit "$STATUS"
