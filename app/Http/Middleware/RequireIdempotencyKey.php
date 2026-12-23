<?php

namespace App\Http\Middleware;

use App\Support\Negotiation\CanonicalJson;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates the UUID v4 Idempotency-Key header on mutating negotiation routes
 * and computes a deterministic SHA-256 request fingerprint.
 */
class RequireIdempotencyKey
{
    public const HEADER_NAME = 'Idempotency-Key';

    public const KEY_ATTRIBUTE = 'negotiation.idempotency_key';

    public const FINGERPRINT_ATTRIBUTE = 'negotiation.request_fingerprint';

    private const UUID_V4_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i';

    public function handle(Request $request, Closure $next): Response
    {
        $rawKey = $request->header(self::HEADER_NAME);
        $key = is_string($rawKey) ? strtolower(trim($rawKey)) : '';

        if ($key === '' || preg_match(self::UUID_V4_PATTERN, $key) !== 1) {
            return $this->missingKeyResponse($request);
        }

        $fingerprint = $this->computeFingerprint($request);

        $request->attributes->set(self::KEY_ATTRIBUTE, $key);
        $request->attributes->set(self::FINGERPRINT_ATTRIBUTE, $fingerprint);

        return $next($request);
    }

    public static function keyFrom(Request $request): ?string
    {
        $value = $request->attributes->get(self::KEY_ATTRIBUTE);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function fingerprintFrom(Request $request): ?string
    {
        $value = $request->attributes->get(self::FINGERPRINT_ATTRIBUTE);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function missingKeyResponse(Request $request): Response
    {
        $message = __('negotiation.errors.idempotency_key_required');

        if ($request->expectsJson() || $request->is('negotiations/*', '_test/negotiations/*')) {
            return response()->json([
                'success' => false,
                'code' => 'idempotency_key_required',
                'message' => $message,
            ], 400);
        }

        abort(400, $message);
    }

    private function computeFingerprint(Request $request): string
    {
        $route = $request->route();
        $routeName = $route?->getName();
        $routeKey = is_string($routeName) && $routeName !== ''
            ? $routeName
            : $request->method().' '.$request->path();

        $params = [];
        foreach ($route?->parameters() ?? [] as $name => $value) {
            $params[(string) $name] = $this->normalizeValue($value);
        }

        $rawBody = $request->isJson()
            ? $request->json()->all()
            : $request->request->all();

        $body = $this->normalizeValue(Arr::except($rawBody, ['_token', '_method']));
        if (! is_array($body)) {
            $body = [];
        }

        $files = $this->normalizeFiles($request->allFiles());
        if ($files !== []) {
            $body['_files'] = $files;
        }

        return hash('sha256', CanonicalJson::encode([
            'route' => $routeKey,
            'params' => $params,
            'body' => $body,
        ]));
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof Model) {
            return (string) $value->getKey();
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UploadedFile) {
            return [
                'name' => $value->getClientOriginalName(),
                'size' => $value->getSize(),
            ];
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map($this->normalizeValue(...), $value);
            }

            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[(string) $key] = $this->normalizeValue($item);
            }

            return $normalized;
        }

        if ($value instanceof stdClass) {
            $normalized = [];
            foreach (get_object_vars($value) as $key => $item) {
                $normalized[(string) $key] = $this->normalizeValue($item);
            }

            return (object) $normalized;
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $files
     * @return array<string, mixed>
     */
    private function normalizeFiles(array $files): array
    {
        $normalized = [];

        foreach ($files as $field => $entry) {
            if ($entry instanceof UploadedFile) {
                $normalized[(string) $field] = [
                    'name' => $entry->getClientOriginalName(),
                    'size' => $entry->getSize(),
                ];
            } elseif (is_array($entry)) {
                $normalized[(string) $field] = $this->normalizeFiles($entry);
            }
        }

        return $normalized;
    }
}

