<?php

namespace App\Http\Requests\Scorecard;

use Illuminate\Foundation\Http\FormRequest;

class ReviewImportLegalDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:approve,reject'],
            'review_notes' => ['nullable', 'string', 'max:1000', 'required_if:decision,reject'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'decision' => __('scorecard.legal.fields.decision'),
            'review_notes' => __('scorecard.legal.fields.review_notes'),
        ];
    }
}
