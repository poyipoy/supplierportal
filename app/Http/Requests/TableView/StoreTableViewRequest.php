<?php

namespace App\Http\Requests\TableView;

use App\Models\UserTableView;
use App\Support\Grid\TableViewRegistry;
use App\Support\Grid\TableViewStateValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreTableViewRequest extends FormRequest
{
    public function authorize(): bool
    {
        $tableKey = (string) $this->route('tableKey');
        abort_unless(TableViewRegistry::exists($tableKey), 404);

        $user = $this->user();
        if ($user === null) {
            return false;
        }

        $rawScope = $this->input('scope');
        $scope = is_string($rawScope) && in_array($rawScope, UserTableView::SCOPES, true)
            ? $rawScope
            : UserTableView::SCOPE_PERSONAL;

        return Gate::forUser($user)->allows('create', [UserTableView::class, $tableKey, $scope]);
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
            'name' => ['required', 'string', 'min:1', 'max:80', 'not_regex:/[\x00-\x1F\x7F]/'],
            'scope' => ['sometimes', 'string', Rule::in(UserTableView::SCOPES)],
            'is_default' => ['sometimes', 'boolean'],
            'state' => ['required', 'array'],
            'user_id' => ['prohibited'],
            'audience' => ['prohibited'],
            'table_key' => ['prohibited'],
        ];
    }

    /**
     * @return array{name: string, scope: string, is_default: bool, state: array<string, mixed>}
     */
    public function validatedPayload(): array
    {
        $validated = $this->validated();
        $tableKey = (string) $this->route('tableKey');

        return [
            'name' => trim((string) $validated['name']),
            'scope' => (string) ($validated['scope'] ?? UserTableView::SCOPE_PERSONAL),
            'is_default' => (bool) ($validated['is_default'] ?? false),
            'state' => TableViewStateValidator::validateAndNormalize($validated['state'], $tableKey),
        ];
    }
}
