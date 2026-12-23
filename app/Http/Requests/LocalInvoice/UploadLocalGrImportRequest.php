<?php

namespace App\Http\Requests\LocalInvoice;

use App\Services\LocalInvoice\LocalProcurementStreamingReader;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadLocalGrImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && $user->is_active && ($user->isFinance() || $user->isAdmin() || $user->isPurchasing());
    }

    public function rules(): array
    {
        $file = $this->file('import_file');
        $extension = $file instanceof UploadedFile ? $file->getClientOriginalExtension() : '';

        return [
            'import_file' => [
                'required',
                'file',
                'extensions:xlsx,csv,xls',
                'max:'.LocalProcurementStreamingReader::maxFileKib($extension),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'import_file.required' => __('local_procurement.validation.gr_sheet_required'),
            'import_file.file' => __('local_procurement.validation.sheet_invalid'),
            'import_file.extensions' => __('local_procurement.validation.sheet_type'),
            'import_file.mimes' => __('local_procurement.validation.sheet_type'),
            'import_file.max' => __('local_procurement.validation.sheet_size'),
        ];
    }
}
