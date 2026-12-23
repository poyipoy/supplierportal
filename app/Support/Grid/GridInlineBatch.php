<?php

namespace App\Support\Grid;

use App\Exceptions\BusinessRuleException;
use App\Support\HashidCodec;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Reusable batch parser, per-row atomic transaction executor, and structured
 * JSON responder for Infor LN-style buffered AG Grid quick inline editing.
 */
final class GridInlineBatch
{
    public const MAX_ROWS = 50;

    public const ID_HASHID = 'hashid';

    public const ID_INT = 'int';

    /**
     * Validate request envelope, row IDs, optimistic version tokens, and column allowlists.
     *
     * @param  list<string>  $allowedColumns
     * @return list<array{rowId: string, modelId: int, version: string, changes: array<string, mixed>}>
     *
     * @throws ValidationException
     */
    public static function parse(Request $request, array $allowedColumns, string $idMode = self::ID_HASHID): array
    {
        $rawRows = $request->input('rows');
        if (! is_array($rawRows) || ! array_is_list($rawRows) || $rawRows === []) {
            throw ValidationException::withMessages([
                'rows' => [__('validation.required', ['attribute' => 'rows'])],
            ]);
        }

        if (count($rawRows) > self::MAX_ROWS) {
            throw ValidationException::withMessages([
                'rows' => [__('validation.max.array', ['attribute' => 'rows', 'max' => self::MAX_ROWS])],
            ]);
        }

        $allowedMap = array_flip($allowedColumns);
        $seenModelIds = [];
        $parsed = [];
        $errors = [];

        foreach ($rawRows as $index => $entry) {
            $prefix = "rows.{$index}";
            if (! is_array($entry)) {
                $errors[$prefix] = [__('validation.array', ['attribute' => $prefix])];

                continue;
            }

            $rawId = $entry['id'] ?? null;
            [$rowId, $modelId] = self::decodeIdentifier($rawId, $idMode);
            if ($rowId === null || $modelId === null) {
                $errors["{$prefix}.id"] = [__('table.inline.invalid_id')];

                continue;
            }

            if (isset($seenModelIds[$modelId])) {
                $errors["{$prefix}.id"] = [__('validation.distinct', ['attribute' => "{$prefix}.id"])];

                continue;
            }
            $seenModelIds[$modelId] = true;

            $rawVersion = $entry['version'] ?? null;
            $version = is_string($rawVersion) ? trim($rawVersion) : '';
            if ($version === '' || strlen($version) > 128) {
                $errors["{$prefix}.version"] = [__('validation.required', ['attribute' => 'version'])];

                continue;
            }

            $rawChanges = $entry['changes'] ?? null;
            if (! is_array($rawChanges) || $rawChanges === [] || array_is_list($rawChanges)) {
                $errors["{$prefix}.changes"] = [__('validation.required', ['attribute' => 'changes'])];

                continue;
            }

            $cleanChanges = [];
            foreach ($rawChanges as $colKey => $value) {
                if (! is_string($colKey) || ! isset($allowedMap[$colKey])) {
                    $colLabel = is_string($colKey) ? $colKey : (string) $colKey;
                    $errors["{$prefix}.changes.{$colLabel}"] = [__('table.inline.unknown_column', ['column' => $colLabel])];

                    continue;
                }
                if (is_array($value) || is_object($value)) {
                    $errors["{$prefix}.changes.{$colKey}"] = [__('validation.string', ['attribute' => $colKey])];

                    continue;
                }
                $cleanChanges[$colKey] = $value;
            }

            $parsed[] = [
                'rowId' => $rowId,
                'modelId' => $modelId,
                'version' => $version,
                'changes' => $cleanChanges,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $parsed;
    }

    /**
     * Execute each validated row inside its own atomic DB transaction and return
     * a structured batch JSON response (`200`, `207`, `409`, `422`, or `403`).
     *
     * @param  list<array{rowId: string, modelId: int, version: string, changes: array<string, mixed>}>  $entries
     * @param  Closure(array{rowId: string, modelId: int, version: string, changes: array<string, mixed>}): array<string, mixed>  $handler
     */
    public static function execute(array $entries, Closure $handler): JsonResponse
    {
        $results = [];
        $saved = 0;
        $failed = 0;
        $conflicts = 0;
        $forbiddenCount = 0;

        foreach ($entries as $entry) {
            $rowId = $entry['rowId'];

            try {
                $rawRow = DB::transaction(static fn (): array => $handler($entry));
                $normalizedRow = self::prepareRowForJson(GridResponse::normalizeRow($rawRow));

                $results[] = [
                    'id' => $rowId,
                    'status' => 'saved',
                    'row' => $normalizedRow,
                ];
                $saved++;
            } catch (GridInlineConflictException $e) {
                $currentRow = $e->currentRow !== null
                    ? self::prepareRowForJson(GridResponse::normalizeRow($e->currentRow))
                    : null;

                $results[] = [
                    'id' => $rowId,
                    'status' => 'conflict',
                    'message' => $e->getMessage(),
                    'current_row' => $currentRow,
                ];
                $conflicts++;
            } catch (AuthorizationException $e) {
                $results[] = [
                    'id' => $rowId,
                    'status' => 'forbidden',
                    'message' => $e->getMessage() !== '' ? $e->getMessage() : __('table.inline.forbidden_row'),
                ];
                $failed++;
                $forbiddenCount++;
            } catch (ModelNotFoundException) {
                $results[] = [
                    'id' => $rowId,
                    'status' => 'not_found',
                    'message' => __('table.inline.not_found_row'),
                ];
                $failed++;
            } catch (ValidationException $e) {
                $flatErrors = [];
                $firstMessage = '';
                foreach ($e->errors() as $field => $messages) {
                    $list = array_values(array_filter(array_map('strval', (array) $messages)));
                    if ($list === []) {
                        continue;
                    }
                    $flatErrors[(string) $field] = $list;
                    if ($firstMessage === '') {
                        $firstMessage = $list[0];
                    }
                }

                $results[] = [
                    'id' => $rowId,
                    'status' => 'validation_error',
                    'errors' => $flatErrors === [] ? new stdClass : $flatErrors,
                    'message' => $firstMessage !== '' ? $firstMessage : $e->getMessage(),
                ];
                $failed++;
            } catch (BusinessRuleException $e) {
                $results[] = [
                    'id' => $rowId,
                    'status' => 'validation_error',
                    'errors' => ['_row' => [$e->getMessage()]],
                    'message' => $e->getMessage(),
                ];
                $failed++;
            }
        }

        $total = count($entries);
        $httpStatus = match (true) {
            $total > 0 && $failed === 0 && $conflicts === 0 => 200,
            $saved > 0 => 207,
            $conflicts > 0 => 409,
            $total > 0 && $forbiddenCount === $total => 403,
            default => 422,
        };

        return response()->json(
            data: [
                'ok' => $failed === 0 && $conflicts === 0,
                'summary' => [
                    'total' => $total,
                    'saved' => $saved,
                    'failed' => $failed,
                    'conflicts' => $conflicts,
                ],
                'results' => $results,
            ],
            status: $httpStatus,
            headers: [
                'Cache-Control' => 'private, no-store',
            ],
            options: JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }

    /**
     * Map an exception column key (e.g. from FormRequest rules) to a grid column key
     * using `$fieldToColumn` aliases, preserving only clean grid column keys.
     *
     * @param  array<string, list<string>>  $errors
     * @param  array<string, string>  $fieldToColumn
     *
     * @throws ValidationException
     */
    public static function rethrowMappedValidation(array $errors, array $fieldToColumn): never
    {
        $mapped = [];
        foreach ($errors as $field => $messages) {
            $colKey = $fieldToColumn[(string) $field] ?? (string) $field;
            foreach ((array) $messages as $msg) {
                $mapped[$colKey][] = (string) $msg;
            }
        }

        throw ValidationException::withMessages($mapped);
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private static function decodeIdentifier(mixed $rawId, string $idMode): array
    {
        if ($idMode === self::ID_INT) {
            if (is_int($rawId)) {
                return $rawId > 0 ? [(string) $rawId, $rawId] : [null, null];
            }
            if (is_string($rawId)) {
                $trimmed = trim($rawId);
                if (preg_match('/^[1-9]\d{0,17}$/', $trimmed) === 1) {
                    return [$trimmed, (int) $trimmed];
                }
            }

            return [null, null];
        }

        if (! is_string($rawId)) {
            return [null, null];
        }

        $trimmed = trim($rawId);
        if ($trimmed === '' || strlen($trimmed) > 64 || ctype_digit($trimmed) || ! HashidCodec::isCanonical($trimmed)) {
            return [null, null];
        }

        $decoded = HashidCodec::decode($trimmed);
        if ($decoded === null || $decoded <= 0) {
            return [null, null];
        }

        return [$trimmed, $decoded];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function prepareRowForJson(array $row): array
    {
        if (isset($row['cells']) && $row['cells'] === []) {
            $row['cells'] = new stdClass;
        }

        return $row;
    }
}

