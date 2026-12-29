<?php

return [
    'registration' => [
        'submitted' => ['title' => 'Pendaftaran Supplier Baru', 'message' => 'Supplier :company telah mengajukan pendaftaran :reference.'],
        'resubmitted' => ['title' => 'Supplier Registration Diajukan Ulang', 'message' => 'Supplier :company telah mengajukan ulang pendaftaran dengan revisi.'],
        'revision_requested' => ['title' => 'Revisi Supplier Registration Diminta', 'message' => 'Revisi pendaftaran supplier :company diminta oleh :reviewer.'],
        'rejected' => ['title' => 'Supplier Registration Ditolak', 'message' => 'Pendaftaran supplier :company ditolak oleh :reviewer.'],
        'approved' => ['title' => 'Supplier Registration Disetujui', 'message' => 'Supplier :company telah disetujui dengan cakupan portal: :scopes.'],
        'scopes' => ['import' => 'Pengadaan Material', 'local' => 'Local Supplier', 'both' => 'Pengadaan Material, Local Supplier'],
    ],

    'feedback' => ['all_read' => 'Semua notifikasi telah ditandai sebagai dibaca.', 'category_read' => 'Notifikasi kategori :category telah ditandai sebagai dibaca.', 'saved' => 'Preferensi notifikasi disimpan.', 'reset' => 'Preferensi notifikasi dikembalikan ke pengaturan awal.', 'silenced' => 'Popup untuk jenis notifikasi ini dimatikan. Notifikasi tetap masuk ke daftar Notifikasi, dan dapat diubah lewat Pengaturan Notifikasi.'],
    'conversation' => [
        'muted' => 'Notifikasi percakapan dibisukan.',
        'unmuted' => 'Notifikasi percakapan diaktifkan kembali.',
        'revise_unavailable' => 'Silakan revisi penawaran untuk PR :pr_number karena semua item ditandai tidak tersedia.',
        'revise_expired' => 'Silakan revisi penawaran untuk PR :pr_number karena masa berlaku penawaran telah berakhir.',
        'with_revision_note' => ":message\n\nCatatan revisi: :note",
        'extend_validity' => 'Silakan perpanjang masa berlaku penawaran untuk PR :pr_number.',
        'confirm_delivery' => 'Silakan konfirmasi estimasi pengiriman terbaru untuk PR :pr_number.',
        'revise_price' => 'Silakan revisi harga penawaran untuk PR :pr_number.

Catatan revisi: :note',
        'rejected_with_note' => "Penawaran untuk PR :pr_number ditolak oleh Pengadaan.\n\nCatatan: :note",
        'with_note' => ":message\n\nCatatan: :note",
        'empty_message' => 'Masukkan pesan atau lampirkan setidaknya satu berkas.',
        'purchasing_only' => 'Hanya Pengadaan yang dapat menjalankan tindakan negosiasi.',
        'no_quotation' => 'Tidak ditemukan penawaran terkait percakapan ini.',
        'note_required' => 'Catatan wajib diisi untuk tindakan ini.',
        'quotation_in_use' => 'Penawaran ini telah digunakan dalam alokasi atau PO dan tidak dapat diubah.',
        'no_messages' => 'Belum ada pesan',
        'user' => 'Pengguna',
        'completed_pr' => 'PR telah selesai. Revisi penawaran tidak dapat diminta.',
        'revision_ineligible' => 'Revisi hanya dapat diminta untuk penawaran yang telah diajukan dan belum digunakan untuk membuat PO.',
        'cannot_accept' => 'Penawaran ini tidak dapat diterima.',
        'all_unavailable' => 'Penawaran ini tidak dapat diterima karena supplier menandai semua item sebagai tidak tersedia.',
        'expired' => 'Penawaran ini telah kedaluwarsa. Minta supplier mengajukan revisi sebelum menerimanya.',
        'cannot_reject' => 'Penawaran ini tidak dapat ditolak.',
        'no_available_items' => 'Penawaran tanpa item tersedia tidak dapat ditolak.',
    ],
    'validation' => ['available_boolean' => 'Pilih hanya notifikasi yang tersedia untuk akun Anda dengan nilai aktif atau nonaktif.', 'unsupported_field' => 'Kolom ini tidak didukung oleh preferensi notifikasi.'],
    'exports' => [
        'completed' => [
            'title' => 'Ekspor Selesai',
            'message' => 'Ekspor :label siap diunduh.',
        ],
        'failed' => [
            'title' => 'Ekspor Gagal',
            'message' => 'Ekspor tidak dapat diproses. Silakan coba lagi.',
        ],
    ],
    'preferences.title' => 'Pengaturan Notifikasi - ADASI Supplier Portal',
    'preferences.description' => 'Pilih notifikasi dalam aplikasi yang ingin Anda terima.',
    'preferences.review' => 'Periksa preferensi notifikasi Anda',
    'preferences.settings' => 'Pengaturan notifikasi',
    'preferences.no_settings' => 'Tidak ada pengaturan notifikasi untuk akun Anda.',
    'preferences.search' => 'Cari notifikasi...',
    'preferences.search_label' => 'Cari preferensi notifikasi',
    'preferences.clear_search' => 'Hapus pencarian',
    'preferences.search_matches' => ':shown dari :total ditampilkan',
    'preferences.filter' => 'Filter notifikasi',
    'preferences.all' => 'Semua',
    'preferences.off' => 'Nonaktif',
    'preferences.inbox_only' => 'Hanya kotak masuk',
    'preferences.shown' => ':shown dari :total notifikasi ditampilkan',
    'preferences.quick_setup' => 'Pengaturan cepat',
    'preferences.everything' => 'Semuanya',
    'preferences.everything_help' => 'Kotak masuk dan pop-up aktif untuk semua notifikasi.',
    'preferences.action_only' => 'Hanya yang memerlukan tindakan',
    'preferences.action_only_help' => 'Kotak masuk dan pop-up hanya untuk notifikasi yang memerlukan tindakan Anda. Lainnya dinonaktifkan.',
    'preferences.quiet' => 'Mode senyap',
    'preferences.quiet_help' => 'Aktifkan semua notifikasi, tetapi tampilkan pop-up hanya untuk yang memerlukan tindakan Anda.',
    'preferences.channel_inbox' => 'Kotak masuk',
    'preferences.channel_popup' => 'Pop-up',
    'preferences.legend_inbox' => 'Muncul di menu lonceng notifikasi pada bilah atas.',
    'preferences.legend_popup' => 'Juga tampil sebagai pop-up saat Anda bekerja. Memerlukan kotak masuk.',
    'preferences.bulk_inbox' => 'Kotak masuk untuk semua notifikasi :category',
    'preferences.bulk_popup' => 'Pop-up untuk semua notifikasi :category',
    'preferences.panel' => 'Preferensi notifikasi',
    'preferences.action' => 'Perlu tindakan',
    'preferences.warning' => 'Notifikasi ini memerlukan tindakan Anda. Menonaktifkannya dapat membuat tugas tertunda terlewat.',
    'preferences.empty' => 'Preferensi notifikasi tidak ditemukan',
    'preferences.empty_help' => 'Tidak ada pengaturan notifikasi yang sesuai dengan pencarian dan filter Anda.',
    'preferences.clear_filters' => 'Kosongkan filter',
    'preferences.no_changes' => 'Tidak ada perubahan belum disimpan',
    'preferences.discard' => 'Batalkan',
    'preferences.reset' => 'Atur ulang ke default',
    'preferences.reset_title' => 'Atur ulang preferensi notifikasi',
    'preferences.reset_help' => 'Semua pengaturan notifikasi kembali ke default dan perubahan belum disimpan di halaman ini akan dibatalkan.',
    'preferences.category_summary' => ':on dari :total aktif',
    'preferences.summary' => ':enabled dari :total aktif · :silent hanya kotak masuk · :off nonaktif',
    'preferences.unsaved' => 'Perubahan belum disimpan: :count',
    'preferences.scope' => 'Scope notifikasi portal supplier',
    'preferences.muted_title' => 'Percakapan dibisukan',
    'preferences.muted_help' => 'Percakapan yang dibisukan tetap masuk ke kotak masuk tanpa pop-up atau penghitung lencana belum dibaca. Aktifkan kembali percakapan mana pun di sini.',
    'preferences.muted_empty' => 'Tidak ada percakapan yang dibisukan.',
    'preferences.unmute' => 'Aktifkan notifikasi',
    'preferences.open_conversation' => 'Buka percakapan',
    'events' => [
        'ga_advance_disbursed' => [
            'label' => 'Advance Payment cair',
            'description' => 'Advance Payment Anda sudah ditransfer dan pertanggungjawabannya mulai berjalan.',
        ],
        'ga_advance_settlement_reminder' => [
            'label' => 'Pertanggungjawaban advance terlambat',
            'description' => 'Satu pengingat saat Advance Payment belum dipertanggungjawabkan melewati batas.',
        ],
        'pr_submitted' => [
            'label' => 'PR diajukan',
            'description' => 'PR diajukan untuk diperiksa.',
        ],
        'pr_supplier_invited' => [
            'label' => 'Ditambahkan ke requisition',
            'description' => 'Purchasing menambahkan Anda ke requisition yang sudah terbuka untuk penawaran.',
        ],
        'pr_supplier_removed' => [
            'label' => 'Undangan requisition dibatalkan',
            'description' => 'Undangan Anda untuk mengirim penawaran pada purchase requisition telah dibatalkan.',
        ],
        'pr_deadline_extended' => [
            'label' => 'Batas penawaran berubah',
            'description' => 'Purchasing menetapkan atau memperpanjang batas requisition yang terbuka untuk Anda.',
        ],
        'pr_deadline_reminder' => [
            'label' => 'Pengingat batas penawaran',
            'description' => 'Requisition yang belum Anda jawab akan segera ditutup untuk penawaran.',
        ],
        'pr_deadline_closed' => [
            'label' => 'Batas penawaran sudah lewat',
            'description' => 'Requisition yang Anda buat sudah berhenti menerima penawaran.',
        ],
        'pr_cancelled' => [
            'label' => 'Purchase requisition dibatalkan',
            'description' => 'Purchase requisition yang terbuka bagi Anda telah dibatalkan oleh Purchasing.',
        ],
        'quotation_submitted' => [
            'label' => 'Penawaran diajukan',
            'description' => 'Supplier mengajukan penawaran.',
        ],
        'quotation_revised' => [
            'label' => 'Revisi penawaran diajukan',
            'description' => 'Supplier mengajukan kembali penawaran yang direvisi.',
        ],
        'quotation_accepted' => [
            'label' => 'Penawaran diterima',
            'description' => 'Pengadaan menerima penawaran Anda.',
        ],
        'quotation_rejected' => [
            'label' => 'Penawaran ditolak',
            'description' => 'Pengadaan menolak penawaran Anda.',
        ],
        'quotation_revision_requested' => [
            'label' => 'Revisi penawaran diminta',
            'description' => 'Pengadaan meminta Anda merevisi penawaran.',
        ],
        'quotation_negotiation_message' => [
            'label' => 'Permintaan negosiasi',
            'description' => 'Pengadaan mengirim permintaan negosiasi terkait penawaran Anda.',
        ],
        'conversation_message_created' => [
            'label' => 'Pesan percakapan',
            'description' => 'Mitra percakapan mengirim pesan atau lampiran.',
        ],
        'negotiation_counter' => [
            'label' => 'Penawaran balik atau revisi negosiasi',
            'description' => 'Pengadaan mengirim penawaran balik atau meminta pembaruan penawaran.',
        ],
        'negotiation_response' => [
            'label' => 'Respons atau keputusan negosiasi',
            'description' => 'Penawaran negosiasi diajukan, disepakati, ditolak, atau dilepas.',
        ],
        'negotiation_approval' => [
            'label' => 'Persetujuan internal negosiasi',
            'description' => 'Penawaran negosiasi memerlukan persetujuan internal pembeli.',
        ],
        'negotiation_expired' => [
            'label' => 'Penawaran negosiasi kedaluwarsa',
            'description' => 'Masa berlaku atau batas waktu respons negosiasi telah berakhir.',
        ],
        'po_issued' => [
            'label' => 'Purchase Order diterbitkan',
            'description' => 'Purchase Order diterbitkan untuk item yang diberikan kepada Anda.',
        ],
        'document_status_updated' => [
            'label' => 'Status dokumen impor diperbarui',
            'description' => 'Status dokumen impor berubah pada PO yang Anda buat.',
        ],
        'document_all_completed' => [
            'label' => 'Dokumen impor lengkap',
            'description' => 'Semua dokumen impor wajib pada PO yang Anda buat telah lengkap.',
        ],
        'po_item_progress_updated' => [
            'label' => 'Progres material diperbarui',
            'description' => 'Supplier memperbarui progres material atau estimasi kesiapan.',
        ],
        'shipment_submitted' => [
            'label' => 'Pengiriman diajukan',
            'description' => 'Supplier mengajukan pengiriman.',
        ],
        'shipment_document_status_updated' => [
            'label' => 'Dokumen pengiriman ditinjau',
            'description' => 'Purchasing mengubah status dokumen pada salah satu pengiriman Anda.',
        ],
        'po_material_arrived' => [
            'label' => 'Material siap untuk QC',
            'description' => 'Material tiba dan siap diperiksa mutunya.',
        ],
        'qc_inspection_ok' => [
            'label' => 'Inspeksi QC lulus',
            'description' => 'Material lulus inspeksi mutu.',
        ],
        'qc_inspection_ng' => [
            'label' => 'Inspeksi QC tidak lulus',
            'description' => 'Inspeksi mutu menemukan material yang memerlukan klaim.',
        ],
        'claim_created' => [
            'label' => 'Klaim material dibuat',
            'description' => 'Pengadaan membuat klaim untuk material Anda.',
        ],
        'claim_responded' => [
            'label' => 'Tanggapan klaim material',
            'description' => 'Supplier menanggapi klaim material.',
        ],
        'claim_resolved' => [
            'label' => 'Klaim material diselesaikan',
            'description' => 'Pengadaan menyelesaikan klaim material Anda.',
        ],
        'local_invoice_submitted' => [
            'label' => 'Invoice diajukan',
            'description' => 'Pengajuan invoice baru diterima oleh sistem.',
        ],
        'local_invoice_resubmitted' => [
            'label' => 'Invoice diajukan ulang',
            'description' => 'Revisi invoice diajukan ulang untuk verifikasi.',
        ],
        'local_invoice_cancelled' => [
            'label' => 'Invoice dibatalkan',
            'description' => 'Pengajuan invoice Anda dibatalkan.',
        ],
        'local_invoice_physical_received' => [
            'label' => 'Berkas fisik diterima',
            'description' => 'Kasir mencatat penerimaan berkas fisik invoice Anda.',
        ],
        'local_invoice_approved' => [
            'label' => 'Invoice siap dibayar',
            'description' => 'Invoice Anda disetujui dan berstatus Siap Dibayar.',
        ],
        'local_invoice_revision_requested' => [
            'label' => 'Revisi invoice diminta',
            'description' => 'Finance meminta revisi invoice Anda.',
        ],
        'local_invoice_rejected' => [
            'label' => 'Invoice ditolak',
            'description' => 'Finance menolak pengajuan invoice Anda.',
        ],
        'local_invoice_partial_payment' => [
            'label' => 'Koreksi pembayaran diperlukan',
            'description' => 'Transfer aktual belum memenuhi nilai settlement invoice Anda.',
        ],
        'local_invoice_paid' => [
            'label' => 'Invoice dibayar',
            'description' => 'Settlement pembayaran invoice Anda selesai.',
        ],
        'local_invoice_overpaid' => [
            'label' => 'Kelebihan bayar tercatat',
            'description' => 'Kelebihan pembayaran invoice Anda dicatat sebagai pengembalian dana.',
        ],
        'local_invoice_refund_settled' => [
            'label' => 'Pengembalian dana selesai',
            'description' => 'Pengembalian kelebihan pembayaran Anda dicatat selesai.',
        ],
        'local_invoice_physical_delivery_reminder' => [
            'label' => 'Pengingat pengiriman berkas',
            'description' => 'Jadwal penyerahan berkas fisik invoice Anda sudah dekat.',
        ],
        'local_invoice_delivery_missed' => [
            'label' => 'Penyerahan berkas terlewat',
            'description' => 'Berkas invoice tidak diserahkan pada tanggal yang dijadwalkan.',
        ],
        'local_invoice_expired' => [
            'label' => 'Invoice kedaluwarsa',
            'description' => 'Invoice kedaluwarsa setelah dua kali melewatkan penyerahan berkas.',
        ],
        'local_invoice_rescheduled' => [
            'label' => 'Penyerahan berkas dijadwalkan ulang',
            'description' => 'Tanggal penyerahan berkas invoice berubah.',
        ],
        'local_invoice_delivery_date_closed' => [
            'label' => 'Kantor tutup pada tanggal penyerahan',
            'description' => 'Kantor tutup pada tanggal yang Anda jadwalkan untuk menyerahkan dokumen invoice.',
        ],
        'supplier_registration_submitted' => [
            'label' => 'Pendaftaran supplier diajukan',
            'description' => 'Supplier mengajukan pendaftaran baru.',
        ],
        'supplier_registration_resubmitted' => [
            'label' => 'Pendaftaran supplier diajukan ulang',
            'description' => 'Supplier mengajukan kembali pendaftaran yang direvisi.',
        ],
        'supplier_registration_revision_requested' => [
            'label' => 'Revisi pendaftaran diminta',
            'description' => 'Peninjau meminta perubahan pendaftaran supplier.',
        ],
        'supplier_registration_rejected' => [
            'label' => 'Pendaftaran supplier ditolak',
            'description' => 'Peninjau menolak pendaftaran supplier.',
        ],
        'supplier_registration_approved' => [
            'label' => 'Pendaftaran supplier disetujui',
            'description' => 'Peninjau menyetujui pendaftaran supplier.',
        ],
        'export_completed' => [
            'label' => 'Ekspor selesai',
            'description' => 'Ekspor Anda siap diunduh.',
        ],
        'export_failed' => [
            'label' => 'Ekspor gagal',
            'description' => 'Ekspor Anda tidak dapat diselesaikan.',
        ],
        'new_device_login' => [
            'label' => 'Login dari perangkat baru',
            'description' => 'Akun Anda login dari perangkat baru.',
        ],
        'repeated_lockouts_detected' => [
            'label' => 'Pemblokiran login berulang',
            'description' => 'Akun mencapai batas pemblokiran login berulang.',
        ],
        'supplier_audit_assigned' => [
            'label' => 'Supplier Audit ditugaskan',
            'description' => 'Purchasing menugaskan form Supplier Audit kepada Anda.',
        ],
        'supplier_audit_revision_requested' => [
            'label' => 'Revisi Supplier Audit diminta',
            'description' => 'Purchasing meminta Anda merevisi form Supplier Audit yang sudah disubmit.',
        ],
        'supplier_audit_result_published' => [
            'label' => 'Hasil Supplier Audit terbit',
            'description' => 'Purchasing menerbitkan atau mengganti berkas hasil Supplier Audit Anda.',
        ],
        'supplier_audit_cancelled' => [
            'label' => 'Supplier Audit dibatalkan',
            'description' => 'Purchasing membatalkan Supplier Audit yang ditugaskan kepada Anda.',
        ],
        'supplier_audit_deadline_changed' => [
            'label' => 'Deadline Supplier Audit berubah',
            'description' => 'Purchasing menetapkan, mengubah, atau menghapus deadline Supplier Audit Anda.',
        ],
        'supplier_audit_invoice_blocked' => [
            'label' => 'Invoice baru diblokir Supplier Audit',
            'description' => 'Supplier Audit Anda melewati deadline, sehingga pengajuan invoice baru ditunda sampai form disubmit.',
        ],
        'supplier_audit_submitted' => [
            'label' => 'Supplier Audit disubmit',
            'description' => 'Supplier local mengirim form Supplier Audit.',
        ],
    ],
    'categories' => [
        'requisitions' => 'Purchase Requisition',
        'quotations' => 'Penawaran',
        'conversations' => 'Percakapan',
        'purchase_orders' => 'Purchase Order',
        'documents' => 'Dokumen',
        'shipments_qc' => 'Pengiriman dan QC',
        'claims' => 'Klaim material',
        'local_invoices' => 'Invoice lokal',
        'ga_claims' => 'Klaim karyawan',
        'registration' => 'Pendaftaran supplier',
        'supplier_audits' => 'Supplier Audit',
        'exports' => 'Ekspor',
        'security' => 'Keamanan',
    ],
    'invoice' => [
        'events' => [
            'submitted' => [
                'title' => 'Invoice diajukan',
                'message' => ':submission - Invoice :invoice menunggu dokumen fisik.',
            ],
            'resubmitted' => [
                'title' => 'Invoice diajukan ulang',
                'message' => ':submission - Revisi invoice :invoice menunggu dokumen fisik.',
            ],
            'cancelled' => [
                'title' => 'Invoice dibatalkan',
                'message' => ':submission - Invoice :invoice dibatalkan. :reason',
            ],
            'physical_received' => [
                'title' => 'Berkas fisik diterima',
                'message' => ':submission - Berkas fisik invoice :invoice telah diterima. Termin pembayaran: :payment_term hari. Jatuh tempo: :due_date. :raw_notes',
            ],
            'approved' => [
                'title' => 'Invoice siap dibayar',
                'message' => ':submission - Invoice :invoice disetujui dan siap dibayar. Jatuh tempo: :due_date.',
            ],
            'revision_requested' => [
                'title' => 'Revisi invoice diminta',
                'message' => ':submission - Silakan revisi invoice :invoice. :reason',
            ],
            'rejected' => [
                'title' => 'Invoice ditolak',
                'message' => ':submission - Invoice :invoice ditolak. :reason',
            ],
            'partial_payment' => [
                'title' => 'Koreksi pembayaran diperlukan',
                'message' => ':submission - Invoice :invoice memerlukan koreksi pembayaran. Aktual: :actual. Seharusnya: :expected. Kekurangan: :remaining. Referensi transfer: :reference. :reason',
            ],
            'paid' => [
                'title' => 'Invoice dibayar',
                'message' => ':submission - Penyelesaian pembayaran invoice :invoice selesai. Nilai: :amount. Referensi transfer: :reference.',
            ],
            'overpaid' => [
                'title' => 'Kelebihan bayar tercatat',
                'message' => ':submission - Lebih bayar invoice :invoice dicatat untuk pengembalian dana. Nilai: :amount.',
            ],
            'refund_settled' => [
                'title' => 'Pengembalian dana selesai',
                'message' => ':submission - Pengembalian dana invoice :invoice selesai. Nilai: :amount. :raw_notes',
            ],
            'physical_delivery_reminder' => [
                'title' => 'Pengingat penyerahan berkas fisik',
                'message' => ':submission - Jadwal penyerahan berkas fisik invoice :invoice sudah dekat.',
            ],
            'delivery_date_closed' => [
                'title' => 'Kantor tutup pada tanggal penyerahan Anda',
                'message' => 'Kantor tutup pada :closed_date (:holiday) sehingga dokumen tidak dapat diserahkan pada hari itu. Jumlah invoice terjadwal pada tanggal tersebut: :count. Rabu berikutnya yang tersedia adalah :next_date.',
                'message_no_next' => 'Kantor tutup pada :closed_date (:holiday) sehingga dokumen tidak dapat diserahkan pada hari itu. Jumlah invoice terjadwal pada tanggal tersebut: :count.',
            ],
            'delivery_missed' => [
                'title' => 'Penyerahan berkas terlewat',
                'message' => ':submission - Berkas invoice :invoice tidak diserahkan pada :missed_date. Jadwal baru adalah :next_date. Anda dapat memilih hari Rabu lain. Jika jadwal baru terlewat, invoice kedaluwarsa.',
                'message_no_next' => ':submission - Berkas invoice :invoice tidak diserahkan pada :missed_date. Pilih hari Rabu yang baru. Jika jadwal baru terlewat, invoice kedaluwarsa.',
                'message_finance' => ':submission - Berkas invoice :invoice tidak diserahkan pada :missed_date. Jadwal baru adalah :next_date.',
                'message_finance_no_next' => ':submission - Berkas invoice :invoice tidak diserahkan pada :missed_date. Jadwal baru perlu dipilih.',
            ],
            'expired' => [
                'title' => 'Invoice kedaluwarsa',
                'message' => ':submission - Invoice :invoice kedaluwarsa karena berkasnya tidak diserahkan pada dua jadwal. Anda dapat mengajukannya lagi dengan nomor invoice yang sama.',
                'message_finance' => ':submission - Invoice :invoice kedaluwarsa karena berkasnya tidak diserahkan pada dua jadwal.',
            ],
            'rescheduled' => [
                'title' => 'Penyerahan berkas dijadwalkan ulang',
                'message' => ':submission - Jadwal penyerahan berkas fisik invoice :invoice berubah.',
            ],
            'physical_verified' => [
                'title' => 'Dokumen fisik terverifikasi',
                'message' => ':submission - Dokumen fisik invoice :invoice telah diverifikasi.',
            ],
            'payment_scheduled' => [
                'title' => 'Pembayaran dijadwalkan',
                'message' => ':submission - Pembayaran invoice :invoice telah dijadwalkan.',
            ],
            'completed' => [
                'title' => 'Pembayaran selesai',
                'message' => ':submission - Pembayaran invoice :invoice selesai.',
            ],
        ],
        'updated' => [
            'title' => 'Invoice diperbarui',
            'message' => ':submission - Invoice :invoice telah diperbarui.',
        ],
        'confirmation' => [
            'message' => ':submission - :invoice',
        ],
    ],
    'business_holidays' => [
        'missing_year' => [
            'title' => 'Hari libur tahun depan belum diisi',
            'message' => 'Belum ada hari libur kantor untuk tahun :year. Isi agar tanggal penyerahan dan jam kerja tetap benar.',
        ],
    ],
    'security' => [
        'new_device' => [
            'title' => 'Login baru terdeteksi',
            'message' => 'Akun Anda login dari perangkat yang belum pernah digunakan untuk akun ini.',
        ],
        'lockouts' => [
            'title' => 'Pemblokiran login berulang terdeteksi',
            'message' => 'Akun ":account" dibatasi sebanyak :count kali dalam satu jam terakhir.',
        ],
    ],
    'center' => [
        'all' => 'Semua',
        'all_description' => 'Semua notifikasi',
        'chat' => 'Percakapan',
        'chat_description' => 'Pesan negosiasi',
        'quotation' => 'Penawaran',
        'quotation_description' => 'PR dan penawaran',
        'documents' => 'Dokumen PO',
        'document' => 'Dokumen',
        'document_description' => 'Status dokumen impor',
        'invoice' => 'Invoice',
        'invoice_description' => 'Pembaruan invoice lokal',
        'other' => 'Lainnya',
        'other_description' => 'Informasi sistem lainnya',
    ],
    'chat' => [
        'message_title' => 'Pesan baru dari :sender',
        'message_body' => ':preview',
        'attachment_body' => 'Mengirim lampiran dalam percakapan.',
    ],
    'negotiation' => [
        'revision' => [
            'title' => 'Revisi Penawaran Diminta',
            'message' => 'Pengadaan meminta revisi penawaran untuk PR :pr_number.',
        ],
        'accepted' => [
            'title' => 'Penawaran Diterima',
            'message' => 'Penawaran untuk PR :pr_number telah diterima Pengadaan.',
        ],
        'rejected' => [
            'title' => 'Penawaran Ditolak',
            'message' => 'Penawaran untuk PR :pr_number ditolak Pengadaan.',
        ],
        'message' => [
            'title' => 'Pesan Negosiasi Baru',
            'message' => 'Pengadaan mengirim pesan negosiasi untuk PR :pr_number.',
        ],
        'counter_sent' => [
            'title' => 'Penawaran Balik Dikirim',
            'message' => 'Pengadaan mengirim penawaran balik v:version untuk PR :pr_number.',
        ],
        'offer_submitted' => [
            'title' => 'Penawaran Diajukan',
            'message' => 'Supplier mengirim penawaran v:version untuk PR :pr_number.',
        ],
        'approval_requested' => [
            'title' => 'Persetujuan Negosiasi Diminta',
            'message' => 'Persetujuan internal diperlukan untuk penawaran v:version pada PR :pr_number.',
        ],
        'deal_agreed' => [
            'title' => 'Kesepakatan Negosiasi Tercapai',
            'message' => 'Penawaran v:version untuk PR :pr_number telah disepakati.',
        ],
        'deal_rejected' => [
            'title' => 'Negosiasi Ditolak',
            'message' => 'Negosiasi untuk PR :pr_number ditutup karena ditolak.',
        ],
        'offer_expired' => [
            'title' => 'Penawaran Negosiasi Kedaluwarsa',
            'message' => 'Penawaran v:version untuk PR :pr_number telah kedaluwarsa.',
        ],
        'award_released' => [
            'title' => 'Pemenang Dilepas',
            'message' => 'Penetapan pemenang untuk PR :pr_number dilepas agar negosiasi dilanjutkan.',
        ],
        'internal_note' => [
            'title' => 'Catatan Internal Baru',
            'message' => 'Anggota tim menambahkan catatan internal pada PR :pr_number.',
        ],
    ],
];
