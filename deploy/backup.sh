#!/usr/bin/env bash
# Backup harian po-app: dump PostgreSQL + file upload (storage/app/public & private).
# Cron (user samnpaakuntansi, jam server UTC → 02:30 WIB):
#   30 19 * * * bash /var/www/po-app/current/deploy/backup.sh >> /var/www/po-app/shared/storage/logs/backup.log 2>&1
#
# RCLONE_REMOTE diisi di deploy.env → backup juga disalin ke luar server (mis. "gdrive:backup/po-app").
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/po-app}"
[ -f "$APP_DIR/deploy.env" ] && source "$APP_DIR/deploy.env"

BACKUP_DIR="${BACKUP_DIR:-/var/backups/po-app}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
RCLONE_REMOTE="${RCLONE_REMOTE:-}"

env_get() { grep -E "^$1=" "$APP_DIR/shared/.env" | tail -n1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

STAMP="$(date +%Y%m%d-%H%M)"
mkdir -p "$BACKUP_DIR"

PGPASSWORD="$(env_get DB_PASSWORD)" pg_dump \
  -h "$(env_get DB_HOST)" -p "$(env_get DB_PORT)" -U "$(env_get DB_USERNAME)" \
  --format=custom --no-owner "$(env_get DB_DATABASE)" > "$BACKUP_DIR/db-$STAMP.dump"

# public = logo & foto produk; private = backup .sql dari menu super admin.
mkdir -p "$APP_DIR/shared/storage/app/private"
tar -czf "$BACKUP_DIR/storage-$STAMP.tar.gz" -C "$APP_DIR/shared/storage/app" public private

find "$BACKUP_DIR" -type f -mtime +"$RETENTION_DAYS" -delete

if [ -n "$RCLONE_REMOTE" ]; then
  rclone copy "$BACKUP_DIR" "$RCLONE_REMOTE" --max-age 25h
  rclone delete "$RCLONE_REMOTE" --min-age "${RETENTION_DAYS}d"
fi

echo "$(date -Is) backup OK: db-$STAMP.dump, storage-$STAMP.tar.gz"
