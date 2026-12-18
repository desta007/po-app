#!/usr/bin/env bash
# Deploy zero-downtime backend po-app (Laravel API): releases/<waktu> + symlink current (deploy/README.md §7).
# Frontend TIDAK dibangun di sini — masih di Vercel.
#
#   bash deploy.sh             → deploy BRANCH terbaru dari REPO_URL
#   bash deploy.sh rollback    → kembali ke rilis sebelumnya (migrasi DB TIDAK di-rollback)
#
# Konfigurasi lewat env atau file $APP_DIR/deploy.env, contoh:
#   REPO_URL=https://github.com/desta007/po-app.git
#   BRANCH=main
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/po-app}"
[ -f "$APP_DIR/deploy.env" ] && source "$APP_DIR/deploy.env"

BRANCH="${BRANCH:-main}"
KEEP_RELEASES="${KEEP_RELEASES:-5}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.3-fpm}"

RELEASES="$APP_DIR/releases"
SHARED="$APP_DIR/shared"
CURRENT="$APP_DIR/current"

log() { printf '\n\033[1;34m▶ %s\033[0m\n' "$*"; }

activate() {
  ln -sfn "$1" "$APP_DIR/current.tmp"
  mv -Tf "$APP_DIR/current.tmp" "$CURRENT"
  # Reload halus: reset OPcache yang masih memegang path rilis lama. App lain di server tidak putus.
  sudo systemctl reload "$PHP_FPM_SERVICE"
  php "$CURRENT/backend/artisan" queue:restart
}

if [ "${1:-}" = "rollback" ]; then
  active="$(basename "$(readlink -f "$CURRENT")")"
  previous="$(ls -1 "$RELEASES" | sort | grep -B1 -Fx "$active" | head -n1)"
  if [ -z "$previous" ] || [ "$previous" = "$active" ]; then
    echo "Tidak ada rilis sebelum $active." >&2
    exit 1
  fi
  log "Rollback $active → $previous"
  activate "$RELEASES/$previous"
  echo "Selesai. Rilis bermasalah tetap ada di $RELEASES/$active (hapus manual bila perlu)."
  exit 0
fi

: "${REPO_URL:?Isi REPO_URL (env atau $APP_DIR/deploy.env)}"
[ -f "$SHARED/.env" ] || { echo "Belum ada $SHARED/.env — lihat deploy/README.md §5." >&2; exit 1; }

RELEASE="$RELEASES/$(date +%Y%m%d%H%M%S)"

log "Siapkan folder shared"
mkdir -p "$SHARED/storage"/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,logs}

# Repo berisi frontend/ & mobile/ juga — cukup ambil backend/ dan deploy/ (hemat disk & waktu).
log "Clone $BRANCH → $RELEASE (backend + deploy saja)"
git clone --quiet --depth 1 --filter=blob:none --sparse --branch "$BRANCH" "$REPO_URL" "$RELEASE"
git -C "$RELEASE" sparse-checkout set backend deploy

log "Backend: composer install"
cd "$RELEASE/backend"
rm -rf storage
ln -s "$SHARED/storage" storage
ln -s "$SHARED/.env" .env
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress

log "Backend: migrate + cache"
php artisan migrate --force
php artisan optimize   # config, route, event, view cache

log "Aktifkan rilis"
activate "$RELEASE"

log "Hapus rilis lama (simpan $KEEP_RELEASES terakhir)"
ls -1 "$RELEASES" | sort | head -n -"$KEEP_RELEASES" | sed "s:^:$RELEASES/:" | xargs -r rm -rf

log "Health check"
if curl -fsS -o /dev/null "$(grep -E '^APP_URL=' "$SHARED/.env" | cut -d= -f2- | tr -d '"')/up"; then
  echo "OK — $(basename "$RELEASE") live."
else
  echo "PERINGATAN: /up gagal. Cek shared/storage/logs, lalu 'bash deploy.sh rollback' bila perlu." >&2
  exit 1
fi
