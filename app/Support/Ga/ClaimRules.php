<?php

namespace App\Support\Ga;

use App\Models\GaClaim;
use App\Models\GaUpdItem;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\Pdf\FormDocument;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Single source for the Entertainment Sales multi-event nominative rules,
 * company branch letterhead rules, and Advance Payment request rules.
 * Shared by the self-service form, payment voucher form, settlement form, and services.
 */
final class ClaimRules
{
    public const AMOUNT_REGEX = 'regex:/^\d{1,16}(\.\d{1,2})?$/';

    private const AMOUNT_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    public const KM_REGEX = 'regex:/^\d{1,8}(\.\d{1,2})?$/';

    private const KM_PATTERN = '/^\d{1,8}(\.\d{1,2})?$/';

    /**
     * Claim types whose supporting attachments are optional on create, PV, and resubmit.
     *
     * @var array<int, string>
     */
    public const OPTIONAL_SUPPORTING_CLAIM_TYPES = [
        GaClaim::TYPE_ENTERTAINMENT_SALES,
        GaClaim::TYPE_UPD_EMPLOYEE,
        GaClaim::TYPE_UPD_SALES,
        GaClaim::TYPE_ADVANCE_PAYMENT,
    ];

    public static function requiresSupportingAttachment(?string $claimType): bool
    {
        return ! in_array((string) $claimType, self::OPTIONAL_SUPPORTING_CLAIM_TYPES, true);
    }

    /**
     * @return list<mixed>
     */
    public static function companyBranch(): array
    {
        return ['nullable', 'string', Rule::in(FormDocument::branchKeys())];
    }

    /**
     * @return array<string, mixed>
     */
    public static function entertainment(string $prefix = '', bool $requireValueDate = true): array
    {
        $other = (string) config('ga_claims.entertainment_other_type', 'other');
        $maxItems = (int) config('ga_claims.max_entertainment_items', 25);
        $maxRelations = (int) config('ga_claims.max_relations', 20);
        $today = BusinessTime::today()->toDateString();

        $positiveAmountRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value)) {
                return;
            }
            $raw = trim((string) $value);
            if (preg_match(self::AMOUNT_PATTERN, $raw) !== 1) {
                return;
            }
            if (Money::compare(Money::normalize($raw), '0.01') < 0) {
                $fail(__('ga.entertainment.validation.amount_positive'));
            }
        };

        $totalPersonMinRule = new class implements DataAwareRule, ValidationRule
        {
            /** @var array<string, mixed> */
            private array $data = [];

            public function setData(array $data): static
            {
                $this->data = $data;

                return $this;
            }

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                if (! is_numeric($value)) {
                    return;
                }
                $itemPath = preg_replace('/\.total_person$/', '', $attribute);
                if (! is_string($itemPath) || $itemPath === $attribute) {
                    return;
                }
                $relations = data_get($this->data, $itemPath.'.relations', []);
                $count = count(ClaimRules::relationRows($relations));
                if ($count > 0 && (int) $value < $count) {
                    $fail(__('ga.entertainment.validation.total_person_min_relations', ['count' => $count]));
                }
            }
        };

        return [
            $prefix.'entertainment_items' => ['required', 'array', 'min:1', 'max:'.$maxItems],
            $prefix.'entertainment_items.*.given_on' => array_values(array_filter([
                'required',
                'date_format:Y-m-d',
                $requireValueDate ? 'before_or_equal:'.$today : null,
            ])),
            $prefix.'entertainment_items.*.type' => ['required', Rule::in((array) config('ga_claims.entertainment_types', []))],
            $prefix.'entertainment_items.*.type_note' => ['nullable', 'string', 'max:150', 'required_if:'.$prefix.'entertainment_items.*.type,'.$other],
            $prefix.'entertainment_items.*.venue_name' => ['required', 'string', 'max:200'],
            $prefix.'entertainment_items.*.venue_address' => ['required', 'string', 'max:500'],
            $prefix.'entertainment_items.*.amount' => ['required', self::AMOUNT_REGEX, $positiveAmountRule],
            $prefix.'entertainment_items.*.total_person' => ['required', 'integer', 'min:1', 'max:999', $totalPersonMinRule],
            $prefix.'entertainment_items.*.business_purpose' => ['nullable', 'string', 'max:1000'],
            $prefix.'entertainment_items.*.internal_participants' => ['nullable', 'string', 'max:500'],
            $prefix.'entertainment_items.*.relations' => ['required', 'array', 'min:1', 'max:'.$maxRelations],
            $prefix.'entertainment_items.*.relations.*.name' => ['required', 'string', 'max:150'],
            $prefix.'entertainment_items.*.relations.*.position' => ['required', 'string', 'max:150'],
            $prefix.'entertainment_items.*.relations.*.company' => ['required', 'string', 'max:200'],
            $prefix.'entertainment_items.*.relations.*.business_type' => ['required', 'string', 'max:150'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function advanceRequest(): array
    {
        return [
            'advance_category' => ['required', Rule::in(GaClaim::ADVANCE_CATEGORIES)],
            'description' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * Multi-item validation rules for UPD Employee & UPD Sales claims.
     *
     * @return array<string, mixed>
     */
    public static function upd(string $prefix = '', bool $requireValueDate = true): array
    {
        $maxItems = (int) config('ga_claims.max_upd_items', 50);
        $today = BusinessTime::today()->toDateString();

        $positiveAmountRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value)) {
                return;
            }
            $raw = trim((string) $value);
            if (preg_match(self::AMOUNT_PATTERN, $raw) !== 1) {
                return;
            }
            if (Money::compare(Money::normalize($raw), '0.01') < 0) {
                $fail(__('ga.upd.validation.amount_positive'));
            }
        };

        $kmAfterMinBeforeRule = new class implements DataAwareRule, ValidationRule
        {
            /** @var array<string, mixed> */
            private array $data = [];

            public function setData(array $data): static
            {
                $this->data = $data;

                return $this;
            }

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                $afterRaw = is_scalar($value) ? trim((string) $value) : '';
                if ($afterRaw === '' || ! ClaimRules::isValidKmString($afterRaw)) {
                    return;
                }
                $itemPath = preg_replace('/\.km_after$/', '', $attribute);
                if (! is_string($itemPath) || $itemPath === $attribute) {
                    return;
                }
                $beforeRaw = data_get($this->data, $itemPath.'.km_before');
                $beforeTrimmed = is_scalar($beforeRaw) ? trim((string) $beforeRaw) : '';
                if ($beforeTrimmed === '' || ! ClaimRules::isValidKmString($beforeTrimmed)) {
                    return;
                }
                if (Money::compare($afterRaw, $beforeTrimmed, 2) < 0) {
                    $fail(__('ga.upd.validation.km_after_gte_before'));
                }
            }
        };

        return [
            $prefix.'upd_period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            $prefix.'upd_npk' => ['nullable', 'string', 'max:40'],
            $prefix.'upd_items' => ['required', 'array', 'min:1', 'max:'.$maxItems],
            $prefix.'upd_items.*.item_date' => array_values(array_filter([
                'required',
                'date_format:Y-m-d',
                $requireValueDate ? 'before_or_equal:'.$today : null,
            ])),
            $prefix.'upd_items.*.claim_description' => ['required', 'string', 'max:180'],
            $prefix.'upd_items.*.destination' => ['nullable', 'string', 'max:180'],
            $prefix.'upd_items.*.eligibility_code' => ['required', 'string', Rule::in(GaUpdItem::ELIGIBILITY_CODES)],
            $prefix.'upd_items.*.km_over_60' => ['nullable', 'string', 'max:50'],
            $prefix.'upd_items.*.km_before' => ['nullable', 'string', self::KM_REGEX],
            $prefix.'upd_items.*.km_after' => ['nullable', 'string', self::KM_REGEX, $kmAfterMinBeforeRule],
            $prefix.'upd_items.*.km_net' => ['nullable', 'string', self::KM_REGEX],
            $prefix.'upd_items.*.amount' => ['required', self::AMOUNT_REGEX, $positiveAmountRule],
        ];
    }

    /**
     * Loose rules for "Simpan draft": shape and length only.
     *
     * @return array<string, mixed>
     */
    public static function draft(): array
    {
        $maxItems = (int) config('ga_claims.max_entertainment_items', 25);
        $maxUpdItems = (int) config('ga_claims.max_upd_items', 50);

        return [
            'draft' => ['nullable', 'string', 'max:64'],
            'company_branch' => self::companyBranch(),
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
            'advance_category' => ['nullable', Rule::in(GaClaim::ADVANCE_CATEGORIES)],
            'upd_period' => ['nullable', 'string', 'max:7'],
            'upd_npk' => ['nullable', 'string', 'max:40'],
            'upd_items' => ['nullable', 'array', 'max:'.$maxUpdItems],
            'upd_items.*' => ['nullable', 'array'],
            'entertainment_items' => ['nullable', 'array', 'max:'.$maxItems],
            'entertainment_items.*' => ['nullable', 'array'],
            'entertainment' => ['nullable', 'array'],
            'relations' => ['nullable', 'array', 'max:'.(int) config('ga_claims.max_relations', 20)],
            'relations.*' => ['nullable', 'array'],
            'kept_document_ids' => ['nullable', 'array', 'max:30'],
            'kept_document_ids.*' => ['string', 'max:32'],
            'supporting' => ['nullable', 'array', 'max:'.(int) config('ga_claims.evidence_max_files', 5)],
            'supporting.*' => ['file', 'max:10240'],
        ];
    }

    /**
     * Messages that name the field the user sees (both locales, lang/{en,id}/ga.php).
     *
     * @return array<string, string>
     */
    public static function messages(string $prefix = ''): array
    {
        return [
            'company_branch.in' => __('payment_voucher.validation.invalid_branch'),
            $prefix.'entertainment_items.required' => __('ga.entertainment.validation.items_required'),
            $prefix.'entertainment_items.min' => __('ga.entertainment.validation.items_required'),
            $prefix.'entertainment_items.*.type_note.required_if' => __('ga.entertainment.validation.type_note'),
            $prefix.'entertainment_items.*.relations.required' => __('ga.entertainment.validation.relations_required'),
            $prefix.'entertainment_items.*.relations.min' => __('ga.entertainment.validation.relations_required'),
            $prefix.'entertainment_items.*.given_on.before_or_equal' => __('ga.entertainment.validation.given_on_future'),
            $prefix.'entertainment_items.*.amount.required' => __('ga.entertainment.validation.amount_required'),
            $prefix.'entertainment_items.*.amount.regex' => __('ga.entertainment.validation.amount_positive'),
            $prefix.'entertainment_items.*.total_person.required' => __('ga.entertainment.validation.total_person_required'),
            $prefix.'entertainment_items.*.total_person.min' => __('ga.entertainment.validation.total_person_required'),
            $prefix.'upd_period.required' => __('ga.upd.validation.period_required'),
            $prefix.'upd_period.regex' => __('ga.upd.validation.period_invalid'),
            $prefix.'upd_items.required' => __('ga.upd.validation.items_required'),
            $prefix.'upd_items.min' => __('ga.upd.validation.items_required'),
            $prefix.'upd_items.*.item_date.required' => __('ga.upd.validation.item_date_required'),
            $prefix.'upd_items.*.item_date.before_or_equal' => __('ga.upd.validation.item_date_future'),
            $prefix.'upd_items.*.claim_description.required' => __('ga.upd.validation.claim_required'),
            $prefix.'upd_items.*.eligibility_code.in' => __('ga.upd.validation.eligibility_invalid'),
            $prefix.'upd_items.*.km_before.regex' => __('ga.upd.validation.km_invalid'),
            $prefix.'upd_items.*.km_after.regex' => __('ga.upd.validation.km_invalid'),
            $prefix.'upd_items.*.km_net.regex' => __('ga.upd.validation.km_invalid'),
            $prefix.'upd_items.*.amount.required' => __('ga.upd.validation.amount_required'),
            $prefix.'upd_items.*.amount.regex' => __('ga.upd.validation.amount_positive'),
        ];
    }

    /**
     * Normalize multi-event entertainment payload, accepting both the new
     * `entertainment_items[]` array and legacy single-event `entertainment` + `relations`.
     *
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    public static function normalizeEntertainmentItems(array $input, ?string $fallbackAmount = null): array
    {
        if (isset($input['entertainment_items']) && is_array($input['entertainment_items'])) {
            $out = [];
            foreach (array_values($input['entertainment_items']) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $relations = self::relationRows($item['relations'] ?? []);
                $rawTotalPerson = $item['total_person'] ?? null;

                $out[] = [
                    'given_on' => trim((string) ($item['given_on'] ?? '')),
                    'type' => trim((string) ($item['type'] ?? '')),
                    'type_note' => trim((string) ($item['type_note'] ?? '')),
                    'venue_name' => trim((string) ($item['venue_name'] ?? '')),
                    'venue_address' => trim((string) ($item['venue_address'] ?? '')),
                    'amount' => trim((string) ($item['amount'] ?? '')),
                    'total_person' => is_scalar($rawTotalPerson) && trim((string) $rawTotalPerson) !== ''
                        ? trim((string) $rawTotalPerson)
                        : null,
                    'business_purpose' => trim((string) ($item['business_purpose'] ?? '')),
                    'internal_participants' => trim((string) ($item['internal_participants'] ?? '')),
                    'relations' => $relations,
                ];
            }

            return $out;
        }

        if (isset($input['entertainment']) && is_array($input['entertainment'])) {
            $legacy = $input['entertainment'];
            $relations = self::relationRows($input['relations'] ?? []);
            $rawAmount = trim((string) ($legacy['amount'] ?? $fallbackAmount ?? ''));
            $rawTotalPerson = $legacy['total_person'] ?? null;

            return [[
                'given_on' => trim((string) ($legacy['given_on'] ?? '')),
                'type' => trim((string) ($legacy['type'] ?? '')),
                'type_note' => trim((string) ($legacy['type_note'] ?? '')),
                'venue_name' => trim((string) ($legacy['venue_name'] ?? '')),
                'venue_address' => trim((string) ($legacy['venue_address'] ?? '')),
                'amount' => $rawAmount,
                'total_person' => is_scalar($rawTotalPerson) && trim((string) $rawTotalPerson) !== ''
                    ? trim((string) $rawTotalPerson)
                    : (string) max(1, count($relations)),
                'business_purpose' => trim((string) ($legacy['business_purpose'] ?? '')),
                'internal_participants' => trim((string) ($legacy['internal_participants'] ?? '')),
                'relations' => $relations,
            ]];
        }

        return [];
    }

    /**
     * Authoritative BCMath sum of all entertainment event amounts.
     * Returns null when items are empty or any item amount is not a valid decimal.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function sumEntertainmentAmounts(array $items): ?string
    {
        if ($items === []) {
            return null;
        }

        $total = Money::ZERO;
        foreach ($items as $item) {
            $raw = trim((string) ($item['amount'] ?? ''));
            if (preg_match(self::AMOUNT_PATTERN, $raw) !== 1) {
                return null;
            }
            $total = Money::add($total, Money::normalize($raw));
        }

        return $total;
    }

    /**
     * Earliest valid Y-m-d event date across entertainment items (for GaClaim.claim_date).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function earliestEntertainmentDate(array $items): ?string
    {
        $dates = [];
        foreach ($items as $item) {
            $givenOn = trim((string) ($item['given_on'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $givenOn) === 1) {
                $dates[] = $givenOn;
            }
        }

        if ($dates === []) {
            return null;
        }

        sort($dates);

        return $dates[0];
    }

    /**
     * Hydrate multi-event entertainment items for Blade forms from old() input or draft/model prefill.
     *
     * @param  array<string, mixed>  $oldInput
     * @param  array<string, mixed>  $prefill
     * @return list<array<string, mixed>>
     */
    public static function initialEntertainmentItemsForForm(array $oldInput, array $prefill = []): array
    {
        $oldFallback = $oldInput['amount'] ?? $oldInput['realization_amount'] ?? $oldInput['dpp_amount'] ?? null;
        if (isset($oldInput['entertainment_items']) || isset($oldInput['entertainment'])) {
            return self::normalizeEntertainmentItems($oldInput, is_scalar($oldFallback) ? (string) $oldFallback : null);
        }

        $prefillFallback = $prefill['amount'] ?? $prefill['realization_amount'] ?? $prefill['dpp_amount'] ?? null;
        if (isset($prefill['entertainment_items']) || isset($prefill['entertainment'])) {
            return self::normalizeEntertainmentItems($prefill, is_scalar($prefillFallback) ? (string) $prefillFallback : null);
        }

        return [];
    }

    /**
     * Normalised relation rows as stored (empty rows dropped).
     *
     * @return list<array{name: string, position: string, company: string, business_type: string}>
     */
    public static function relationRows(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? array_values($rows) : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $clean = [];
            foreach (['name', 'position', 'company', 'business_type'] as $key) {
                $clean[$key] = trim((string) ($row[$key] ?? ''));
            }
            if (implode('', $clean) !== '') {
                $out[] = $clean;
            }
        }

        return $out;
    }

    /**
     * Normalize multi-row UPD expense items payload.
     *
     * @param  array<string, mixed>  $input
     * @return list<array{
     *     item_date: string,
     *     claim_description: string,
     *     destination: string,
     *     eligibility_code: string,
     *     km_over_60: string,
     *     km_before: string,
     *     km_after: string,
     *     km_net: string,
     *     amount: string
     * }>
     */
    public static function normalizeUpdItems(array $input): array
    {
        $rawItems = $input['upd_items'] ?? null;
        if (! is_array($rawItems)) {
            return [];
        }

        $out = [];
        foreach (array_values($rawItems) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $rawElig = strtoupper(trim((string) ($item['eligibility_code'] ?? GaUpdItem::ELIGIBILITY_E)));
            $out[] = [
                'item_date' => trim((string) ($item['item_date'] ?? '')),
                'claim_description' => trim((string) ($item['claim_description'] ?? '')),
                'destination' => trim((string) ($item['destination'] ?? '')),
                'eligibility_code' => $rawElig !== '' ? $rawElig : GaUpdItem::ELIGIBILITY_E,
                'km_over_60' => trim((string) ($item['km_over_60'] ?? '')),
                'km_before' => self::trimKmInput($item['km_before'] ?? null),
                'km_after' => self::trimKmInput($item['km_after'] ?? null),
                'km_net' => self::trimKmInput($item['km_net'] ?? null),
                'amount' => trim((string) ($item['amount'] ?? '')),
            ];
        }

        return $out;
    }

    public static function isValidKmString(string $value): bool
    {
        return preg_match(self::KM_PATTERN, trim($value)) === 1;
    }

    public static function normalizeKmValue(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        return Money::normalize($raw, 2);
    }

    private static function trimKmInput(mixed $value): string
    {
        if ($value === null || ! is_scalar($value)) {
            return '';
        }

        return trim((string) $value);
    }

    /**
     * Authoritative BCMath sum of all UPD line item amounts.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function sumUpdAmounts(array $items): ?string
    {
        if ($items === []) {
            return null;
        }

        $total = Money::ZERO;
        foreach ($items as $item) {
            $raw = trim((string) ($item['amount'] ?? ''));
            if (preg_match(self::AMOUNT_PATTERN, $raw) !== 1) {
                return null;
            }
            $total = Money::add($total, Money::normalize($raw));
        }

        return $total;
    }

    /**
     * Earliest valid Y-m-d date across UPD items (fallback for GaClaim.claim_date).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function earliestUpdDate(array $items): ?string
    {
        $dates = [];
        foreach ($items as $item) {
            $date = trim((string) ($item['item_date'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $dates[] = $date;
            }
        }

        if ($dates === []) {
            return null;
        }

        sort($dates);

        return $dates[0];
    }

    /**
     * Hydrate UPD items for Blade forms from old() input or draft/model prefill.
     *
     * @param  array<string, mixed>  $oldInput
     * @param  array<string, mixed>  $prefill
     * @return list<array<string, string>>
     */
    public static function initialUpdItemsForForm(array $oldInput, array $prefill = []): array
    {
        if (isset($oldInput['upd_items']) && is_array($oldInput['upd_items'])) {
            return self::normalizeUpdItems($oldInput);
        }

        if (isset($prefill['upd_items']) && is_array($prefill['upd_items'])) {
            return self::normalizeUpdItems($prefill);
        }

        return [];
    }
}
