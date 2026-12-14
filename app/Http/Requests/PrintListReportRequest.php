<?php

namespace App\Http\Requests;

use App\Support\Grid\PrintDefaults;
use Illuminate\Foundation\Http\FormRequest;

/**
 * List report payload built by the grid print dialog from the rows the user already sees.
 * The PDF only re-renders that text; it grants no access to data beyond the payload.
 */
class PrintListReportRequest extends FormRequest
{
    public const MAX_ROWS = 500;

    public const MAX_COLUMNS = 40;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'paper' => ['required', 'string', 'in:'.implode(',', PrintDefaults::PAPERS)],
            'orientation' => ['required', 'string', 'in:'.implode(',', PrintDefaults::ORIENTATIONS)],
            'header_text' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'boolean'],
            'columns' => ['required', 'array', 'min:1', 'max:'.self::MAX_COLUMNS],
            'columns.*.label' => ['required', 'string', 'max:120'],
            'columns.*.align' => ['required', 'string', 'in:left,center,right'],
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'rows.*' => ['required', 'array', 'max:'.self::MAX_COLUMNS],
            'rows.*.*' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
