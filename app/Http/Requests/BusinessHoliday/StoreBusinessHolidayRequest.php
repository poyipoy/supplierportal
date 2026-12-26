<?php

namespace App\Http\Requests\BusinessHoliday;

use App\Models\BusinessHoliday;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class StoreBusinessHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', BusinessHoliday::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['bail', 'required', 'date_format:Y-m-d', $this->uniqueDate()],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(BusinessHoliday::TYPES)],
            'is_closed' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['date.unique' => __('business_holidays.validation.date_taken')];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'date' => __('business_holidays.fields.date'),
            'name' => __('business_holidays.fields.name'),
            'type' => __('business_holidays.fields.type'),
            'is_closed' => __('business_holidays.fields.office'),
        ];
    }

    protected function uniqueDate(): Unique
    {
        return Rule::unique('business_holidays', 'date');
    }
}
