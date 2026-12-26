# Audit teks portal ADASI berdasarkan ASD-STE100 Indonesian

Tanggal audit 23 Desember 2026.

## Cakupan dan hasil pemeriksaan

Seluruh berkas kamus aplikasi kedua locale dibaca melalui PHP. Pemindai proyek dijalankan pada Blade, JavaScript, controller, service, notifikasi, model, impor, ekspor, job dan konfigurasi. ASD-STE100 Indonesian merupakan adaptasi penulisan teknis. Audit menerapkan antislop untuk teks antarmuka kedua locale.

| Locale | Jumlah teks | Usulan ditinjau | Perlu tinjau konteks | Tidak terjaring aturan otomatis |
|---|---:|---:|---:|---:|
| id | 12,920 | 45 | 205 | 12,670 |
| en | 12,920 | 0 | 82 | 12,838 |

Pemindai menemukan 58,569 kandidat literal dan 15,096 referensi terjemahan. Sebanyak 43,560 kandidat telah diklasifikasikan oleh aturan pemindai, sedangkan 15,009 memerlukan peninjauan konteks.

Penyaringan otomatis mencakup seluruh inventaris kamus. Status tanpa temuan otomatis belum membuktikan kepatuhan semantik. Referensi dihitung dari pemanggilan statis; key dinamis mungkin tetap aktif walaupun hitungan nol. Hasil pemindai dapat memuat kode, istilah bisnis dan data protokol yang perlu dipertahankan. Audit browser lintas role serta penilaian semantik satu per satu seluruh inventaris belum dilakukan.

## Temuan dengan usulan perbaikan

| Lokasi (file dan key) | Teks asli | Usulan | Alasan |
|---|---|---|---|
| lang/id/admin.php / copy.an_error_occurred_while_saving_the_user_please_try_again | Terjadi kesalahan saat menyimpan pengguna. Silakan coba lagi. | Gagal menyimpan pengguna. Silakan coba lagi. | Pesan kesalahan langsung |
| lang/id/admin.php / copy.an_error_occurred_while_updating_the_user_please_try_again | Terjadi kesalahan saat memperbarui pengguna. Silakan coba lagi. | Gagal memperbarui pengguna. Silakan coba lagi. | Pesan kesalahan langsung |
| lang/id/auth.php / feedback.stale_challenge | Tantangan masuk ini sudah tidak berlaku. | Permintaan verifikasi masuk ini sudah tidak berlaku. | Istilah konkret |
| lang/id/auth.php / failed | Kredensial ini tidak sesuai dengan data kami. | Data masuk tidak sesuai dengan catatan kami. | Istilah mudah dipahami; tetap menyembunyikan penyebab spesifik |
| lang/id/auth.php / password | Kata sandi yang diberikan salah. | Kata sandi salah. | Kata berlebih |
| lang/id/auth.php / confirm.wait | Kata sandi Anda telah dikonfirmasi. Tunggu sementara kami melanjutkan. | Kata sandi sudah dikonfirmasi. Tunggu hingga proses berlanjut. | Kalimat singkat |
| lang/id/customization.php / reset_dashboard_help | Panel dashboard portal ini kembali ke urutan dan visibilitas default. Pengaturan lain tidak berubah. | Urutan panel dan panel yang ditampilkan kembali ke pengaturan bawaan dashboard portal ini. Pengaturan lain tetap sama. | Konkret |
| lang/id/documents.php / sync.legacy_endpoint_blocked | Purchase order ini menggunakan dokumen kepabeanan berbasis pengiriman. Pilih dokumen pengiriman secara spesifik untuk memperbarui status. | Purchase order ini menggunakan dokumen kepabeanan per pengiriman. Pilih dokumen pengiriman yang ingin Anda perbarui statusnya. | Rujukan konkret |
| lang/id/documents.php / sync.po_read_only_use_shipment | Perubahan status dokumen bersifat baca-saja (read-only) di menu Purchase Orders. Buka halaman detail Shipment untuk memperbarui status dokumen. | Anda hanya dapat melihat status dokumen di menu Purchase Orders. Buka detail Shipment untuk memperbarui status. | Tindakan dan lokasi jelas |
| lang/id/ga.php / validation.basic_role | Hanya GA atau Admin yang dapat melakukan verifikasi dasar. | Hanya GA atau Admin yang dapat menjalankan verifikasi dasar. | Pertahankan istilah tahap verifikasi dasar |
| lang/id/js.php / local_import.stale_progress | Progres belum diperbarui baru-baru ini. Jumlah terakhir tetap ditampilkan sementara status import masih diperiksa. | Progres belum diperbarui. Jumlah terakhir tetap tampil selama status impor masih diperiksa. | Hilangkan pengulangan waktu |
| lang/id/menu_access.php / subtitle | Atur baseline akses menu per role dan override khusus per akun di seluruh portal. | Atur akses menu bawaan tiap role dan pengecualian akses tiap akun di seluruh portal. | Istilah akses jelas |
| lang/id/menu_access.php / empty.no_audit_logs_hint | Pembaruan baseline role, override per akun, dan reset akan tercatat otomatis di sini. | Perubahan akses bawaan role, pengecualian akses akun, dan pengaturan ulang akan tercatat otomatis di sini. | Konsistensi istilah |
| lang/id/negotiation_workspace.php / summary_fallback | Korespondensi komersial dan lini masa dokumen aktif. | Percakapan komersial dan riwayat dokumen aktif. | Istilah umum |
| lang/id/negotiation_workspace.php / locks.default | Perubahan komersial sedang dikunci pada thread ini. | Ketentuan komersial dalam percakapan ini sedang dikunci. | Istilah umum |
| lang/id/negotiation_workspace.php / states.loading_label | Menyinkronkan lini masa negosiasi | Menyinkronkan riwayat negosiasi | Istilah umum |
| lang/id/negotiation_workspace.php / states.sync_backoff | Koneksi tidak stabil — mencoba ulang | Koneksi tidak stabil. Mencoba ulang. | Status langsung |
| lang/id/negotiation_workspace.php / states.sync_offline | Luring — sinkronisasi dijeda | Luring. Sinkronisasi dijeda. | Status langsung |
| lang/id/negotiation_workspace.php / states.sync_paused | Sesi dijeda — masuk kembali untuk lanjut | Sesi dijeda. Masuk kembali untuk melanjutkan. | Instruksi langsung |
| lang/id/negotiation_workspace.php / states.sync_stopped | Sinkronisasi berhenti — muat ulang halaman | Sinkronisasi berhenti. Muat ulang halaman. | Instruksi langsung |
| lang/id/negotiation_workspace.php / mounts.attachments_note | Lampiran disaring ketat sesuai visibilitas kanal Anda. | Anda hanya dapat melihat lampiran dari kanal yang boleh Anda akses. | Hak akses jelas |
| lang/id/negotiation_workspace.php / mounts.participants_empty | Belum ada baris peserta aktif yang dimuat. | Belum ada peserta aktif yang dimuat. | Istilah implementasi tidak diperlukan |
| lang/id/negotiation_workspace.php / mounts.composer_label | Wadah penulisan pesan | Tulis pesan | Label tindakan |
| lang/id/negotiation_workspace.php / mounts.channel_group_label | Kanal visibilitas pesan | Kanal pesan | Label ringkas |
| lang/id/negotiation_workspace.php / dialogs.network_safe_to_retry | Belum pasti terkirim. Status server belum berubah; Anda dapat mencoba ulang dengan kunci permintaan yang sama. | Pengiriman belum pasti. Status server belum berubah. Anda dapat mencoba ulang dengan kunci permintaan yang sama. | Pertahankan ketidakpastian dan syarat retry |
| lang/id/negotiation_workspace.php / dialogs.actions.approve | Setujui Approval | Setujui permintaan | Pengulangan makna |
| lang/id/negotiation_workspace.php / dialogs.titles.approval_approve | Setujui Permintaan Approval | Setujui permintaan persetujuan | Konsistensi istilah |
| lang/id/negotiation_workspace.php / dialogs.titles.approval_return | Kembalikan Permintaan Approval | Kembalikan permintaan persetujuan | Konsistensi istilah |
| lang/id/negotiation_workspace.php / dialogs.titles.approval_withdraw | Tarik Permintaan Approval | Tarik permintaan persetujuan | Konsistensi istilah |
| lang/id/negotiation_workspace.php / composer.read_only | Anda hanya memiliki akses baca pada percakapan ini. | Anda hanya dapat membaca percakapan ini. | Kalimat langsung |
| lang/id/negotiation_workspace.php / search.no_matches | Tidak ada pesan cocok | Tidak ada pesan yang cocok | Tata bahasa |
| lang/id/payment_voucher.php / feedback.created | Voucher Bayar [:number] berhasil diterbitkan. Silakan generate PDF di halaman ini. | Voucher Bayar [:number] sudah diterbitkan. Buat PDF di halaman ini. | Kata kerja langsung |
| lang/id/qc.php / copy.an_error_occurred_while_saving_the_inspection_please_try_again | Terjadi kesalahan saat menyimpan inspeksi. Silakan coba lagi. | Gagal menyimpan inspeksi. Silakan coba lagi. | Pesan kesalahan langsung |
| lang/id/registration.php / join | Bergabung dalam Jaringan Rantai Pasok ADASI | Daftar sebagai Supplier ADASI | Judul berorientasi tindakan |
| lang/id/registration.php / join_help | Daftarkan legalitas entitas perusahaan Anda untuk bermitra dalam pengadaan material baja impor & lokal berstandar Astra. | Perlu konfirmasi cakupan pendaftaran sebelum menulis ulang. | Klaim cakupan impor perlu dicocokkan dengan aturan registrasi lokal |
| lang/id/registration.php / start_help | Lengkapi kredensial akses dan profil legal perusahaan Anda untuk memulai proses onboarding supplier ADASI. | Lengkapi data akun dan legalitas perusahaan untuk memulai Supplier Registration ADASI. | Istilah langsung dan baku |
| lang/id/registration.php / draft_help | Tersimpan draf data teks dari sesi sebelumnya pada perangkat ini. Ingin memulihkan data tersebut? | Draf teks dari sesi sebelumnya tersimpan di perangkat ini. Pulihkan draf? | Rujukan jelas |
| lang/id/registration.php / errors | Terdapat beberapa kesalahan input yang perlu diperbaiki: | Perbaiki kolom berikut: | Instruksi langsung |
| lang/id/registration.php / address | Alamat Domisili Legal Perusahaan | Alamat Domisili Perusahaan | Istilah sederhana; periksa label legalitas |
| lang/id/registration.php / account_holder | Nama Pemilik Rekening (Atas Nama) | Nama Pemilik Rekening | Pengulangan |
| lang/id/registration.php / search_bank_edit | Ketik nama bank (e.g. BCA, Mandiri, BRI)... | Ketik nama bank (contoh: BCA, Mandiri, BRI)... | Konsistensi bahasa |
| lang/id/registration.php / js.help1 | Lengkapi kredensial akses dan profil legal perusahaan Anda untuk memulai proses onboarding. | Lengkapi data akun dan legalitas perusahaan untuk memulai pendaftaran. | Istilah langsung |
| lang/id/shipments.php / copy.actual_weight_kg_must_be_supplied_explicitly_and_be_greater_than_zero | Berat aktual (kg) wajib diisi secara eksplisit dan lebih besar dari nol. | Isi berat aktual (kg) dengan nilai lebih dari nol. | Instruksi langsung, batas tetap |
| lang/id/supplier.php / copy.imported_values_are_mapped_by_pr_item_id_and_are_not_committed_to_database_until_saved | Nilai impor dipetakan berdasarkan ID Item PR dan belum disimpan ke database sebelum penyimpanan dilakukan. | Nilai impor mengikuti ID Item PR. Data baru masuk ke database setelah Anda menyimpannya. | Pemisahan tindakan dan status |
| lang/id/supplier.php / copy.failed_to_save_quotation_an_unexpected_error_occurred_please_try_again | Gagal menyimpan penawaran. Terjadi kesalahan. Silakan coba lagi. | Gagal menyimpan penawaran. Silakan coba lagi. | Pengulangan |

## Prioritas tindak lanjut

- P1: Tinjau klaim cakupan Supplier Registration, pesan akses, konfirmasi persetujuan, dan pesan kegagalan transaksi. Pertahankan syarat, hak akses, angka, serta status proses.
- P2: Samakan istilah antarlayar untuk persetujuan, peran, unggah berkas, hak akses, serta navigasi. Istilah Supplier, Vendor, DRP, PO, GR dan istilah bisnis kanonik mengikuti AGENTS.md.
- P3: Perpendek petunjuk yang berulang, hilangkan jargon implementasi yang tidak membantu operator, dan gunakan label tindakan yang spesifik.

## Berkas audit

- [Inventaris kamus lengkap](ASD-STE100-COPY-INVENTORY.csv) dengan locale, key, teks, referensi dan status penyaringan.
- [Kandidat teks langsung](ASD-STE100-COPY-INLINE-REVIEW.csv) dengan lokasi baris dan konteks pemindai.

CSV menggunakan apostrof pelindung pada nilai yang dapat dibaca sebagai rumus spreadsheet. Key dan teks sumber lain dicatat dari hasil ekstraksi PHP.

Sebelum menerapkan usulan, cocokkan dengan sumber render dan tes kontrak. Pertahankan placeholder, format plural, nama resmi dan dokumen dengan format tetap. Audit tidak mengubah teks aplikasi.

## Pemeriksaan hasil audit

- CSV kamus berisi 25.840 entri dari 102 berkas. CSV literal berisi 15.009 kandidat dari 868 berkas sumber. Semua path kandidat ditemukan.
- Semua usulan yang tercatat mempertahankan placeholder sumber menurut pemeriksaan pola placeholder.
- Ada 16 kemunculan key hasil flatten yang bertumpuk pada `navigation.roles.*` (delapan per locale). Inventaris menghitung keduanya. Resolusi aktual Laravel perlu diperiksa sebelum mengubah label tersebut.
- `git diff --check` lulus. Tidak ada perubahan runtime, migrasi, atau build aplikasi dalam audit ini.
