<?php

namespace App\Services\Negotiation;

use App\Services\Auth\KnownDeviceService;
use App\Support\Negotiation\NegotiationFeatures;
use Illuminate\Http\Request;

/**
 * Request or system metadata captured on each negotiation audit event.
 * Raw session identifiers are HMAC-hashed before storage.
 */
final readonly class AuditContext
{
    public function __construct(
        public ?string $sessionRef,
        public ?string $deviceHash,
        public ?string $ipAddress,
        public ?string $userAgent,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $sessionRef = null;
        if ($request->hasSession()) {
            $sessionId = $request->session()->getId();
            if (is_string($sessionId) && $sessionId !== '') {
                $hmacKey = NegotiationFeatures::auditKey();
                if ($hmacKey === '') {
                    $hmacKey = (string) config('app.key');
                }
                $sessionRef = hash_hmac('sha256', $sessionId, $hmacKey);
            }
        }

        $ip = trim((string) ($request->ip() ?? ''));
        $ipAddress = $ip !== '' ? substr($ip, 0, 45) : null;

        $ua = trim((string) $request->userAgent());
        $userAgent = $ua !== ''
            ? mb_substr(mb_scrub($ua, 'UTF-8'), 0, 255, 'UTF-8')
            : null;

        return new self(
            sessionRef: $sessionRef,
            deviceHash: app(KnownDeviceService::class)->currentDeviceHash($request),
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }

    public static function system(): self
    {
        return new self(
            sessionRef: null,
            deviceHash: null,
            ipAddress: null,
            userAgent: null,
        );
    }
}

