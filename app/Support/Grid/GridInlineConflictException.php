<?php

namespace App\Support\Grid;

use RuntimeException;

/**
 * Raised when a locked inline update detects a stale row version or an
 * authoritative state transition that invalidated inline editing on the row.
 */
final class GridInlineConflictException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $currentRow
     */
    public function __construct(
        string $message = '',
        public readonly ?array $currentRow = null,
    ) {
        parent::__construct($message !== '' ? $message : __('table.inline.conflict_message'));
    }
}

