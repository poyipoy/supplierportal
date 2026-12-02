# Rencana: Revisi Klaim Karyawan: Entertainment Sales, UPD, Advance Payment, Draft

> Status: FINAL untuk persetujuan. Asumsi berisiko sudah diverifikasi langsung di kode (Bagian 8b). Bahasa: Indonesia; identifier kode tetap Inggris.

## 1. Konteks

Permintaan 30 Nov 2026 untuk modul klaim karyawan (GA claim):

1. Ubah daftar tipe klaim: `Entertainment` menjadi `Entertainment Sales`, tambah `UPD Employee`, `UPD Sales`, `Advance Payment`.
2. Entertainment Sales memakai form nominatif khusus (referensi mockup "Reimburse Entertain Customer"). Setelah submit, voucher langsung terbit dan klaim masuk DRP Claim.
3. Advance Payment (uang muka) dengan dua kategori (Personal, Entertainment) dan pertanggungjawaban tiga skenario: sisa dana, kurang dana, balance.

Rencana ini dibangun di atas refactor yang belum di-commit di working tree: 124 file, migrasi `2026_11_30_000001` dan `2026_12_01_000001`. Refactor itu menambah role `employee`, klaim self-service (`employee.claims.*`, `qc.claims.*`), rekening karyawan ganda, satu voucher per klaim (`payment_vouchers.ga_claim_id` UNIQUE), dan DRP Claim (`DRP-CLM-`). Mockup HTML dan gambar hanya referensi, bukan patokan desain. Desain mengikuti DESIGN.md dan komponen `x-ui.*`.

## 2. Keputusan pengguna (sesi tanya-jawab, final)

| # | Topik | Keputusan |
|---|---|---|
| K1 | Waktu terbit voucher | Entertainment Sales dan permintaan Advance Payment yang diajukan karyawan/QC sendiri langsung READY_TO_PAY + voucher saat submit. Kontrol Finance pindah ke saat menyusun DRP, dengan aksi baru "Batalkan klaim & void voucher". |
| K2 | Input settlement | Karyawan mengisi total realisasi; sistem menghitung skenario. Untuk kategori Entertainment, realisasi = kolom "Nilai" pada form nominatif. |
| K3 | Relasi usaha | Teks bebas + saran dari riwayat relasi milik pengguna sendiri. Tidak ada master baru. |
| K4 | Business Travel | Tetap bisa dipilih. |
| K5 | Pengaman sebelum submit | Draft penuh. |
| K6 | Cakupan draft | Semua form: klaim self-service, settlement, dan modul Payment Voucher (termasuk voucher supplier/manual). |
| K7 | Advance terbuka | Pengajuan Advance Payment baru diblokir selama masih ada advance terbuka. |
| K8 | Laporan nominatif | Export XLSX untuk Finance masuk cakupan. |
| K9 | Jenis entertainment | Makan/jamuan, Hiburan, Olahraga/rekreasi, Cenderamata/bingkisan, Lainnya (keterangan wajib). Disimpan di config. |
| K10 | Umur draft | Disimpan sampai dibuang manual. Tidak ada penghapusan otomatis. |
| K11 | Penyimpanan draft | Tabel draft terpisah. `ga_claims`, `payment_vouchers`, dan state machine-nya tidak diubah untuk draft. |
| K12 | Baseline | Lanjut di atas working tree tanpa commit. Langkah 0 hanya mencatat baseline tes. |
| K13 | Label bahasa Indonesia | Istilah pengguna dipakai apa adanya di kedua locale. |
| K14 | Notifikasi Finance | Notifikasi in-app (lonceng + realtime) ke user Finance aktif saat settlement diajukan atau diajukan ulang, dan saat klaim voucher-langsung masuk DRP Claim. Bisa dimatikan lewat preferensi notifikasi. |

## 3. Asumsi kerja (koreksi bila salah)

- A1. Satu klaim Entertainment Sales = satu kegiatan entertainment; nominal klaim = "Nilai".
- A2. Satu advance kategori Entertainment = satu kegiatan, yang dicatat saat settlement.
- A3. Bukti:
  - Entertainment Sales minimal 1 berkas, maksimal 5.
  - Permintaan Advance Payment tanpa bukti wajib (belum ada pengeluaran).
  - Tipe lain mengikuti aturan HTTP saat ini (wajib).
  - Settlement wajib nota (boleh kosong bila realisasi = 0); skenario sisa dana juga wajib bukti transfer.
- A4. Finance/Purchasing/Admin boleh membuat settlement atas nama karyawan, untuk karyawan tanpa akun portal.
- A5. Verifikasi settlement dan aksi "Batalkan klaim & void voucher" hanya untuk Finance/Admin.
- A6. "Advance terbuka" = permintaan Advance Payment yang tidak CANCELLED dan settlement-nya belum COMPLETED, termasuk yang belum cair. Dengan begitu dua permintaan berturut-turut tetap terblokir.
- A7. Label "Entertainment Sales", "UPD Employee", "UPD Sales", dan "Advance Payment" sama di `lang/en` dan `lang/id` (istilah bisnis internal, sesuai UI Language Policy), dan dipin di `TranslationContentTest`.
- A8. Deskripsi voucher baru memakai label tipe berbahasa Inggris, karena PDF voucher adalah formulir English tetap (AGENTS.md, Formulir cetak bersama).
- A9. Rekening tujuan pengembalian dana diambil dari `config('finance.adasi_refund_account')`. Tidak ada rekening yang di-hardcode.
- A10. Tidak ada jurnal/GL (mockup LPJ menampilkan pratinjau jurnal; portal tidak punya chart of accounts).
  - Tidak ada batas waktu LPJ, scheduler, atau pengingat (dikonfirmasi, pertanyaan 15).
  - Daftar karyawan dan Finance menampilkan tanggal cair dan lama terbuka (hari).
  - Tanggal cair diambil dari `payment_groups.transfer_date` grup DRP, dengan fallback `ga_claims.paid_at`. `paid_at` adalah waktu sistem, bukan tanggal transfer.

## 4. Alur per tipe dan pengaju

| Tipe | Diajukan karyawan/QC (self-service) | Diajukan Finance/Purchasing/Admin (modul Payment Voucher) |
|---|---|---|
| Entertainment Sales | Langsung READY_TO_PAY + voucher, lalu DRP Claim | Langsung (perilaku sekarang) |
| Advance Payment (permintaan) | Langsung, setelah cek advance terbuka | Langsung, setelah cek advance terbuka |
| Business Travel, Reimburse/Claim, UPD Employee, UPD Sales | SUBMITTED, lalu verifikasi Finance, voucher, DRP | Langsung (perilaku sekarang) |
| Kekurangan dana (lahir dari settlement) | Personal: menunggu verifikasi Finance. Entertainment: langsung. | Sama |

Siklus advance (status tampilan turunan, tidak disimpan):

- Menunggu pencairan: READY_TO_PAY.
- Terbuka, perlu LPJ: PAID, dan settlement belum ada atau NEED_REVISION.
- LPJ diproses: settlement SUBMITTED atau AWAITING_PAYMENT.
- Selesai: settlement COMPLETED.

| Hasil settlement | Kondisi | Input tambahan | Personal | Entertainment |
|---|---|---|---|---|
| Sisa dana (REFUND) | realisasi < uang muka | tanggal transfer, bukti transfer, nota | Finance memverifikasi dana diterima, lalu COMPLETED | Sama |
| Kurang dana (SHORTFALL) | realisasi > uang muka | rekening tujuan, keterangan, nota | Klaim kekurangan SUBMITTED. Verifikasi Finance menyetujui klaim itu (voucher terbit), lalu DRP, PAID, COMPLETED. | Klaim kekurangan langsung READY_TO_PAY + voucher saat submit, lalu DRP, PAID, COMPLETED |
| Balance (BALANCED) | realisasi = uang muka | nota | Finance verifikasi, lalu COMPLETED | Sama |

## 5. Model data (migrasi baru, semua dengan `down()` yang menolak kehilangan data)

**M1 `rename_and_extend_ga_claim_types`.** Pola yang sama dengan `2026_10_07_000002`: expand, map, guard, contract, lewat `DB::statement` mentah dan `requireMysql()`.
- Expand ENUM `claim_type` menjadi lama + baru.
- `UPDATE ... SET claim_type='Entertainment Sales' WHERE claim_type='Entertainment'`.
- Guard: tidak boleh ada nilai di luar daftar final.
- Contract ke 6 nilai: `Entertainment Sales`, `Business Travel`, `Reimburse/Claim`, `UPD Employee`, `UPD Sales`, `Advance Payment`.
- `down()` melempar exception bila ada baris `UPD Employee`, `UPD Sales`, atau `Advance Payment`. Selain itu `down()` memetakan balik ke `Entertainment`.
- Snapshot teks lama (deskripsi voucher, notes histori) tidak diubah.

**M2 `create_advance_and_entertainment_tables`**

- `ga_claims` menerima:
  - `advance_category` ENUM(`PERSONAL`,`ENTERTAINMENT`) NULL.
  - `advance_claim_id` self-FK NULL. Diisi hanya pada klaim kekurangan dana dan menunjuk ke permintaan advance-nya.
  - CHECK: `claim_type='Advance Payment'` ⇔ `advance_category IS NOT NULL`. Kolom FK tidak dimasukkan ke CHECK; aturan `advance_claim_id` dijaga service + tes.
- `ga_entertainment_details` (1:1, `ga_claim_id` UNIQUE): menempel ke klaim Entertainment Sales, atau ke permintaan advance kategori Entertainment (diisi saat settlement).
  - Kolom: `given_on` (date), `entertainment_type` (key config), `entertainment_type_note`, `venue_name`, `venue_address`, `business_purpose`, `internal_participants`, `recorded_by` (FK users, untuk saran riwayat milik sendiri).
  - Tidak ada kolom nilai; nilai diambil dari `ga_claims.amount` atau `ga_advance_settlements.realization_amount` supaya tidak ada dua sumber.
- `ga_entertainment_relations`:
  - Kolom: `ga_entertainment_detail_id` (FK cascade), `relation_name`, `position`, `company_name`, `business_type`, `sort_order`.
  - Penyimpanan memakai replace-all di dalam transaksi.
- `ga_advance_settlements` (1:1, `advance_claim_id` UNIQUE):
  - Status dan hasil: `status` ENUM(`SUBMITTED`,`NEED_REVISION`,`AWAITING_PAYMENT`,`COMPLETED`); `outcome` ENUM(`REFUND`,`SHORTFALL`,`BALANCED`).
  - Nominal: `advance_amount` (snapshot), `realization_amount`, `difference_amount` (decimal 20,2).
  - Per hasil: `refund_transfer_date`, `shortfall_bank_account_id` (FK `employee_bank_accounts`), `shortfall_note`, `shortfall_claim_id` (FK UNIQUE, klaim kekurangan yang aktif).
  - Revisi: `remarks`, `revision_number`, `revision_reason`.
  - Aktor + waktu: submitted, verified, completed.
  - CHECK: hasil konsisten dengan nominal (REFUND: realisasi < uang muka; SHORTFALL: realisasi > uang muka; BALANCED: sama), `difference_amount` = selisih absolut, nilai ≥ 0, dan REFUND wajib `refund_transfer_date`.
- `ga_advance_settlement_histories`: `from_status`, `to_status`, `event`, `actor_id`, `notes`, `snapshot` JSON (nominal + hasil saat event), `created_at`.
- `ga_claim_documents` menerima `ga_advance_settlement_id` FK NULL.
  - Dokumen settlement tetap ber-`ga_claim_id` = permintaan advance, sehingga `GaClaimDocumentPolicy`, `ga-claim-documents.show`, dan `FileAccessGuard` tetap berlaku.
  - `document_type` baru: `settlement_receipt`, `refund_proof` (kolom varchar, tanpa perubahan enum).
  - `revision_number` = revisi settlement.

**M3 `create_form_drafts_tables`**

- `form_drafts`:
  - Kolom: `user_id` (pemilik), `form_key` (`ga_claim`, `ga_advance_settlement`, `payment_voucher`), `ga_claim_id` NULL (konteks draft settlement), `payload` JSON (whitelist per `form_key`, maksimal 64 KB), `summary`, `version` (optimistic lock), timestamps.
  - UNIQUE (`user_id`, `form_key`, `ga_claim_id`): satu draft settlement per pengguna per advance. Draft klaim/voucher boleh banyak, karena `ga_claim_id` NULL.
  - Model `FormDraft` memakai `HasHashids` (parameter `{draft}`).
- `form_draft_documents`:
  - Kolom: `form_draft_id` (FK cascade), `field`, `file_path` UNIQUE, metadata berkas, `file_inspection_id`, `uploaded_by`.
  - Berkas disimpan dengan profil inspeksi domain tujuan. Promosi menyalin `file_path` + `file_inspection_id` (lihat 8b).

Tidak ada perubahan skema untuk "Batalkan klaim & void voucher". Status `CANCELLED` sudah ada di ENUM, dan kolom `voided_*` sudah ada di `payment_vouchers`.

## 6. State machine dan aturan layanan

**Klaim (`GaClaimStatus`).** Satu transisi baru: `READY_TO_PAY → CANCELLED`. Transisi ini hanya lewat layanan pembatalan Finance/Admin, bila klaim tidak dipesan di batch DRP aktif (cek yang sama dengan `GaVerificationService::reverifyBank()`). Efeknya:
- Voucher GA di-void lewat jalur khusus GA (`status=CANCELLED`, `voided_*`, audit `ga_claim_voucher_voided`). `PaymentVoucherPolicy::void` tetap menolak void manual voucher GA.
- Notifikasi ke pengaju.
- Bila klaim itu klaim kekurangan dana, settlement-nya kembali ke `NEED_REVISION` dengan alasan yang sama.

**Klaim kekurangan dana selalu lahir READY_TO_PAY.** Klaim dibuat dan langsung disetujui (`approveClaimLocked()`: snapshot rekening + voucher VC) pada salah satu momen:
- Personal: saat Finance memverifikasi settlement.
- Entertainment: saat karyawan submit settlement.

Konsekuensinya, klaim kekurangan dana tidak pernah berstatus SUBMITTED atau NEED_REVISION. Rekening dan keterangan disimpan di settlement sampai klaim dibuat.

**Settlement**

| Dari | Aksi | Ke |
|---|---|---|
| (tidak ada) / NEED_REVISION | submit karyawan atau atas nama (`settle`) | SUBMITTED; khusus Entertainment + SHORTFALL langsung AWAITING_PAYMENT (klaim kekurangan + voucher dibuat dalam transaksi yang sama) |
| SUBMITTED | Finance setuju, hasil REFUND/BALANCED | COMPLETED |
| SUBMITTED | Finance setuju, hasil SHORTFALL (Personal) | AWAITING_PAYMENT (klaim kekurangan + voucher dibuat) |
| SUBMITTED | Finance minta revisi (alasan wajib) | NEED_REVISION |
| AWAITING_PAYMENT | Finance minta revisi / batalkan klaim kekurangan (harus belum masuk batch aktif) | NEED_REVISION (klaim kekurangan CANCELLED + voucher void) |
| AWAITING_PAYMENT | klaim kekurangan PAID (hook di `PaymentExecutionService::markGroupPaid`, transaksi yang sama) | COMPLETED |

**Aturan bersama**
- Nominal dihitung dengan `App\Support\Money`/BCMath; nilai dari browser hanya input realisasi.
- Klaim kekurangan dana tunduk pada `FinanceConfigurationGuard::amount(..., 'ga_claim_max_amount')`.
- Cek advance terbuka berjalan di bawah lock baris `employees` yang sudah dipakai `submitClaim`, sehingga dua submit bersamaan diserialisasi.
- Urutan lock di semua jalur, untuk mencegah deadlock: `employees` → `ga_claims` (id menaik: permintaan advance, lalu klaim kekurangan) → `ga_advance_settlements` → `form_drafts`.
- `markGroupPaid` mengunci klaim lalu settlement; ini sudah sesuai urutan tersebut.
- Submit dari draft mengunci baris draft. Berkas yang dipertahankan dipromosikan ke tabel dokumen domain, dan baris draft dihapus dalam transaksi yang sama. Berkas draft yang tidak dipakai dihapus setelah commit; berkas yang ditulis di percobaan yang rollback dibersihkan seperti pola saat ini.

## 7. Rute (penamaan `role.resource.action`, mengikuti grup yang sudah ada)

Nama rute sengaja ditaruh di bawah prefix yang sudah dipetakan di `MaintenanceModuleRegistry`, jadi tidak perlu key modul baru:
- `employee.claims.*`, `qc.claims.*`, `finance.ga-claims.*`, `purchasing.payment-vouchers.claims.*` → `staff.ga_claims`.
- `*.payment-vouchers.*` → `staff.payment_vouchers`.

**Draft memakai endpoint store yang sudah ada.** Tombol "Simpan draft" adalah submitter `name="intent" value="draft"`, dan "Ajukan" adalah `intent=submit`.
- `async-form-submit.js` sudah mengirim name/value submitter (`submitAsync`, baris 306-307), tetapi mengabaikan `formaction`. Karena itu dua URL tidak dipakai.
- Precedent: form lain sudah membawa intent draft lewat field input.
- FormRequest memakai aturan longgar saat `intent=draft` (tipe/panjang/berkas saja) dan aturan penuh saat `submit`.
- Hidden `draft` (hash) menandai draft yang sedang diedit.

Hasilnya: rute baru lebih sedikit, budget `uploads` yang sudah ada untuk `*.claims.store` dan `*.payment-vouchers.store` otomatis berlaku, dan registry yang berubah lebih sedikit.

| Area | Rute baru | Catatan |
|---|---|---|
| Self-service (`employee.`, `qc.`; `SelfServiceClaimController` + controller settlement baru) | `claims.relations.search` (GET), `claims.drafts.edit` (GET `{draft}`), `claims.drafts.destroy` (DELETE `{draft}`), `claims.drafts.documents.show` (GET `{draft}/{draftDocument}`), `claims.settlement.create` (GET `{claim}`), `claims.settlement.store` (POST `{claim}`, intent draft/submit), `claims.settlement.draft.destroy` (DELETE `{claim}`) | Akhiran `.search` masuk budget `search`. `claims.settlement.store` ditambahkan ke budget `uploads` di `LimitOperationalRequests`. |
| Modul Payment Voucher (`purchasing.`, `finance.`; trait `HandlesManualPaymentVouchers`) | `payment-vouchers.drafts.{edit,destroy,documents.show}`, `payment-vouchers.relations.search`, `purchasing.payment-vouchers.claims.settlement.{create,store,draft.destroy}` | `payment-vouchers.store` menerima `intent`. Draft voucher mencakup payee supplier/manual/karyawan. |
| Finance (`role:finance,admin`, `FinanceGaClaimController`) | `finance.ga-claims.settlement.{create,store,draft.destroy}`, `finance.ga-claims.settlement.verify` (POST: setuju/revisi), `finance.ga-claims.cancel` (POST: batalkan klaim & void voucher), `finance.ga-claims.nominative-export` (POST, dispatch async) | Export didaftarkan ke budget `exports`, allowlist `ExportDispatcher`, `LIST_EXPORT_CLASSES`, dan `ExportDefinitions` (Tier 2, format saja; preseden `finance.local-invoices`). |

Registry yang wajib diperbarui:
- `DecodeHashids::HASHED_PARAM_KEYS` untuk `draft` dan `draftDocument`.
- `config/portal_sessions.php` untuk setiap halaman GET berparameter (`drafts.edit`, `settlement.create`).
- Klasifikasi `WorkspaceShell` beserta `WorkspaceShellRouteClassificationTest`: dokumen = `*.documents.show` (non-shell), JSON search tidak di-wrap.
- `RouteContractTest` bila ada kontrak role baru.
- `page_registry`/sidebar tidak berubah, karena tidak ada menu baru. Draft dan settlement diakses dari halaman daftar dan detail klaim.

## 8. UI, aksesibilitas, dan copy

**Design Read:** form operasional ERP yang padat untuk karyawan dan Finance, memakai bahasa visual ADASI (token `--md-*`/`--ui-*`, komponen `x-ui.*`, DESIGN.md §6.3). Dial: ENERGY 1, RHYTHM 1, MOTION 1.

Alasan setiap dial:
- ENERGY 1: ERP enterprise; DESIGN.md melarang dekorasi.
- RHYTHM 1: section seragam itu disengaja, karena operator mengenali pola form yang sama.
- MOTION 1: hanya transisi yang sudah ada.

Arah desain berasal dari DESIGN.md (R-37 terpenuhi). Aksen satu-satunya adalah tombol primer pada action bar.

**Form klaim (`employee/claims/create` dan mode edit draft; partial yang sama dipakai di `payment-vouchers/create` untuk payee karyawan)**

Layout:
- Kolom kiri: section form.
- Kolom kanan: panel sticky.
- Mengikuti preseden `local-invoices/form.blade.php:421-505`. Panel tidak boleh menutupi konten (DESIGN.md §10).

Pemilih tipe klaim:
- `<select>` biasa, karena ada 6 opsi (lebih dari 5, jadi select).
- Section per tipe dibungkus `<fieldset :disabled>` + `x-show`. Field tipe yang tidak aktif tidak terkirim, tidak bisa difokus, dan nilainya tetap tersimpan saat pengguna berganti tipe.

Section khusus Entertainment Sales:
1. **Pemberian entertainment.** Field:
   - Tanggal pemberian (`x-ui.date-picker`, tidak boleh lewat hari ini).
   - Jenis (select dari config). Bila "Lainnya" dipilih, muncul field keterangan yang wajib diisi.
   - Nama tempat.
   - Alamat lengkap (`<textarea autocomplete="off">`, karena ini alamat tempat, bukan alamat pengguna).
   - Nilai (Rp).
   - Keterangan/tujuan bisnis.
2. **Relasi usaha yang dijamu.**
   - Kotak pencarian riwayat relasi milik sendiri (`x-ui.searchable-select` remote). Memilih satu saran menambah baris yang sudah terisi.
   - Tabel `<table>` dengan `<th scope="col">`: Nama relasi, Jabatan, Perusahaan, Jenis usaha, Aksi.
   - Tombol "Tambah relasi". Batas 20 baris.
   - Field "Peserta internal" (opsional).
3. **Bukti.** `x-ui.file-upload` multiple, maksimal 5 berkas.

Panel kanan "Kelengkapan data nominatif":
- 10 butir sesuai kolom daftar nominatif.
- Status ditulis sebagai teks "Terisi" atau "Belum diisi" + ikon `aria-hidden`, jadi tidak bergantung pada warna.
- Nada netral sebelum ada interaksi.
- Ringkasan "8 dari 10 kolom terisi" diumumkan lewat satu live region `polite`, hanya saat `change`/`blur`, tidak per ketikan.
- Tombol submit **tidak** dinonaktifkan. Server tetap otoritatif, dan respons 422 menampilkan ringkasan error yang bertaut ke field (pola `data-async-submit`, fokus pindah ke ringkasan). Catatan panel: "Semua kolom wajib terisi sebelum klaim diajukan."

Section khusus Advance Payment:
- Kategori: dua radio dalam `<fieldset><legend>` (Personal, Entertainment).
- Tujuan penggunaan.
- Nominal uang muka.
- Bila karyawan masih punya advance terbuka, tampilkan pemberitahuan sejak awal dengan tautan ke advance tersebut. Server tetap menolak bila pemberitahuan diabaikan.

Action bar sticky:
- Kiri: "Batal".
- Kanan: "Simpan draft" (sekunder) dan tombol primer.
- Label tombol primer mengikuti tipe: "Ajukan klaim", atau "Ajukan & terbitkan voucher" untuk tipe yang vouchernya langsung terbit (K1).
- Tipe voucher-langsung menampilkan dialog konfirmasi `AdasiAlert.confirm` dengan nominal, rekening tujuan, dan kalimat "Voucher langsung terbit dan klaim masuk DRP Claim."

**Form pertanggungjawaban (settlement)**

Header: "Pertanggungjawaban Advance Payment", nomor advance, dan status chip.

Blok referensi `<dl>`: kategori, tanggal cair, nominal uang muka, rekening pencairan.

Input realisasi:
- Personal: satu input "Total realisasi (sesuai nota)".
- Entertainment: partial nominatif; "Nilai" menjadi realisasi.

Hasil turunan ditampilkan di satu `role="status"`, misalnya "Sisa dana Rp 750.000 wajib dikembalikan ke rekening perusahaan."

Sub-form hasil (`<fieldset>` dengan legend, nonaktif bila tidak berlaku):
- **Sisa dana:** rekening perusahaan dari config, tanggal transfer (`x-ui.date-picker`), bukti transfer (maksimal 2 berkas).
- **Kurang dana:** rekening tujuan (`x-ga.claim-bank-picker`) dan keterangan.
- **Balance:** tanpa input tambahan.

Nota pengeluaran: `x-ui.file-upload` multiple, maksimal 10 berkas.

Action bar: "Simpan draft" dan "Ajukan pertanggungjawaban". Untuk Entertainment dengan kurang dana, ada konfirmasi "Voucher kekurangan dana langsung terbit."

**Halaman Finance (`finance/ga-claims/show`)**
- Card "Data nominatif".
- Card "Advance & pertanggungjawaban": status turunan, nominal, hasil, dokumen per revisi, dan riwayat.
- Panel "Verifikasi pertanggungjawaban" dengan aksi "Setujui" dan "Minta revisi" (alasan wajib).
- Aksi "Batalkan klaim & void voucher": hanya untuk READY_TO_PAY yang belum masuk batch aktif, dengan alasan wajib dan dialog konfirmasi.

**Daftar**
- Index klaim karyawan dan tab "Klaim Karyawan" punya section "Draf saya" dengan kolom jenis form, terakhir diubah, dan aksi "Lanjutkan" / "Buang draft". Membuang draft memakai konfirmasi.
- Chip tipe menampilkan kategori, misalnya "Advance Payment · Personal".
- Status pertanggungjawaban ikut tampil.
- Kandidat DRP Claim menampilkan tipe, penanda advance/kekurangan dana, dan tautan ke detail, supaya Finance bisa memeriksa sebelum memasukkan klaim ke batch.

**Aksesibilitas (WCAG 2.2 AA)**
- Setiap input baris relasi punya label tersembunyi yang menyebut kolom dan nomor baris, misalnya "Nama relasi, baris 2".
- Tombol hapus berlabel "Hapus relasi baris 2" dengan target sentuh minimal 24×24 px.
- Setelah "Tambah relasi", fokus pindah ke input pertama baris baru. Setelah hapus, fokus pindah ke baris berikutnya atau ke tombol tambah, lalu live region mengumumkan perubahan.
- Nominal memakai `inputmode="decimal"`; regex server tetap berlaku.
- Kontras memakai token (`on-surface-variant` untuk teks sekunder); status chip dari `StatusHelper`.
- Semua kontrol bisa dioperasikan dengan keyboard, dan dialog bisa ditutup dengan Escape (komponen `AdasiModal`/`AdasiAlert` yang sudah ada).
- String JS baru dibangun di Blade dan dikirim ke komponen Alpine (pola `payment-vouchers/create.blade.php:43-55`), karena kamus JS global sudah melewati 16 KiB.

**Copy:** tanpa em dash, tanpa emoji, tanpa ikon dekoratif. CTA menyebut aksi yang terjadi ("Ajukan & terbitkan voucher", "Simpan draft", "Buang draft", "Ajukan pertanggungjawaban").

## 8b. Hasil verifikasi asumsi berisiko terhadap kode

Agent review adversarial berhenti karena batas pemakaian, jadi butir-butirnya diperiksa langsung di kode.

| Asumsi | Bukti | Dampak ke rencana |
|---|---|---|
| Tombol draft bisa memakai `formaction` | `resources/js/async-form-submit.js:306-316`: submitter name/value ikut terkirim, URL selalu dari `form.getAttribute('action')` | Pakai `intent=draft\|submit` pada endpoint yang sama. JS bersama tidak diubah. |
| Berkas draft bisa dipromosikan ke tabel dokumen domain | `app/Services/FileSecurity/FileAccessGuard.php:54-70`: berkas terbaca bila `file_inspection_id` ada, `inspection.file_path === document.file_path`, dan ukuran + SHA-256 cocok. Baris baru tanpa inspeksi dinilai ERROR dan menghasilkan 404 (`:30-33`). | Promosi wajib menyalin `file_path` + `file_inspection_id` apa adanya, tanpa memindah berkas. Berkas draft disimpan lewat `storeUpload` dengan profil domain tujuan (`ga`/`payment_voucher`), sehingga batas tipe/ukuran sudah berlaku sejak draft. |
| Berkas yang dipertahankan dari dua uploader dalam satu form | `resources/views/components/ui/file-upload.blade.php:66-73`: semua uploader mengirim `kept_document_ids[]` global | ID diberi prefix sumber (`d:<id>` dokumen draft, `g:<id>` dokumen GA revisi sebelumnya). Server memvalidasi kepemilikan tiap ID dan memakai `field`/`document_type` milik dokumen itu (pola `ResubmitLocalInvoiceRequest::dropSupersededKeptDocuments()`). |
| Saran relasi remote membawa data baris | `resources/js/searchable-select.js:285-300` (`addSuggestion`) tidak menyalin `dataset`, padahal opsi lokal menyalinnya (`:93`, `:161-164`) | Tambah penyalinan `dataset` di `addSuggestion`, plus tes di `tests/js/searchable-select.test.mjs`. Komponen form membaca `dataset` dari opsi terpilih saat event `change`. |
| CHECK constraint berdampingan dengan FK | Preseden `2026_10_14_000004_add_ordered_and_acceptance_fields_to_pr_item_awards.php:47-51` (`ALTER TABLE ... ADD CONSTRAINT ... CHECK` lewat `DB::statement`; kolom FK tidak dimasukkan ke CHECK) | Pola yang sama dipakai untuk M2. |
| Titik hook pembayaran | `PaymentExecutionService::markGroupPaid` adalah satu-satunya jalur GA ke PAID (`markEntireBatchPaid` memanggilnya per grup) | Hook dipanggil tepat setelah transisi klaim ke PAID, bila `advance_claim_id` terisi, di transaksi yang sama. |
| Otorisasi dokumen settlement | `GaClaimDocumentPolicy`: Finance/Purchasing/Admin boleh semua; employee/QC hanya milik sendiri via `GaClaim::isOwnedByUser` | Dokumen settlement tetap ber-`ga_claim_id` = permintaan advance. Tes: pemilik 200, karyawan lain 403. |
| Pemilik klaim kekurangan dana | `isOwnedByUser` memakai `submitted_by` atau `employee.user_id` | Klaim kekurangan yang dibuat saat verifikasi Finance memakai `submitted_by` = pengaju settlement, bukan aktor Finance. Aktor Finance tercatat di `finance_verified_by` dan histori. |
| Draft voucher tidak bisa disimpan di `payment_vouchers` | `voucher_number`, nominal, dan snapshot NOT NULL (`2026_11_11_000004`) | Sudah sesuai K11. `ManualPaymentVoucherService::issue()` saat ini hanya menerima satu `UploadedFile`, jadi perlu diperluas untuk dokumen draft yang dipromosikan. |
| Struk TT-GA mencetak `claim_type` mentah | `resources/views/pdf/ga-claim-receipt.blade.php:57` | Ganti dengan label English (`trans(..., 'en')`) di Langkah 2. |

## 9. Langkah eksekusi (blueprint; setiap langkah bisa dikerjakan tanpa membaca langkah lain)

Urutan dependensi: 0 → 1 → 2 → 3 → 4 → 5 → 6 → 7 → 9. Langkah 8 bisa berjalan setelah 5, paralel dengan 6 dan 7. Langkah 1b tidak bergantung pada langkah lain.

Keputusan pengguna: tidak ada commit sebelum mulai. Karena itu setiap langkah melaporkan daftar file yang disentuh dan hasil tes aktual, supaya diff fitur bisa dibedakan dari refactor yang sudah ada.

**Langkah 0. Baseline (tanpa mengubah kode)**
- Cek dulu bahwa tidak ada proses `artisan test`/phpunit lain yang memakai `adasi_portal_test`.
- Jalankan `TestingEnvironmentDatabaseSafetyTest`.
- Jalankan suite terkait: `tests/Feature/Ga`, `GaClaimWorkflowTest`, `GaClaimCanonicalizationTest`, `GaClaimTypeMigrationTest`, `tests/Feature/PaymentVoucher`, `FinanceDrpCandidatesTest`, `FinanceDrpPaidTest`, `UnifiedPaymentEngineTest`, `Finance/PaymentBatchTransferExportTest`, `RegionalGaClaimDisplayTest`, `WaveTwoTransitionMatrixTest`.
- Jalankan tes registry: `MaintenanceModuleRegistryTest`, `PortalSessionRegistryCompletenessTest`, `WorkspaceShellRouteClassificationTest`, `RouteContractTest`, `HashidUrlSecurityTest`.
- Jalankan tes i18n: `TranslationParityTest`, `TranslationContentTest`, `LocalizationPerformanceTest`.
- Jalankan tes JS: `payment-voucher-form`, `app-lazy-modules`, `searchable-select`, `submit-guard`, `async-*`.
- Selesai bila: daftar kegagalan yang sudah ada tercatat. Dugaan awal: `LocalizationPerformanceTest`, karena kamus JS sudah lebih dari 16 KiB, dan ledger copy yang memang merah di baseline.

**Langkah 1. Konsolidasi tanpa perubahan perilaku (orch-refine-code)**
- Tambahkan tes karakterisasi bila cakupan tipis.
- Satukan validasi resubmit: `HandlesManualPaymentVouchers::resubmitClaim` (validasi inline) dan `FinanceGaClaimController::resubmit` memakai `ResubmitGaClaimRequest`, hanya bila aturannya identik.
- Pindahkan helper uang JS (`parseDecimalToCents`, `formatIdrCents`) ke modul bersama. `payment-voucher-form.js` me-re-export-nya, jadi tes lama tetap lulus.
- Selesai bila: semua tes yang hijau di baseline tetap hijau.

**Langkah 1b. Perbaikan cacat di file yang akan disentuh**
- Urutan prefix Tailwind salah di `employee/claims/create.blade.php:87` dan `ga/employees/index.blade.php` (`hover:tw:` seharusnya `tw:hover:`).
- Selesai bila: class muncul di CSS hasil `npm.cmd run build` dan kartu rekening terpilih ter-highlight.

**Langkah 2. Tipe klaim**
- Kerjakan migrasi M1.
- Konstanta `GaClaim`: tipe baru, `CLAIM_TYPES`, `claimTypeLabel()`.
- Tambah key lang en/id dengan label identik, dipin di `TranslationContentTest`.
- Aturan bukti wajib dipindah dari Entertainment ke Entertainment Sales.
- Deskripsi voucher memakai label English.
- Tes yang diperbarui: `GaClaimCanonicalizationTest:106`, `GaClaimTypeMigrationTest:62` (+ tes migrasi M1 di grup `schema-migration`), `LocalizationLocalRenderingTest:99-110`, `WaveTwoTransitionMatrixTest:270`, `payment-voucher-form.test.mjs:86-88`.
- Selesai bila: 6 tipe tampil di semua select/filter (form karyawan, modul voucher, tab klaim, DRP Claim), dan baris Entertainment lama terbaca sebagai Entertainment Sales.

**Langkah 3. Batalkan klaim & void voucher (Finance)**
- Transisi `READY_TO_PAY → CANCELLED`.
- Layanan pembatalan: cek reservasi DRP di bawah lock, void voucher GA, audit, notifikasi `ga_claim.cancelled`, label event.
- Ability `cancelReadyToPay`, rute `finance.ga-claims.cancel`, panel di `finance/ga-claims/show`.
- Tes:
  - Ditolak bila klaim sudah di batch aktif.
  - Ditolak untuk Purchasing/karyawan (403).
  - Voucher berubah CANCELLED, audit tercatat, `createGaBatch` tidak lagi memilih klaim itu.
  - Race dengan `createGaBatch` lewat worker subprocess (pola `tests/Support/local-invoice-concurrency-worker.php`).

**Langkah 4. Infrastruktur draft**
- Migrasi M3, model `FormDraft` (hashids) + `FormDraftPolicy` (hanya pemilik), `FormDraftService` (save/discard/promote, whitelist payload per `form_key`).
- Tombol "Simpan draft" = submitter `intent=draft` pada endpoint store yang sama. FormRequest memakai aturan longgar saat draft.
- ID berkas yang dipertahankan diberi prefix sumber (`d:`/`g:`).
- Pasang draft di form klaim generik dan form Payment Voucher (payee supplier/manual/karyawan), lengkap dengan section "Draf saya".
- Promosi berkas di `GaClaimService::submitClaim` dan `ManualPaymentVoucherService::issue`.
- Tes:
  - IDOR: draft pengguna lain menghasilkan 404/403.
  - Draft tidak pernah muncul di daftar Finance, DRP, maupun hitungan.
  - Nomor CLM/VC hanya terbit saat submit.
  - Submit ganda dari draft yang sama hanya menghasilkan satu dokumen.
  - Buang draft menghapus berkas setelah commit.
  - Rollback membersihkan berkas.

**Langkah 5. Entertainment Sales**
- Bagian entertainment dari M2, plus `GaEntertainmentDetailWriter`.
- Aturan kondisional di `StoreGaClaimRequest` / `StoreManualPaymentVoucherRequest`: 10 kolom, relasi 1 sampai 20, "Lainnya" wajib keterangan, bukti 1 sampai 5.
- Voucher langsung untuk self-service.
- Endpoint saran relasi (riwayat sendiri, minimal 2 karakter, maksimal 20 hasil).
- `addSuggestion` di `searchable-select.js` diubah supaya menyalin `dataset`, plus tes JS.
- Partial Blade + modul `resources/js/ga-claim-form.js` (lazy, didaftarkan di `app.js` dan `tests/js/app-lazy-modules.test.mjs`), panel kelengkapan, dan tampilan detail karyawan/Finance.
- Notifikasi K14 `ga_claim.drp_ready` ke Finance aktif saat klaim voucher-langsung terbit.
  - Event key deterministik: `ga-claim:drp-ready:{claim}:{user}`.
  - Entri baru di `config/notification_preferences.php` supaya bisa dimatikan per user.
  - Domain GLOBAL (prefix `ga_claim.` di `NotificationDomain`).
  - URL dari `NotificationUrlResolver`.
- Tes: validasi per kolom, isolasi saran antar-pengguna, voucher langsung + notifikasi Finance (sekali per user, menghormati preferensi), draft dengan baris relasi, dan tes JS untuk helper baris/kelengkapan.

**Langkah 6. Permintaan Advance Payment**
- Kolom `advance_category`/`advance_claim_id` + CHECK.
- Section form, voucher langsung, dan blok advance terbuka.
- Status turunan di daftar dan detail; penanda di kandidat DRP.
- Tes: blokir advance kedua (termasuk yang belum cair), dan race dua koneksi untuk karyawan yang sama yang menghasilkan tepat satu sukses.

**Langkah 7. Settlement**
- Sisa M2 (settlement, histori, FK dokumen) + enum status/hasil (pola `GaClaimStatus` + `StatusHelper` + `lang/*/status.php`).
- `GaAdvanceSettlementService` dan hook di `markGroupPaid`.
- Form settlement self-service dan atas nama, dengan draft.
- Panel verifikasi Finance; instruksi rekening dari config.
- Notifikasi:
  - Ke Finance: `ga_settlement.submitted` (submit dan resubmit; key `ga-settlement:submitted:{settlement}:{revision}:{user}`).
  - Ke pengaju: `ga_settlement.verified`, `ga_settlement.revision_requested`, `ga_settlement.completed`.
- Tes:
  - 3 hasil × 2 kategori.
  - Revisi lalu resubmit.
  - Batalkan klaim kekurangan, lalu settlement kembali ke NEED_REVISION.
  - Klaim kekurangan PAID membuat settlement COMPLETED.
  - Race: submit settlement vs pembatalan Finance vs `markGroupPaid`.
  - Matriks otorisasi.

**Langkah 8. Export daftar nominatif**
- `GaEntertainmentNominativeExport` + definisi Tier 2 + allowlist dispatcher.
- Rute POST + form di tab Klaim Karyawan (Finance/Admin).
- Kolom: Tanggal, Tempat, Alamat, Jenis, Nilai, Nama relasi, Jabatan, Perusahaan, Jenis usaha, Keterangan, No. klaim, Karyawan. Satu baris per relasi; nilai hanya di baris pertama tiap kegiatan.
- Tes mengikuti gerbang di `docs/guides/ADVANCED-EXPORT-DEVELOPMENT.md` §5: heading en/id, sanitizer formula, filter, otorisasi, batas baris.

**Langkah 9. Registry, dokumentasi, verifikasi penuh**
- Registry dari Bagian 7.
- Dokumentasi:
  - AGENTS.md: bagian GA (tipe, alur, draft, settlement, pembatalan; pembalikan keputusan 7 Okt 2026), peta skema, jumlah policy/model hashid, dan baris role `employee` yang sudah basi.
  - Quick reference CLAUDE.md.
  - Catatan drift `context.md`.
  - Salinan rencana ini ke `docs/plans/`.
- Jalankan `graphify update .`.
- Jalankan verifikasi penuh (Bagian 10).

## 10. Verifikasi

- **Per langkah:**
  - Tes terarah: `php artisan test --filter=<Test>`.
  - `php -l <file>`, `vendor/bin/pint --test <file>`.
  - `node --test tests/js/<file>.test.mjs` (file eksplisit).
  - Untuk perubahan Blade/CSS/JS: `npm.cmd run build`, lalu `php artisan view:cache` dan `php artisan route:list --no-ansi`.
  - `git diff --check`.
- **Akhir:**
  - `composer test:parallel` (Parallel lalu Serial).
  - Tes migrasi grup `schema-migration` hanya di `adasi_portal_test`. Tidak pernah `migrate` pada DB aplikasi.
- **Browser** (database seed terpisah + `artisan serve`). Click-through dengan keyboard saja dan tema gelap/terang, dengan bukti per elemen (antislop R-35):
  - Karyawan: submit Entertainment Sales (simpan, buka, dan buang draft; tambah/hapus/sarankan relasi; panel kelengkapan; dialog konfirmasi), lalu voucher dicetak.
  - Advance: permintaan, blokir advance kedua, dan settlement untuk 3 hasil × 2 kategori.
  - Finance: setuju, revisi, batalkan & void, susun DRP, mark paid, lalu settlement COMPLETED; jalankan export.
- **Belum terverifikasi sampai benar-benar dijalankan:** MariaDB 11.4 (CI `deep`), staging, Excel desktop, screen reader nyata.

## 11. Risiko dan mitigasi

| Risiko | Mitigasi |
|---|---|
| Voucher langsung untuk pengajuan karyawan melemahkan kontrol sebelum bayar | Aksi pembatalan Finance; Finance memeriksa saat menyusun DRP; batas `ga_claim_max_amount`; draft + dialog konfirmasi; audit |
| Diff bercampur dengan refactor yang belum di-commit | Baseline Langkah 0; laporan file per langkah |
| ENUM + CHECK berbeda perilaku di MySQL 8.0 vs MariaDB 11.4 | Kolom FK tidak masuk CHECK; CI `deep` menjalankan kedua engine |
| Promosi berkas draft ditolak `FileAccessGuard` | Terverifikasi (8b): salin `file_path` + `file_inspection_id`; tes unduh setelah promosi untuk setiap tabel dokumen |
| Kamus JS global sudah lewat 16 KiB | String JS baru per halaman |
| Detail regulasi pajak (nomor lampiran SPT) tidak dikarang | Copy netral: "daftar nominatif biaya entertainment"; Finance mengonfirmasi kolom export |
