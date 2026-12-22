#!/usr/bin/env bash
# Jalankan seluruh suite tes (php artisan test) untuk satu worktree di container kamalan-php.
# Pakai: scripts/test-suite.sh <worktree-path> [--filter X]
#
#   docker run --rm -e APP_URL=https://kamalan.eventaries.cloud -v <wt>:/app -w /app \
#       kamalan-php:latest sh -c 'apk add --no-cache nodejs >/dev/null && php artisan test'
#
# Lock per worktree (/tmp/ktest-<basename>.lock) dipegang selama suite berjalan: suite dan
# server tes tidak boleh memakai worktree yang sama bersamaan (keduanya memakai
# storage/framework/testing dan saling merusak). Kalau lock dipegang proses lain, tunggu
# sampai 10 menit lalu gagal dengan pesan yang jelas.
#
# Container berjalan sebagai root karena `apk add nodejs` butuh root; supaya tidak ada file
# milik root di worktree, setelah suite selesai (lewat trap di dalam container) storage/ dan
# bootstrap/cache/ di-chown balik ke user host.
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
LOCK="/tmp/ktest-$BASE_NAME.lock"
WAIT_SECONDS=${TEST_SUITE_LOCK_WAIT:-600}
IMAGE=kamalan-php:latest
UID_HOST=$(id -u)
GID_HOST=$(id -g)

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

# Filter dikirim lewat env, bukan disisipkan ke string sh -c.
set +e
TEST_FILTER="${FILTER_ARGS[1]-}" docker run --rm \
    --user 0:0 \
    -e APP_URL=https://kamalan.eventaries.cloud \
    -e "HOST_UID=$UID_HOST" \
    -e "HOST_GID=$GID_HOST" \
    -v "$WT:/app" \
    -w /app \
    "$IMAGE" \
    sh -c 'fix_owner() {
            # File yang dibuat root di worktree (cache view, session, log, hasil phpunit, build
            # aset Filament) -> user host, supaya tidak ada milik root di worktree.
            chown -R "$1:$2" /app/storage /app/bootstrap/cache /app/public /app/.phpunit.result.cache 2>/dev/null || true
        }
        trap "fix_owner $HOST_UID $HOST_GID" EXIT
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
