<?php

namespace App\Console\Commands;

use App\Models\NegotiationThread;
use App\Services\Negotiation\NegotiationAuditVerifier;
use App\Support\HashidCodec;
use Illuminate\Console\Command;

/**
 * Verifies every negotiation thread's HMAC audit chain and offer version hashes.
 */
class VerifyNegotiationAuditCommand extends Command
{
    protected $signature = 'negotiations:verify-audit
        {--thread= : Verify one thread by numeric ID or hashid}
        {--json : Emit machine-readable JSON}';

    protected $description = 'Verify negotiation offer content hashes and HMAC-chained audit events (read-only)';

    public function handle(NegotiationAuditVerifier $verifier): int
    {
        $threadOption = $this->option('thread');
        $onlyThread = null;

        if ($threadOption !== null && trim((string) $threadOption) !== '') {
            $onlyThread = $this->resolveThread(trim((string) $threadOption));
            if ($onlyThread === null) {
                $message = "Negotiation thread [{$threadOption}] was not found.";
                if ($this->option('json')) {
                    $this->line((string) json_encode(['error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                } else {
                    $this->error($message);
                }

                return self::FAILURE;
            }
        }

        $report = $verifier->verifyAll($onlyThread);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $report['failed_count'] === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf(
            'Checked %d thread(s): %d valid, %d unaudited, %d failed.',
            $report['checked_count'],
            $report['valid_count'],
            $report['unaudited_count'],
            $report['failed_count'],
        ));

        foreach ($report['threads'] as $item) {
            if ($item['status'] === NegotiationAuditVerifier::STATUS_BROKEN) {
                $location = $item['first_broken_seq'] !== null
                    ? 'seq '.$item['first_broken_seq']
                    : 'offer version '.($item['broken_offer_version'] ?? '?');
                $this->error(sprintf(
                    'Thread #%d (%s): broken at %s (%s).',
                    $item['thread_id'],
                    $item['thread_hash'],
                    $location,
                    (string) $item['reason'],
                ));
            } elseif ($item['status'] === NegotiationAuditVerifier::STATUS_UNAUDITED) {
                $this->line(sprintf(
                    'Thread #%d (%s): belum diaudit (audit_seq = 0).',
                    $item['thread_id'],
                    $item['thread_hash'],
                ));
            }
        }

        return $report['failed_count'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function resolveThread(string $identifier): ?NegotiationThread
    {
        $decodedId = ctype_digit($identifier)
            ? (int) $identifier
            : HashidCodec::decode($identifier);

        if ($decodedId === null) {
            return null;
        }

        return NegotiationThread::query()->find($decodedId);
    }
}

