# Deploy backend po-app ke VPS — Runbook

Backend Laravel + PostgreSQL + queue worker pindah dari Railway ke VPS IDCloudHost, **native (tanpa Docker)**, dengan pola yang sama seperti unihunting-app: folder `releases/` + symlink `current`, pool PHP-FPM sendiri, database sendiri, worker via Supervisor, scheduler & backup via cron.

| | Nilai |
|---|---|
| VPS | `103.183.75.244` — Ubuntu 22.04, 2 vCPU, RAM 2 GB, user `samnpaakuntansi` (sudo tanpa password) |
| Domain API | `po-api.dc-tech.web.id` (DNS di Hostinger, zona `dc-tech.web.id`) |
| Repo | `https://github.com/desta007/po-app.git` (publik, branch `main`) |
| Folder app | `/var/www/po-app` |
| Frontend | **tetap di Vercel** (`VITE_API_URL` → domain API baru) |
| WhatsApp | **tetap di VPS lama** `103.63.25.61` → `https://waha.dc-tech.web.id` (lihat `docker-compose.waha.yml`) |

### VPS ini dipakai bersama app lain

| Sudah ada di server | Dipakai oleh |
|---|---|
| Nginx host (`samnpa.com`, `akuntansi.samnpa.com`) + Certbot | app akuntansi (laravel-simak) |
| PHP 8.3 FPM, pool `www` (`php8.3-fpm.sock`) | app akuntansi |
| MySQL 8 (127.0.0.1:3306) | app akuntansi |
| UFW: 22, 80, 443 | — |

Prinsip agar app akuntansi **tidak terganggu**:

- Tidak menjalankan `apt upgrade`, tidak menghapus/mengubah site Nginx lain.
- po-app punya **pool PHP-FPM sendiri** (`php8.3-fpm-po-app.sock`), **database PostgreSQL & user sendiri** (`po_app`), program Supervisor `po-app-worker`, site Nginx `po-api`, folder backup `/var/backups/po-app`.
- Selalu `sudo php-fpm8.3 -t` sebelum reload PHP-FPM dan `sudo nginx -t` sebelum reload Nginx — config rusak ikut menjatuhkan app akuntansi.

| File repo | Tujuan di server |
|---|---|
| [`env.production.example`](env.production.example) | `/var/www/po-app/shared/.env` |
| [`nginx/po-api.conf`](nginx/po-api.conf) | `/etc/nginx/sites-available/po-api` |
| [`php/po-app-fpm-pool.conf`](php/po-app-fpm-pool.conf) | `/etc/php/8.3/fpm/pool.d/po-app.conf` |
| [`supervisor/po-app-worker.conf`](supervisor/po-app-worker.conf) | `/etc/supervisor/conf.d/` |
| [`deploy.sh`](deploy.sh) | dijalankan dari rilis aktif (`current/deploy/deploy.sh`) |
| [`backup.sh`](backup.sh) | cron harian |

```
/var/www/po-app/
├── deploy.env              # REPO_URL, BRANCH, (RCLONE_REMOTE)
├── current -> releases/20261218093000
├── releases/               # 5 rilis terakhir (rollback); hanya backend/ + deploy/ (sparse checkout)
└── shared/
    ├── .env
    └── storage/            # log, cache view, file upload (logo & foto produk)
```

---

## 1. Persiapan server (sekali)

Sudah dikerjakan 2026-12-18:

```bash
# Swap 2 GB + swappiness 10
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
echo 'vm.swappiness=10' | sudo tee /etc/sysctl.d/99-swappiness.conf && sudo sysctl -p /etc/sysctl.d/99-swappiness.conf

# Ekstensi PHP + Supervisor + ACL (config lama dipertahankan).
# Catatan: ini ikut menaikkan PHP 8.3.23 → 8.3.37 untuk seluruh server (PPA hanya punya versi terbaru).
sudo apt-get install -y -o Dpkg::Options::=--force-confold php8.3-pgsql php8.3-bcmath supervisor acl

# PostgreSQL 18 dari repo resmi — SAMA dengan versi Railway (18.7), agar pg_dump/pg_restore cocok.
# (Bawaan Ubuntu 22.04 = 14, sudah EOL.)
sudo install -d /usr/share/postgresql-common/pgdg
sudo curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc
echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt jammy-pgdg main" | sudo tee /etc/apt/sources.list.d/pgdg.list
sudo apt-get update && sudo apt-get install -y postgresql-18
```

## 2. DNS

Di Hostinger, zona `dc-tech.web.id`: **A `po-api` → `103.183.75.244`** (TTL 300). Pastikan tidak ada `AAAA`.
Cek: `dig +short po-api.dc-tech.web.id` hanya menjawab `103.183.75.244`.

## 3. PHP-FPM pool

```bash
sudo cp deploy/php/po-app-fpm-pool.conf /etc/php/8.3/fpm/pool.d/po-app.conf
sudo php-fpm8.3 -t                   # harus "test is successful" — kalau gagal JANGAN reload
sudo systemctl reload php8.3-fpm     # reload halus, app akuntansi tetap jalan
ls -l /run/php/                      # muncul php8.3-fpm-po-app.sock
```

## 4. Database & folder

```bash
DB_PASS="$(openssl rand -base64 24 | tr -d '/+=')"
sudo -u postgres psql -c "CREATE USER po_app WITH PASSWORD '$DB_PASS';"
sudo -u postgres psql -c "CREATE DATABASE po_app OWNER po_app;"

sudo mkdir -p /var/www/po-app/{releases,shared/storage}
sudo chown -R samnpaakuntansi:samnpaakuntansi /var/www/po-app
mkdir -p /var/www/po-app/shared/storage/{app/public,app/private,framework/cache/data,framework/sessions,framework/views,logs}
# PHP-FPM (www-data) & worker/cron (samnpaakuntansi) sama-sama boleh menulis storage, termasuk file baru
sudo setfacl -R -m u:www-data:rwX,u:samnpaakuntansi:rwX /var/www/po-app/shared/storage
sudo setfacl -R -d -m u:www-data:rwX,u:samnpaakuntansi:rwX /var/www/po-app/shared/storage

sudo mkdir -p /var/backups/po-app && sudo chown samnpaakuntansi: /var/backups/po-app && chmod 700 /var/backups/po-app
```

## 5. `.env` & `deploy.env`

```bash
nano /var/www/po-app/shared/.env          # isi = deploy/env.production.example, ganti semua GANTI_*
chmod 640 /var/www/po-app/shared/.env && sudo chgrp www-data /var/www/po-app/shared/.env

cat > /var/www/po-app/deploy.env <<'EOF'
REPO_URL=https://github.com/desta007/po-app.git
BRANCH=main
# RCLONE_REMOTE=gdrive:backup/po-app
EOF
```

| Variabel | Catatan |
|---|---|
| `APP_KEY` | **Salin dari Railway**, jangan generate baru. |
| `FRONTEND_URL` | URL Vercel, **tanpa garis miring di akhir** (garis miring = login gagal karena CORS). |
| `WAHA_API_KEY` | Sama dengan yang dipakai Railway sekarang. |
| `DB_PASSWORD` | Dari langkah 4. |
| `SANCTUM_STATEFUL_DOMAINS`, `SESSION_SAME_SITE` | Sama dengan Railway (`po-app-six.vercel.app`, `none`). |
| `FILESYSTEM_DISK` | `local` (sama dengan Railway) — jangan `public`. |

Setiap mengubah `.env` setelah live: `cd /var/www/po-app/current/backend && php artisan config:cache && php artisan queue:restart && sudo systemctl reload php8.3-fpm`.

## 6. Nginx + SSL

```bash
sudo certbot certonly --nginx -d po-api.dc-tech.web.id     # DNS (§2) harus sudah mengarah
sudo cp deploy/nginx/po-api.conf /etc/nginx/sites-available/po-api
sudo ln -sf /etc/nginx/sites-available/po-api /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo certbot renew --dry-run
```

## 7. Deploy

Pertama kali:

```bash
cd ~ && git clone --depth 1 https://github.com/desta007/po-app.git po-app-bootstrap
bash po-app-bootstrap/deploy/deploy.sh && rm -rf po-app-bootstrap
```

Rilis berikutnya (setelah push ke `main`) & rollback:

```bash
bash /var/www/po-app/current/deploy/deploy.sh
bash /var/www/po-app/current/deploy/deploy.sh rollback     # kode saja; migrasi DB tidak dibatalkan
```

`deploy.sh`: clone (sparse: `backend/` + `deploy/`) → symlink `.env` & `storage` ke `shared/` → `composer install --no-dev` → `migrate --force` → `optimize` → pindah symlink `current` → reload PHP-FPM → `queue:restart` → hapus rilis lama → cek `GET /up`.

## 8. Worker & cron

```bash
sudo cp /var/www/po-app/current/deploy/supervisor/po-app-worker.conf /etc/supervisor/conf.d/
sudo supervisorctl reread && sudo supervisorctl update po-app-worker
sudo supervisorctl status                     # po-app-worker_00 → RUNNING

# Jam server UTC (jangan diubah). Scheduler tiap menit (reminder 07:00/09:00 WIB & cek WAHA tiap 5 menit),
# backup 02:30 WIB = 19:30 UTC. Menambah baris tanpa menghapus cron yang ada:
( crontab -l 2>/dev/null
  echo '# po-app — scheduler & backup harian 02:30 WIB (19:30 UTC)'
  echo '* * * * * cd /var/www/po-app/current/backend && php artisan schedule:run >> /dev/null 2>&1'
  echo '30 19 * * * bash /var/www/po-app/current/deploy/backup.sh >> /var/www/po-app/shared/storage/logs/backup.log 2>&1'
) | crontab -
```

## 9. Cutover dari Railway

Railway: project **`po-app`** (service `po-app` + `Postgres`, volume upload di `/app/storage/app/public`) dan project **`divine-learning`** (service `po-app` = **queue worker**).

> Selama masa uji, **worker & cron scheduler di VPS belum dinyalakan** — kalau sudah, VPS ikut mengirim WhatsApp/reminder dari salinan data → pelanggan dapat pesan dobel. Keduanya (§8) baru dipasang saat cutover, setelah Railway dimatikan.

1. **Sebelumnya:** stack VPS sudah jalan & teruji dengan salinan data (`https://po-api.dc-tech.web.id/up` → 200).
2. Railway: `php artisan down` di service po-app **dan matikan worker** di project `divine-learning` (agar tidak ada data/WA baru di DB lama).
3. Dump DB Railway (URL **publik** = variabel `DATABASE_PUBLIC_URL` service Postgres) dari VPS lalu restore:
   ```bash
   pg_dump "$(cat ~/.railway_db_url)" -Fc --no-owner --no-privileges -f ~/railway-final.dump
   PGPASSWORD="$DB_PASS" pg_restore -h 127.0.0.1 -U po_app -d po_app --clean --if-exists --no-owner --no-privileges ~/railway-final.dump
   cd /var/www/po-app/current/backend && php artisan migrate --force && php artisan cache:clear
   ```
4. **File upload** (logo & foto produk, ±31 MB) dari volume Railway → `shared/storage/app/public/`. Path di DB relatif (`/storage/...`), file fisiknya harus ikut. Lewat `railway ssh` (key SSH harus didaftarkan dulu: `railway ssh keys add`):
   ```bash
   # di laptop — config SSH Railway: railway ssh config -s po-app --alias rw-poapp
   ssh rw-poapp "tar czf - -C /app/storage/app/public logos products" > uploads.tgz
   scp uploads.tgz samnpaakuntansi@103.183.75.244:/tmp/
   # di VPS
   tar xzf /tmp/uploads.tgz -C /var/www/po-app/shared/storage/app/public
   sudo setfacl -R -m u:www-data:rwX,u:samnpaakuntansi:rwX /var/www/po-app/shared/storage/app/public
   ```
5. Pasang worker & cron (§8).
5. Vercel → Settings → Environment Variables: `VITE_API_URL=https://po-api.dc-tech.web.id` → **Redeploy**.
6. Midtrans dashboard → Payment Notification URL → domain API baru.
7. Smoke test (§10). Railway **jangan dihapus** dulu — biarkan mati (down) 1–2 minggu sebagai cadangan, sampai aplikasi mobile versi baru (URL API baru) sudah dipakai pengguna.

## 10. Checklist setelah deploy

- [ ] `curl -I https://po-api.dc-tech.web.id/up` → `200`; `http://` redirect ke `https://`.
- [ ] Login di frontend Vercel berhasil (tidak ada error CORS di console).
- [ ] Gambar produk & logo tampil (`/storage/...`), upload foto baru berhasil.
- [ ] Buat PO → notifikasi WhatsApp terkirim (`tail -f shared/storage/logs/worker.log`).
- [ ] Katalog publik + checkout + pembayaran Midtrans (notifikasi status masuk).
- [ ] Ekspor PDF & Excel berhasil.
- [ ] `sudo supervisorctl status` → `po-app-worker` RUNNING; backup pertama ada di `/var/backups/po-app`.
- [ ] **`https://akuntansi.samnpa.com` dan `https://samnpa.com` tetap normal.**

## 11. Log & sumber daya

| Apa | Di mana |
|---|---|
| Error Laravel | `shared/storage/logs/laravel-YYYY-MM-DD.log` (14 hari) |
| Error PHP-FPM pool | `shared/storage/logs/php-fpm.log` |
| Queue worker | `shared/storage/logs/worker.log` |
| Backup | `shared/storage/logs/backup.log` |
| Nginx | `/var/log/nginx/po-api.{access,error}.log` |

RAM dipakai bersama app akuntansi (MySQL ±400 MB): pantau `free -h` dan `ps -eo user,rss,cmd --sort=-rss | head`. Bila sering swap berat, turunkan `pm.max_children` atau naikkan paket VPS.

## 12. Backup & restore

`backup.sh` membuat `db-<waktu>.dump` (pg_dump custom, hanya DB `po_app`) dan `storage-<waktu>.tar.gz` di `/var/backups/po-app`, simpan 14 hari. **Salin ke luar server** dengan rclone (`RCLONE_REMOTE` di `deploy.env`) — backup di VPS yang sama ikut hilang bila VPS rusak.

```bash
sudo supervisorctl stop po-app-worker:*
PGPASSWORD='<DB_PASSWORD>' pg_restore -h 127.0.0.1 -U po_app -d po_app --clean --if-exists --no-owner db-YYYYMMDD-HHMM.dump
tar -xzf storage-YYYYMMDD-HHMM.tar.gz -C /var/www/po-app/shared/storage/app
cd /var/www/po-app/current/backend && php artisan cache:clear && sudo supervisorctl start po-app-worker:*
```

## 13. Troubleshooting

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Login gagal, error CORS | `FRONTEND_URL` beda dengan domain Vercel / ada garis miring di akhir / config belum di-cache ulang | Perbaiki `.env`, jalankan perintah di §5 |
| WhatsApp tidak terkirim | Worker mati, atau session WAHA di VPS lama `FAILED` | `sudo supervisorctl status`, `worker.log`; cek `https://waha.dc-tech.web.id/dashboard` |
| Reminder tidak jalan | Cron scheduler belum dipasang | `crontab -l` (§8) |
| `502 Bad Gateway` | Socket pool belum ada | `ls /run/php/`, `sudo php-fpm8.3 -t`, cek `php-fpm.log` |
| `413 Request Entity Too Large` | Upload > 12 MB | Batas `client_max_body_size` & `post_max_size` |
| `500` + "Permission denied" | `www-data` tidak bisa menulis `storage` | Ulangi `setfacl` (§4) |
| Gambar upload `404` | File belum dimigrasi / alias `/storage/` salah | `ls shared/storage/app/public` |
