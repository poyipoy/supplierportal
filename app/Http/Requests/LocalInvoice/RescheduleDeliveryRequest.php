<?php

namespace App\Http\Requests\LocalInvoice;

use App\Services\LocalInvoice\DeliveryScheduleValidator;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class RescheduleDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('reschedule', $this->route('invoice'));
    }

    public function rules(): array
    {
        return [
            'scheduled_physical_delivery_date' => ['bail', 'required', 'date_format:Y-m-d', function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    app(DeliveryScheduleValidator::class)->assert($value, $attribute);
                } catch (ValidationException $exception) {
                    $fail($exception->validator->errors()->first());
                }
            }],
        ];
    }

    public function attributes(): array
    {
        return ['scheduled_physical_delivery_date' => __('local_invoice.labels.delivery_date')];
    }
}
