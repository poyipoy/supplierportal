<?php

return [
    'page_title' => 'Manajemen Akses Menu',
    'session_code' => 'admmnu0000m000',
    'subtitle' => 'Atur akses menu bawaan tiap role dan pengecualian akses tiap akun di seluruh portal.',

    'tabs' => [
        'by_role' => 'Berdasarkan Role',
        'by_user' => 'Berdasarkan Akun',
    ],

    'profiles' => [
        'admin' => [
            'label' => 'Admin',
            'description' => 'Administrasi sistem, manajemen pengguna, dan tata kelola master data.',
        ],
        'purchasing' => [
            'label' => 'Purchasing',
            'description' => 'Pengadaan impor, PO/GR lokal, manajemen supplier, dan pemantauan DRP.',
        ],
        'finance' => [
            'label' => 'Finance',
            'description' => 'Hutang usaha, pembayaran DRP, master data, dan penyatuan akun accounting lama.',
        ],
        'ga' => [
            'label' => 'General Affairs',
            'description' => 'Master karyawan, antrean persetujuan GA, dan voucher pembayaran.',
        ],
        'qc' => [
            'label' => 'Quality Control',
            'description' => 'Inspeksi kualitas material.',
        ],
        'employee' => [
            'label' => 'Karyawan',
            'description' => 'Pengajuan voucher klaim mandiri dan riwayat klaim pribadi.',
        ],
        'supplier_import' => [
            'label' => 'Supplier (Impor)',
            'description' => 'Portal pengadaan material untuk penawaran, PO, pengiriman, dan klaim.',
        ],
        'supplier_local' => [
            'label' => 'Supplier (Lokal)',
            'description' => 'Portal supplier lokal untuk invoice, purchase order, profil vendor, dan audit.',
        ],
    ],

    'actions' => [
        'save' => 'Simpan Perubahan',
        'saving' => 'Menyimpan...',
        'discard' => 'Batalkan',
        'history' => 'Riwayat Audit',
        'expand_all' => 'Buka Semua',
        'collapse_all' => 'Tutup Semua',
        'select_all' => 'Izinkan Semua',
        'clear_all' => 'Blokir Semua',
        'reset_to_role' => 'Reset ke Default Role',
        'refresh' => 'Muat Ulang',
        'retry' => 'Coba Lagi',
        'close' => 'Tutup',
        'prev_page' => 'Sebelumnya',
        'next_page' => 'Berikutnya',
        'group_inherit' => 'Warisi Role',
        'group_allow' => 'Izinkan Cabang',
        'group_deny' => 'Blokir Cabang',
    ],

    'filters' => [
        'search_roles' => 'Cari role...',
        'search_users' => 'Cari nama atau email...',
        'search_menus' => 'Cari menu atau kode sesi...',
        'all_roles' => 'Semua Role',
        'overrides_only' => 'Hanya override',
        'status_all' => 'Semua',
        'status_allowed' => 'Diizinkan',
        'status_denied' => 'Diblokir',
        'status_overridden' => 'Override',
        'clear_search' => 'Hapus pencarian',
    ],

    'effects' => [
        'inherit' => 'Warisi',
        'allow' => 'Izinkan',
        'deny' => 'Blokir',
    ],

    'badges' => [
        'inherited_allow' => 'Warisan: Diizinkan',
        'inherited_deny' => 'Warisan: Diblokir',
        'override_allow' => 'Override: Diizinkan',
        'override_deny' => 'Override: Diblokir',
        'locked' => 'Terkunci (Wajib)',
        'role_allow' => 'Diizinkan',
        'role_deny' => 'Diblokir',
        'unsaved_count' => ':count perubahan belum disimpan|:count perubahan belum disimpan',
        'users_count' => ':count akun|:count akun',
        'active_ratio' => ':allowed / :total aktif',
        'legacy_accounting_note' => 'Akun accounting lama (mewarisi baseline role Finance)',
        'dynamic_gate_dept_head' => 'Memerlukan status Kepala Departemen aktif',
        'dynamic_gate_ga_approvals' => 'Memerlukan status Approver GA aktif',
        'inactive_account' => 'Nonaktif',
    ],

    'stats' => [
        'allowed' => 'Diizinkan',
        'denied' => 'Diblokir',
        'inherited' => 'Warisan Role',
        'override_allow' => 'Override Izinkan',
        'override_deny' => 'Override Blokir',
    ],

    'status_bar' => [
        'ready' => 'Siap',
        'modified' => 'Dimodifikasi (:count tertunda)',
        'saving' => 'Menyimpan perubahan...',
        'loading' => 'Memuat matriks akses...',
        'last_saved' => 'Terakhir disimpan: :time oleh :actor',
        'never_saved' => 'Default baseline aktif',
    ],

    'empty' => [
        'select_target' => 'Pilih role atau akun di panel kiri untuk meninjau dan mengatur akses menunya.',
        'no_roles_match' => 'Tidak ada role yang cocok dengan pencarian.',
        'no_users_match' => 'Tidak ada akun yang cocok dengan pencarian dan filter saat ini.',
        'no_menus_match' => 'Tidak ada item menu yang cocok dengan pencarian atau filter saat ini.',
        'no_scopes' => 'Akun supplier ini belum memiliki scope portal yang ditetapkan.',
        'no_audit_logs' => 'Belum ada riwayat perubahan akses menu yang tercatat.',
        'no_audit_logs_hint' => 'Perubahan akses bawaan role, pengecualian akses akun, dan pengaturan ulang akan tercatat otomatis di sini.',
    ],

    'confirm' => [
        'unsaved_title' => 'Buang perubahan belum disimpan?',
        'unsaved_text' => 'Terdapat :count perubahan yang belum disimpan. Berpindah sekarang akan membatalkan perubahan tersebut.',
        'unsaved_confirm' => 'Buang & Pindah',
        'unsaved_cancel' => 'Tetap di Sini',
        'reset_title' => 'Reset override ke default role?',
        'reset_text' => 'Semua override Izinkan/Blokir khusus untuk :name akan dihapus dan dikembalikan ke baseline role.',
        'reset_confirm' => 'Reset Override',
        'save_title' => 'Simpan perubahan akses menu?',
        'save_role_text' => 'Terapkan :count perubahan ke akses bawaan role :target. Pengguna terkait langsung melihat pembaruan menu.',
        'save_user_text' => 'Terapkan :count perubahan akses khusus ke akun :target. Perubahan langsung berlaku.',
        'save_confirm' => 'Simpan Perubahan',
        'cancel' => 'Batal',
    ],

    'feedback' => [
        'role_saved' => 'Akses menu role diperbarui (:count perubahan disimpan).',
        'user_saved' => 'Akses menu khusus akun diperbarui (:count perubahan disimpan).',
        'user_reset' => 'Akses akun dikembalikan ke bawaan role (:count aturan khusus dihapus).',
        'no_changes' => 'Tidak ada perubahan untuk disimpan.',
        'load_error' => 'Gagal memuat data akses menu. Silakan coba lagi.',
        'save_error' => 'Gagal menyimpan perubahan akses menu.',
    ],

    'audit' => [
        'title' => 'Riwayat Audit Akses Menu',
        'subtitle_role' => 'Perubahan terbaru untuk role: :target',
        'subtitle_user' => 'Perubahan terbaru untuk akun: :target',
        'subtitle_all' => 'Perubahan akses menu terbaru untuk semua role dan akun',
        'scope_current' => 'Pilihan Saat Ini',
        'scope_all' => 'Semua Perubahan',
        'entries_count' => ':count catatan|:count catatan',
        'action_role_updated' => 'Baseline Role Diperbarui',
        'action_user_overrides_updated' => 'Override Akun Diperbarui',
        'action_user_overrides_reset' => 'Override Akun Direset',
        'columns' => [
            'when' => 'Waktu',
            'actor' => 'Diubah Oleh',
            'target' => 'Target',
            'action' => 'Aksi',
            'changes' => 'Rincian Perubahan',
        ],
    ],

    'errors' => [
        'route_forbidden' => 'Anda tidak memiliki izin akses menu untuk halaman ini.',
        'invalid_profile' => 'Profil role yang dipilih tidak valid.',
        'invalid_menu_for_profile' => 'Satu atau lebih item menu tidak termasuk dalam profil role yang dipilih.',
        'invalid_menu_for_user' => 'Satu atau lebih item menu tidak termasuk dalam profil akun ini.',
        'invalid_override_effect' => 'Efek override harus bernilai inherit, allow, atau deny.',
        'admin_lockout_forbidden' => 'Proteksi anti-lockout: Dashboard Admin dan Manajemen Akses Menu wajib tetap aktif untuk Admin.',
        'version_conflict' => 'Izin akses telah diubah oleh sesi lain. Data terbaru telah dimuat ulang agar Anda dapat meninjau sebelum menyimpan.',
    ],

    'no_access_page' => [
        'title' => 'Tidak Ada Menu Portal yang Tersedia',
        'description' => 'Akun Anda saat ini belum memiliki akses menu yang aktif pada konteks portal ini.',
        'help' => 'Silakan hubungi administrator sistem untuk meminta akses menu. Anda tetap dapat mengelola profil atau keluar di bawah ini.',
    ],

    'aria' => [
        'workspace' => 'Ruang kerja manajemen akses menu',
        'splitter' => 'Ubah ukuran panel daftar role dan akun',
        'left_pane' => 'Pemilih role dan akun',
        'right_pane' => 'Pohon hierarki akses menu',
        'tree' => 'Hierarki akses menu',
        'toggle_branch' => 'Buka atau tutup cabang :label',
        'role_checkbox' => 'Izinkan akses ke :label',
        'group_checkbox' => 'Ubah semua item di bawah :label',
        'user_effect_group' => 'Mode akses untuk :label',
        'locked_hint' => 'Wajib aktif untuk administrasi sistem dan tidak dapat dinonaktifkan.',
        'status_filter' => 'Filter menu berdasarkan status akses',
        'audit_scope' => 'Cakupan riwayat audit',
        'announced_expanded_all' => 'Semua cabang menu telah dibuka.',
        'announced_collapsed_all' => 'Semua cabang menu telah ditutup.',
        'announced_allowed_all' => 'Semua menu yang dapat diubah ditandai diizinkan.',
        'announced_denied_all' => 'Semua menu yang dapat diubah ditandai diblokir.',
        'announced_discarded' => 'Perubahan belum disimpan dibatalkan.',
    ],
];
