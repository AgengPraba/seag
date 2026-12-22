# Panduan Uji Coba Lokal di VM Ubuntu (Tanpa FortiGate) — SIMRS Dev Windows

Panduan ini digunakan untuk menjalankan simulasi penuh **Caddy (HTTPS Lokal) + Keycloak + SEAG** pada VM Ubuntu Server kosongan di LAN RS yang terhubung ke **SIMRS Dev di Windows (`http://10.21.16.101:88/simrs-dev/`)**, tanpa menyentuh FortiGate maupun domain publik.

---

## 1. Persiapan VM Ubuntu Server Kosongan

Login SSH ke VM Ubuntu, lalu cek koneksi ke server Windows SIMRS Dev terlebih dahulu:

```bash
curl -I http://10.21.16.101:88/simrs-dev/index.php/app/auth/login
```
> Pastikan mendapat respon HTTP (`200` atau `302`). Jika timeout, periksa Windows Firewall di `10.21.16.101` untuk port `88/tcp`.

Install Docker Engine & Docker Compose plugin:

```bash
sudo apt update
sudo apt install -y ca-certificates curl gnupg git openssl

# Install Docker resmi
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker $USER
newgrp docker

docker --version
docker compose version
```

Catat IP LAN VM Ubuntu Anda (misalnya `10.21.16.200`):
```bash
hostname -I
```

---

## 2. Deploy SEAG + Keycloak + Caddy (Mode Lokal)

Salin proyek `seag` ke VM Ubuntu (via `git clone` atau `scp`), lalu jalankan:

```bash
cd seag
cp .env.local-vm.example .env
```

Generate secret acak untuk `INTERNAL_API_SERVICE_SECRET`:
```bash
openssl rand -hex 32
```

Edit `.env` (`nano .env`) dan ganti semua nilai `CHANGE_ME_*` (password DB SEAG, password DB Keycloak, password Admin Keycloak, dan `INTERNAL_API_SERVICE_SECRET`).

Jalankan Docker Compose dengan override lokal (`Caddyfile.local` yang memakai `tls internal`):
```bash
docker compose -f docker-compose.yml -f docker-compose.local.yml up -d --build
```

Generate `APP_KEY`, migrasi database, dan buat akun admin awal:
```bash
# 1. Generate APP_KEY lalu tempel ke baris APP_KEY= di .env
docker compose exec seag-app php artisan key:generate --show
nano .env

# 2. Restart seag-app agar APP_KEY termuat ke cache config
docker compose restart seag-app

# 3. Migrasi & seed administrator awal
docker compose exec seag-app php artisan migrate --force
docker compose exec seag-app php artisan db:seed --class=AdministratorSeeder --force
```

---

## 3. Ekspor Sertifikat Local CA Caddy (`root.crt`)

Caddy otomatis membuat Local CA sendiri untuk domain `.rsud.local`. Ekspor sertifikat root-nya dari container Caddy:

```bash
docker compose cp caddy:/data/caddy/pki/authorities/local/root.crt ./caddy-local-root.crt
```

File `caddy-local-root.crt` ini akan dipasang di:
1. **Laptop penguji** (agar browser tidak memunculkan peringatan SSL).
2. **Server Windows `10.21.16.101`** (agar PHP cURL di CI3 bisa memverifikasi HTTPS Keycloak secara aman tanpa mematikan `CURLOPT_SSL_VERIFYPEER`).

---

## 4. Konfigurasi Laptop Penguji

### A. Tambahkan ke file `hosts`
- **Linux/macOS**: `sudo nano /etc/hosts`
- **Windows**: buka Notepad sebagai Administrator -> `C:\Windows\System32\drivers\etc\hosts`

Tambahkan baris berikut (ganti `<IP_VM_UBUNTU>` dengan IP LAN VM Ubuntu):
```text
<IP_VM_UBUNTU>  seag-dev.rsud.local sso-dev.rsud.local simrs-dev.rsud.local
```

### B. Trust `caddy-local-root.crt` di Browser/OS (Opsional tapi disarankan)
- **Windows**: klik dua kali `caddy-local-root.crt` -> *Install Certificate* -> *Local Machine* -> *Place all certificates in the following store* -> **Trusted Root Certification Authorities**.
- **Linux (Ubuntu/Fedora)**: salin ke trust store OS atau import di Chrome/Firefox Settings -> *Authorities*.

---

## 5. Konfigurasi di Server Windows (`10.21.16.101`)

1. **Edit `C:\Windows\System32\drivers\etc\hosts`** (sebagai Administrator), tambahkan:
   ```text
   <IP_VM_UBUNTU>  sso-dev.rsud.local
   ```
2. **Salin `caddy-local-root.crt`** ke folder misalnya `C:\certs\caddy-local-root.crt`.
   - File ini nantinya dipakai di konfigurasi PHP cURL / OIDC client CI3 (`CURLOPT_CAINFO` atau `curl.cainfo` di `php.ini`).
3. **Uji konektivitas dari PowerShell/CMD Windows `10.21.16.101` ke VM Ubuntu**:
   ```powershell
   # Uji Internal API SEAG (port 8080 LAN-only)
   curl.exe -s -X POST http://<IP_VM_UBUNTU>:8080/internal/v1/access/verify `
     -H "Content-Type: application/json" `
     -H "X-Gateway-Service-Secret: <INTERNAL_API_SERVICE_SECRET>" `
     -d "{\"issuer\":\"https://sso-dev.rsud.local/realms/rsud-dev\",\"subject\":\"test\"}"
   ```
   Jika terhubung dengan benar, responnya adalah JSON `{"allowed":false,"status":"not_mapped",...}` (HTTP 200).

---

## 6. Verifikasi Layanan di Browser Laptop

Buka 3 URL berikut dari browser laptop Anda:
1. **Portal SEAG**: `https://seag-dev.rsud.local`
   - Login default: `admin@rsud-tidar.local` / `AdminRSUDTidar2026!` (segera ganti password).
2. **Keycloak Admin**: `https://sso-dev.rsud.local`
   - Login dengan `KC_ADMIN_USER` & `KC_ADMIN_PASSWORD` dari `.env`.
   - Buat Realm `rsud-dev` dan Client `simrs-dev` dengan Redirect URI:
     `https://simrs-dev.rsud.local/simrs-dev/index.php/app/auth/oidc_callback` *(sesuaikan dengan controller CI3 nanti)*.
3. **SIMRS Dev via Caddy**: `https://simrs-dev.rsud.local/simrs-dev/index.php/app/auth/login`
   - Pastikan halaman login SIMRS Dev tampil lewat HTTPS.
   - **Catatan**: jika setelah login/klik link URL berpindah balik ke `http://10.21.16.101:88/simrs-dev/...`, berarti `$config['base_url']` di CI3 masih statis dan perlu kita buat dinamis mengikuti `HTTP_HOST` & `X-Forwarded-Proto`.

---

## 7. Transisi ke Produksi (Saat Sudah Siap ke FortiGate)

Saat uji coba lokal berhasil dan siap dipublikasikan lewat FortiGate:
- Cukup ganti nilai domain di `.env` ke domain publik resmi RS.
- Jalankan tanpa file override lokal: `docker compose up -d` (otomatis memakai `docker/caddy/Caddyfile` dengan Let's Encrypt HTTPS).

