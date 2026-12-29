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
     * Statutory/legal keys exempt from sentence-length caps.
     *
     * @var list<string>
     */
    private const LONG_SENTENCE_ALLOWLIST = [
        'registration.declaration',
    ];

    /**
     * Pinned history notes exempt from the "via" Latinism check (TranslationContentTest contract).
     *
     * @var list<string>
     */
    private const VIA_ALLOWLIST = [
        'ga.history.direct_drp_approved',
    ];

    private const MAX_SENTENCE_WORDS = 25;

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

    private static function stripPlaceholders(string $value): string
    {
        return preg_replace('/:[a-zA-Z][a-zA-Z0-9_]*/', '', $value) ?? $value;
    }

    private static function hasProseSemicolon(string $value): bool
    {
        return preg_match('/[;\x{FF1B}\x{FE54}\x{037E}]/u', $value) === 1;
    }

    private static function hasEnglishContraction(string $value): bool
    {
        $pattern = "/\b(?:can|won|don|doesn|isn|aren|couldn|shouldn|wouldn|didn|haven|hasn|hadn|wasn|weren|mustn|needn|shan|mightn|ain)['\x{2019}]t\b"
            ."|\b(?:you|we|they)['\x{2019}](?:re|ll|ve|d)\b"
            ."|\b(?:it|that|there|what|who|where|when|why|how|he|she|here)['\x{2019}]s\b"
            ."|\b(?:it|i)['\x{2019}](?:ll|d)\b"
            ."|\bi['\x{2019}](?:m|ve)\b"
            ."|\blet['\x{2019}]s\b/iu";

        return preg_match($pattern, $value) === 1;
    }

    private static function hasLatinismOrSlashConjunction(string $value, bool $allowVia = false): bool
    {
        $pattern = '/(?<![A-Za-z])(?:e\.g\.|i\.e\.|etc\.|mis\.|dsb\.|dll\.|dst\.|dan\/atau|and\/or|a\/n|s\/d|s\.d\.)(?![A-Za-z])/i';
        if (preg_match($pattern, $value) === 1) {
            return true;
        }

        if (! $allowVia && preg_match('/\bvia\b/i', $value) === 1) {
            return true;
        }

        return false;
    }

    private static function matchTechnicalJargon(string $value): ?string
    {
        // Check raw value BEFORE stripping :placeholders so "HTTP :status" and "HTTP 500" are caught.
        if (preg_match('/\bHTTP\s+(?:\d{3}|:[a-zA-Z_][a-zA-Z0-9_]*)/i', $value, $match) === 1) {
            return $match[0];
        }

        $withoutPlaceholders = self::stripPlaceholders($value);

        // Case-sensitive raw machine status enums (SCREAMING_SNAKE_CASE).
        $rawEnumPattern = '/\b(?:READY_TO_PAY|WAITING_PHYSICAL_DOCUMENT|FINALIZED|PARTIALLY_PAID|NEED_REVISION|UNDER_VERIFICATION)\b/';
        if (preg_match($rawEnumPattern, $withoutPlaceholders, $match) === 1) {
            return $match[0];
        }

        // Case-insensitive technical, backend, infra, and statistical jargon.
        $jargonPattern = '/(Zero dual-axis|P10-P90|P25-P75|\bIQR\b|Pareto frontier|quintile|\bt-1\b|direct database access|server calculates authoritative|\brequest key\b|\bbuffered\b|Raw integer batch IDs|hashed identifiers|Finance V2|Master Data Supplier V2|di-VOID|gap locks|cryptographically signed|kriptografis|php artisan migrate|\b16 KiB\b|\bMiB\b|\bKiB\b|\bQR token\b|\bMFA\b|left triangle|right rail|\[A\] boxes|worker ekspor|export worker|\bpayload\b|\bendpoint\b|\bwebhook\b|\bwebsocket\b|\bstack trace\b|\bserver-side\b|\bclient-side\b|\bmodal\b|rate limit|atomically|secara atomik|authoritative|\bupsert\b|max_file_uploads|hosting capacity|kapasitas hosting|SHA-256 Checksum|\bpr_item_id\b|\bdeterministic\b|\bdeterministik\b|\basynchronous\b|\basync\b|\'submitted\'|\'accepted\')/i';

        if (preg_match($jargonPattern, $withoutPlaceholders, $match) === 1) {
            return $match[0];
        }

        return null;
    }

    private static function matchIndonesianGlossaryViolation(string $fullKey, string $value): ?string
    {
        $withoutPlaceholders = self::stripPlaceholders($value);

        if (preg_match('/\bfile\b/i', $withoutPlaceholders) === 1) {
            return 'file -> berkas';
        }

        if (preg_match('/\b(bila|apabila)\b/i', $withoutPlaceholders) === 1) {
            return 'bila/apabila -> jika';
        }

        if (preg_match('/(?:Autentikasi\s+Dua\s+Faktor|\bDua\s+Faktor\b)/i', $withoutPlaceholders) === 1) {
            return 'Autentikasi Dua Faktor -> Verifikasi 2 Langkah (2FA)';
        }

        if (! in_array($fullKey, self::STATUTORY_GLOSSARY_ALLOWLIST, true)) {
            if (preg_match('/\b(harap|mohon)\b/i', $withoutPlaceholders) === 1) {
                return 'harap/mohon -> silakan';
            }

            if (preg_match('/(Pesanan Pembelian|Permintaan Pembelian|Waiting QC)/i', $withoutPlaceholders) === 1) {
                return 'glossary drift';
            }
        }

        return null;
    }

    private static function hasParentheticalPlural(string $value): bool
    {
        return preg_match('/\((?:e?s|ies|n)\)/i', $value) === 1;
    }

    /**
     * @return list<array{words: int, sentence: string}>
     */
    private static function findLongSentences(string $value, int $maxWords = self::MAX_SENTENCE_WORDS): array
    {
        $hits = [];

        // Split trans_choice variants and multi-line notes first, then sentence boundaries.
        $segments = preg_split('/\||\R+/', trim(strip_tags($value))) ?: [];
        foreach ($segments as $segment) {
            $sentences = preg_split('/(?<=[.!?])\s+/', trim($segment)) ?: [];
            foreach ($sentences as $sentence) {
                $words = preg_split('/\s+/', trim($sentence), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (count($words) > $maxWords) {
                    $hits[] = [
                        'words' => count($words),
                        'sentence' => $sentence,
                    ];
                }
            }
        }

        return $hits;
    }

    public function test_no_prose_semicolons_in_translation_files(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if (in_array($entry['fullKey'], self::SEMICOLON_ALLOWLIST, true)) {
                continue;
            }

            if (self::hasProseSemicolon($entry['value'])) {
                $offenders[] = $entry['locale'].'/'.$entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'Prose semicolons (ASCII or Unicode) are forbidden in user-facing translations.');
    }

    public function test_no_english_contractions_in_en_translation_files(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if ($entry['locale'] !== 'en') {
                continue;
            }

            if (self::hasEnglishContraction($entry['value'])) {
                $offenders[] = $entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'ASD-STE100 forbids informal English contractions.');
    }

    public function test_no_latinisms_or_slash_conjunctions_in_translation_files(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            $allowVia = in_array($entry['fullKey'], self::VIA_ALLOWLIST, true);

            if (self::hasLatinismOrSlashConjunction($entry['value'], $allowVia)) {
                $offenders[] = $entry['locale'].'/'.$entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'Latin abbreviations and slash conjunctions are forbidden.');
    }

    public function test_no_technical_or_statistical_jargon_in_user_facing_translations(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            $match = self::matchTechnicalJargon($entry['value']);
            if ($match !== null) {
                $offenders[] = sprintf('%s/%s [%s]: %s', $entry['locale'], $entry['fullKey'], $match, $entry['value']);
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

            $violation = self::matchIndonesianGlossaryViolation($entry['fullKey'], $entry['value']);
            if ($violation !== null) {
                $offenders[] = sprintf('%s [%s]: %s', $entry['fullKey'], $violation, $entry['value']);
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

            if (self::hasParentheticalPlural($entry['value'])) {
                $offenders[] = $entry['locale'].'/'.$entry['fullKey'].': '.$entry['value'];
            }
        }

        $this->assertSame([], $offenders, 'Use natural singular/plural wording instead of parenthetical plural suffixes.');
    }

    public function test_sentence_length_stays_concise_outside_statutory_templates(): void
    {
        $offenders = [];

        foreach ($this->allTranslations() as $entry) {
            if (in_array($entry['fullKey'], self::LONG_SENTENCE_ALLOWLIST, true)) {
                continue;
            }

            foreach (self::findLongSentences($entry['value']) as $hit) {
                $offenders[] = sprintf('%s/%s (%dw): %s', $entry['locale'], $entry['fullKey'], $hit['words'], $hit['sentence']);
            }
        }

        $this->assertSame([], $offenders, 'Keep user-facing sentences at most '.self::MAX_SENTENCE_WORDS.' words (ASD-STE100).');
    }

    public function test_receipt_verification_statements_avoid_cryptographic_jargon(): void
    {
        foreach (['local_invoice.receipt.statement', 'ga.receipt.statement'] as $key) {
            foreach (['en', 'id'] as $locale) {
                $text = __($key, [], $locale);
                $this->assertDoesNotMatchRegularExpression('/cryptograph|kriptograf/i', $text, $locale.'/'.$key);
                $this->assertFalse(self::hasProseSemicolon($text), $locale.'/'.$key);
            }
        }

        // Statutory physical submission notice remains intact (DocumentFormStyleTest contract).
        $this->assertStringContainsString(
            'This receipt only records your online submission',
            __('local_invoice.receipt.instruction', [], 'en')
        );
    }

    public function test_copy_guard_regexes_reject_known_synthetic_violations(): void
    {
        // ASCII and Unicode semicolons
        $this->assertTrue(self::hasProseSemicolon('First clause; second clause.'));
        $this->assertTrue(self::hasProseSemicolon("Text\u{FF1B}more"));
        $this->assertTrue(self::hasProseSemicolon("Text\u{FE54}more"));
        $this->assertTrue(self::hasProseSemicolon("Text\u{037E}more"));
        $this->assertFalse(self::hasProseSemicolon('First sentence. Second sentence.'));

        // Straight and curly apostrophe English contractions
        foreach (["can't", "can\u{2019}t", "hadn't", "you'll", "we\u{2019}ve", "they'd", "what's", "mustn't", "here\u{2019}s"] as $sample) {
            $this->assertTrue(self::hasEnglishContraction("User {$sample} proceed."), "Expected contraction match for {$sample}");
        }
        $this->assertFalse(self::hasEnglishContraction('Users cannot proceed with its own request.'));

        // Latinisms, slash conjunctions, and Indonesian abbreviations
        foreach (['e.g., PO123', 'i.e. confirmed', 'items, etc.', 'mis. faktur', 'dsb.', 'dll.', 'dst.', 'dan/atau', 'and/or', 'a/n PT ADASI', '1 s/d 5', '1 s.d. 5', 'Send via email'] as $sample) {
            $this->assertTrue(self::hasLatinismOrSlashConjunction($sample), "Expected Latinism match for {$sample}");
        }
        $this->assertFalse(self::hasLatinismOrSlashConjunction('Send by email, such as PDF or CSV.'));

        // Technical/infra jargon, HTTP :status before placeholder stripping, raw machine enums
        foreach ([
            'Request failed with HTTP :status.',
            'Server returned HTTP 500.',
            'Status is UNDER_VERIFICATION.',
            'Claim is NEED_REVISION.',
            'Batch is PARTIALLY_PAID.',
            'Exceeds PHP max_file_uploads limit.',
            'Upload runs via async job due to hosting capacity.',
            'Copy SHA-256 Checksum',
            'Missing pr_item_id column.',
            'Sorting uses deterministic order.',
            "Only 'submitted' quotations allowed.",
        ] as $sample) {
            $this->assertNotNull(self::matchTechnicalJargon($sample), "Expected jargon match for {$sample}");
        }
        $this->assertNull(self::matchTechnicalJargon('Invoice is under verification and finalized for payment.'));

        // Indonesian canonical glossary rules including 2FA
        $this->assertNotNull(self::matchIndonesianGlossaryViolation('security.title', 'Autentikasi Dua Faktor'));
        $this->assertNotNull(self::matchIndonesianGlossaryViolation('admin.two_factor', 'Reset Dua Faktor'));
        $this->assertNull(self::matchIndonesianGlossaryViolation('security.title', 'Verifikasi 2 Langkah (2FA)'));

        // Parenthetical plurals
        foreach (['item(s)', 'box(es)', 'entry(ies)', 'record(n)'] as $sample) {
            $this->assertTrue(self::hasParentheticalPlural($sample), "Expected plural match for {$sample}");
        }
        $this->assertFalse(self::hasParentheticalPlural('1 item or 2 items'));

        // Sentence length > 25 words
        $twentySixWords = implode(' ', array_fill(0, 26, 'word')).'.';
        $twentyFiveWords = implode(' ', array_fill(0, 25, 'word')).'.';
        $this->assertNotEmpty(self::findLongSentences($twentySixWords));
        $this->assertSame([], self::findLongSentences($twentyFiveWords));
    }
}
