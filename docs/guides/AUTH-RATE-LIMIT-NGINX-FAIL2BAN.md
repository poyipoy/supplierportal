# Pembatasan login di web server (Nginx dan fail2ban)

Portal sudah membatasi percobaan login di dalam aplikasi. Panduan ini menambah lapisan opsional
di web server, supaya banjir permintaan berhenti sebelum menyentuh PHP dan database.

**Panduan ini hanya untuk server yang Anda kelola sendiri dan memakai Nginx.** Produksi saat ini
berjalan di cPanel (Apache/LiteSpeed) tanpa akses root, jadi contoh di bawah tidak bisa dipasang di
sana. Perlindungan aplikasi tetap aktif tanpa lapisan ini. Pembatasan tambahan di cPanel harus
diminta ke penyedia hosting.

## Yang sudah dibatasi aplikasi

| Yang dihitung | Batas bawaan | Pengaturan |
|---|---|---|
| Gagal login, satu email dari satu IP | 5 per menit | `config/auth_security.php` |
| Gagal login, satu email dari semua IP | 5 per 15 menit | `config/auth_security.php` |
| Gagal login, satu IP | 30 per 5 menit | `config/auth_security.php` |
| Gagal login, satu jaringan (/24 atau /64) | 50 per 5 menit | `config/auth_security.php` |
| Email berbeda yang gagal dari satu IP | 15 per 5 menit | `AUTH_DISTINCT_EMAIL_BLOCK_THRESHOLD` (`0` = mati) |
| Kode 2FA | 5 per 10 menit per akun, 20 per 5 menit per IP | `config/auth_security.php` |
| Sambungkan Kembali | 30 per menit | `routes/web.php` |

Bila satu email terkunci karena gagal dari banyak IP, pemiliknya tetap bisa login dari browser yang
pernah dipakai login ke akun itu, paling banyak 5 percobaan per 15 menit.

## Pastikan alamat IP pengunjung benar

Hampir semua batas di atas dihitung per alamat IP. Kalau aplikasi hanya melihat alamat proxy, semua
pengunjung berbagi satu hitungan dan satu penyerang bisa mengunci semua orang.

Cara memeriksa: login dari dua jaringan berbeda (misalnya kantor dan ponsel), lalu buka **Audit
Autentikasi** sebagai Admin. Kolom alamat IP harus menampilkan dua alamat yang berbeda.

| Susunan server | Yang perlu diatur |
|---|---|
| Nginx langsung ke PHP-FPM | Tidak ada. `TRUSTED_PROXIES` tetap kosong. |
| Nginx meneruskan ke Apache | Nginx mengirim `X-Forwarded-For` dan `X-Forwarded-Proto`; isi `TRUSTED_PROXIES` dengan alamat Nginx. |
| Load balancer di depan Nginx | Di Nginx: `set_real_ip_from <alamat load balancer>;` dan `real_ip_header X-Forwarded-For;`. |

`TRUSTED_PROXIES` hanya menerima alamat IP atau CIDR yang ditulis lengkap; tanda `*` diabaikan.
Jalankan `php artisan config:cache` setelah mengubah `.env`.

## Nginx

Simpan sebagai `/etc/nginx/conf.d/adasi-auth-limits.conf` (konteks `http`):

```nginx
# Hanya POST yang dihitung. limit_req mengabaikan permintaan dengan kunci kosong.
map $request_method $adasi_auth_client {
    default "";
    POST    $binary_remote_addr;
}

limit_req_zone $adasi_auth_client zone=adasi_login:10m     rate=30r/m;
limit_req_zone $adasi_auth_client zone=adasi_mfa:10m       rate=30r/m;
limit_req_zone $adasi_auth_client zone=adasi_reconnect:10m rate=60r/m;
```

Tambahkan ke blok `server` portal yang sudah ada:

```nginx
limit_req_status 429;
limit_req_log_level warn;

location = /login {
    limit_req zone=adasi_login burst=20 nodelay;
    try_files $uri /index.php?$query_string;
}

location = /two-factor-challenge {
    limit_req zone=adasi_mfa burst=20 nodelay;
    try_files $uri /index.php?$query_string;
}

# Bagian v2/ADASI_PRD hanya terpakai bila PORTAL_PATH_PREFIX_ENABLED=true.
location ~ ^/(?:v2/ADASI_PRD/)?session/reconnect$ {
    limit_req zone=adasi_reconnect burst=30 nodelay;
    try_files $uri /index.php?$query_string;
}
```

Alasan angkanya:

- `rate=30r/m` dengan `burst=20` menerima 21 permintaan sekaligus, lalu satu setiap dua detik. Ini
  sengaja lebih longgar daripada batas aplikasi, karena satu kantor biasanya memakai satu IP publik.
- Satu klik **Masuk** yang ditolak bisa terhitung dua kali: halaman login mengirim ulang formulir
  dengan cara biasa bila jawabannya bukan dari portal.
- Bila `PORTAL_PATH_PREFIX` diganti, sesuaikan juga pola `session/reconnect`. `/login` dan
  `/two-factor-challenge` selalu berada di root.

Langkah pemasangan:

1. Tambahkan `limit_req_dry_run on;` di blok `server`. Dalam mode ini Nginx (1.17.1 ke atas) hanya
   mencatat, belum menolak.
2. Jalankan `nginx -t`, lalu muat ulang Nginx.
3. Setelah beberapa hari kerja, cari `limiting requests` di error log. Kalau alamat kantor muncul,
   naikkan `rate` atau `burst`.
4. Hapus baris `limit_req_dry_run`, lalu ulangi langkah 2.
5. Uji dari satu komputer di luar kantor. Permintaan ini tidak membawa token CSRF, jadi tidak
   dihitung sebagai gagal login. Hasilnya harus sekitar 21 jawaban `419`, sisanya `429`:

```sh
for i in $(seq 1 30); do
  curl -s -o /dev/null -w '%{http_code}\n' -X POST https://portal.example.com/login
done | sort | uniq -c
```

Konfigurasi ini sudah dicoba dengan Nginx 1.22 di komputer pengembangan (PHP diganti jawaban
statis). Belum pernah dijalankan di server ADASI.

## fail2ban

fail2ban memblokir alamat di firewall setelah alamat itu berkali-kali melewati batas. Jangan
memakainya bila ada load balancer di depan Nginx: firewall hanya melihat alamat load balancer.

`/etc/fail2ban/filter.d/nginx-limit-req.local` membatasi filter bawaan ke zona login dan 2FA. Zona
`adasi_reconnect` sengaja tidak ikut, supaya tab portal yang mencoba tersambung kembali tidak membuat
satu kantor terblokir:

```ini
[Definition]
ngx_limit_req_zones = adasi_login|adasi_mfa
```

`/etc/fail2ban/filter.d/adasi-auth.conf` membaca penolakan dari aplikasi di access log format
`combined`:

```ini
[Definition]
failregex = ^<HOST> \S+ \S+ \[[^\]]*\] "POST /(?:login|two-factor-challenge)(?:\?\S*)? HTTP/[\d.]+" 429
datepattern = ^[^\[]*\[({DATE})
              {^LN-BEG}
```

Hanya status `429` yang dihitung. Kata sandi salah dijawab `302` atau `422`, sama seperti login
berhasil atau salah ketik, jadi tidak aman dipakai untuk memblokir.

`/etc/fail2ban/jail.d/adasi-auth.local` (ganti `203.0.113.10` dengan IP publik kantor):

```ini
[nginx-limit-req]
enabled  = true
port     = http,https
logpath  = /var/log/nginx/error.log
findtime = 10m
maxretry = 20
bantime  = 1h
ignoreip = 127.0.0.1/8 ::1 203.0.113.10

[adasi-auth]
enabled  = true
port     = http,https
filter   = adasi-auth
logpath  = /var/log/nginx/access.log
findtime = 15m
maxretry = 15
bantime  = 1h
ignoreip = 127.0.0.1/8 ::1 203.0.113.10
```

Pola di atas sudah dicocokkan dengan log Nginx hasil uji, tetapi fail2ban-nya sendiri belum
dijalankan. Periksa di server sebelum mengaktifkannya:

```sh
fail2ban-regex /var/log/nginx/access.log /etc/fail2ban/filter.d/adasi-auth.conf
systemctl reload fail2ban
fail2ban-client status adasi-auth
```

## Bila orang yang sah ikut terblokir

| Yang terlihat | Penyebab | Tindakan |
|---|---|---|
| Halaman portal "Tunggu sebentar" | Batas aplikasi | Tunggu waktu yang tertulis, paling lama 15 menit |
| Halaman `429` polos | Batas Nginx | Coba lagi setelah semenit; naikkan `rate` atau `burst` bila berulang |
| Portal tidak bisa dibuka dari satu alamat saja | fail2ban | `fail2ban-client set adasi-auth unbanip <alamat>`, lalu tambahkan ke `ignoreip` |
| Satu kantor terblokir karena banyak orang salah kata sandi | Batas email berbeda per IP | Naikkan `AUTH_DISTINCT_EMAIL_BLOCK_THRESHOLD` (di atas 30 tidak berpengaruh, karena batas 30 gagal per IP tercapai lebih dulu) |

## Fase berikutnya: passkey (WebAuthn)

Pembatasan memperlambat orang yang menebak kata sandi. Ia tidak menolong bila kata sandi sudah bocor
atau diketik di situs palsu. Passkey menutup keduanya: browser menandatangani tantangan yang terikat
ke domain portal, jadi tidak ada kata sandi yang bisa ditebak atau dicuri.

Pekerjaan ini sebaiknya menjadi fase terpisah karena membutuhkan package dan tabel baru, alur
pendaftaran dan perangkat hilang, serta keputusan tentang akun yang wajib memakainya. Domain portal
juga harus sudah tetap, karena passkey berhenti berlaku bila domainnya berganti. Sampai saat itu,
2FA adalah lapisan kedua yang tersedia.
