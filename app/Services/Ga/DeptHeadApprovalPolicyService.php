<?php

namespace App\Services\Ga;

use App\Exceptions\BusinessRuleArgumentException;
use App\Models\Department;
use App\Models\FinanceApprovalSetting;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Finance-configurable Department Head approval policy:
 *  - Global ON/OFF master switch (`finance_approval_settings.is_enabled`)
 *  - Per-claim-type allowlist (`finance_approval_settings.payload.claim_types`)
 *  - Per-department override (`departments.dept_head_approval_mode`: default | required | exempt)
 *
 * Precedence:
 *  1. Advance shortfall claims (`advance_claim_id !== null`) never require Dept Head approval.
 *  2. Master global OFF -> false for every claim.
 *  3. Department override `exempt` -> false; `required` -> true.
 *  4. Department `default` -> true iff `$claimType` is in the enabled claim types list.
 */
class DeptHeadApprovalPolicyService
{
    /** @var array{enabled: bool, claim_types: list<string>}|null */
    private static ?array $memo = null;

    public static function clearMemo(): void
    {
        self::$memo = null;
    }

    /**
     * @return array{enabled: bool, claim_types: list<string>}
     */
    public function getConfig(bool $fresh = false): array
    {
        if (! $fresh && self::$memo !== null) {
            return self::$memo;
        }

        $defaults = [
            'enabled' => true,
            'claim_types' => [GaClaim::TYPE_ADVANCE_PAYMENT],
        ];

        if (! Schema::hasTable('finance_approval_settings')) {
            return self::$memo = $defaults;
        }

        $row = FinanceApprovalSetting::query()
            ->where('setting_key', FinanceApprovalSetting::SETTING_DEPT_HEAD_APPROVAL)
            ->first();

        if (! $row instanceof FinanceApprovalSetting) {
            return self::$memo = $defaults;
        }

        $rawTypes = is_array($row->payload) ? ($row->payload['claim_types'] ?? null) : null;
        $claimTypes = is_array($rawTypes)
            ? array_values(array_unique(array_filter(
                array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $rawTypes),
                static fn (string $type): bool => in_array($type, GaClaim::CLAIM_TYPES, true)
            )))
            : $defaults['claim_types'];

        return self::$memo = [
            'enabled' => (bool) $row->is_enabled,
            'claim_types' => $claimTypes,
        ];
    }

    public function requiresFor(
        string $claimType,
        ?Department $department = null,
        ?int $advanceClaimId = null,
        bool $fresh = false,
    ): bool {
        if ($advanceClaimId !== null) {
            return false;
        }

        $config = $this->getConfig(fresh: $fresh);
        if (! $config['enabled']) {
            return false;
        }

        $mode = $department?->deptHeadApprovalMode() ?? Department::DEPT_HEAD_MODE_DEFAULT;
        if ($mode === Department::DEPT_HEAD_MODE_EXEMPT) {
            return false;
        }
        if ($mode === Department::DEPT_HEAD_MODE_REQUIRED) {
            return true;
        }

        return in_array($claimType, $config['claim_types'], true);
    }

    /**
     * @param  list<string>  $claimTypes
     */
    public function updateGlobalSettings(User $actor, bool $enabled, array $claimTypes): FinanceApprovalSetting
    {
        if (! $actor->is_active || (! $actor->isFinance() && ! $actor->isAdmin())) {
            throw new BusinessRuleArgumentException(__('ga.validation.finance_role'));
        }

        $cleanTypes = [];
        foreach ($claimTypes as $type) {
            if (! is_string($type) || ! in_array($type, GaClaim::CLAIM_TYPES, true)) {
                throw ValidationException::withMessages([
                    'claim_types' => __('ga.approval_settings.validation.invalid_claim_type'),
                ]);
            }
            $cleanTypes[] = $type;
        }
        $cleanTypes = array_values(array_unique($cleanTypes));

        $saved = DB::transaction(function () use ($actor, $enabled, $cleanTypes): FinanceApprovalSetting {
            $setting = FinanceApprovalSetting::query()
                ->where('setting_key', FinanceApprovalSetting::SETTING_DEPT_HEAD_APPROVAL)
                ->lockForUpdate()
                ->first();

            $before = $setting !== null
                ? ['is_enabled' => (bool) $setting->is_enabled, 'claim_types' => $setting->payload['claim_types'] ?? []]
                : null;

            if ($setting === null) {
                $setting = FinanceApprovalSetting::create([
                    'setting_key' => FinanceApprovalSetting::SETTING_DEPT_HEAD_APPROVAL,
                    'is_enabled' => $enabled,
                    'payload' => ['claim_types' => $cleanTypes],
                    'updated_by' => $actor->id,
                ]);
            } else {
                $setting->update([
                    'is_enabled' => $enabled,
                    'payload' => ['claim_types' => $cleanTypes],
                    'updated_by' => $actor->id,
                ]);
            }

            $after = ['is_enabled' => (bool) $setting->is_enabled, 'claim_types' => $cleanTypes];
            if ($before !== $after) {
                app(LocalFinanceAuditService::class)->record(
                    $setting,
                    'dept_head_approval_settings_updated',
                    $actor,
                    $before,
                    $after
                );
            }

            return $setting->fresh('updater');
        });

        self::clearMemo();

        return $saved;
    }

    public function updateDepartmentMode(User $actor, Department $department, string $mode): Department
    {
        if (! $actor->is_active || (! $actor->isFinance() && ! $actor->isAdmin())) {
            throw new BusinessRuleArgumentException(__('ga.validation.finance_role'));
        }

        if (! in_array($mode, Department::DEPT_HEAD_MODES, true)) {
            throw ValidationException::withMessages([
                'dept_head_approval_mode' => __('ga.approval_settings.validation.invalid_department_mode'),
            ]);
        }

        return DB::transaction(function () use ($actor, $department, $mode): Department {
            /** @var Department $locked */
            $locked = Department::query()->whereKey($department->id)->lockForUpdate()->firstOrFail();
            $beforeMode = $locked->deptHeadApprovalMode();

            if ($beforeMode !== $mode) {
                $locked->update([
                    'dept_head_approval_mode' => $mode,
                    'updated_by' => $actor->id,
                ]);

                app(LocalFinanceAuditService::class)->record(
                    $locked,
                    'department_dept_head_mode_updated',
                    $actor,
                    ['dept_head_approval_mode' => $beforeMode],
                    ['dept_head_approval_mode' => $mode]
                );
            }

            return $locked->fresh(['head.user']);
        });
    }
}

