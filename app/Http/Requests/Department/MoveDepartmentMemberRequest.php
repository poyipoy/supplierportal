<?php

namespace App\Http\Requests\Department;

use App\Models\Department;
use App\Models\Employee;
use App\Support\HashidCodec;
use Illuminate\Foundation\Http\FormRequest;

class MoveDepartmentMemberRequest extends FormRequest
{
    private ?int $resolvedEmployeeId = null;

    public function authorize(): bool
    {
        $department = $this->route('department');

        return $department instanceof Department
            && ($this->user()?->can('manageMembers', $department) ?? false);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('employee_id') && is_string($this->input('employee_id'))) {
            $this->merge([
                'employee_id' => trim($this->input('employee_id')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'employee_id' => [
                'bail',
                'required',
                'string',
                function (string $attribute, mixed $value, callable $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $decoded = HashidCodec::decode($value);
                    if ($decoded === null || ! Employee::query()->whereKey($decoded)->exists()) {
                        $fail(__('departments.validation.employee_invalid'));

                        return;
                    }

                    $this->resolvedEmployeeId = $decoded;
                },
            ],
        ];
    }

    public function employee(): Employee
    {
        return Employee::query()->findOrFail($this->resolvedEmployeeId);
    }
}
