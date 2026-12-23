# Panduan Integrasi OIDC Client + SEAG untuk SIMRS Dev (CodeIgniter 3 / PHP 7.4)

Panduan ini menyiapkan **SIMRS Dev CI3** (Windows `10.21.16.101:88`) agar bertindak sebagai **OIDC Client langsung ke Keycloak** dan memverifikasi kelayakan akses eksternal ke **Laravel SEAG** sebelum membuat **native session SIMRS**.

- Akses dari **LAN internal (`10.21.16.101:88`)** tetap memakai form login bawaan SIMRS seperti biasa (tidak ada perubahan perilaku).
- Akses dari **domain eksternal (`simrs-dev.rsud.local` / domain publik)** otomatis memakai **SSO Keycloak (Password + OTP MFA)** + verifikasi **SEAG**.

---

## 1. Prasyarat di Folder `simrs` (Fedora Lerd PHP 7.4)

### A. Install library JWT resmi via Composer (di dalam container Lerd)
Buka terminal di folder `/home/agengpraba/codes/RSUD-Tidar/simrs`:
```bash
lerd composer require firebase/php-jwt:^6.10
```
Pastikan di `application/config/config.php` autoload Composer aktif dan `base_url` membaca `X-Forwarded-Host` & `X-Forwarded-Proto`:
```php
$config['composer_autoload'] = FCPATH . 'vendor/autoload.php';

$forwardedHost = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? '';
$host = $forwardedHost !== '' ? trim(explode(',', $forwardedHost)[0]) : ($_SERVER['HTTP_HOST'] ?? 'simrs.test');
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

$config['base_url'] = ($isHttps ? 'https' : 'http') . '://' . $host . '/';
```

### B. Salin Sertifikat Local CA Caddy & Pastikan `.env` VM Sesuai
1. Salin `caddy-local-root.crt` dari VM Ubuntu ke dalam folder proyek `simrs` agar otomatis terbaca di dalam container `lerd-php74-fpm`:
   ```bash
   mkdir -p /home/agengpraba/codes/RSUD-Tidar/simrs/application/config/certs
   scp seag@192.168.122.89:~/seag/caddy-local-root.crt \
     /home/agengpraba/codes/RSUD-Tidar/simrs/application/config/certs/caddy-local-root.crt
   ```
   *(Tambahkan `application/config/certs/` ke `.gitignore` proyek `simrs`. Di produksi nanti saat memakai Let's Encrypt, kosongkan `ca_bundle_path` menjadi `''`.)*
2. Di `.env` VM Ubuntu, pastikan `INTERNAL_API_ALLOWED_IPS=192.168.122.1,172.16.0.0/12` lalu recreate `seag-app`.
3. Di Keycloak (`https://sso-dev.rsud.local` -> Client `simrs-dev` -> Settings), pastikan **Valid redirect URIs** memuat:
   `https://simrs-dev.rsud.local/index.php/app/auth/oidc_callback`

---

## 2. File Baru #1: `application/config/oidc.php`

Buat file baru `application/config/oidc.php` di `simrs`.
> **PENTING**: Jangan commit nilai `client_secret` dan `seag_service_secret` ke Git!

```php
<?php
defined('BASEPATH') or exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Konfigurasi OIDC (Keycloak) & SEAG Internal API
|--------------------------------------------------------------------------
*/
$config['oidc'] = [
    // Daftar host eksternal yang wajib login via Keycloak + SEAG
    // Akses langsung ke simrs.test tetap memakai login internal biasa.
    'external_hosts' => [
        'simrs-dev.rsud.local',
        // Tambahkan domain publik produksi nanti, misal: 'simrs.rsudtidar.go.id'
    ],

    // Konfigurasi Keycloak Realm & Client
    'issuer'        => 'https://sso-dev.rsud.local/realms/rsud-dev',
    'client_id'     => 'simrs-dev',
    'client_secret' => getenv('OIDC_CLIENT_SECRET') ?: 'ISI_CLIENT_SECRET_DARI_KEYCLOAK',
    'redirect_uri'  => 'https://simrs-dev.rsud.local/index.php/app/auth/oidc_callback',
    'scopes'        => 'openid profile email',

    // Sertifikat Root CA lokal Caddy (kosongkan '' di produksi Let's Encrypt)
    'ca_bundle_path' => APPPATH . 'config/certs/caddy-local-root.crt',

    // Resolve lokal untuk container PHP agar mengenali domain Keycloak di VM
    // (Kosongkan [] di produksi saat memakai DNS publik)
    'curl_resolve' => [
        'sso-dev.rsud.local:443:192.168.122.89',
    ],

    // Endpoint Internal API Laravel SEAG (port 8080 LAN-only di VM Ubuntu)
    'seag_verify_url'     => 'http://192.168.122.89:8080/internal/v1/access/verify',
    'seag_service_id'     => 'simrs-dev-ci3',
    'seag_service_secret' => getenv('SEAG_INTERNAL_SECRET') ?: 'ISI_INTERNAL_API_SERVICE_SECRET_DARI_ENV_VM',

    // Timeout request HTTP (detik)
    'http_timeout' => 10,
];
```

---

## 3. File Baru #2: `application/libraries/Oidc_client.php`

Buat file `application/libraries/Oidc_client.php` yang menangani:
- Pembuatan URL authorize dengan **PKCE S256**, `state`, dan `nonce`.
- Penukaran authorization code ke token endpoint Keycloak.
- Verifikasi tanda tangan kriptografi & seluruh klaim ID Token (`iss`, `aud`, `azp`, `exp`, `iat`, `nonce`, `sub`) memakai `firebase/php-jwt`.
- Verifikasi kelayakan akses eksternal ke **SEAG Internal API** secara **fail-closed**.

```php
<?php
defined('BASEPATH') or exit('No direct script access allowed');

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

class Oidc_client
{
    /** @var CI_Controller */
    private $ci;

    /** @var array */
    private $cfg;

    public function __construct()
    {
        $this->ci =& get_instance();
        $this->ci->config->load('oidc', TRUE);
        $this->cfg = $this->ci->config->item('oidc', 'oidc');
    }

    /**
     * Cek apakah request saat ini datang melalui host eksternal (Caddy).
     * Memeriksa X-Forwarded-Host terlebih dahulu karena Caddy mengirim Host upstream (simrs.test).
     */
    public function is_external_request(): bool
    {
        $forwardedHost = (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? '');
        $rawHost = $forwardedHost !== ''
            ? trim(explode(',', $forwardedHost)[0])
            : (string) ($_SERVER['HTTP_HOST'] ?? '');

        $host = strtolower($rawHost);
        $hostOnly = explode(':', $host)[0];
        $externalHosts = array_map('strtolower', $this->cfg['external_hosts'] ?? []);

        return in_array($hostOnly, $externalHosts, true) || in_array($host, $externalHosts, true);
    }

    /**
     * Buat URL redirect login Keycloak dengan state, nonce, dan PKCE S256.
     */
    public function build_authorization_url(): string
    {
        $state        = bin2hex(random_bytes(16));
        $nonce        = bin2hex(random_bytes(16));
        $codeVerifier = $this->base64url_encode(random_bytes(32));
        $codeChallenge = $this->base64url_encode(hash('sha256', $codeVerifier, true));

        $this->ci->session->set_userdata([
            'oidc_state'         => $state,
            'oidc_nonce'         => $nonce,
            'oidc_code_verifier' => $codeVerifier,
        ]);

        $issuer = rtrim($this->cfg['issuer'], '/');
        $params = [
            'client_id'             => $this->cfg['client_id'],
            'redirect_uri'          => $this->cfg['redirect_uri'],
            'response_type'         => 'code',
            'scope'                 => $this->cfg['scopes'] ?? 'openid profile email',
            'state'                 => $state,
            'nonce'                 => $nonce,
            'code_challenge'        => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        return $issuer . '/protocol/openid-connect/auth?' . http_build_query($params);
    }

    /**
     * Proses callback OIDC: validasi state, tukar code, verifikasi ID Token, lalu cek SEAG.
     *
     * @return array ['allowed' => bool, 'simrs_user_id' => ?string, 'error' => ?string]
     */
    public function handle_callback(string $code, string $state): array
    {
        $expectedState = (string) $this->ci->session->userdata('oidc_state');
        $expectedNonce = (string) $this->ci->session->userdata('oidc_nonce');
        $codeVerifier  = (string) $this->ci->session->userdata('oidc_code_verifier');

        // Hapus nilai sekali pakai dari session (anti-replay)
        $this->ci->session->unset_userdata(['oidc_state', 'oidc_nonce', 'oidc_code_verifier']);

        if ($expectedState === '' || !hash_equals($expectedState, $state)) {
            return $this->deny('Sesi autentikasi OIDC tidak valid (state mismatch). Silakan coba login kembali.');
        }

        if ($code === '' || $codeVerifier === '') {
            return $this->deny('Parameter callback OIDC tidak lengkap.');
        }

        // 1. Tukar Authorization Code dengan Token di Keycloak
        $issuer = rtrim($this->cfg['issuer'], '/');
        $tokenResp = $this->http_post_form(
            $issuer . '/protocol/openid-connect/token',
            [
                'grant_type'    => 'authorization_code',
                'client_id'     => $this->cfg['client_id'],
                'client_secret' => $this->cfg['client_secret'],
                'code'          => $code,
                'redirect_uri'  => $this->cfg['redirect_uri'],
                'code_verifier' => $codeVerifier,
            ]
        );

        if (!$tokenResp['ok'] || empty($tokenResp['json']['id_token'])) {
            log_message('error', 'OIDC token exchange failed: HTTP ' . $tokenResp['status']);
            return $this->deny('Gagal memverifikasi otorisasi ke Keycloak.');
        }

        // 2. Ambil JWKS Keycloak & Verifikasi Signature + Klaim ID Token
        $jwksResp = $this->http_get_json($issuer . '/protocol/openid-connect/certs');
        if (!$jwksResp['ok'] || empty($jwksResp['json']['keys'])) {
            log_message('error', 'OIDC JWKS fetch failed: HTTP ' . $jwksResp['status']);
            return $this->deny('Gagal memuat kunci verifikasi Keycloak.');
        }

        try {
            JWT::$leeway = 30;
            $keys = JWK::parseKeySet($jwksResp['json']);
            $claims = (array) JWT::decode($tokenResp['json']['id_token'], $keys);
        } catch (\Throwable $e) {
            log_message('error', 'OIDC ID Token verification failed: ' . $e->getMessage());
            return $this->deny('Token identitas Keycloak tidak valid atau kedaluwarsa.');
        }

        // Validasi klaim wajib: iss, aud, azp, nonce, sub
        $tokenIss = rtrim((string) ($claims['iss'] ?? ''), '/');
        if (!hash_equals($issuer, $tokenIss)) {
            return $this->deny('Issuer token tidak sesuai.');
        }

        $aud = $claims['aud'] ?? null;
        $audList = is_array($aud) ? $aud : [$aud];
        if (!in_array($this->cfg['client_id'], $audList, true)) {
            return $this->deny('Audience token tidak sesuai.');
        }

        if (isset($claims['azp']) && !hash_equals($this->cfg['client_id'], (string) $claims['azp'])) {
            return $this->deny('Authorized party (azp) token tidak sesuai.');
        }

        $tokenNonce = (string) ($claims['nonce'] ?? '');
        if ($expectedNonce === '' || !hash_equals($expectedNonce, $tokenNonce)) {
            return $this->deny('Nonce token tidak cocok.');
        }

        $subject = trim((string) ($claims['sub'] ?? ''));
        if ($subject === '') {
            return $this->deny('Identitas subject OIDC kosong.');
        }

        // 3. Verifikasi Kelayakan Akses Eksternal ke SEAG Internal API (Fail-Closed)
        return $this->verify_with_seag($issuer, $subject);
    }

    /**
     * Panggil POST /internal/v1/access/verify di SEAG.
     */
    private function verify_with_seag(string $issuer, string $subject): array
    {
        $resp = $this->http_post_json(
            $this->cfg['seag_verify_url'],
            [
                'issuer'  => $issuer,
                'subject' => $subject,
            ],
            [
                'X-Gateway-Service-ID: ' . ($this->cfg['seag_service_id'] ?? 'simrs-dev-ci3'),
                'X-Gateway-Service-Secret: ' . ($this->cfg['seag_service_secret'] ?? ''),
            ]
        );

        if (!$resp['ok'] || !is_array($resp['json'])) {
            log_message('error', 'SEAG eligibility check failed: HTTP ' . $resp['status'] . ' ' . $resp['error']);
            return $this->deny('Layanan verifikasi akses eksternal (SEAG) tidak dapat dihubungi. Akses ditolak.');
        }

        $body = $resp['json'];
        if (($body['allowed'] ?? false) !== true || empty($body['simrs_user_id'])) {
            $status = (string) ($body['status'] ?? 'denied');
            return $this->deny('Akses eksternal Anda belum disetujui, telah kedaluwarsa, atau dicabut oleh Administrator (status: ' . $status . ').');
        }

        return [
            'allowed'       => true,
            'simrs_user_id' => (string) $body['simrs_user_id'],
            'error'         => null,
        ];
    }

    private function deny(string $message): array
    {
        return [
            'allowed'       => false,
            'simrs_user_id' => null,
            'error'         => $message,
        ];
    }

    private function base64url_encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function apply_curl_tls($ch, string $url): void
    {
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, (int) ($this->cfg['http_timeout'] ?? 10));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

        $curlResolve = $this->cfg['curl_resolve'] ?? [];
        if (is_array($curlResolve) && !empty($curlResolve)) {
            curl_setopt($ch, CURLOPT_RESOLVE, $curlResolve);
        }

        if (stripos($url, 'https://') === 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

            $caPath = (string) ($this->cfg['ca_bundle_path'] ?? '');
            if ($caPath !== '' && file_exists($caPath)) {
                curl_setopt($ch, CURLOPT_CAINFO, $caPath);
            }
        }
    }

    private function http_get_json(string $url): array
    {
        $ch = curl_init($url);
        $this->apply_curl_tls($ch, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return [
            'ok'     => ($err === '' && $status >= 200 && $status < 300),
            'status' => $status,
            'error'  => $err,
            'json'   => is_string($raw) ? json_decode($raw, true) : null,
        ];
    }

    private function http_post_form(string $url, array $fields): array
    {
        $ch = curl_init($url);
        $this->apply_curl_tls($ch, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return [
            'ok'     => ($err === '' && $status >= 200 && $status < 300),
            'status' => $status,
            'error'  => $err,
            'json'   => is_string($raw) ? json_decode($raw, true) : null,
        ];
    }

    private function http_post_json(string $url, array $payload, array $extraHeaders = []): array
    {
        $ch = curl_init($url);
        $this->apply_curl_tls($ch, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge([
            'Content-Type: application/json',
            'Accept: application/json',
        ], $extraHeaders));

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return [
            'ok'     => ($err === '' && $status >= 200 && $status < 300),
            'status' => $status,
            'error'  => $err,
            'json'   => is_string($raw) ? json_decode($raw, true) : null,
        ];
    }
}
```

---

## 4. Tambahkan Method `login_by_oidc_user_id()` di `M_app.php`

Tambahkan method baru ini di dalam class `M_app` (tanpa mengubah method `login()` lama). Struktur `$sess_data`-nya **100% identik** dengan `M_app::login()`, namun memverifikasi `active_st = 1` dan `deleted_st = 0` berdasarkan `simrs_user_id` yang terverifikasi dari SEAG:

```php
  public function login_by_oidc_user_id($simrs_user_id)
  {
    $user = $this->db
      ->where('user_id', (string) $simrs_user_id)
      ->where('deleted_st', 0)
      ->get('app_user')
      ->row_array();

    if ($user == null) {
      return -2; // Akun SIMRS tidak ditemukan
    }

    if ((int) $user['active_st'] !== 1) {
      return -1; // Akun SIMRS tidak aktif
    }

    $role = $this->db->where('role_id', $user['role_id'])->get('app_role')->row_array();
    $pegawai = $this->db->where('pegawai_id', $user['pegawai_id'])->get('mst_pegawai')->row_array();
    $jabatan = $this->db->select('jabatan_id')->where('pegawai_id', $user['pegawai_id'])->get('peg_jabatan')->row_array();
    $profesi = $this->db
      ->select('profesi_id, profesi_nm')
      ->where('profesi_id', @$pegawai['profesi_id'])
      ->get('mst_profesi')->row_array();
    $sub_profesi = $this->db
      ->select('subprofesi_id, subprofesi_nm')
      ->where('subprofesi_id', @$pegawai['subprofesi_id'])
      ->get('mst_sub_profesi')->row_array();

    $lokasi = $this->db->select('lokasi_id')
      ->where('pegawai_id', $user['pegawai_id'])
      ->where('utama_st', 1)
      ->get('peg_lokasi')->row_array();

    // Regenerasi session ID untuk mencegah session fixation
    $this->session->sess_regenerate(TRUE);

    $sess_data = array(
      'login_st'              => 1,
      'force_change_password' => 0,
      'login_at'              => date('Y-m-d H:i:s'),
      'user_id'               => $user['user_id'],
      'user_name'             => $user['user_name'],
      'user_realname'         => $user['user_realname'],
      'user_photo'            => $user['user_photo'],
      'role_id'               => $user['role_id'],
      'role_nm'               => @$role['role_nm'],
      'pegawai_id'            => $user['pegawai_id'],
      'pegawai_nm'            => @$pegawai['pegawai_nm'],
      'jabatan'               => $jabatan,
      'profesi_id'            => @$pegawai['profesi_id'],
      'profesi_nm'            => @$profesi['profesi_nm'],
      'subprofesi_id'         => @$pegawai['subprofesi_id'],
      'subprofesi_nm'         => @$sub_profesi['subprofesi_nm'],
      'nik'                   => @$pegawai['nik'],
      'inacbg_coder_st'       => @$pegawai['inacbg_coder_st'],
      'nip'                   => @$pegawai['nip'],
      'pegawai_photo'         => @$pegawai['photo'],
      'lokasi'                => $lokasi,
      'dokter_st'             => (int) @$pegawai['dokter_st'],
      'sex_id'                => @$pegawai['sex_id'],
      'sip_no'                => @$pegawai['sip_no'],
      'sip_tgl'               => @$pegawai['sip_tgl'],
      'sip_exp'               => @$pegawai['sip_exp'],
      'auth_source'           => 'oidc_keycloak',
    );

    $this->session->set_userdata($sess_data);

    $this->db->where('user_id', $user['user_id'])->update('app_user', array(
      'login_st' => $sess_data['login_st'],
      'login_at' => $sess_data['login_at'],
    ));

    return 1;
  }
```

---

## 5. Tambahkan `oidc_login()` & `oidc_callback()` di `Auth.php`

1. Di `Auth::login()` (ketika diakses lewat host eksternal `simrs-dev.rsud.local` dan tidak ada error sebelumnya, otomatis arahkan ke Keycloak):

```php
  function login()
  {
    $this->load->library('oidc_client');

    // Jika diakses dari host eksternal (Caddy), wajib lewat SSO Keycloak
    // (Kecuali sedang menampilkan pesan penolakan agar tidak redirect loop)
    if ($this->oidc_client->is_external_request() && !$this->session->flashdata('flash_error')) {
      redirect(site_url('app/auth/oidc_login'));
      return;
    }

    $data['identitas'] = $this->m_app->identitas_get();
    $this->load->view('auth/login', $data);
  }
```

2. Di `Auth::login_action()` (blokir form login biasa jika diakses dari host eksternal, sehingga tidak bisa bypass Keycloak):

```php
  function login_action()
  {
    $this->load->library('oidc_client');
    if ($this->oidc_client->is_external_request()) {
      $this->session->set_flashdata('flash_error', 'Akses eksternal wajib login melalui SSO Keycloak.');
      redirect(site_url('app/auth/oidc_login'));
      return;
    }

    // ... kode login_action lama tetap sama ...
  }
```

3. Tambahkan 2 method baru di dalam class `Auth`:

```php
  public function oidc_login()
  {
    $this->load->library('oidc_client');
    $authUrl = $this->oidc_client->build_authorization_url();
    redirect($authUrl);
  }

  public function oidc_callback()
  {
    $this->load->library('oidc_client');

    $error = (string) $this->input->get('error');
    if ($error !== '') {
      $this->session->set_flashdata('flash_error', 'Autentikasi Keycloak dibatalkan atau gagal (' . html_escape($error) . ').');
      redirect(site_url('app/auth/login'));
      return;
    }

    $code  = (string) $this->input->get('code');
    $state = (string) $this->input->get('state');

    $result = $this->oidc_client->handle_callback($code, $state);
    if (!$result['allowed']) {
      $this->session->set_flashdata('flash_error', $result['error']);
      redirect(site_url('app/auth/login'));
      return;
    }

    $res = $this->m_app->login_by_oidc_user_id($result['simrs_user_id']);
    if ($res === 1) {
      redirect(site_url() . '/app/dashboard?n=' . md5('A00'));
      return;
    }

    if ($res === -1) {
      $this->session->set_flashdata('flash_error', 'Akun SIMRS Anda sedang tidak aktif.');
    } else {
      $this->session->set_flashdata('flash_error', 'Akun SIMRS yang dipetakan tidak ditemukan.');
    }
    redirect(site_url('app/auth/login'));
  }
```

---

## 6. Skenario Pengujian End-to-End

1. **Tes LAN Internal (Harus tetap normal)**:
   - Buka `http://10.21.16.101:88/simrs-dev/index.php/app/auth/login` -> tetap tampil form login biasa + CAPTCHA.
2. **Tes Akses Eksternal — User Approved**:
   - Buka `https://simrs-dev.rsud.local/simrs-dev/index.php/app/auth/login`.
   - Otomatis redirect ke `https://sso-dev.rsud.local` -> login `dokter.uji` + scan QR OTP -> otomatis masuk ke dashboard SIMRS (`app/dashboard`) dengan sesi & role asli SIMRS.
   - Cek di `https://seag-dev.rsud.local` menu **Audit Log** -> muncul event `access.eligibility_granted`.
3. **Tes Akses Eksternal — User Revoked**:
   - Di SEAG, klik **Cabut Akses** pada user uji -> logout SIMRS -> coba login lagi -> otomatis ditolak dengan status `revoked` dan tercatat `access.eligibility_denied` di Audit Log SEAG.

