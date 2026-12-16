# Deployment Guide — Acceptra Production

Stack: **Docker Compose · Nginx · PHP 8.4 · PostgreSQL 16 · Redis 7 · Cloudflare (Full Strict)**

---

## Prasyarat

| Kebutuhan | Keterangan |
|---|---|
| VPS Ubuntu 26.04 LTS | Min. 2 vCPU / 4 GB RAM / 40 GB SSD |
| Domain | Dikelola di Cloudflare |
| Cloudflare R2 | Bucket sudah dibuat, API token tersedia |
| Resend | Domain sudah terverifikasi, API key tersedia |
| GitHub access | Personal Access Token (PAT) untuk clone repo private |

---

## A. Setup VPS (sekali saja)

### A1. Login & Update OS
```bash
ssh -i ~/.ssh/acceptra.pem superadmin@<IP-VPS>
sudo apt update && sudo apt upgrade -y
```

### A2. Firewall
```bash
sudo ufw allow OpenSSH
sudo ufw allow 80
sudo ufw allow 443
sudo ufw enable
```

### A3. Install Docker
```bash
curl -fsSL https://get.docker.com -o get-docker.sh
sudo sh get-docker.sh
sudo usermod -aG docker $USER
```

Logout dan login ulang SSH agar grup Docker aktif.

```bash
docker --version
docker compose version
```

---

## B. Setup Cloudflare (sekali saja)

### B1. SSL Mode
Dashboard Cloudflare → domain `acceptra.id` → **SSL/TLS → Overview → Full (strict)**

### B2. Origin Certificate
**SSL/TLS → Origin Server → Create Certificate**
- Validity: 15 tahun
- Hostnames: `acceptra.id`, `*.acceptra.id`
- Simpan dua file output:
  - `acceptra.id.pem` (Certificate)
  - `acceptra.id.key` (Private Key)

### B3. DNS Record
**DNS → Records → Add record**
```
Type : A
Name : acceptra.id
IPv4 : <IP-VPS>
Proxy: ON (orange cloud)
```

---

## C. Deploy Aplikasi

### C1. Clone Repository
```bash
sudo mkdir -p /var/www/acceptra
sudo chown $USER:$USER /var/www/acceptra
git clone https://github.com/ferdyalwondho/acceptra-web.git /var/www/acceptra
cd /var/www/acceptra
git checkout main
```

> Repo private → Git akan minta **username** dan **Personal Access Token** (bukan password).
> Buat PAT di: GitHub → Settings → Developer settings → Personal access tokens → Fine-grained → repo:read

### C2. Pasang SSL Certificate
```bash
mkdir -p /var/www/acceptra/docker/nginx/certs
nano /var/www/acceptra/docker/nginx/certs/acceptra.id.pem   # paste isi Certificate
nano /var/www/acceptra/docker/nginx/certs/acceptra.id.key   # paste isi Private Key
chmod 600 /var/www/acceptra/docker/nginx/certs/acceptra.id.key
```

### C3. Buat File `.env`
```bash
cp /var/www/acceptra/.env.example /var/www/acceptra/.env
nano /var/www/acceptra/.env
```

Isi nilai berikut (sesuaikan dengan credential production):

```env
APP_NAME=Acceptra
APP_ENV=production
APP_KEY=                          # dikosongkan dulu, diisi oleh artisan key:generate
APP_DEBUG=false
APP_TIMEZONE=Asia/Jakarta
APP_URL=https://acceptra.id

APP_LOCALE=id
APP_FALLBACK_LOCALE=en

# Docker production toggles
NGINX_CONF=prod.conf
PHP_INI=prod.ini
DB_HOST_BIND=127.0.0.1
REDIS_HOST_BIND=127.0.0.1

LOG_CHANNEL=stack
LOG_LEVEL=error

DB_CONNECTION=pgsql
DB_HOST=pgsql
DB_PORT=5432
DB_DATABASE=acceptra
DB_USERNAME=acceptra
DB_PASSWORD=<password_kuat>

SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_DOMAIN=acceptra.id
SESSION_SECURE_COOKIE=true

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=s3
QUEUE_CONNECTION=redis
CACHE_STORE=redis
CACHE_PREFIX=acceptra_

REDIS_CLIENT=predis
REDIS_HOST=redis
REDIS_PASSWORD=null
REDIS_PORT=6379

MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=smtp.resend.com
MAIL_PORT=465
MAIL_USERNAME=resend
MAIL_PASSWORD=<resend_api_key>
MAIL_FROM_ADDRESS="noreply@acceptra.id"
MAIL_FROM_NAME="${APP_NAME}"

AWS_ACCESS_KEY_ID=<r2_access_key_id>
AWS_SECRET_ACCESS_KEY=<r2_secret_access_key>
AWS_DEFAULT_REGION=auto
AWS_BUCKET=<nama_bucket_r2>
AWS_USE_PATH_STYLE_ENDPOINT=true
AWS_ENDPOINT=https://<account_id>.r2.cloudflarestorage.com

VITE_APP_NAME="${APP_NAME}"
```

### C4. Jalankan Container
```bash
cd /var/www/acceptra
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

> Build pertama memakan waktu ~5–10 menit (compile PHP extensions).

Pantau progress:
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml logs app -f
```

### C5. Install Dependencies & Build Aset
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app composer install --no-dev --optimize-autoloader

docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app npm ci --legacy-peer-deps

docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app npm run build
```

> `--legacy-peer-deps` diperlukan karena vite@8 belum didukung penuh oleh laravel-vite-plugin.

### C6. Setup Laravel
```bash
# Generate APP_KEY (jalankan SATU KALI saja)
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan key:generate

# Verifikasi key tersimpan benar (harus muncul SATU baris base64:...)
grep APP_KEY /var/www/acceptra/.env

# Migrate database
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force

# Symlink storage
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan storage:link

# Optimize untuk production
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan config:cache
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan route:cache
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan view:cache
```

### C7. Seed Data Awal (opsional, hanya untuk fresh install)
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan db:seed
```

---

## D. Verifikasi

```bash
# Semua container harus "Up"
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps

# Test langsung bypass Cloudflare (harus 302 → /login)
curl -H "Host: acceptra.id" https://localhost/login -k -I
```

Buka `https://acceptra.id` di browser → harus muncul halaman login.

---

## E. Update / Redeploy

Setiap ada perubahan code dari `main`:

```bash
cd /var/www/acceptra

# Pull perubahan terbaru
git pull origin main

# Rebuild container jika ada perubahan Dockerfile
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build

# Update dependencies jika ada perubahan composer.json / package.json
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app composer install --no-dev --optimize-autoloader
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app npm ci --legacy-peer-deps && npm run build

# Jalankan migrasi baru (jika ada)
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force

# Refresh cache
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan optimize
```

---

## F. Troubleshooting

### 500 Internal Server Error
```bash
# Lihat error terbaru
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app tail -50 storage/logs/laravel.log

# Test app langsung bypass Cloudflare
curl -H "Host: acceptra.id" https://localhost -k -I
```

### APP_KEY kosong / dobel setelah key:generate
Cek isi `.env`:
```bash
grep APP_KEY /var/www/acceptra/.env
```
Jika ada dua nilai, perbaiki manual:
```bash
sed -i 's|APP_KEY=.*|APP_KEY=base64:<nilai_key>|' /var/www/acceptra/.env
docker compose -f docker-compose.yml -f docker-compose.prod.yml down
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan config:cache
```

> **Catatan penting:** Setelah mengubah `.env`, container **harus di-restart** (`down` + `up`) agar nilai baru terbaca — `config:cache` saja tidak cukup karena Docker meng-inject env saat container start.

### Cloudflare masih tampilkan error lama
Purge cache: Cloudflare Dashboard → **Caching → Purge Everything**

### Build npm gagal (ERESOLVE)
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app npm ci --legacy-peer-deps
```

### Container tidak mau start
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml logs <nama_service>
# Contoh: logs pgsql, logs nginx, logs app
```

---

## G. Catatan Keamanan

- File `.env` dan `docker/nginx/certs/` **tidak boleh** masuk ke git (sudah di-gitignore).
- PostgreSQL & Redis di-bind ke `127.0.0.1` (tidak terekspos ke internet), meskipun Docker mem-bypass UFW.
- `APP_DEBUG=false` wajib di production — jangan pernah diubah ke `true` di server production.
- Rotasi `APP_KEY` akan membuat semua session aktif invalid — lakukan hanya saat benar-benar diperlukan.
- Cloudflare Origin Certificate berlaku 15 tahun — tidak perlu diperbarui dalam waktu dekat.

---

## H. Backup Otomatis Database ke Google Drive (sekali setup per server)

Backup harian otomatis (DB + `.env`, terenkripsi) ke Google Drive via `rclone` + cron. Dipasang pertama kali setelah insiden ransomware di provider hosting staging (Biznet Gio, Des 2026) — tujuannya supaya kalau provider down lagi, ada salinan offsite yang siap dipakai migrasi ke server baru.

> **Scope backup cuma DB + `.env`.** Dokumen upload (PDF/signature) ada di Cloudflare R2 (`FILESYSTEM_DISK=s3`) — provider terpisah, tidak perlu dibackup ulang di sini. Container (`app`/`nginx`/`redis`/`queue`/`scheduler`) juga tidak perlu dibackup — stateless, dibuat ulang dari `Dockerfile`/`docker-compose.yml` yang sudah ada di git.

### H1. Install rclone di VPS
```bash
sudo apt-get install -y rclone
```

### H2. Setup koneksi Google Drive (butuh browser — jalankan dari komputer lokal, BUKAN dari VPS)
VPS tidak punya browser, jadi proses otorisasi OAuth dilakukan di komputer lokal dulu, baru hasil konfigurasinya disalin ke VPS.

Di komputer lokal:
```bash
brew install rclone   # macOS. Linux: curl https://rclone.org/install.sh | sudo bash
rclone config create gdrive_acceptra drive scope=drive.file
```
Browser lokal akan terbuka otomatis → login & klik **Allow** dengan akun Google yang mau dipakai menyimpan backup. `scope=drive.file` dipakai supaya rclone cuma bisa akses file yang ia buat sendiri (bukan seluruh Drive akun tsb) — membatasi dampak kalau token ini bocor.

Buat folder tujuan di Drive (sekali saja):
```bash
rclone mkdir gdrive_acceptra:"Acceptra Backups"
```

Salin config (berisi refresh token) ke VPS:
```bash
ssh -i ~/.ssh/acceptra.pem superadmin@<IP-VPS> "mkdir -p ~/.config/rclone && chmod 700 ~/.config/rclone"
scp -i ~/.ssh/acceptra.pem ~/.config/rclone/rclone.conf superadmin@<IP-VPS>:~/.config/rclone/rclone.conf
ssh -i ~/.ssh/acceptra.pem superadmin@<IP-VPS> "chmod 600 ~/.config/rclone/rclone.conf"
```

### H3. Buat passphrase enkripsi khusus untuk backup otomatis
```bash
openssl rand -base64 32 | ssh -i ~/.ssh/acceptra.pem superadmin@<IP-VPS> "cat > ~/.backup_passphrase && chmod 600 ~/.backup_passphrase"
```
**Simpan passphrase ini di password manager sebelum lanjut.** GPG symmetric encryption tidak bisa di-recover — kalau passphrase ini hilang, semua backup yang sudah terenkripsi dengannya tidak bisa dibuka lagi selamanya.

### H4. Pasang script backup di VPS
Taruh di `~/scripts/backup_to_drive.sh` — **sengaja di `/home/superadmin/`, bukan di `/var/www/acceptra`**, supaya tidak pernah ikut tersentuh `git pull`/`checkout`/deploy apa pun ke depannya.

```bash
mkdir -p ~/scripts ~/backups
cat > ~/scripts/backup_to_drive.sh << 'SCRIPT_EOF'
#!/bin/bash
set -uo pipefail

BACKUP_DIR=/home/superadmin/backups
PASS_FILE=/home/superadmin/.backup_passphrase
LOG=/home/superadmin/backup.log
RETENTION_DAYS=30
REMOTE='gdrive_acceptra:Acceptra Backups'

mkdir -p "$BACKUP_DIR"
TS=$(date +%Y%m%d_%H%M%S)
DUMP="$BACKUP_DIR/backup_acceptra_${TS}.sql.gz"
ENVCOPY="$BACKUP_DIR/env_backup_${TS}"
BUNDLE="$BACKUP_DIR/acceptra_staging_backup_${TS}.tar.gz"
ENC="$BUNDLE.gpg"

log() { echo "[$(date '+%F %T')] $1" >> "$LOG"; }

fail() {
  log "ERROR: $1"
  rm -f "$DUMP" "$ENVCOPY" "$BUNDLE"
  exit 1
}

docker exec acceptra_pgsql pg_dump -U acceptra -d acceptra 2>>"$LOG" | gzip > "$DUMP" || fail "pg_dump failed"
cp /var/www/acceptra/.env "$ENVCOPY" || fail "env copy failed"

gzip -t "$DUMP" || fail "dump gzip integrity check failed"
zcat "$DUMP" | tail -5 | grep -q "PostgreSQL database dump complete" || fail "dump missing completion marker"

tar czf "$BUNDLE" -C "$BACKUP_DIR" "$(basename "$DUMP")" "$(basename "$ENVCOPY")" || fail "tar bundling failed"

[ -f "$PASS_FILE" ] || fail "passphrase file missing at $PASS_FILE"
cat "$PASS_FILE" | gpg --batch --yes --passphrase-fd 0 -c --cipher-algo AES256 "$BUNDLE" || fail "gpg encryption failed"

rm -f "$DUMP" "$ENVCOPY" "$BUNDLE"

if rclone copy "$ENC" "$REMOTE" 2>>"$LOG"; then
  log "OK: uploaded $(basename "$ENC") ($(du -h "$ENC" | cut -f1))"
else
  log "WARNING: rclone upload failed, keeping local encrypted copy at $ENC"
fi

find "$BACKUP_DIR" -name 'acceptra_staging_backup_*.tar.gz.gpg' -mtime +$RETENTION_DAYS -delete
rclone delete --min-age "${RETENTION_DAYS}d" "$REMOTE" 2>>"$LOG"
SCRIPT_EOF
chmod 700 ~/scripts/backup_to_drive.sh
```

> Nama container postgres (`acceptra_pgsql`) dan path `.env` di script di atas mengasumsikan nama default `docker-compose.yml`. Sesuaikan kalau container name di server Anda beda.

### H5. Pasang cron (jalan tengah malam, waktu lokal server)
```bash
timedatectl   # pastikan timezone server, mis. Asia/Jakarta
(crontab -l 2>/dev/null; echo '0 0 * * * /home/superadmin/scripts/backup_to_drive.sh') | crontab -
crontab -l    # verifikasi
```

### H6. Test manual sebelum percaya ke cron
```bash
bash ~/scripts/backup_to_drive.sh
cat ~/backup.log                                    # harus ada baris "OK: uploaded ..."
rclone lsf "gdrive_acceptra:Acceptra Backups"       # file harus muncul
```
Test juga bisa dibuka lagi (decrypt) sebelum benar-benar mengandalkannya:
```bash
cat ~/.backup_passphrase | gpg --batch --yes --passphrase-fd 0 -d ~/backups/<nama_file>.tar.gz.gpg | tar tz
```

### H7. Kalau migrasi ke server baru
Config rclone (`~/.config/rclone/rclone.conf`) dan file passphrase **tidak ikut pindah otomatis** — ulangi H1–H6 di server baru. Kalau mau pakai Drive remote yang sama (folder "Acceptra Backups" yang sudah ada), cukup salin ulang `rclone.conf` dari server lama / dari komputer lokal yang dipakai waktu setup H2, tidak perlu otorisasi OAuth browser lagi.
