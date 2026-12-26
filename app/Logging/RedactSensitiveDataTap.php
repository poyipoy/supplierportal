<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

final class RedactSensitiveDataTap
{
    private const SENSITIVE_KEY_PATTERN = '/(?:^|_|-)(?:password|passphrase|secret|token|authorization|cookie|access_key|recovery_code|two_factor|one_time_password|bank_account|account_number|npwp|api_key|private_key)(?:$|_|-)/i';

    private const BEARER_PATTERN = '/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i';

    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! method_exists($monolog, 'pushProcessor')) {
            return;
        }

        $monolog->pushProcessor(fn (LogRecord $record): LogRecord => $this->redactRecord($record));
    }

    public function redactRecord(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redactString($record->message),
            context: $this->redactArray($record->context),
            extra: $this->redactArray($record->extra),
        );
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function redactArray(array $data): array
    {
        $redacted = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $redacted[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $redacted[$key] = $this->redactArray($value);
            } elseif (is_string($value)) {
                $redacted[$key] = $this->redactString($value);
            } else {
                $redacted[$key] = $value;
            }
        }

        return $redacted;
    }

    private function redactString(string $value): string
    {
        return (string) preg_replace(self::BEARER_PATTERN, 'Bearer [REDACTED]', $value);
    }
}
