<?php

namespace App\Http\Requests;

use App\Support\Grid\PrintDefaults;
use Illuminate\Foundation\Http\FormRequest;

class PrintDefaultsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return PrintDefaults::rules();
    }
}
