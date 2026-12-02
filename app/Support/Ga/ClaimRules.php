<?php

namespace App\Support\Ga;

use App\Models\GaClaim;
use Illuminate\Validation\Rule;

/**
 * Single source for the Entertainment Sales nominative rules and the Advance
 * Payment request rules, shared by the self-service form, the payment voucher
 * form, the settlement form and the service layer.
 */
final class ClaimRules
{
    public const AMOUNT_REGEX = 'regex:/^\d{1,16}(\.\d{1,2})?$/';

    /**
     * @return array<string, mixed>
     */
    public static function entertainment(string $prefix = '', bool $requireValueDate = true): array
    {
        $other = (string) config('ga_claims.entertainment_other_type', 'other');

        return [
            $prefix.'entertainment' => ['required', 'array'],
            $prefix.'entertainment.given_on' => array_filter(['required', 'date_format:Y-m-d', $requireValueDate ? 'before_or_equal:today' : null]),
            $prefix.'entertainment.type' => ['required', Rule::in((array) config('ga_claims.entertainment_types', []))],
            $prefix.'entertainment.type_note' => ['nullable', 'string', 'max:150', 'required_if:'.$prefix.'entertainment.type,'.$other],
            $prefix.'entertainment.venue_name' => ['required', 'string', 'max:200'],
            $prefix.'entertainment.venue_address' => ['required', 'string', 'max:500'],
            $prefix.'entertainment.business_purpose' => ['required', 'string', 'max:1000'],
            $prefix.'entertainment.internal_participants' => ['nullable', 'string', 'max:500'],
            $prefix.'relations' => ['required', 'array', 'min:1', 'max:'.(int) config('ga_claims.max_relations', 20)],
            $prefix.'relations.*.name' => ['required', 'string', 'max:150'],
            $prefix.'relations.*.position' => ['required', 'string', 'max:150'],
            $prefix.'relations.*.company' => ['required', 'string', 'max:200'],
            $prefix.'relations.*.business_type' => ['required', 'string', 'max:150'],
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
     * Loose rules for "Simpan draft": shape and length only.
     *
     * @return array<string, mixed>
     */
    public static function draft(): array
    {
        return [
            'draft' => ['nullable', 'string', 'max:64'],
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
            'advance_category' => ['nullable', Rule::in(GaClaim::ADVANCE_CATEGORIES)],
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
            $prefix.'entertainment.type_note.required_if' => __('ga.entertainment.validation.type_note'),
            $prefix.'relations.required' => __('ga.entertainment.validation.relations_required'),
            $prefix.'relations.min' => __('ga.entertainment.validation.relations_required'),
            $prefix.'entertainment.given_on.before_or_equal' => __('ga.entertainment.validation.given_on_future'),
        ];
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
}
