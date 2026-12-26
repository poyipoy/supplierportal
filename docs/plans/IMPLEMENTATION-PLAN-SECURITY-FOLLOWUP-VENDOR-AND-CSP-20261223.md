# Rencana Implementasi: Tindak Lanjut Keamanan #1 (Upgrade Vendor P0) & #2 (Migrasi CSP Penuh `@alpinejs/csp`)

**Tanggal:** 23 Desember 2026  
**Status:** Draft untuk Persetujuan Gate 1 (`/plan` + `/blueprint`)  
**Branch Target:** Buat branch baru dari `security/quick-wins-1-10` (atau `master` setelah `security/quick-wins-1-10` di-merge):
- Workstream 1: `security/vendor-upgrades-p0`
- Workstream 2: `security/csp-alpine-migration` (atau satu PR per wave C1–C7)

**Metodologi Wajib:** `/boost` · `/backend-security-coder` · `/laravel-security` · `/accessibility` (WCAG 2.2 AA) · `/orch-fix-defect` (reproduce RED → fix GREEN → review → gated commit) · `/blueprint` (cold-start executable steps).  
**Label Bukti:** **[V]** terverifikasi langsung dari kode/CLI/lockfile, **[I]** disimpulkan dari bukti terverifikasi, **[A]** asumsi yang wajib diverifikasi eksekutor sebelum implementasi.

---

## 1. Tujuan & Ringkasan Masalah

Menutup dua tindak lanjut keamanan non-trivial yang tersisa dari audit menyeluruh 6 fase (`SEC-001`, `SEC-002`, `SEC-503`):

1. **Tindak Lanjut #1 — Upgrade Vendor P0 (`SEC-001`, `SEC-002`, & `npm audit` Vite):**
   - **[V]** `composer audit --locked` (23 Des 2026) melaporkan **113 advisories pada 20 paket PHP** (termasuk 29 advisories pada `laravel/framework v12.69.3` seperti `CVE-2026-142641`, `TrustProxies X-Forwarded-Prefix`, `RedirectResponse::enforceSameOrigin()` open redirect, `whereRelation()` operator injection; 40 advisories pada komponen `symfony/* v7.4.x`; 17 advisories pada `phpseclib 4.0.2`; 7 advisories pada `guzzlehttp/*`; 5 pada `laravel/reverb v1.10.2`; 4 pada `vlucas/phpdotenv v5.6.4`; 4 pada `league/commonmark 2.10.3`; 2 pada `masterminds/html5 2.10.1`; 2 pada `nesbot/carbon 3.13.2`; 1 pada `lcobucci/jwt 5.6.1`; 1 pada `laravel/pint v1.29.1`; dan 1 pada `openspout/openspout v4.28.5`).
   - **[V]** `npm audit --package-lock-only` melaporkan **1 advisori Critical** pada `vite 7.3.7` (`GHSA-p4f5-76q4-ffq7`: RCE pada dev server jika terekspos jaringan, fixed di `vite 7.3.8` tanpa perlu upgrade ke Vite 8).
   - **[V]** Simulasi *read-only* `composer update --with-all-dependencies --dry-run` membuktikan **19 dari 20 paket PHP** dapat langsung naik ke versi patch tanpa breaking major upgrade. **1 pengecualian kritis**: `openspout/openspout v5.16.2` (fix untuk `PKSA-fzw3-cjhk-3239` / `GHSA-84qc-g7hh-cwgg`) mensyaratkan `php ~8.4.0 || ~8.5.0 || ~8.6.0`, sementara Laragon lokal berjalan di **PHP 8.2.30**, `composer.json` menarget `php: ^8.2`, dan cPanel produksi berjalan di **PHP 8.3**.

2. **Tindak Lanjut #2 — Migrasi CSP Penuh (`SEC-503`):**
   - **[V]** [AddSecurityHeaders.php](file:///c:/laragon/www/adasi_portal_supplier/app/Http/Middleware/AddSecurityHeaders.php#L140-L167) saat ini masih mengizinkan `script-src 'self' 'unsafe-eval' 'nonce-...' https://cdn.jsdelivr.net ...` dan `script-src-attr 'unsafe-inline'`.
   - **[V]** Hasil inventarisasi langsung atas **470 file Blade** menemukan permukaan migrasi yang terukur dan terkendali:
     - **30 atribut inline `on*=`** di **20 file Blade** (8 di antaranya halaman error `401..503.blade.php`), dan **0** inline `on*=`/`javascript:` di `resources/js/`, `public/assets/js/`, maupun `app/`.
     - **72 `x-data=`** di **50 file Blade** (`45` inline object `{ ... }`, `23` factory call `foo(...)`, `4` bare identifier), dan total **1.759 baris direktif Alpine** di **69 file Blade**.
     - Bahaya khusus `@alpinejs/csp` terdeteksi di Blade: **19** `x-data` inline dengan method/getter (`15` file), **66** arrow function `=>` (`30` file), **15** template literal `` `...` `` (`8` file), **68** referensi global `window`/`document`/`Math`/`String`/`Boolean` (`26` file), **65** multi-statement `;` (`26` file), dan **9** spread/`new` (`9` file).
     - **9 referensi `cdn.jsdelivr.net`** di **7 file Blade** (`chart.js@4.5.1`, `pusher-js@8.4.0`, `laravel-echo@1.19.0`) yang seluruhnya sudah ber-SRI (`sha384`).
   - Target akhir: mengganti `alpinejs 3.15.12` → `@alpinejs/csp 3.17.6`, menghapus seluruh 30 inline `on*=` handler, memindahkan seluruh ekspresi Alpine non-CSP ke komponen `Alpine.data()` modular di Vite, serta mencabut `'unsafe-eval'` dan mengganti `script-src-attr 'unsafe-inline'` → `script-src-attr 'none'` di CSP **tanpa regresi fungsional maupun aksesibilitas WCAG 2.2 AA**.

---

## 2. User Review Required & Keputusan Bisnis/Teknis (K1–K6)

> [!IMPORTANT]
> **Blocker PHP 8.4 pada `openspout/openspout` (`PKSA-fzw3-cjhk-3239` / `GHSA-84qc-g7hh-cwgg`):**
> `openspout/openspout v5.16.2` mewajibkan `php ~8.4.0 || ~8.5.0 || ~8.6.0` **[V]**. Portal saat ini berjalan di PHP 8.2 (lokal) & PHP 8.3 (cPanel produksi). Advisori tersebut adalah *DoS memory exhaustion* akibat jumlah atribut XML tak terbatas saat membaca file ODS/XLSX.
> **Rekomendasi Default (K1):** Naikkan `openspout/openspout` ke `^4.33.0` (rilis 4.x terbaru untuk PHP 8.2/8.3) **DAN** tambahkan kontrol kompensasi *app-layer* di `NativeArchiveInspector::inspectXml()` berupa batas maksimum atribut per elemen XML (`<= 64` atribut per node) sebelum file XLSX pernah menyentuh OpenSpout, disertai tes regresi dan entri terukur `config.audit.ignore` bertanggal kedaluwarsa (sampai host naik ke PHP 8.4+).

> [!WARNING]
> **Kontrak Tes Eksisting yang Sengaja Berubah di Workstream 2:**
> 1. [SecurityHeadersTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Auth/SecurityHeadersTest.php#L79-L102) saat ini secara eksplisit meng-assert keberadaan `'unsafe-eval'` dan `script-src-attr 'unsafe-inline'`. Pada Langkah **C7**, assertion ini akan dibalik menjadi `assertStringNotContainsString("'unsafe-eval'")` dan `assertStringContainsString("script-src-attr 'none'")`.
> 2. [FrontendAssetLoadingTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/FrontendAssetLoadingTest.php#L65-L73) meng-assert markup mentah `:type="visible ? 'text' : 'password'"` pada halaman login. Jika ekspresi tersebut direfaktor menjadi getter CSP-safe `:type="passwordInputType"`, assertion pada test ini harus diperbarui untuk memverifikasi perilaku & atribut a11y yang sama.
> 3. [vite.config.js](file:///c:/laragon/www/adasi_portal_supplier/vite.config.js#L97) memiliki `manualChunks` yang mencocokkan `/node_modules/alpinejs/`; wajib ditambah `/node_modules/@alpinejs/csp/` agar chunk `portal-core` tidak pecah.

| # | Keputusan | Opsi Rekomendasi (Default) | Dampak jika Berubah |
|---|---|---|---|
| **K1** | `openspout/openspout` pada PHP 8.2/8.3 | Tetap di `^4.33.0` + batas atribut XML `<= 64` di `NativeArchiveInspector::inspectXml()` + `audit.ignore` ter-dokumentasi hingga migrasi PHP 8.4 | Jika ingin 0 ignore di `composer audit`, lingkungan lokal & produksi cPanel harus naik ke PHP 8.4 lebih dulu |
| **K2** | Pin eksak di `composer.json` (`laravel/passport`, `openspout/openspout`, `picqer/php-barcode-generator`, `brianium/paratest`) | Longgarkan hanya yang berdampak keamanan (`laravel/passport: ^13.14`, `openspout/openspout: ^4.33`); `picqer` & `paratest` boleh dibiarkan atau dinaikkan ke patch terbaru | Mengurangi blast radius perubahan lockfile |
| **K3** | `vite` `7.3.7` → `7.3.8` (`GHSA-p4f5-76q4-ffq7`) | Ikut dieksekusi di **Step P2** (tetap di Vite 7, 100% kompatibel dengan `laravel-vite-plugin 2.1.0` & `@tailwindcss/vite 4.3.x`) | Tidak ada breaking change bundler |
| **K4** | `https://cdn.jsdelivr.net` di CSP (`chart.js`, `pusher-js`, `laravel-echo`) | **Pertahankan SRI-pinned CDN** di Steps C1–C7 agar fokus mencabut `'unsafe-eval'` & `script-src-attr 'unsafe-inline'` dulu; sediakan **Step C8 (Opsional)** untuk self-host via Vite | Memisahkan risiko bundler/ukuran bundle dari target utama CSP |
| **K5** | Strategi aktivasi CSP ketat di produksi | Rollout bertahap: aktifkan `CSP_ENFORCE=false` (`Report-Only`) + `CSP_REPORT_URI` di staging/produksi 1 siklus pantauan sebelum `CSP_ENFORCE=true` | Menangkap pelanggaran CSP tersembunyi tanpa memblokir user |
| **K6** | Pemecahan PR & Branch | Workstream 1 (**1 PR** cepat, P0) terpisah dari Workstream 2 (**7 PR kecil** berurutan/paralel per domain) | Workstream 1 bisa langsung tayang ke produksi tanpa menunggu migrasi 69 view Blade selesai |

---

## 3. Arsitektur & Grafik Ketergantungan (Blueprint DAG)

```mermaid
flowchart TD
    subgraph WS1["Workstream 1: Upgrade Vendor P0 (PR terpisah, prioritas segera)"]
        P1["Step P1: Kontrol Kompensasi OpenSpout XML Attr Limit (RED->GREEN)"]
        P2["Step P2: Upgrade Composer (19 paket + OpenSpout 4.33 + Passport 13.14) & Vite 7.3.8"]
        P3["Step P3: Verifikasi Penuh Regresi, Audit CI & Smoke Test"]
        P1 --> P2 --> P3
    end

    subgraph WS2["Workstream 2: Migrasi CSP Penuh (@alpinejs/csp + Zero Inline Handlers)"]
        C1["Step C1: Audit Guard Statis CSP + Hapus 30 Inline on*= (20 file Blade)"]
        C2["Step C2: Fondasi @alpinejs/csp + Helper Dataset/JSON Config + Refactor UI Core (14 komponen)"]
        C3["Step C3: Migrasi Alpine Auth, Layout, Partials & Profile (20 file)"]
        C4["Step C4: Migrasi Alpine Finance, GA, Employee & Payment Vouchers (14 file)"]
        C5["Step C5: Migrasi Alpine Purchasing, Local Invoice, Supplier & Admin (21 file)"]
        C6["Step C6: Switch Import alpinejs -> @alpinejs/csp + Update vite.config.js + Build & E2E Smoke"]
        C7["Step C7: Cabut 'unsafe-eval' & script-src-attr 'unsafe-inline' di AddSecurityHeaders + Guard CI"]
        C8["Step C8 (Opsional): Self-host Chart.js, Pusher & Echo via Vite & Cabut cdn.jsdelivr.net"]

        C1 --> C2
        C2 --> C3
        C2 --> C4
        C2 --> C5
        C3 --> C6
        C4 --> C6
        C5 --> C6
        C6 --> C7
        C7 -.-> C8
    end

    P3 -.->|"Disarankan selesai lebih dulu"| C1
```

**Deteksi Paralelisme:**
- **Workstream 1 (P1→P2→P3)** bersifat **serial**, cepat (estimasi 0.5–1 hari), dan **independen** dari Workstream 2 sehingga wajib di-merge lebih dulu untuk menutup 112 advisories PHP + 1 Critical Vite segera.
- Di **Workstream 2**, setelah **C1** dan **C2** selesai, **Steps C3, C4, dan C5 tidak berbagi file Blade sama sekali** sehingga dapat dikerjakan **paralel** (3 cabang/agen terpisah dengan `app.js` registration terpisah ke registry per domain: `resources/js/alpine/auth-profile.js`, `resources/js/alpine/finance-ga.js`, `resources/js/alpine/procurement-admin.js` agar bebas merge conflict!).

---

## 4. Rencana Detail Workstream 1 — Upgrade Vendor P0 (`SEC-001`, `SEC-002`)

### Step P1 — Kontrol Kompensasi OpenSpout XML Attribute Limit (`GHSA-84qc-g7hh-cwgg`)
- **Model Tier:** Default | **Mode:** `/orch-fix-defect` (RED→GREEN) | **Estimasi:** 1–2 jam
- **Context Brief:** `openspout/openspout` versi 4.x–5.16.0 rentan *DoS memory exhaustion* saat membaca XLSX/ODS dengan jumlah atribut tak terbatas pada satu elemen XML. Karena `v5.16.2` membutuhkan PHP 8.4+, setiap upload XLSX di portal sudah melewati `NativeArchiveInspector::inspectXml()` sebelum dibaca OpenSpout. Menambahkan batas atribut per elemen di `inspectXml()` menutup vektor eksploitasi di layer inspeksi native tanpa menunggu upgrade PHP 8.4.

#### File Changes
- **[MODIFY]** [config/native_file_security.php](file:///c:/laragon/www/adasi_portal_supplier/config/native_file_security.php)  
  Tambahkan `'max_xml_attributes' => 64` pada profil `'office'` dan `'streaming_office'` (jangan ubah batas byte eksisting yang dikunci `NativeFileSecurityTest:335-346`).
- **[MODIFY]** [app/Services/FileSecurity/NativeArchiveInspector.php](file:///c:/laragon/www/adasi_portal_supplier/app/Services/FileSecurity/NativeArchiveInspector.php)  
  Di dalam loop `inspectXml()` ketika `$reader->nodeType === \XMLReader::ELEMENT`:
  ```php
  $maxXmlAttributes = (int) ($limits['max_xml_attributes'] ?? 64);
  if ($reader->nodeType === \XMLReader::ELEMENT && $reader->attributeCount > $maxXmlAttributes) {
      $this->reject('budget');
  }
  ```
- **[MODIFY]** [tests/Unit/NativeFileSecurityTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Unit/NativeFileSecurityTest.php)  
  (RED dulu) Tambahkan test `test_office_xml_with_excessive_element_attributes_is_rejected` yang membuat XLSX dengan satu tag XML memiliki 100 atribut dan meng-assert `ValidationException` dengan pesan `__('file_security.errors.budget')`.

#### Verification & Exit Criteria
```powershell
php artisan test tests/Unit/NativeFileSecurityTest.php tests/Feature/DomainNativeFileSecurityTest.php tests/Unit/LocalProcurementStreamingReaderTest.php tests/Unit/LocalProcurementProjectedReaderTest.php
vendor\bin\pint --test config\native_file_security.php app\Services\FileSecurity\NativeArchiveInspector.php tests\Unit\NativeFileSecurityTest.php
```
- **Exit:** Test baru gagal sebelum patch, lulus setelah patch; 0 regresi pada reader OpenSpout.
- **Rollback:** `git checkout -- config/native_file_security.php app/Services/FileSecurity/NativeArchiveInspector.php tests/Unit/NativeFileSecurityTest.php`.

---

### Step P2 — Upgrade Terkontrol Dependensi Composer & Vite 7.3.8
- **Model Tier:** Strongest (resolusi dependensi & evaluasi breaking change) | **Estimasi:** 2–3 jam
- **Context Brief:** Berdasarkan simulasi `composer update --with-all-dependencies --dry-run` **[V]**, upgrade paket PHP yang sudah kompatibel akan menyelesaikan **112 dari 113 advisories** secara bersih, sedangkan `npm audit fix` (atau bump `vite` → `7.3.8`) menyelesaikan **1/1 Critical advisory npm**.

#### Matriks Target Versi Terverifikasi (`composer.lock` & `package-lock.json`)
| Paket | Terkunci Saat Ini **[V]** | Target Upgrade **[V]** | Advisori Tertutup | Catatan Kompatibilitas |
|---|---:|---:|---:|---|
| `laravel/framework` | `v12.69.3` | `v12.78.0` | 29 | Cek `TrustProxies`, `RedirectResponse::enforceSameOrigin`, `Validator` file rules (`SEC-001`) |
| `symfony/http-foundation` | `v7.4.21` | `v7.4.27` | 13 | Cek `TrustProxies` & request header parsing |
| `symfony/http-kernel` | `v7.4.16` | `v7.4.27` | 8 | Cek exception/response pipeline |
| `symfony/routing` | `v7.4.15` | `v7.4.27` | 6 | Cek route parameter & hashid binding |
| `symfony/mime` | `v7.4.22` | `v7.4.27` | 5 | Cek `finfo`/MIME upload tests |
| `symfony/mailer` | `v7.4.15` | `v7.4.27` | 4 | Cek Mailable / notification tests |
| `symfony/psr-http-message-bridge` | `v7.4.21` | `v7.4.27` | 2 | Cek Passport OAuth `/oauth/token` |
| `symfony/error-handler` | `v7.4.15` | `v7.4.27` | 1 | Cek `bootstrap/app.php` exception handlers |
| `symfony/yaml` (dev) | `v7.4.21` | `v7.4.27` | 1 | Dev only (`laravel/sail`) |
| `phpseclib/phpseclib` | `4.0.2` | `4.0.5` | 17 | Transitive via `laravel/passport` — uji RSA key/SSO |
| `guzzlehttp/guzzle` | `7.15.3` | `7.19.1` | 6 | Transitive via `laravel/framework` & `pusher` |
| `guzzlehttp/psr7` | `2.13.0` | `2.13.8` | 1 | Transitive via `guzzle`, `reverb`, `pusher` |
| `laravel/reverb` | `v1.10.2` | `v1.15.0` | 5 | Uji konfigurasi broadcast & negotiation relay |
| `league/commonmark` | `2.10.3` | `2.11.1` | 4 | Markdown rendering |
| `vlucas/phpdotenv` | `v5.6.4` | `v5.8.1+` | 4 | Cek boot `.env` & `.env.testing` |
| `masterminds/html5` | `2.10.1` | `2.13.0` | 2 | Transitive via `dompdf/dompdf` — uji render PDF |
| `nesbot/carbon` | `3.13.2` | `3.16.1` | 2 | Uji `BusinessTime` & tanggal bisnis WIB |
| `lcobucci/jwt` | `5.6.1` | `5.6.2` | 1 | Transitive via `league/oauth2-server` — uji SSO JWT |
| `laravel/pint` (dev) | `v1.29.1` | `v1.30.7` | 1 | Cek `vendor\bin\pint --test` pasca-upgrade |
| `laravel/passport` (direct pin) | `13.10.0` | `^13.14.0` | (support) | Longgarkan pin eksak; uji seluruh `SsoAuthorizationFlowTest` |
| `phpoffice/phpspreadsheet` | `1.30.7` | `1.30.9` | (patch) | Tetap 1.30.x (kompatibel `maatwebsite/excel 3.1.70`) |
| `openspout/openspout` (direct pin) | `4.28.5` | `^4.33.0` | Mitigasi K1 | `v5.16.2` butuh PHP 8.4+; dimitigasi oleh **Step P1** |
| `vite` (npm dev) | `7.3.7` | `7.3.8` | 1 (Critical) | Tetap Vite 7, 0 breaking change `laravel-vite-plugin` |

#### File Changes
- **[MODIFY]** [composer.json](file:///c:/laragon/www/adasi_portal_supplier/composer.json)
  1. Ubah `"laravel/passport": "13.10.0"` → `"laravel/passport": "^13.14"`, dan `"openspout/openspout": "4.28.5"` → `"openspout/openspout": "^4.33"`.
  2. (Sesuai Keputusan **K1**) Tambahkan blok `config.audit.ignore` yang terdokumentasi eksplisit hanya untuk `PKSA-fzw3-cjhk-3239` (dengan catatan migrasi PHP 8.4+ dan proteksi Step P1) agar workflow `.github/workflows/security.yml` tidak terblokir permanen oleh advisori yang mustahil dipasang di PHP 8.2/8.3:
     ```json
     "audit": {
         "ignore": {
             "PKSA-fzw3-cjhk-3239": "OpenSpout >=5.16.1 requires PHP >=8.4 (host runs PHP 8.2/8.3); mitigated by NativeArchiveInspector::inspectXml() max_xml_attributes=64 pre-admission guard. Re-evaluate on PHP 8.4 upgrade."
         }
     }
     ```
- **[MODIFY]** `composer.lock` (via `composer update --with-all-dependencies --no-interaction`)
- **[MODIFY]** [package.json](file:///c:/laragon/www/adasi_portal_supplier/package.json) & `package-lock.json` (upgrade `"vite": "^7.3.8"` via `npm.cmd install --save-dev vite@7.3.8`)

#### Verification & Exit Criteria
```powershell
composer audit --locked --no-interaction
npm.cmd audit --package-lock-only
npm.cmd run build
php artisan config:clear
php artisan route:list --except-vendor | Select-Object -First 20
```
- **Exit:** `composer audit --locked` exit code `0` (0 advisori tak tertangani; hanya 1 ignored terdokumentasi K1); `npm.cmd audit --package-lock-only` melaporkan `0 vulnerabilities`; `npm.cmd run build` menghasilkan manifest Vite bersih tanpa warning error.
- **Rollback:** `git checkout -- composer.json composer.lock package.json package-lock.json; composer install --no-interaction; npm.cmd ci`.

---

### Step P3 — Verifikasi Regresi Penuh Pasca-Upgrade Vendor
- **Model Tier:** Default | **Estimasi:** 2 jam
- **Context Brief:** Upgrade minor `laravel/framework` (12.69 → 12.78), `symfony/*` (7.4.15 → 7.4.27), `phpseclib` (4.0.2 → 4.0.5), `masterminds/html5` (2.10 → 2.13), `nesbot/carbon` (3.13 → 3.16), dan `openspout` (4.28 → 4.33) berpotensi menyentuh perilaku halus di SSO/OAuth, PDF Dompdf, OpenSpout export/import, TrustProxies, dan `Validator`.

#### Verification Commands (Jalankan berurutan, JANGAN paralel terhadap `adasi_portal_test` tanpa `composer test:parallel`)
```powershell
# 1. Suite keamanan & regression terbaru
php artisan test tests/Feature/Security/QuickWinsSecurityRegressionTest.php tests/Feature/Security/ArchitecturalSecurityRegressionTest.php

# 2. Area paling sensitif terhadap upgrade vendor (SSO/Passport/phpseclib/JWT, PDF/html5, OpenSpout/PhpSpreadsheet, TrustProxies/Headers, Carbon/BusinessTime)
php artisan test tests/Feature/Auth tests/Feature/PaymentVoucher/ManualPaymentVoucherPdfTest.php tests/Feature/PaymentVoucher/EntertainmentNominativePdfTest.php tests/Feature/DetailExportSecurityTest.php tests/Unit/NativeFileSecurityTest.php tests/Unit/LocalProcurementStreamingReaderTest.php tests/Unit/LocalProcurementProjectedReaderTest.php tests/Feature/Procurement/ReferencePriceRulesManagementTest.php tests/Feature/BusinessCalendar

# 3. Full CI regression subset (dari .github/workflows/tests.yml)
php artisan test tests/Feature/TestingEnvironmentDatabaseSafetyTest.php tests/Feature/SupplierDataIsolationTest.php tests/Feature/LocalInvoice/LocalInvoiceScopeIsolationTest.php tests/Feature/HashidUrlSecurityTest.php tests/Feature/Department/DepartmentAccessTest.php tests/Unit/TranslationParityTest.php tests/Unit/TranslationContentTest.php

# 4. JS tests & Pint (dengan Pint v1.30.7 terbaru)
npm.cmd run test:js
vendor\bin\pint --test
```
- **Catatan Pra-Eksisting:** Tetap pisahkan 5 kegagalan pra-eksisting di `master` yang sudah terdokumentasi (`PasswordAssistanceTest:133`, `PaymentBatchDrpExportTest:691`, `PaymentBatchTransferExportTest:1209` + 2 fixture `TARIKAN TRANSFER.xlsx`, `SupplierRegistrationSecurityTest:216` HIBP) agar tidak disalahartikan sebagai regresi upgrade.
- **Exit:** 100% suite target hijau; siap di-review dan di-merge sebagai **PR #1 (P0 Vendor Upgrade)** sebelum Workstream 2.

---

## 5. Rencana Detail Workstream 2 — Migrasi CSP Penuh (`SEC-503`)

### Strategi Arsitektur `@alpinejs/csp` (Standar Wajib Steps C1–C7)

Agar migrasi 69 file Blade konsisten, aman terhadap XSS, dan memenuhi **WCAG 2.2 AA** (`/accessibility`):

1. **Pola Pass Config Server → JS (Zero Inline JS Arguments):**
   - **Hindari:** `x-data="myForm({ a: @js($a), b: @js($b) })"` (rentan gagal parse pada kompleksitas tinggi & memicu kebutuhan parser objek inline).
   - **Gunakan pola terstandar** via helper kecil di `resources/js/alpine/config-reader.js`:
     - **Opsi A (kecil/sederhana):** atribut `data-alpine-config='@json($config)'` atau individual `data-*` attributes pada root elemen `x-data="myForm"`.
     - **Opsi B (konfigurasi besar/nested array):** `<script type="application/json" id="cfg-..." data-alpine-config>@json($config)</script>` di dekat root elemen, direferensikan lewat `data-config-id="cfg-..."` (tetap aman karena `type="application/json"` tidak pernah dieksekusi browser dan tidak melanggar CSP!).
   ```js
   // resources/js/alpine/config-reader.js
   export function readAlpineConfig(el, fallback = {}) {
       const refId = el?.dataset?.configId;
       if (refId) {
           const scriptEl = document.getElementById(refId);
           if (scriptEl && scriptEl.type === 'application/json') {
               try { return JSON.parse(scriptEl.textContent || '{}'); } catch { return fallback; }
           }
       }
       if (el?.dataset?.alpineConfig) {
           try { return JSON.parse(el.dataset.alpineConfig); } catch { return fallback; }
       }
       return fallback;
   }
   ```
2. **Aturan Ketat Template Blade untuk `@alpinejs/csp 3.17.x`:**
   - **DILARANG** di dalam atribut `x-*`, `@*`, `:*`: arrow function (`=>`), template literal (`` `...` ``), referensi global (`window`, `document`, `Math`, `JSON`, `String`, `Boolean`, `Number`, `parseInt`, `parseFloat`, `setTimeout`, `console`, `new ...`), multi-statement (`;`), spread (`...`), dan method inline di dalam `x-data="{ foo() {} }"`.
   - **WAJIB:** seluruh logika mutasi state, validasi, format teks/counter (`${len}/255`), pemanggilan `window.AdasiI18n.t(...)`, `$nextTick(...)`, dan `dispatchEvent(...)` dipindahkan ke method/getter di dalam `Alpine.data('namaKomponen', () => ({ ... }))`.
   - **Komponen Ringan Bersama (`resources/js/alpine/ui-primitives.js`):** sediakan komponen reusable untuk 15+ pola berulang yang sebelumnya berupa inline `x-data="{ visible: false }"` / `x-data="{ open: false }"` / `x-data="{ tab: '...' }"`:
     - `adasiPasswordToggle` (`visible`, `toggle()`, `inputType`, `toggleAriaLabel`)
     - `adasiDisclosure` (`open`, `toggle()`, `show()`, `hide()`, baca `data-initial-open="true"`)
     - `adasiTabSwitcher` (`tab`, `setTabFromEl()`, `isTab()`, baca `data-initial-tab`)
     - `adasiDismissible` (`visible`, `close()`, opsional `data-auto-dismiss-ms`)
     - `adasiDialogTrigger` (menggantikan `x-data="{}" x-on:click="$dispatch('open-ui-dialog', '...')"` dengan atribut deklaratif `data-open-ui-dialog="..."` / `data-close-ui-dialog="..."` pada event delegator global di `app.js`!)
     - `adasiCharCounter` (`text`, `max`, `countLabel` — menggantikan `` `${current.length} / 255` ``)
3. **Kontrak Aksesibilitas WCAG 2.2 AA (`/accessibility`) di Setiap Wave:**
   - Setiap penghapusan `onclick=` dan refaktor Alpine **wajib** mempertahankan:
     - Elemen semantik native (`<button type="button">` untuk aksi, `<a href>` untuk navigasi — dilarang `div` clickable tanpa `role="button"` + `tabindex="0"` + `Enter`/`Space`).
     - `aria-expanded`, `aria-controls`, `aria-pressed`, `aria-label` (terutama tombol ikon-only & toggle password), `aria-live="polite"` untuk error/counter/toast.
     - Manajemen fokus modal/drawer (focus trap saat buka, tutup dengan `Escape`, kembalikan fokus ke tombol pemicu saat tutup — SC 2.1.2 & SC 2.4.11).
     - Ukuran target minimal `24x24px` (SC 2.5.8) dan tidak menghilangkan fallback native tanpa JS (mis. `type="password"` tetap default di HTML server-side).

---

### Step C1 — Guard Statis CSP & Penghapusan Seluruh 30 Inline `on*=` Handler (`script-src-attr`)
- **Model Tier:** Default | **Mode:** `/orch-fix-defect` (RED→GREEN) | **Estimasi:** 0.5 hari
- **Context Brief:** Sebelum mencabut `script-src-attr 'unsafe-inline'`, seluruh 30 atribut `on*=` di 20 file Blade **[V]** harus diganti dengan event delegation berbasis atribut `data-*` (yang sudah konsisten dengan arsitektur portal `data-adasi-*`).

#### Rincian 30 Handler yang Diganti (4 Pola Deklaratif Bersih)
1. **Konfirmasi Form (`data-adasi-confirm-submit`) — 5 file (6 form):**
   - [employee/claims/create.blade.php:61](file:///c:/laragon/www/adasi_portal_supplier/resources/views/employee/claims/create.blade.php#L61)
   - [finance/ga-claims/show.blade.php:245,362](file:///c:/laragon/www/adasi_portal_supplier/resources/views/finance/ga-claims/show.blade.php#L245) (termasuk dukungan `data-report-validity="true"` untuk baris 362)
   - [ga/settlements/form.blade.php:57](file:///c:/laragon/www/adasi_portal_supplier/resources/views/ga/settlements/form.blade.php#L57)
   - [local-invoices/detail.blade.php:85](file:///c:/laragon/www/adasi_portal_supplier/resources/views/local-invoices/detail.blade.php#L85) (`data-confirm-tone="danger"`)
   - [purchasing/import-suppliers/show.blade.php:166](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/import-suppliers/show.blade.php#L166)
   - **Solusi:** Tambah delegator `submit` global di `resources/js/confirm-submit.js` (di-import dari `resources/js/app.js`) yang membaca `data-confirm-title`, `data-confirm-text`, `data-confirm-ok`, `data-confirm-cancel`, `data-confirm-tone` (`default|danger`), `data-confirm-validate="true"`, lalu memanggil `window.AdasiAlert.confirm` / `confirmDanger` dan `window.AdasiButton?.submitForm(form) ?? form.submit()`.
2. **Halaman Error (`401`, `403`, `404`, `405`, `419`, `429`, `500`, `503`) — 8 file (8 tombol):**
   - [resources/views/errors/401.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/errors/401.blade.php#L30) s.d. `503.blade.php`.
   - **Solusi:** Ganti `onclick="window.history.back()..."` / `onclick="window.location.reload()"` menjadi atribut `data-error-action="back" data-fallback-url="{{ url('/') }}"` dan `data-error-action="reload"`, ditangani oleh satu `<script nonce="{{ app(\App\Support\Security\CspNonce::class)->get() }}">` kecil pada layout error bersama (atau partial `errors/_error_actions_script.blade.php`) sehingga tetap bekerja meski Vite bundle tidak dimuat pada halaman 500/503!
3. **Dialog Close & PR/Chat Form Actions — 6 file (15 handler):**
   - [conversations/partials/_negotiation_dialogs.blade.php](file:///c:/laragon/www/adasi_portal_supplier/resources/views/conversations/partials/_negotiation_dialogs.blade.php) (6x `onsubmit="return false"`): ganti ke `data-prevent-native-submit="true"` yang di-bind di `resources/js/negotiation/dialogs.js` (dan `conversations/show.blade.php:195` `onsubmit="sendMessage(event)"` dipindah ke `addEventListener('submit', sendMessage)` pada script nonce halaman tersebut).
   - [purchasing/po/show.blade.php:666,806](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/po/show.blade.php#L666): ganti `onclick="window.dispatchEvent(new CustomEvent('close-ui-dialog', ...))"` ke `data-close-ui-dialog="update-shipment-docs"` dan `data-close-ui-dialog="batch-update-po-docs"` (delegator klik global di `app.js`).
   - [purchasing/pr/create.blade.php:207,210](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/create.blade.php#L207), [purchasing/pr/edit.blade.php:221,224](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/edit.blade.php#L221), [purchasing/pr/_item_row.blade.php:322,323](file:///c:/laragon/www/adasi_portal_supplier/resources/views/purchasing/pr/_item_row.blade.php#L322): ganti ke `data-pr-action="save-draft|submit|duplicate-row|remove-row"` dan bind lewat delegated `click` listener di script PR (`pr-form` / nonce script).
   - *(Catatan: hit ke-30 di `purchasing/comparison/_scripts.blade.php:379` adalah `const onKeyDown = (event) => {` di dalam `<script>`, bukan atribut HTML — verifikasi & eksklusikan dari regex scan!)*

#### File Changes
- **[NEW]** `resources/js/confirm-submit.js` + unit test `tests/js/confirm-submit.test.mjs`
- **[NEW]** `tests/Feature/Security/CspStaticMarkupComplianceTest.php` (RED→GREEN: guard otomatis yang memindai seluruh `resources/views/**/*.blade.php` dan memastikan **0** atribut HTML `on*=` dan **0** `href="javascript:"`).
- **[MODIFY]** `resources/js/app.js` (import `./confirm-submit` + delegator `[data-open-ui-dialog]` / `[data-close-ui-dialog]`)
- **[MODIFY]** 19 file Blade yang memiliki atribut `on*=` (tercantum di atas).

#### Verification & Exit Criteria
```powershell
php artisan test tests/Feature/Security/CspStaticMarkupComplianceTest.php tests/Feature/FrontendAssetLoadingTest.php
npm.cmd run test:js
npm.cmd run build
```
- **Exit:** `CspStaticMarkupComplianceTest` membuktikan **0** atribut inline `on*=` di seluruh `resources/views/`; seluruh form konfirmasi, dialog PO, tombol PR, chat, dan halaman error bekerja via klik & keyboard (`Enter`/`Space`).

---

### Step C2 — Fondasi Helper `@alpinejs/csp` & Refaktor 14 Komponen UI Inti (`components/ui/*` + `components/payment/*`)
- **Model Tier:** Strongest (komponen dipakai di seluruh portal; risiko regresi & a11y tertinggi) | **Estimasi:** 1.5–2 hari
- **Context Brief:** 13 file di `resources/views/components/ui/` + 1 file di `resources/views/components/payment/` adalah pondasi UI seluruh aplikasi (`dialog`, `drawer`, `multi-select`, `searchable-select`, `_searchable-free-input`, `file-upload`, `session-expired-modal`, `toast-container`, `toast`, `alert`, `data-table`, `filter-bar`, `textarea`, `branch-header-picker`). Memigrasikan seluruh komponen ini terlebih dahulu menciptakan pola bersih yang bisa langsung dipakai Steps C3–C5 tanpa duplikasi.

#### File Changes
- **[NEW]** `resources/js/alpine/config-reader.js` (pembaca JSON config aman `readAlpineConfig`)
- **[NEW]** `resources/js/alpine/ui-primitives.js` (`adasiPasswordToggle`, `adasiDisclosure`, `adasiTabSwitcher`, `adasiDismissible`, `adasiCharCounter`, `adasiHybridViewMode`, `adasiDialog`, `adasiDrawer`, `adasiMultiSelect`, `adasiBranchHeaderPicker`, `adasiInlineToast`)
- **[MODIFY]** `resources/js/file-upload.js`, `resources/js/searchable-select.js`, `resources/js/searchable-free-input.js`, `resources/js/session-expired-modal.js`, `resources/js/toast-center.js` (dukung baca config via `readAlpineConfig(this.$el)` + pindahkan seluruh ekspresi arrow/multi-statement/template-literal dari Blade ke method JS seperti `removeExistingAndFocus()`, `handleExternalSetEvent()`, `progressLabel()`)
- **[MODIFY]** 14 komponen Blade di `resources/views/components/ui/` dan `resources/views/components/payment/branch-header-picker.blade.php`
- **[NEW]** `tests/js/alpine-ui-primitives.test.mjs` (verifikasi state, fokus restore, Escape key, `aria-expanded`, `aria-live`)

#### Verification & Exit Criteria
```powershell
npm.cmd run test:js
npm.cmd run build
php artisan test tests/Feature/RenderedComponentTest.php tests/Feature/UiIconComponentTest.php tests/Feature/FrontendAssetLoadingTest.php
```
- **Exit:** 0 hazard CSP (`arrowFn`, `templateLiteral`, `globalRef`, `multiStatement`, `xDataInlineMethods`, `spreadOrNew`) di seluruh `resources/views/components/`; modal/drawer tetap lulus kontrol fokus & Escape WCAG 2.2.

---

### Step C3 — Migrasi Alpine Domain Auth, Layout, Partials & Profile (20 file Blade) *(Paralel dengan C4 & C5)*
- **Model Tier:** Default | **Estimasi:** 1 hari
- **Cakupan File (20 file — 0 overlap dengan C4/C5):**
  - `auth/` (6): `login.blade.php`, `confirm-password.blade.php`, `forgot-password.blade.php`, `supplier-register.blade.php` (141 baris direktif — wizard registrasi!), `supplier-registration-access.blade.php`, `supplier-registration-edit.blade.php`
  - `layouts/` (1) & `partials/` (4): `layouts/app.blade.php`, `partials/navbar.blade.php`, `partials/sidebar.blade.php`, `partials/po-acknowledgement-form.blade.php`, `partials/workspace-session-bar.blade.php`
  - `profile/` (9): `customization.blade.php`, `notifications.blade.php`, `security.blade.php`, `partials/active-sessions.blade.php`, `partials/known-devices.blade.php`, `partials/logout-other-devices-form.blade.php`, `partials/two-factor-authentication-form.blade.php`, `partials/update-profile-avatar-form.blade.php`, `partials/update-profile-information-form.blade.php`

#### File Changes
- **[NEW]** `resources/js/alpine/auth-profile.js` (registrasi `adasiLoginForm`, `adasiRegistrationEditForm`, `adasiProfileInfoForm`, `adasiSavedViewsManager`, dll. — semua menggunakan `readAlpineConfig(this.$el)`)
- **[MODIFY]** `resources/js/customization-form.js`, `resources/js/notification-preferences.js`, `resources/js/profile-avatar-cropper.js`, dan modul wizard `supplier-register` (baca config dari `readAlpineConfig(this.$el)` + pindahkan `window.AdasiI18n.t(...)` / multi-statement validation ke method JS)
- **[MODIFY]** 20 file Blade di atas
- **[MODIFY]** `tests/Feature/FrontendAssetLoadingTest.php` (sesuaikan `test_login_controls_have_a_working_native_password_fallback` bila `:type` berubah ke getter `passwordInputType`, tetap assert `type="password"` native dan `aria-label`!).

#### Verification & Exit Criteria
```powershell
php artisan test tests/Feature/Auth tests/Feature/SupplierRegistration tests/Feature/UserAccountNavigationTest.php tests/Feature/UserLocalePreferencesTest.php tests/Feature/UserRegionalPreferencesTest.php tests/Feature/FrontendAssetLoadingTest.php
npm.cmd run test:js
```
- **Exit:** 0 hazard CSP di `auth/`, `layouts/`, `partials/`, `profile/`; seluruh tes Auth, 2FA, SSO, Profile, dan Supplier Registration lulus.

---

### Step C4 — Migrasi Alpine Domain Finance, GA, Employee & Payment Vouchers (14 file Blade) *(Paralel dengan C3 & C5)*
- **Model Tier:** Default | **Estimasi:** 1 hari
- **Cakupan File (14 file — 0 overlap dengan C3/C5):**
  - `finance/` (4): `approval-settings/index.blade.php` (5 inline `x-data`, 34 direktif), `dashboard.blade.php`, `drp/_mark_paid_modal.blade.php`, `ga-claims/show.blade.php`
  - `ga/` (6): `approvals/show.blade.php`, `claims/partials/completeness-panel.blade.php`, `claims/partials/entertainment-fields.blade.php` (53 direktif, 4 template literals), `claims/partials/upd-fields.blade.php` (66 direktif, 2 template literals), `employees/index.blade.php`, `settlements/form.blade.php`
  - `employee/` (2): `claims/create.blade.php`, `claims/show.blade.php`
  - `payment-vouchers/` (2): `create.blade.php` (72 direktif), `show.blade.php`

#### File Changes
- **[NEW]** `resources/js/alpine/finance-ga.js` (`adasiApprovalSettingsSection`, `adasiMarkPaidModal`, `adasiEmployeeAccountMode`, `adasiPaymentForecastBridge`)
- **[MODIFY]** `resources/js/ga-claim-form.js` & `resources/js/payment-voucher-form.js` (baca config via `readAlpineConfig(this.$el)`, tambah helper method `updLineCountLabel()`, `entertainmentSummaryLabel()`, `updItemName(rowIdx, field)`, `bankAccountOptionLabel(acc)`, `openEmployeeNoticeLabel()`, `focusRecordTab()` sehingga 0 template literal/global ref/arrow fn di Blade)
- **[MODIFY]** 14 file Blade di atas

#### Verification & Exit Criteria
```powershell
php artisan test tests/Feature/Finance/FinancialSecurityControlsTest.php tests/Feature/Finance/PaymentBatchSettlementTest.php tests/Feature/FinanceDrpPaidTest.php tests/Feature/Ga/AdvanceAndEntertainmentClaimTest.php tests/Feature/Ga/GaApprovalTest.php tests/Feature/Ga/GaAdvanceDeptHeadApprovalTest.php tests/Feature/PaymentVoucher/ManualPaymentVoucherWorkflowTest.php
npm.cmd run test:js
```
- **Exit:** 0 hazard CSP di `finance/`, `ga/`, `employee/`, `payment-vouchers/`; seluruh kalkulasi nominal GA/Entertainment/UPD/DRP tetap identik dan lulus test.

---

### Step C5 — Migrasi Alpine Domain Purchasing, Local Invoice, Supplier, Shipments & Admin (21 file Blade) *(Paralel dengan C3 & C4)*
- **Model Tier:** Default | **Estimasi:** 1.5 hari
- **Cakupan File (21 file — 0 overlap dengan C3/C4):**
  - `admin/` (5): `maintenance/_form.blade.php`, `menu-access/index.blade.php`, `menu-access/_left_pane.blade.php` (80 direktif), `menu-access/_tree_pane.blade.php` (139 direktif), `menu-access/_audit_dialog.blade.php` (35 direktif)
  - `purchasing/` (5): `comparison/_inter_supplier_content.blade.php`, `pr/_import.blade.php`, `pr/show.blade.php`, `supplier-audits/create.blade.php`, `supplier-audits/show.blade.php`
  - `local-invoices/` (1) & `local-supplier/` (2): `local-invoices/form.blade.php`, `local-supplier/supplier-audits/edit.blade.php`, `local-supplier/vendor-profile/_change_forms_flush.blade.php`
  - `supplier/` (6), `shipments/` (1), `supplier-audits/` (1): `supplier/goods-locations/index.blade.php`, `supplier/price-history/historical.blade.php`, `supplier/quotations/_summary_note.blade.php`, `supplier/shipments/_preshipment_form.blade.php` (**150 direktif — file Alpine terbesar!**), `supplier/shipments/create.blade.php`, `supplier/shipments/show.blade.php`, `shipments/_preshipment_detail.blade.php`, `supplier-audits/_answers-readonly.blade.php`

#### File Changes
- **[NEW]** `resources/js/alpine/procurement-admin.js` (`adasiMaintenanceForm`, `adasiMaintenanceModuleCounter`, `adasiPrInvitationRevoke`, `adasiSupplierAuditAssign`, `adasiAuditAnswersFilter`, `adasiTaxInvoiceMask`, `adasiGoodsLocationForm`)
- **[MODIFY]** `resources/js/psi-form.js` (pindahkan seluruh 14 multi-statement & 11 arrow/global handler dari `_preshipment_form.blade.php` ke method JS: `handleResetEvent($event)`, `locationDisplay(loc)`, `openManageLocationsWithDefault()`), `resources/js/pages/admin-menu-access.js`, `resources/js/supplier-audit-form.js`, `resources/js/vendor-change-form.js`
- **[MODIFY]** 21 file Blade di atas

#### Verification & Exit Criteria
```powershell
php artisan test tests/Feature/Procurement tests/Feature/LocalInvoice/LocalInvoiceScopeIsolationTest.php tests/Feature/SupplierDataIsolationTest.php tests/Feature/Supplier/SupplierPortalContextV2Test.php tests/Feature/DocumentChain/SmartPanelIsolationTest.php
npm.cmd run test:js
```
- **Exit:** 0 hazard CSP di seluruh 21 file; total seluruh **69 file Blade Alpine** bebas dari pola non-CSP.

---

### Step C6 — Switch Import ke `@alpinejs/csp`, Update `vite.config.js` & Verifikasi Runtime Browser
- **Model Tier:** Strongest (integrasi lintas semua modul + verifikasi runtime browser) | **Estimasi:** 0.5–1 hari
- **Context Brief:** Setelah C1–C5 hijau, barulah paket `alpinejs` diganti `@alpinejs/csp` (`^3.17.6`), `vite.config.js` diupdate, dan dilakukan uji runtime browser dengan CSP ketat (tanpa `'unsafe-eval'`) + audit `axe-core` WCAG 2.2 AA.

#### File Changes
- **[MODIFY]** [package.json](file:///c:/laragon/www/adasi_portal_supplier/package.json) & `package-lock.json`  
  Ganti `"alpinejs": "^3.4.2"` → `"@alpinejs/csp": "^3.17.6"` (`npm.cmd uninstall alpinejs; npm.cmd install --save-dev @alpinejs/csp@^3.17.6`).
- **[MODIFY]** [resources/js/app.js](file:///c:/laragon/www/adasi_portal_supplier/resources/js/app.js#L11)  
  ```js
  import Alpine from '@alpinejs/csp';
  ```
  Daftarkan `ui-primitives.js` dan lazy-load/register `alpine/auth-profile.js`, `alpine/finance-ga.js`, `alpine/procurement-admin.js` berdasarkan selector marker DOM (`hasMarker(...)`) sebelum `Alpine.start()` agar bundle awal tetap ringan.
- **[MODIFY]** [vite.config.js](file:///c:/laragon/www/adasi_portal_supplier/vite.config.js#L97)  
  Tambahkan `normalized.includes('/node_modules/@alpinejs/csp/')` di blok `portal-core` `manualChunks`.
- **[MODIFY]** `tests/Feature/Security/CspStaticMarkupComplianceTest.php`  
  Aktifkan assertion lengkap untuk memindai seluruh 470 Blade view dari 0 inline `on*=`, 0 arrow function di atribut Alpine, 0 template literal, 0 referensi global, 0 multi-statement, dan 0 inline `x-data="{ ... method() {} }"`.

#### Verification & Exit Criteria
```powershell
npm.cmd run build
npm.cmd run test:js
php artisan test tests/Feature/Security/CspStaticMarkupComplianceTest.php tests/Feature/FrontendAssetLoadingTest.php
```
- **Verifikasi Manual / Browser (DevTools Console + A11y):**
  1. Jalankan aplikasi lokal dengan `CSP_ENFORCE=true` (sementara tanpa `'unsafe-eval'` di Step C7 atau lewat header override browser) dan klik melalui 10 alur kritis di Chrome: Login/Password Toggle, Supplier Register Wizard, Sidebar/Navbar, Admin Menu Access, PR Create/Show, PO Show Dialogs, Negotiation Workspace/Chat, GA Claim (Entertainment + UPD), Advance Settlement, Local Invoice Form, dan Pre-Shipment Form.
  2. Pastikan **0 error** `Alpine Expression Error` dan **0 error** `Refused to evaluate a string as JavaScript` / `Refused to execute inline event handler` di Console.
  3. Jalankan cek keyboard-only (`Tab`, `Shift+Tab`, `Enter`, `Space`, `Escape`) + `axe-core` pada halaman utama & dialog untuk memastikan 0 pelanggaran baru WCAG 2.2 AA.

---

### Step C7 — Cabut `'unsafe-eval'` & `script-src-attr 'unsafe-inline'` di `AddSecurityHeaders` + Rollout Aman
- **Model Tier:** Default | **Mode:** `/orch-fix-defect` (RED→GREEN) | **Estimasi:** 0.5 hari

#### File Changes
- **[MODIFY]** [app/Http/Middleware/AddSecurityHeaders.php](file:///c:/laragon/www/adasi_portal_supplier/app/Http/Middleware/AddSecurityHeaders.php#L140-L167)
  ```php
  $directives = [
      "default-src 'self'",
      "base-uri 'self'",
      "object-src 'none'",
      'frame-ancestors '.($allowSameOriginFrame ? "'self'" : "'none'"),
      "form-action 'self'",
      "img-src 'self' data: blob:",
      "font-src 'self' data: https://cdn.jsdelivr.net",
      "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net",
      "script-src 'self' 'nonce-{$nonce}' https://cdn.jsdelivr.net https://challenges.cloudflare.com",
      "script-src-attr 'none'",
      "connect-src 'self' ws: wss: https://challenges.cloudflare.com https://*.pusher.com wss://*.pusher.com https://cdn.jsdelivr.net",
      "frame-src 'self' https://challenges.cloudflare.com blob:",
  ];
  ```
- **[MODIFY]** [tests/Feature/Auth/SecurityHeadersTest.php](file:///c:/laragon/www/adasi_portal_supplier/tests/Feature/Auth/SecurityHeadersTest.php#L75-L110)  
  Perbarui assertion:
  - `assertStringNotContainsString("'unsafe-eval'", $policy)`
  - `assertStringNotContainsString("script-src-attr 'unsafe-inline'", $policy)`
  - `assertStringContainsString("script-src-attr 'none'", $policy)`
  - `assertStringContainsString("script-src 'self' 'nonce-", $policy)`
- **[MODIFY]** [.github/workflows/tests.yml](file:///c:/laragon/www/adasi_portal_supplier/.github/workflows/tests.yml)  
  Tambahkan `tests/Feature/Security/CspStaticMarkupComplianceTest.php` ke daftar CI regression subset agar tidak pernah ada regresi inline `on*=` atau ekspresi Alpine non-CSP masuk kembali di PR mendatang.

#### Strategi Rollout Produksi cPanel (Keputusan K5)
1. Deploy rilis ke staging/produksi dengan `.env`: `CSP_ENFORCE=false` + `CSP_REPORT_URI=https://<endpoint-monitoring>` selama 3–7 hari kerja untuk memverifikasi 0 *CSP report* pada semua 8 role.
2. Setelah 0 pelanggaran nyata, ubah `CSP_ENFORCE=true` dan jalankan `php artisan config:cache`.
3. **Rollback instan tanpa deploy ulang kode:** ubah `.env` `CSP_ENFORCE=false` + `php artisan config:cache` (langsung turun ke *Report-Only*).

---

### Step C8 *(Opsional — Fase Lanjutan)*: Self-Host `chart.js`, `pusher-js`, & `laravel-echo` via Vite
- **Tujuan:** Menghapus `https://cdn.jsdelivr.net` sepenuhnya dari `script-src`, `style-src`, `font-src`, dan `connect-src` di `AddSecurityHeaders.php` (zero third-party script CDN kecuali Cloudflare Turnstile jika aktif).
- **Cakupan (7 file Blade **[V]**):**
  - `chart.js@4.5.1` di: `finance/dashboard.blade.php:413`, `finance/invoices/index.blade.php:303`, `purchasing/dashboard.blade.php:434`, `purchasing/comparison/_chartjs_loader.blade.php:6`, `qc/dashboard.blade.php:32`, `supplier/price-history/historical.blade.php:288`.
  - `pusher-js@8.4.0` & `laravel-echo@1.19.0` + `preconnect` di: `layouts/app.blade.php:411,1054,1055`.
- **Implementasi:** Pasang `chart.js`, `pusher-js`, `laravel-echo` sebagai `devDependencies` (di-bundle Vite sebagai lazy chunk `charts` dan `realtime` hanya saat marker DOM ada), hapus `<link rel="preconnect" href="https://cdn.jsdelivr.net">`, dan sesuaikan `FrontendAssetLoadingTest::test_static_cdn_scripts_and_styles_have_exact_versions_and_integrity()` serta `SecurityHeadersTest`.

---

## 6. Rencana Verifikasi Gabungan & Kriteria Selesai

### Automated Tests (Harus 100% Hijau Sebelum Merge)
```powershell
# Audit Dependensi
composer audit --locked --no-interaction
npm.cmd audit --package-lock-only

# Build & JS Unit Tests
npm.cmd run build
npm.cmd run test:js

# Static Style & Security/CSP Regression
vendor\bin\pint --test
php artisan test tests/Feature/Security/QuickWinsSecurityRegressionTest.php tests/Feature/Security/ArchitecturalSecurityRegressionTest.php tests/Feature/Security/CspStaticMarkupComplianceTest.php tests/Feature/Auth/SecurityHeadersTest.php tests/Feature/FrontendAssetLoadingTest.php

# Domain Regression Suites (Workstream 1 + 2)
php artisan test tests/Unit/NativeFileSecurityTest.php tests/Feature/DomainNativeFileSecurityTest.php tests/Feature/DetailExportSecurityTest.php tests/Feature/Auth tests/Feature/Finance/FinancialSecurityControlsTest.php tests/Feature/Finance/PaymentBatchSettlementTest.php tests/Feature/FinanceDrpPaidTest.php tests/Feature/Ga/AdvanceAndEntertainmentClaimTest.php tests/Feature/Ga/GaApprovalTest.php tests/Feature/Ga/GaAdvanceDeptHeadApprovalTest.php tests/Feature/QuotationAvailabilityTest.php tests/Feature/Procurement/ReferencePriceRulesManagementTest.php tests/Feature/DocumentChain/SmartPanelIsolationTest.php tests/Unit/TranslationParityTest.php tests/Unit/TranslationContentTest.php
```

### Checklist Verifikasi Manual (Browser + WCAG 2.2 AA)
- [ ] Header respons HTML produksi HTTPS memuat `Content-Security-Policy` tanpa `'unsafe-eval'` dan dengan `script-src-attr 'none'`, plus `upgrade-insecure-requests`.
- [ ] 0 error CSP & 0 `Alpine Expression Error` di Chrome DevTools Console lintas 8 role (`admin`, `purchasing`, `qc`, `finance`, `accounting`, `ga`, `employee`, `supplier` Import & Local).
- [ ] Navigasi keyboard penuh (`Tab`/`Shift+Tab`/`Enter`/`Space`/`Escape`) dan fokus balik (*focus return*) pada semua modal/drawer (`dialog`, `drawer`, `session-expired-modal`, `_mark_paid_modal`, `_negotiation_dialogs`) lulus tanpa focus trap macet.
- [ ] Halaman login tetap berfungsi native (`type="password"`) bila JS gagal/lambat, dengan `aria-label` tombol toggle password terjemahan EN/ID.
- [ ] Halaman error `401/403/404/405/419/429/500/503` tombol "Kembali"/"Muat Ulang" bekerja tanpa `onclick=`.

---

## 7. Protokol Mutasi Rencana & Review Gate

- **Plan Mutation Protocol:** Jika pada Step C3/C4/C5 ditemukan 1 file kompleks (mis. `supplier/shipments/_preshipment_form.blade.php` dengan 150 direktif atau `auth/supplier-register.blade.php` dengan 141 direktif) yang terlalu besar untuk 1 PR, pecah menjadi sub-step terpisah (`C5a`, `C5b`) dan catat di bagian revisi dokumen ini tanpa mengubah invariant exit criteria.
- **Anti-Pattern Gate (Dilarang Keras):**
  1. Dilarang menyisipkan `new Function(...)` atau `eval(...)` buatan sendiri di `resources/js/` untuk "mengakali" `@alpinejs/csp`.
  2. Dilarang menggunakan `x-html` tanpa sanitasi ketat (pertahankan `x-text` untuk semua string data/terjemahan).
  3. Dilarang menaikkan `openspout/openspout` ke `v5.x` selama runtime PHP lokal/cPanel belum PHP 8.4+.
  4. Dilarang menaikkan `vite` ke `8.x` di Workstream 1 tanpa evaluasi kompatibilitas `laravel-vite-plugin 3.x` + `@tailwindcss/vite` + plugin PostCSS kustom di `vite.config.js`.
  5. Dilarang memodifikasi `config/queue.php:47` (`after_commit => false`) atau memberlakukan maker-checker SoD pada single-actor Finance.
