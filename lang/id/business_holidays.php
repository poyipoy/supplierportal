<?php

return [
    'title' => 'Hari Libur Kantor',
    'subtitle' => 'Hari kantor tutup selain akhir pekan. Tanggal mendatang ditampilkan lebih dulu, lalu tanggal yang sudah lewat.',
    'fields' => [
        'date' => 'Tanggal',
        'weekday' => 'Hari',
        'name' => 'Nama Hari Libur',
        'name_placeholder' => 'Contoh: Ulang tahun perusahaan',
        'type' => 'Jenis',
        'office' => 'Kantor',
        'updated_at' => 'Terakhir Diubah',
        'updated_by' => 'Diubah Oleh',
    ],
    'types' => [
        'national' => 'Libur Nasional',
        'joint_leave' => 'Cuti Bersama',
        'company' => 'Libur Perusahaan',
    ],
    'office' => [
        'closed' => 'Tutup',
        'open' => 'Buka',
    ],
    'actions' => [
        'add' => 'Tambah Hari Libur',
        'edit' => 'Ubah Hari Libur',
        'delete' => 'Hapus Hari Libur',
        'create' => 'Buat',
        'save' => 'Simpan',
        'cancel' => 'Batal',
    ],
    'dialog' => [
        'supplier_notice' => 'Supplier yang menjadwalkan penyerahan dokumen pada tanggal yang menjadi tutup akan diberi notifikasi.',
    ],
    'calendar' => [
        'closed_message' => 'Kantor tutup pada :date (:name).',
        'closed_day' => 'tutup: :name',
        'closed_list' => 'Kantor tutup:',
    ],
    'confirm' => [
        'delete_title' => 'Hapus hari libur?',
        'delete_text' => ':name pada :date akan dihapus, sehingga kantor dianggap buka pada tanggal itu.',
    ],
    'feedback' => [
        'saved' => 'Hari libur disimpan.',
        'saved_with_impact' => 'Hari libur disimpan. Invoice terjadwal pada tanggal itu: :invoices. Supplier: :suppliers.',
        'deleted' => 'Hari libur dihapus.',
    ],
    'validation' => [
        'date_taken' => 'Tanggal ini sudah punya hari libur. Ubah baris tersebut.',
    ],
    'empty' => [
        'title' => 'Belum ada hari libur',
        'body' => 'Tambahkan hari libur untuk menandai hari kantor tutup.',
    ],
    'search' => [
        'label' => 'Cari hari libur',
        'placeholder' => 'Cari nama hari libur',
    ],
];
