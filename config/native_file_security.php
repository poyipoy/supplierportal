<?php

$mib = 1024 * 1024;
$documents = ['pdf', 'jpg', 'jpeg', 'png'];
$office = [...$documents, 'xlsx', 'xls', 'doc', 'docx'];
$profile = static fn (int $bytes, array $extensions): array => ['max_bytes' => $bytes, 'extensions' => $extensions];

return [
    'policy_version' => 'native-v1',
    'requests' => ['max_files' => null, 'max_inspection_seconds' => 60],
    // Native inspection is not an antivirus scan. These are finite safety ceilings,
    // not a certification of hosting capacity or permission to raise ZIP limits.
    'profiles' => [
        'registration' => $profile(5 * $mib, $documents),
        'registration_company' => $profile(10 * $mib, $documents),
        'vendor' => $profile(10 * $mib, $documents),
        'invoice' => $profile(5 * $mib, ['pdf']),
        'ga' => $profile(10 * $mib, $office),
        'payment_voucher' => $profile(10 * $mib, $office),
        'mtc' => $profile(5 * $mib, $documents),
        'shipment' => $profile(10 * $mib, array_diff($office, ['xls'])),
        'qc' => $profile(10 * $mib, ['jpg', 'jpeg', 'png']),
        'profile_avatar' => $profile(2 * $mib, ['jpg', 'jpeg', 'png']),
        'claim' => $profile(10 * $mib, array_diff($office, ['xls'])),
        'chat' => $profile(10 * $mib, $office),
        'refund' => $profile(10 * $mib, $documents),
        'audit' => $profile(10 * $mib, [...$documents, 'xlsx']),
        'po_pdf' => $profile(20 * $mib, ['pdf']),
        'gr_pdf' => $profile(5 * $mib, ['pdf']),
        'po_zip_pdf' => $profile(100 * $mib, ['pdf']),
        'po_zip' => $profile(20 * $mib, ['zip']),
        'spreadsheet_preview' => $profile(10 * $mib, ['xlsx', 'xls', 'csv']),
        // Infor CSV is uncompressed, so the same 70,000 rows need a larger file than XLSX.
        'spreadsheet_import' => $profile(10 * $mib, ['xlsx', 'xls', 'csv']) + ['max_bytes_by_extension' => ['csv' => 25 * $mib]],
        'employee_spreadsheet' => $profile(50 * $mib, ['xlsx', 'xls', 'csv']),
    ],
    'zip' => [
        'max_upload_bytes' => 20 * $mib,
        'max_entries' => 100,
        'max_pdfs' => 100,
        'max_entry_bytes' => 100 * $mib,
        'max_total_bytes' => 100 * $mib,
        'max_metadata_bytes' => 4 * $mib,
        'max_name_bytes' => 1024,
        'chunk_bytes' => 64 * 1024,
        'max_runtime_seconds' => 60,
        'max_working_bytes' => 250 * $mib,
        // Host account quota/reserve is UNKNOWN. Async enablement requires its
        // separately verified positive reserve; zero here never proves capacity.
        'minimum_free_bytes' => 0,
        'maximum_concurrent_batches' => 1,
        'allow_zip64' => false,
        'max_compression_ratio' => 100,
        'compression_ratio_min_uncompressed_bytes' => $mib,
    ],
    'office' => [
        'max_entries' => 1000,
        'max_entry_bytes' => 128 * $mib,
        'max_total_bytes' => 128 * $mib,
        'max_metadata_bytes' => 8 * $mib,
        'max_name_bytes' => 1024,
        'max_runtime_seconds' => 60,
        'allow_zip64' => false,
        'max_compression_ratio' => 250,
        'compression_ratio_min_uncompressed_bytes' => $mib,
        'max_xml_attributes' => 64,
    ],
    // Dedicated streaming PO/GR readers retain their measured large-file contract.
    'streaming_office' => [
        'max_entries' => 1000,
        'max_entry_bytes' => 512 * $mib,
        'max_total_bytes' => 512 * $mib,
        'max_metadata_bytes' => 8 * $mib,
        'max_name_bytes' => 1024,
        'max_runtime_seconds' => 60,
        'allow_zip64' => false,
        'max_compression_ratio' => 250,
        'compression_ratio_min_uncompressed_bytes' => $mib,
        'max_xml_attributes' => 64,
    ],
    'images' => ['max_width' => 20000, 'max_height' => 20000, 'max_pixels' => 40000000],
    'pdf' => ['tail_bytes' => 64 * 1024],
    'csv' => ['max_record_bytes' => $mib, 'max_cell_bytes' => 64 * 1024, 'max_columns' => 16384],
];
