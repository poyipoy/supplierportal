<?php

namespace App\Http\Requests\Department;

use App\Models\Department;
use App\Models\Employee;
use App\Support\HashidCodec;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDepartmentRequest extends FormRequest
{
    private ?int $resolvedHeadEmployeeId = null;

    public function authorize(): bool
    {
        $department = $this->route('department');

        return $department instanceof Department
            && ($this->user()?->can('update', $department) ?? false);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('name') && is_string($this->input('name'))) {
            $this->merge([
                'name' => Department::normalizeName($this->input('name')),
            ]);
        }

        if ($this->has('head_employee_id') && is_string($this->input('head_employee_id'))) {
            $trimmed = trim($this->input('head_employee_id'));
            $this->merge([
                'head_employee_id' => $trimmed === '' ? null : $trimmed,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'dept_head_approval_mode' => ['nullable', 'string', Rule::in(Department::DEPT_HEAD_MODES)],
            'head_employee_id' => [
                'bail',
                'nullable',
                'string',
                function (string $attribute, mixed $value, callable $fail): void {
                    if ($value === null || $value === '' || ! is_string($value)) {
                        return;
                    }

                    $decoded = HashidCodec::decode($value);
                    if ($decoded === null || ! Employee::query()->whereKey($decoded)->exists()) {
                        $fail(__('departments.validation.head_invalid'));

                        return;
                    }

                    $this->resolvedHeadEmployeeId = $decoded;
                },
            ],
        ];
    }

    public function headEmployeeId(): ?int
    {
        return $this->resolvedHeadEmployeeId;
    }
}
