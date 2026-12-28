<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use Tests\TestCase;

class AsdSte100CopyGuardTest extends TestCase
{
    /**
     * Exact keys permitted to contain a literal semicolon character.
     *
     * @var list<string>
     */
    private const SEMICOLON_ALLOWLIST = [
        'exports.advanced.csv_delimiter_semicolon',
    ];

    /**
     * Exact keys permitted to keep parenthetical "(s)" (statutory PDFs, shortcut hint, Infor LN scrollbar).
     *
     * @var list<string>
     */
    private const PARENS_S_ALLOWLIST = [
        'documents.po.introduction',
        'documents.po.notes.msds',
        'documents.qc.conclusion_ng',
        'purchasing.infor.save_tip',
        'table.records.previous_records',
        'table.records.next_records',
    ];

    /**
     * Statutory/contractual keys exempt from the Indonesian "harap"/"mohon" and PO/PR glossary rules.
     *
     * @var list<string>
     */
    private const STATUTORY_GLOSSARY_ALLOWLIST = [
        'documents.po.notes.msds',
        'documents.po.notes.signed_copy',
        'documents.copy.purchase_order',
    ];

    /**
     * Statutory/legal or structured multi-line template keys exempt from sentence-length caps.
     *
     * @var list<string>
     */
    private const LONG_SENTENCE_ALLOWLIST = [
        'registration.declaration',
        'local_invoice.refund_contact.body',
        'local_invoice.refund_contact.whatsapp_body',
        'auth.password_assistance.template',
    ];

    /**
     * @return iterable<array{locale: string, fullKey: string, value: string}>
     */
    private function allTranslations(): iterable
    {
        foreach (['en', 'id'] as $locale) {
            foreach (glob(lang_path($locale.'/*.php')) as $path) {
                $domain = basename($path, '.php');
                $data = require $path;

                if (! is_array($data)) {
                    continue;
                }

                foreach (Arr::dot($data) as $key => $value) {
                    if (! is_string($value)) {
                        continue;
                    }

                    yield [
                        'locale' => $locale,
                        'fullKey' => $domain.'.'.$key,
                        'value' => $value,
                    ];
                }
            }
        }
    }

    public function test_no_prose_semicolons_in_translation_files(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if (in_array($entry['fullKey'], self::SEMICOLON_ALLOWLIST, true)) {
                continue;
            }

            if (str_contains($entry['value'], ';')) {
                $offenders[] = $entry['locale'].'/'.$entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'Prose semicolons are forbidden in user-facing translations.');
    }

    public function test_no_english_contractions_in_en_translation_files(): void
    {
        $pattern = "/\b(can't|won't|don't|doesn't|isn't|aren't|couldn't|shouldn't|wouldn't|didn't|haven't|hasn't|wasn't|weren't|you're|we're|they're|it's|that's|there's|let's|i'm)\b/i";
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if ($entry['locale'] !== 'en') {
                continue;
            }

            if (preg_match($pattern, $entry['value'])) {
                $offenders[] = $entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'ASD-STE100 forbids informal English contractions.');
    }

    public function test_no_latinisms_or_slash_conjunctions_in_translation_files(): void
    {
        $pattern = '/\b(e\.g\.|i\.e\.|etc\.|mis\.|dsb\.|dll\.|dan\/atau)\b/i';
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if (preg_match($pattern, $entry['value'])) {
                $offenders[] = $entry['locale'].'/'.$entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'Latin abbreviations and slash conjunctions are forbidden.');
    }

    public function test_no_technical_or_statistical_jargon_in_user_facing_translations(): void
    {
        $pattern = '/(Zero dual-axis|P10-P90|P25-P75|\bIQR\b|Pareto frontier|quintile|\bt-1\b|direct database access|server calculates authoritative|\brequest key\b|\bbuffered\b|Raw integer batch IDs|hashed identifiers|Finance V2|Master Data Supplier V2|READY_TO_PAY|WAITING_PHYSICAL_DOCUMENT|di-VOID|gap locks|cryptographically signed|kriptografis|php artisan migrate|\b16 KiB\b|\bMiB\b|\bKiB\b|\bQR token\b|\bMFA\b|left triangle|right rail|\[A\] boxes|worker ekspor|export worker|HTTP :status|\bpayload\b|\bendpoint\b|\bwebhook\b|\bwebsocket\b|\bstack trace\b|\bserver-side\b|\bclient-side\b|\bmodal\b|rate limit|atomically|secara atomik|authoritative|\bupsert\b)/i';
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            $withoutPlaceholders = preg_replace('/:[a-zA-Z][a-zA-Z0-9_]*/', '', $entry['value']) ?? $entry['value'];

            if (preg_match($pattern, $withoutPlaceholders, $match)) {
                $offenders[] = sprintf('%s/%s [%s]: %s', $entry['locale'], $entry['fullKey'], $match[0], $entry['value']);
            }
        }

        $this->assertSame([], $offenders, 'Technical, backend, and statistical jargon must stay out of user-facing copy.');
    }

    public function test_canonical_indonesian_glossary_rules_are_enforced(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if ($entry['locale'] !== 'id') {
                continue;
            }

            $withoutPlaceholders = preg_replace('/:[a-zA-Z][a-zA-Z0-9_]*/', '', $entry['value']) ?? $entry['value'];

            if (preg_match('/\bfile\b/i', $withoutPlaceholders)) {
                $offenders[] = $entry['fullKey'].' [file -> berkas]: '.$entry['value'];
            }

            if (preg_match('/\b(bila|apabila)\b/i', $withoutPlaceholders)) {
                $offenders[] = $entry['fullKey'].' [bila/apabila -> jika]: '.$entry['value'];
            }

            if (! in_array($entry['fullKey'], self::STATUTORY_GLOSSARY_ALLOWLIST, true)) {
                if (preg_match('/\b(harap|mohon)\b/i', $withoutPlaceholders)) {
                    $offenders[] = $entry['fullKey'].' [harap/mohon -> silakan]: '.$entry['value'];
                }

                if (preg_match('/(Pesanan Pembelian|Permintaan Pembelian|Waiting QC)/i', $withoutPlaceholders)) {
                    $offenders[] = $entry['fullKey'].' [glossary drift]: '.$entry['value'];
                }
            }
        }

        $this->assertSame([], $offenders, 'Indonesian canonical glossary rules violated.');
    }

    public function test_no_parenthetical_plural_s_outside_allowlist(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if (in_array($entry['fullKey'], self::PARENS_S_ALLOWLIST, true)) {
                continue;
            }

            if (preg_match('/\(s\)/i', $entry['value'])) {
                $offenders[] = $entry['locale'].'/'.$entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'Use natural singular/plural wording instead of "(s)".');
    }

    public function test_sentence_length_stays_concise_outside_statutory_templates(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if (in_array($entry['fullKey'], self::LONG_SENTENCE_ALLOWLIST, true)) {
                continue;
            }

            // Split trans_choice variants and multi-line notes first, then sentence boundaries.
            $segments = preg_split('/\||\R+/', trim(strip_tags($entry['value']))) ?: [];
            foreach ($segments as $segment) {
                $sentences = preg_split('/(?<=[.!?])\s+/', trim($segment)) ?: [];
                foreach ($sentences as $sentence) {
                    $words = preg_split('/\s+/', trim($sentence), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    if (count($words) > 32) {
                        $offenders[] = sprintf('%s/%s (%dw): %s', $entry['locale'], $entry['fullKey'], count($words), $sentence);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Keep user-facing sentences concise (ASD-STE100).');
    }

    public function test_receipt_verification_statements_avoid_cryptographic_jargon(): void
    {
        foreach (['local_invoice.receipt.statement', 'ga.receipt.statement'] as $key) {
            foreach (['en', 'id'] as $locale) {
                $text = __($key, [], $locale);
                $this->assertDoesNotMatchRegularExpression('/cryptograph|kriptograf/i', $text, $locale.'/'.$key);
                $this->assertStringNotContainsString(';', $text, $locale.'/'.$key);
            }
        }

        // Statutory physical submission notice remains intact (DocumentFormStyleTest contract).
        $this->assertStringContainsString(
            'This receipt only records your online submission',
            __('local_invoice.receipt.instruction', [], 'en')
        );
    }
}
