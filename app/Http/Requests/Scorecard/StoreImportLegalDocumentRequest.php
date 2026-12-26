<?php

namespace App\Http\Requests\Scorecard;

use App\Models\SupplierImportLegalDocument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreImportLegalDocumentRequest extends FormRequest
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
            'doc_type' => ['required', 'string', Rule::in(SupplierImportLegalDocument::DOC_TYPES)],
            'document_number' => ['nullable', 'string', 'max:120'],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'doc_type' => __('scorecard.legal.fields.doc_type'),
            'document_number' => __('scorecard.legal.fields.document_number'),
            'expires_at' => __('scorecard.legal.fields.expires_at'),
            'file' => __('scorecard.legal.fields.file'),
        ];
    }
}
