<?php

namespace App\Http\Requests\TableView;

use App\Models\UserTableView;
use App\Support\Grid\TableViewStateValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateTableViewRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $tableView = $this->route('tableView');

        if ($user === null || ! $tableView instanceof UserTableView) {
            return false;
        }

        return Gate::forUser($user)->allows('update', $tableView);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge([
                'name' => trim($this->input('name')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'],
            'is_default' => ['sometimes', 'boolean'],
            'state' => ['sometimes', 'array'],
            'scope' => ['prohibited'],
            'user_id' => ['prohibited'],
            'audience' => ['prohibited'],
            'table_key' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validatedPayload(): array
    {
        $validated = $this->validated();
        /** @var UserTableView $tableView */
        $tableView = $this->route('tableView');

        $payload = [];
        if (array_key_exists('name', $validated)) {
            $payload['name'] = trim((string) $validated['name']);
        }
        if (array_key_exists('is_default', $validated)) {
            $payload['is_default'] = (bool) $validated['is_default'];
        }
        if (array_key_exists('state', $validated)) {
            $payload['state'] = TableViewStateValidator::validateAndNormalize($validated['state'], $tableView->table_key);
        }

        return $payload;
    }
}
