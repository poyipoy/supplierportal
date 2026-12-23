<?php

namespace App\Services\Negotiation;

use App\Exceptions\BusinessRuleArgumentException;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationSetting;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads and writes negotiation_settings row "approval" (K-01: off by default,
 * K-06: no auto-approve within tolerance). The threshold and the approver
 * list are buyer-internal and never go into a supplier payload.
 */
class NegotiationApprovalPolicyService
{
    public const SETTING_KEY = 'approval';

    /**
     * Read fresh on every call: a cached value could let a stale setting decide T05.
     *
     * @return array{is_enabled: bool, threshold_idr: ?string, approver_user_ids: list<int>}
     */
    public function settings(): array
    {
        $setting = NegotiationSetting::query()->where('setting_key', self::SETTING_KEY)->first();
        $payload = $setting?->payload ?? [];
        $threshold = $payload['threshold_idr'] ?? null;

        return [
            'is_enabled' => (bool) ($setting?->is_enabled ?? false),
            'threshold_idr' => is_numeric($threshold) ? Money::normalize((string) $threshold, 4) : null,
            'approver_user_ids' => array_values(array_unique(array_map('intval', array_filter(
                (array) ($payload['approver_user_ids'] ?? []),
                static fn ($id): bool => is_numeric($id) && (int) $id > 0,
            )))),
        ];
    }

    /** T05 vs T08: the IDR total reaches the threshold, or has no exchange rate. */
    public function requiresApproval(NegotiationOfferVersion $version): bool
    {
        $settings = $this->settings();
        if (! $settings['is_enabled']) {
            return false;
        }
        if ($version->total_amount_idr === null || $settings['threshold_idr'] === null) {
            return true;
        }

        return Money::compare($version->total_amount_idr, $settings['threshold_idr'], 4) >= 0;
    }

    /**
     * Active purchasing users on the list, excluding the requester (maker-checker).
     *
     * @return Collection<int, User>
     */
    public function eligibleApprovers(User $requester): Collection
    {
        $ids = array_values(array_diff($this->settings()['approver_user_ids'], [(int) $requester->id]));
        if ($ids === []) {
            return collect();
        }

        return User::query()->whereIn('id', $ids)->where('role', 'purchasing')
            ->where('is_active', true)->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
            ->orderBy('id')->get();
    }

    /**
     * @param  list<int>  $approverIds
     */
    public function update(User $actor, bool $enabled, ?string $threshold, array $approverIds, string $reason): NegotiationSetting
    {
        if (! $actor->isAuthenticationEligible() || ! $actor->isAdmin()) {
            throw new BusinessRuleArgumentException(__('negotiation_flow.errors.approval_not_allowed'));
        }

        $approverIds = array_values(array_unique(array_map('intval', $approverIds)));
        $valid = User::query()->whereIn('id', $approverIds)->where('role', 'purchasing')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (count($valid) !== count($approverIds)) {
            throw new BusinessRuleArgumentException(__('negotiation_flow.errors.approval_no_approver'));
        }
        sort($approverIds);
        $threshold = $threshold === null || $threshold === '' ? null : Money::normalize($threshold, 4);

        return DB::transaction(function () use ($actor, $enabled, $threshold, $approverIds, $reason): NegotiationSetting {
            $setting = NegotiationSetting::query()->where('setting_key', self::SETTING_KEY)->lockForUpdate()->first();
            $before = $setting === null ? null : [
                'is_enabled' => (bool) $setting->is_enabled,
                'threshold_idr' => $setting->payload['threshold_idr'] ?? null,
                'approver_user_ids' => $setting->payload['approver_user_ids'] ?? [],
            ];
            $after = ['is_enabled' => $enabled, 'threshold_idr' => $threshold, 'approver_user_ids' => $approverIds];

            $setting ??= new NegotiationSetting(['setting_key' => self::SETTING_KEY]);
            $setting->fill([
                'is_enabled' => $enabled,
                'payload' => ['threshold_idr' => $threshold, 'approver_user_ids' => $approverIds],
                'updated_by' => $actor->id,
            ])->save();

            if ($before !== $after) {
                app(LocalFinanceAuditService::class)->record(
                    $setting,
                    'negotiation_approval_settings_updated',
                    $actor,
                    $before,
                    $after,
                    ['reason' => $reason],
                );
            }

            return $setting;
        });
    }
}
