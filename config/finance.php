<?php

$isProduction = env('APP_ENV') === 'production';

return [
    'maker_checker' => [
        'physical_receipt' => env('FINANCE_MAKER_CHECKER_PHYSICAL_RECEIPT', true),
        'section_verification' => env('FINANCE_MAKER_CHECKER_SECTION_VERIFICATION', true),
        'ready_to_pay' => env('FINANCE_MAKER_CHECKER_READY_TO_PAY', true),
        'batch_finalize' => env('FINANCE_MAKER_CHECKER_BATCH_FINALIZE', true),
        'voucher_settlement' => env('FINANCE_MAKER_CHECKER_VOUCHER_SETTLEMENT', true),
        'ga_basic_verify' => env('FINANCE_MAKER_CHECKER_GA_BASIC_VERIFY', true),
        'dept_head_escalation' => env('FINANCE_MAKER_CHECKER_DEPT_HEAD_ESCALATION', true),
        'allow_admin_override' => env('FINANCE_MAKER_CHECKER_ALLOW_ADMIN_OVERRIDE', true),
    ],

    'limits' => [
        'ga_claim_max_amount' => env('FINANCE_GA_CLAIM_MAX_AMOUNT', $isProduction ? null : '100000000.00'),
        'bank_fee_max_amount' => env('FINANCE_BANK_FEE_MAX_AMOUNT', $isProduction ? null : '100000.00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Interbank transfer rules for supplier DRP groups
    |--------------------------------------------------------------------------
    |
    | Non-BCA groups with a subtotal above llg_max_amount (SKNBI per-transaction
    | limit, PADG 21/11/PADG/2019) are exported as RTGS and get rtgs_fee as the
    | default bank fee. The RTGS default is an unconfirmed third-party figure;
    | Finance must set FINANCE_BANK_FEE_RTGS to the contracted KlikBCA Bisnis rate.
    | rtgs_fee must not exceed limits.bank_fee_max_amount.
    |
    */
    'bank_transfer' => [
        'llg_max_amount' => env('FINANCE_LLG_MAX_AMOUNT', '1000000000.00'),
        'rtgs_fee' => env('FINANCE_BANK_FEE_RTGS', '25000.00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Official ADASI Refund Account Configuration
    |--------------------------------------------------------------------------
    |
    | Used across the supplier portal to present official ADASI bank account
    | details for overpayment refund transfers and finance contact.
    | In production, explicit environment variables are required.
    |
    */
    'adasi_refund_account' => [
        'bank_name' => env('ADASI_REFUND_BANK', 'Bank Central Asia (BCA)'),
        'account_number' => env('ADASI_REFUND_ACCOUNT_NO', env('ADASI_REFUND_ACCOUNT_NUMBER', $isProduction ? null : '0000000000')),
        'account_holder' => env('ADASI_REFUND_ACCOUNT_HOLDER', 'PT Astra Daido Steel Indonesia'),
        'finance_contact' => env('ADASI_FINANCE_CONTACT', env('ADASI_REFUND_CONTACT', $isProduction ? null : 'finance@example.test')),
        'finance_email' => env('ADASI_FINANCE_EMAIL', env('ADASI_REFUND_EMAIL', $isProduction ? null : 'finance@example.test')),
        'finance_wa' => env('ADASI_FINANCE_WA', env('ADASI_REFUND_WA', $isProduction ? null : '080000000000')),
    ],

    /*
    |--------------------------------------------------------------------------
    | BCA Transfer Debit Account
    |--------------------------------------------------------------------------
    |
    | ADASI's BCA debiting account number used in the TARIKAN TRANSFER export
    | (columns D "Debited Acc." and L "Charges Acc.").
    | In production, explicit environment variables are required.
    |
    */
    'transfer_debit_account' => env('ADASI_TRANSFER_DEBIT_ACCOUNT', $isProduction ? null : '0000000000'),

    'three_way_match' => [
        'tolerance_idr' => env('FINANCE_THREE_WAY_MATCH_TOLERANCE_IDR', '100.00'),
        'tolerance_percent' => env('FINANCE_THREE_WAY_MATCH_TOLERANCE_PERCENT', '0.50'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Suggestions read from the supplier's invoice PDF
    |--------------------------------------------------------------------------
    |
    | When on, the local invoice form reads the chosen invoice and tax invoice
    | PDF inside the supplier's browser and offers the values it finds. Nothing
    | read from the file is sent to the server.
    |
    */
    'invoice_pdf_reading' => [
        'enabled' => (bool) env('INVOICE_PDF_READING_ENABLED', false),
    ],
];
