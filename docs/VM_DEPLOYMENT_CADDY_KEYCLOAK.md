# Panduan Deployment VM — SEAG + Caddy + Keycloak (Tanpa Cloudflare)

Dokumen ini menjelaskan cara memasang **SIMRS External Access Gateway (SEAG)**, **Keycloak**, **PostgreSQL**, dan **Caddy** (Reverse Proxy + Automatic HTTPS gratis via Let's Encrypt) pada 1 VM di DMZ agar **SIMRS Dev (CodeIgniter 3)** di jaringan lokal RS dapat diakses secara aman dari luar jaringan RS.

---

## 1. Arsitektur Jaringan

```text
                        INTERNET (Dokter / Pegawai)
                                    |
                            HTTPS (443) / HTTP (80)
                                    v
                     FORTIGATE FIREWALL (VIP 80 & 443)
                                    |
                                    v
              +-------------------------------------------+
              |            VM DMZ (Docker Compose)        |
              |                                           |
              |   Caddy (80, 443 publik; 8080 LAN-only)   |
              |     ├── seag-dev.*     -> seag-app:9000   |
              |     │                     └── seag-db     |
              |     ├── sso-dev.*      -> keycloak:8080   |
              |     │                     └── keycloak-db |
              |     └── simrs-dev.*    -> SIMRS Dev LAN   |
              +-------------------------------------------+
                                    |
                         FortiGate DMZ <-> LAN
                                    v
              +-------------------------------------------+
              |       Server SIMRS Dev CI3 (LAN RS)       |
              |  - OIDC Client langsung ke Keycloak       |
              |  - Verifikasi eligibility ke VM:8080      |
              |  - Akses DB SIMRS hanya lokal di LAN      |
              +-------------------------------------------+
```

### Catatan Keamanan Penting (Tanpa Cloudflare Tunnel)
Karena Caddy melayani publik secara langsung di balik FortiGate:
1. **Hanya port `80/tcp` dan `443/tcp`** yang boleh di-forward (VIP) dari Internet ke VM DMZ.
2. **Jangan pernah** membuka port `8080` (Internal API), `5432` (PostgreSQL), atau `22` (SSH) ke Internet.
3. Di `docker/caddy/Caddyfile`, path `/internal/*` pada domain publik `SEAG_PUBLIC_DOMAIN` otomatis diblokir (`403 Forbidden`). SIMRS Dev memanggil Internal API lewat port LAN-only `:8080`.
4. Database `seag-db` dan `keycloak-db` tidak mempublikasikan port ke host VM sama sekali.

---

## 2. Persiapan DNS & Firewall FortiGate

### A. DNS Publik (A-Record)
Arahkan 3 subdomain berikut ke **IP Publik FortiGate** (yang akan di-VIP ke VM DMZ):
- `simrs-dev.domain-rs.go.id` -> `<IP_PUBLIK_FORTIGATE>`
- `sso-dev.domain-rs.go.id` -> `<IP_PUBLIK_FORTIGATE>`
- `seag-dev.domain-rs.go.id` -> `<IP_PUBLIK_FORTIGATE>`

> Pastikan ketiga subdomain sudah resolve ke IP publik sebelum menyalakan Caddy agar penerbitan sertifikat SSL Let's Encrypt otomatis berhasil.

### B. Aturan Firewall FortiGate (Koordinasi Tim Jaringan)

| Arah Trafik | Sumber | Tujuan | Port | Aksi | Keterangan |
|---|---|---|---|---|---|
| Internet -> DMZ | `all` | VIP VM DMZ | `80/tcp`, `443/tcp` | Allow | HTTP (ACME/redirect) & HTTPS ke Caddy |
| DMZ -> LAN | IP VM DMZ | IP Server SIMRS Dev | `80/tcp` (atau `443/tcp`) | Allow | Caddy reverse proxy ke web SIMRS Dev |
| LAN -> DMZ | IP Server SIMRS Dev | IP VM DMZ | `8080/tcp` | Allow | CI3 memanggil `POST /internal/v1/access/verify` |
| LAN -> DMZ/Internet | IP Server SIMRS Dev | `sso-dev.*` (`443/tcp`) | `443/tcp` | Allow | CI3 menukar OIDC authorization code & ambil JWKS |
| DMZ -> LAN | IP VM DMZ | Server DB SIMRS | `5432/tcp` | **DENY** | Database SIMRS tetap terisolasi di LAN |
| Internet -> DMZ | `all` | IP VM DMZ | `8080`, `5432`, `22` | **DENY** | Jangan ekspos port internal ke publik |

---

## 3. Instalasi di Server VM

### Langkah 1: Pastikan Docker & Docker Compose Terpasang
```bash
docker --version
docker compose version
```

### Langkah 2: Salin Repository & Siapkan `.env`
```bash
git clone <URL_REPO_SEAG> seag
cd seag
cp .env.vm.example .env
```

Generate secret acak yang kuat untuk `INTERNAL_API_SERVICE_SECRET` dan password database:
```bash
openssl rand -hex 32
```

Edit `.env` dan sesuaikan nilai berikut:
- `ACME_EMAIL`
- `SEAG_PUBLIC_DOMAIN`, `KEYCLOAK_PUBLIC_DOMAIN`, `SIMRS_PUBLIC_DOMAIN`
- `SIMRS_UPSTREAM_URL` (contoh: `http://10.21.16.101:80`)
- `APP_URL=https://<SEAG_PUBLIC_DOMAIN>`
- `SEAG_DB_PASSWORD` dan `DB_PASSWORD` (harus sama)
- `KC_DB_PASSWORD` dan `KC_ADMIN_PASSWORD`
- `KEYCLOAK_BASE_URL=https://<KEYCLOAK_PUBLIC_DOMAIN>`
- `INTERNAL_API_SERVICE_SECRET` (tempel hasil `openssl rand -hex 32`)
- `INTERNAL_API_ALLOWED_IPS` (masukkan IP LAN server SIMRS Dev + subnet Docker, misal `10.21.16.101,172.16.0.0/12`)

### Langkah 3: Build & Jalankan Stack
```bash
docker compose up -d --build
```

### Langkah 4: Generate `APP_KEY`, Migrasi Database, & Seed Admin Awal
```bash
# Generate APP_KEY (tambahkan hasilnya ke .env pada baris APP_KEY=)
docker compose exec seag-app php artisan key:generate --show

# Setelah APP_KEY diisi di .env, restart seag-app agar cache config terbaca
docker compose restart seag-app

# Jalankan migrasi PostgreSQL SEAG
docker compose exec seag-app php artisan migrate --force

# Buat akun administrator awal (segera ganti password setelah login pertama!)
docker compose exec seag-app php artisan db:seed --class=AdministratorSeeder --force
```

### Langkah 5: Pantau Log Caddy & Keycloak
```bash
docker compose logs -f caddy keycloak
```
Pastikan Caddy berhasil memperoleh sertifikat TLS Let's Encrypt untuk ketiga domain tanpa error ACME.

---

## 4. Konfigurasi Awal Keycloak

1. Buka `https://<KEYCLOAK_PUBLIC_DOMAIN>` dan login menggunakan `KC_ADMIN_USER` & `KC_ADMIN_PASSWORD`.
2. **Buat Realm baru**: klik dropdown realm (pojok kiri atas) -> **Create Realm** -> nama: `rsud-dev` (sesuaikan dengan `KEYCLOAK_REALM` di `.env`).
3. **Buat OIDC Client untuk SIMRS Dev CI3**:
   - Menu **Clients** -> **Create client**:
     - Client type: `OpenID Connect`
     - Client ID: `simrs-dev`
   - **Capability config**:
     - Client authentication: **ON** (Confidential client)
     - Standard flow: **ON** (Authorization Code Flow)
     - Direct access grants: **OFF**
     - Implicit flow: **OFF**
   - **Login settings**:
     - Valid redirect URIs: `https://<SIMRS_PUBLIC_DOMAIN>/auth/oidc_callback` *(sesuaikan dengan path callback CI3)*
     - Web origins: `https://<SIMRS_PUBLIC_DOMAIN>`
   - Tab **Advanced** -> **Proof Key for Code Exchange Code Challenge Method**: pilih **`S256`**.
   - Tab **Credentials**: salin **Client Secret** (akan dipasang di konfigurasi `.env`/config CI3, **jangan** di-commit ke Git).
4. **Aktifkan MFA (OTP/TOTP)**:
   - Menu **Authentication** -> **Required Actions** -> aktifkan **Configure OTP** (centang *Enabled* dan *Default Action* agar user baru wajib mendaftarkan Google Authenticator/FreeOTP saat login pertama).
5. **Buat Test User Pegawai**:
   - Menu **Users** -> **Add user** -> isi username, email, nama -> set password di tab **Credentials**.
   - Salin **User ID (UUID)** dari URL/detail user tersebut — nilai inilah yang menjadi klaim **`sub`** di OIDC.
   - Nilai **`iss`** adalah `https://<KEYCLOAK_PUBLIC_DOMAIN>/realms/rsud-dev`.

---

## 5. Uji Verifikasi Sebelum Integrasi CI3

1. **Uji Portal SEAG**:
   - Buka `https://<SEAG_PUBLIC_DOMAIN>` -> login sebagai Super Admin -> **segera ubah password default** pada menu **Administrator**.
   - Buat 1 Permintaan Akses di menu **Permintaan Akses**, klik **Setujui**.
   - Buat 1 Mapping di menu **SIMRS Mapping** menggunakan `Issuer` (`https://<KEYCLOAK_PUBLIC_DOMAIN>/realms/rsud-dev`), `Subject` (UUID user Keycloak), dan `SIMRS User ID` uji coba.
2. **Pastikan `/internal/*` Diblokir dari Internet**:
   ```bash
   curl -i -X POST https://<SEAG_PUBLIC_DOMAIN>/internal/v1/access/verify
   # Harus menghasilkan HTTP 403 Forbidden
   ```
3. **Uji Internal API dari Server SIMRS Dev (via LAN port 8080)**:
   ```bash
   curl -s -X POST http://<IP_LAN_VM_DMZ>:8080/internal/v1/access/verify \
     -H "Content-Type: application/json" \
     -H "X-Gateway-Service-Secret: <INTERNAL_API_SERVICE_SECRET>" \
     -d '{"issuer":"https://<KEYCLOAK_PUBLIC_DOMAIN>/realms/rsud-dev","subject":"<UUID_USER_KEYCLOAK>"}'
   ```
   Respon yang diharapkan:
   ```json
   {
     "allowed": true,
     "status": "approved",
     "simrs_user_id": "1024",
     "expires_at": null
   }
   ```
4. **Uji Reverse Proxy SIMRS Dev**:
   - Buka `https://<SIMRS_PUBLIC_DOMAIN>` dari luar jaringan RS dan pastikan halaman SIMRS Dev dapat dimuat melalui HTTPS Caddy.

---

## 6. Langkah Berikutnya: Integrasi OIDC di SIMRS Dev (CI3)

Setelah semua verifikasi di atas berjalan hijau, tahap selanjutnya adalah menambahkan OIDC Client (`Authorization Code + PKCE S256`) di aplikasi SIMRS Dev CI3 yang memanggil `http://<IP_LAN_VM_DMZ>:8080/internal/v1/access/verify` sebelum membangun native session CI3.

