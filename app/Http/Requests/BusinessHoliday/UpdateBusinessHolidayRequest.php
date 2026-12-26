<?php

namespace App\Http\Requests\BusinessHoliday;

use App\Models\BusinessHoliday;
use Illuminate\Validation\Rules\Unique;

class UpdateBusinessHolidayRequest extends StoreBusinessHolidayRequest
{
    public function authorize(): bool
    {
        $holiday = $this->route('businessHoliday');

        return $holiday instanceof BusinessHoliday && ($this->user()?->can('update', $holiday) ?? false);
    }

    protected function uniqueDate(): Unique
    {
        return parent::uniqueDate()->ignore($this->route('businessHoliday'));
    }
}
