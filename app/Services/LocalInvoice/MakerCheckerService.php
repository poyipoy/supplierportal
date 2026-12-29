<?php

namespace App\Services\LocalInvoice;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class MakerCheckerService
{
    public function __construct(private LocalFinanceAuditService $audit) {}

    public function assertActorsRecorded(string $control, Model $subject, User $actor, array $previousActorIds, bool $requireActors = false): void
    {
        if (! config("finance.maker_checker.{$control}", true)) {
            return;
        }

        $missing = in_array(null, $previousActorIds, true) || in_array(0, $previousActorIds, true);
        if ($missing && $requireActors) {
            throw ValidationException::withMessages(['maker_checker' => __('finance_controls.missing_actor')]);
        }
        if ($missing) {
            $this->audit->record($subject, 'historical_actor_unknown', $actor, metadata: ['control' => $control]);
        }
    }
}
