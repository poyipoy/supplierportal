<?php

namespace App\Support;

use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use Illuminate\Http\Request;
use Illuminate\Routing\AbstractRouteCollectionInterface;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PortalContextCodec
{
    public const PAYLOAD_PREFIX = 'scv2';

    public const APPLICATION = 'erp';

    public const TYPE = 'session';

    public const TYPE_RESOURCE = 'resource';

    public const MAX_RAW_LENGTH = 2048;

    public const MAX_DECODED_BYTES = 1536;

    public const MAX_JSON_DEPTH = 4;

    public const MAX_QUERY_PARAMS = 12;

    public const MAX_ARGUMENT_LENGTH = 1024;

    public const MAX_VALUE_LENGTH = 256;

    /** @var list<string> */
    public const PLAIN_INT_KEYS = ['announcement', 'period_id'];

    /** @var list<string> */
    public const BOOLEAN_FLAG_KEYS = ['download', 'inline'];

    /**
     * Opaque client-generated tokens (not record ids). Validated by shape only and
     * never hashid-decoded; the shape mirrors the route `where()` constraint.
     *
     * @var list<string>
     */
    public const TOKEN_KEYS = ['printJob', 'recordJob'];

    private const TOKEN_PATTERN = '/\A[a-z0-9]{16,64}\z/';

    /** @var list<string> */
    public const HASHED_QUERY_KEYS = [
        'pr_id',
        'pr_item',
        'supplier_id',
        'supplier',
        'user_id',
        'shipment_id',
        'duplicate_from',
        'payee_department',
    ];

    /** @var list<string> */
    private const PAYLOAD_KEYS = ['description', 'application', 'type', 'action', 'path', 'argument'];

    /** @var array<string, list<array{action: string, route: string, logicalId: string, pathTemplate: string, params: list<string>, queryAllowlist: list<string>, hashedKeys: list<string>, description: string}>> */
    private static array $sessionIndexCache = [];

    /** @var array<string, list<array{action: string, route: string, logicalId: string, pathTemplate: string, params: list<string>, queryAllowlist: list<string>, hashedKeys: list<string>, description: string}>> */
    private static array $resourceIndexCache = [];

    /** @var array<string, array{static: array<string, list<array<string, mixed>>>, parameterized: array<int, list<array{entry: array<string, mixed>, segments: list<string>, templateLen: int}>>}> */
    private static array $compiledIndexCache = [];

    /** @var array<string, array{static: array<string, list<array<string, mixed>>>, parameterized: array<int, list<array{entry: array<string, mixed>, segments: list<string>, templateLen: int}>>}> */
    private static array $compiledResourceIndexCache = [];

    public static function resetCaches(): void
    {
        self::$sessionIndexCache = [];
        self::$resourceIndexCache = [];
        self::$compiledIndexCache = [];
        self::$compiledResourceIndexCache = [];
    }

    public static function linkProjectionEnabled(): bool
    {
        return (bool) config('portal_urls.context_urls.enabled', false)
            && (bool) config('portal_urls.link_projection.enabled', false);
    }

    public static function encodeScv2Payload(string $description, string $action, string $argument, string $type = self::TYPE): string
    {
        $resolvedType = $type === self::TYPE_RESOURCE ? self::TYPE_RESOURCE : self::TYPE;
        $payload = [
            'description' => $description,
            'application' => self::APPLICATION,
            'type' => $resolvedType,
            'action' => $action,
            'path' => null,
            'argument' => $argument,
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return base64_encode(self::PAYLOAD_PREFIX.$json);
    }

    /**
     * Decode and strictly validate a raw `scv2` Base64 context payload (SEC-03, SEC-06).
     *
     * @return array{description: string, application: string, type: string, action: string, path: null|string, argument: string}
     */
    public static function decodeScv2Payload(string $raw, bool $allowResource = false): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_RAW_LENGTH) {
            throw new HttpException(400, 'Invalid context length.');
        }

        if (strlen($raw) % 4 !== 0 || preg_match('/\A[A-Za-z0-9+\/]+={0,2}\z/', $raw) !== 1) {
            throw new HttpException(400, 'Invalid context encoding.');
        }

        $decoded = base64_decode($raw, true);
        if (! is_string($decoded) || $decoded === '' || strlen($decoded) > self::MAX_DECODED_BYTES) {
            throw new HttpException(400, 'Invalid decoded context size.');
        }

        if (! mb_check_encoding($decoded, 'UTF-8') || ! str_starts_with($decoded, self::PAYLOAD_PREFIX)) {
            throw new HttpException(400, 'Invalid context prefix.');
        }

        $jsonSlice = substr($decoded, strlen(self::PAYLOAD_PREFIX));
        try {
            $data = json_decode($jsonSlice, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'Malformed context payload.');
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new HttpException(400, 'Context payload must be an object.');
        }

        foreach (array_keys($data) as $key) {
            if (! in_array($key, self::PAYLOAD_KEYS, true)) {
                throw new HttpException(400, 'Unexpected context property.');
            }
        }

        $allowedTypes = $allowResource ? [self::TYPE, self::TYPE_RESOURCE] : [self::TYPE];
        $payloadType = $data['type'] ?? null;
        if (($data['application'] ?? null) !== self::APPLICATION || ! is_string($payloadType) || ! in_array($payloadType, $allowedTypes, true)) {
            throw new HttpException(400, 'Invalid context application or type.');
        }

        $action = $data['action'] ?? null;
        if (! is_string($action) || preg_match('/\A[a-z0-9._-]{3,64}\z/', $action) !== 1) {
            throw new HttpException(400, 'Invalid session action.');
        }

        $path = $data['path'] ?? null;
        if ($path !== null && $path !== '') {
            throw new HttpException(400, 'Context path injection rejected.');
        }

        $description = $data['description'] ?? '';
        if (! is_string($description) || preg_match('/[\x00-\x1F\x7F]/', $description) === 1) {
            throw new HttpException(400, 'Invalid context description.');
        }

        $argument = $data['argument'] ?? '';
        if (! is_string($argument) || strlen($argument) > self::MAX_ARGUMENT_LENGTH) {
            throw new HttpException(400, 'Invalid context argument.');
        }

        return [
            'description' => $description,
            'application' => self::APPLICATION,
            'type' => $payloadType,
            'action' => $action,
            'path' => null,
            'argument' => $argument,
        ];
    }

    /**
     * Build normalized session metadata list ordered for deterministic URL matching across PHP and JS.
     *
     * @return list<array{
     *     action: string,
     *     route: string,
     *     logicalId: string,
     *     pathTemplate: string,
     *     params: list<string>,
     *     queryAllowlist: list<string>,
     *     hashedKeys: list<string>,
     *     description: string,
     * }>
     */
    public static function sessionIndex(?User $user = null, ?string $activeSupplierScope = null, ?string $prefixOverride = null): array
    {
        $routes = RouteFacade::getRoutes();
        $activePrefix = trim(PortalPath::prefix(), '/');
        $logicalPrefix = (string) config('portal_urls.context_urls.logical_id_prefix', 'lid://adasi.portal.');
        $memoKey = self::sessionIndexMemoKey($routes, $activePrefix, $logicalPrefix, $user, $activeSupplierScope, $prefixOverride);

        if (isset(self::$sessionIndexCache[$memoKey])) {
            return self::$sessionIndexCache[$memoKey];
        }

        if ($user instanceof User) {
            return self::$sessionIndexCache[$memoKey] = array_values(array_filter(
                self::sessionIndex(prefixOverride: $prefixOverride),
                static fn (array $entry): bool => PortalSessionAuthorizer::canAccess($user, $entry['route'], $activeSupplierScope),
            ));
        }

        $sessions = config('portal_sessions', []);
        if (! is_array($sessions)) {
            return self::$sessionIndexCache[$memoKey] = [];
        }

        $routeLabels = WorkspaceShell::menuRouteLabelMap();
        $entries = [];

        foreach ($sessions as $action => $spec) {
            if (! is_string($action) || ! is_array($spec) || ! is_string($spec['route'] ?? null)) {
                continue;
            }

            $routeName = $spec['route'];
            $route = $routes->getByName($routeName);
            if (! $route instanceof Route) {
                continue;
            }

            $params = array_values(array_filter($spec['params'] ?? [], 'is_string'));
            $queryAllowlist = array_values(array_filter($spec['query_allowlist'] ?? [], 'is_string'));
            $pathTemplate = self::routePathTemplate($route, $prefixOverride, $activePrefix);

            $hashedKeys = [];
            foreach ($params as $param) {
                if (! in_array($param, self::PLAIN_INT_KEYS, true)) {
                    $hashedKeys[] = $param;
                }
            }
            foreach ($queryAllowlist as $qKey) {
                if (in_array($qKey, self::HASHED_QUERY_KEYS, true) && ! in_array($qKey, $hashedKeys, true)) {
                    $hashedKeys[] = $qKey;
                }
            }

            $entries[] = [
                'action' => $action,
                'route' => $routeName,
                'logicalId' => $logicalPrefix.(string) ($spec['logical_id'] ?? 'shared'),
                'pathTemplate' => $pathTemplate,
                'params' => $params,
                'queryAllowlist' => $queryAllowlist,
                'hashedKeys' => $hashedKeys,
                'description' => (string) ($routeLabels[$routeName] ?? $spec['description'] ?? $action),
            ];
        }

        return self::$sessionIndexCache[$memoKey] = $entries;
    }

    /**
     * Build normalized non-shell resource metadata list filtered strictly for the actor's role/scope (SEC-01).
     *
     * @return list<array{
     *     action: string,
     *     route: string,
     *     logicalId: string,
     *     pathTemplate: string,
     *     params: list<string>,
     *     queryAllowlist: list<string>,
     *     hashedKeys: list<string>,
     *     description: string,
     * }>
     */
    public static function resourceIndex(?User $user = null, ?string $activeSupplierScope = null, ?string $prefixOverride = null): array
    {
        $routes = RouteFacade::getRoutes();
        $activePrefix = trim(PortalPath::prefix(), '/');
        $logicalPrefix = (string) config('portal_urls.context_urls.logical_id_prefix', 'lid://adasi.portal.');
        $memoKey = self::sessionIndexMemoKey($routes, $activePrefix, $logicalPrefix, $user, $activeSupplierScope, $prefixOverride);

        if (isset(self::$resourceIndexCache[$memoKey])) {
            return self::$resourceIndexCache[$memoKey];
        }

        if ($user instanceof User) {
            return self::$resourceIndexCache[$memoKey] = array_values(array_filter(
                self::resourceIndex(prefixOverride: $prefixOverride),
                static fn (array $entry): bool => PortalSessionAuthorizer::canAccessResource($user, $entry['route'], $activeSupplierScope),
            ));
        }

        $resources = config('portal_resources', []);
        if (! is_array($resources)) {
            return self::$resourceIndexCache[$memoKey] = [];
        }

        $entries = [];
        foreach ($resources as $action => $spec) {
            if (! is_string($action) || ! is_array($spec) || ! is_string($spec['route'] ?? null)) {
                continue;
            }

            $routeName = $spec['route'];
            $route = $routes->getByName($routeName);
            if (! $route instanceof Route || WorkspaceShell::classifyRoute($route) === WorkspaceShell::CLASS_SHELL_PAGE) {
                continue;
            }

            $params = array_values(array_filter($spec['params'] ?? [], 'is_string'));
            $queryAllowlist = array_values(array_filter($spec['query_allowlist'] ?? [], 'is_string'));
            $pathTemplate = self::routePathTemplate($route, $prefixOverride, $activePrefix);

            $entries[] = [
                'action' => $action,
                'route' => $routeName,
                'logicalId' => $logicalPrefix.(string) ($spec['logical_id'] ?? 'shared'),
                'pathTemplate' => $pathTemplate,
                'params' => $params,
                'queryAllowlist' => $queryAllowlist,
                'hashedKeys' => self::computeHashedKeys($params, $queryAllowlist),
                'description' => (string) ($spec['description'] ?? $action),
            ];
        }

        return self::$resourceIndexCache[$memoKey] = $entries;
    }

    /**
     * Project an internal shell-eligible Laravel URL into its canonical Infor context URL.
     *
     * @param  list<array<string, mixed>>|null  $sessionIndex
     * @param  array{appUuid?: string, prefix?: string, basePath?: string, activeSupplierScope?: null|string}|null  $options
     */
    public static function project(
        string $internalUrl,
        ?User $user = null,
        ?array $sessionIndex = null,
        ?array $options = null,
        bool $lossless = false
    ): ?string {
        return self::projectWithType($internalUrl, self::TYPE, $user, $sessionIndex, $options, $lossless);
    }

    /**
     * Project an authenticated non-shell resource URL into its canonical Infor resource URL (`type: "resource"`).
     *
     * @param  list<array<string, mixed>>|null  $resourceIndex
     * @param  array{appUuid?: string, prefix?: string, basePath?: string, activeSupplierScope?: null|string}|null  $options
     */
    public static function projectResource(
        string $internalUrl,
        ?User $user = null,
        ?array $resourceIndex = null,
        ?array $options = null,
        bool $lossless = true
    ): ?string {
        return self::projectWithType($internalUrl, self::TYPE_RESOURCE, $user, $resourceIndex, $options, $lossless);
    }

    /**
     * Project any eligible internal portal URL (shell session first, then non-shell resource) losslessly.
     *
     * @param  array{appUuid?: string, prefix?: string, basePath?: string, activeSupplierScope?: null|string}|null  $options
     */
    public static function projectAny(
        string $internalUrl,
        ?User $user = null,
        ?string $activeSupplierScope = null,
        ?array $options = null
    ): ?string {
        if ($internalUrl === '' || str_starts_with($internalUrl, '#') || str_contains($internalUrl, 'signature=') || str_contains($internalUrl, 'favoriteContext=')) {
            return null;
        }

        if (preg_match('/\A(?:javascript|mailto|tel|blob|data):/i', ltrim($internalUrl)) === 1) {
            return null;
        }

        $opts = $options ?? [];
        if ($activeSupplierScope !== null && ! array_key_exists('activeSupplierScope', $opts)) {
            $opts['activeSupplierScope'] = $activeSupplierScope;
        }

        $projected = self::projectWithType($internalUrl, self::TYPE, $user, null, $opts, lossless: true);
        if ($projected !== null) {
            return $projected;
        }

        return self::projectWithType($internalUrl, self::TYPE_RESOURCE, $user, null, $opts, lossless: true);
    }

    /**
     * @param  list<array<string, mixed>>|null  $customIndex
     * @param  array{appUuid?: string, prefix?: string, basePath?: string, activeSupplierScope?: null|string}|null  $options
     */
    private static function projectWithType(
        string $internalUrl,
        string $type,
        ?User $user,
        ?array $customIndex,
        ?array $options,
        bool $lossless
    ): ?string {
        if ($internalUrl === '' || str_contains($internalUrl, 'signature=')) {
            return null;
        }

        $parsed = parse_url($internalUrl);
        if (! is_array($parsed) || ! isset($parsed['path'])) {
            return null;
        }

        if (isset($parsed['scheme']) && ! in_array(strtolower((string) $parsed['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $path = self::normalizePath((string) $parsed['path']);
        $httpBase = array_key_exists('basePath', $options ?? [])
            ? PortalPath::normalizeBasePath((string) $options['basePath'])
            : PortalPath::baseUrl();

        $matchPath = $path;
        if ($httpBase !== '') {
            if ($path === $httpBase) {
                $matchPath = '/';
            } elseif (str_starts_with($path, $httpBase.'/')) {
                $matchPath = substr($path, strlen($httpBase));
            } elseif (isset($parsed['host'])) {
                return null;
            }
        }

        $prefix = array_key_exists('prefix', $options ?? [])
            ? trim((string) $options['prefix'], '/')
            : trim(PortalPath::prefix(), '/');
        $activeScope = array_key_exists('activeSupplierScope', $options ?? [])
            ? (is_string($options['activeSupplierScope']) ? $options['activeSupplierScope'] : null)
            : null;

        if ($customIndex === null) {
            $routes = RouteFacade::getRoutes();
            $activePrefix = trim(PortalPath::prefix(), '/');
            $logicalPrefix = (string) config('portal_urls.context_urls.logical_id_prefix', 'lid://adasi.portal.');
            // The structural index is shared by every actor in this request. For link projection, authorize
            // only matching route candidates. The public shell maps still use the fully filtered indexes.
            $memoKey = self::sessionIndexMemoKey($routes, $activePrefix, $logicalPrefix, null, null, $prefix);
            if ($type === self::TYPE_RESOURCE) {
                $index = self::resourceIndex(prefixOverride: $prefix);
                $authorize = $user instanceof User
                    ? static fn (array $entry): bool => PortalSessionAuthorizer::canAccessResource($user, $entry['route'], $activeScope)
                    : null;
                $matched = self::matchPathAgainstCompiledCache($matchPath, $memoKey, $index, self::$compiledResourceIndexCache, $authorize);
            } else {
                $index = self::sessionIndex(prefixOverride: $prefix);
                $authorize = $user instanceof User
                    ? static fn (array $entry): bool => PortalSessionAuthorizer::canAccess($user, $entry['route'], $activeScope)
                    : null;
                $matched = self::matchPathAgainstCompiledCache($matchPath, $memoKey, $index, self::$compiledIndexCache, $authorize);
            }
        } else {
            $matched = self::matchPathAgainstIndex($matchPath, $customIndex);
        }
        if ($matched === null) {
            return null;
        }

        $entry = $matched['entry'];
        $routeParams = $matched['params'];

        foreach ($routeParams as $paramKey => $paramVal) {
            if (! self::validateTypedValue($paramKey, $paramVal, $entry, decodeHashids: false)) {
                return null;
            }
        }

        $rawQuery = (string) ($parsed['query'] ?? '');
        $filteredQuery = [];
        if ($rawQuery !== '') {
            foreach (explode('&', $rawQuery) as $pair) {
                if ($pair === '') {
                    continue;
                }
                if (! str_contains($pair, '=')) {
                    if ($lossless) {
                        return null;
                    }

                    continue;
                }
                [$kRaw, $vRaw] = explode('=', $pair, 2);
                $k = urldecode($kRaw);
                $v = urldecode($vRaw);
                if ($k === WorkspaceShell::EMBED_QUERY_PARAM) {
                    continue;
                }
                if (str_contains($k, '[')) {
                    if ($lossless && $v !== '') {
                        return null;
                    }

                    continue;
                }
                if ($v === '') {
                    continue;
                }
                if (! in_array($k, $entry['queryAllowlist'], true)) {
                    if ($lossless) {
                        return null;
                    }

                    continue;
                }
                if (array_key_exists($k, $filteredQuery)) {
                    return null;
                }
                if (! self::validateTypedValue($k, $v, $entry, decodeHashids: false)) {
                    return null;
                }
                $filteredQuery[$k] = $v;
            }
        }

        if (count($filteredQuery) > self::MAX_QUERY_PARAMS) {
            return null;
        }

        ksort($filteredQuery, SORT_STRING);

        $argument = self::serializeArgument($routeParams, $filteredQuery, $entry['params']);
        if (strlen($argument) > self::MAX_ARGUMENT_LENGTH) {
            return null;
        }

        $resolvedType = $type === self::TYPE_RESOURCE ? self::TYPE_RESOURCE : self::TYPE;
        $favoriteContext = self::encodeScv2Payload(
            $entry['description'],
            $entry['action'],
            $argument,
            $resolvedType,
        );

        $decodedBytes = strlen('scv2'.json_encode([
            'description' => $entry['description'],
            'application' => self::APPLICATION,
            'type' => $resolvedType,
            'action' => $entry['action'],
            'path' => null,
            'argument' => $argument,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        if ($decodedBytes > self::MAX_DECODED_BYTES || strlen($favoriteContext) > self::MAX_RAW_LENGTH) {
            return null;
        }

        $appUuid = strtolower((string) ($options['appUuid'] ?? config('portal_urls.context_urls.app_uuid', '934f47ee-06a4-4f2d-a619-e7cf35e9d91b')));
        $basePath = $httpBase.($prefix !== '' ? '/'.$prefix : '').'/'.$appUuid;

        $originPrefix = '';
        if (isset($parsed['scheme'], $parsed['host'])) {
            $originPrefix = $parsed['scheme'].'://'.$parsed['host'].(isset($parsed['port']) ? ':'.$parsed['port'] : '');
        }

        $fragmentSuffix = isset($parsed['fragment']) && $parsed['fragment'] !== ''
            ? '#'.$parsed['fragment']
            : '';

        return $originPrefix.$basePath.'?'.self::buildContextQueryString($favoriteContext, $entry['logicalId']).$fragmentSuffix;
    }

    /**
     * Resolve and authorize a raw context request (SEC-02, SEC-03, SEC-04, SEC-05, SEC-06, SEC-08).
     *
     * @return array{
     *     action: string,
     *     routeName: string,
     *     logicalId: string,
     *     params: array<string, string>,
     *     query: array<string, string>,
     *     requiredSupplierScope: null|string,
     *     menuTitle: null|string,
     *     internalPath: string,
     *     internalUrl: string,
     *     internalEmbedUrl: string,
     *     canonicalContextPath: string,
     *     canonicalContextUrl: string,
     * }
     */
    public static function resolve(Request $request, ?User $user = null): array
    {
        $rawFavoriteContext = $request->query('favoriteContext');
        if (! is_string($rawFavoriteContext) || $rawFavoriteContext === '') {
            throw new HttpException(400, 'Missing favoriteContext.');
        }

        $payload = self::decodeScv2Payload($rawFavoriteContext);
        $action = $payload['action'];

        $spec = config('portal_sessions.'.$action);
        if (! is_array($spec) || ! is_string($spec['route'] ?? null)) {
            throw new HttpException(404);
        }

        $routeName = $spec['route'];
        $route = RouteFacade::getRoutes()->getByName($routeName);
        if (! $route instanceof Route || WorkspaceShell::classifyRoute($route) !== WorkspaceShell::CLASS_SHELL_PAGE) {
            throw new HttpException(404);
        }

        $logicalPrefix = (string) config('portal_urls.context_urls.logical_id_prefix', 'lid://adasi.portal.');
        $expectedLogicalId = $logicalPrefix.(string) ($spec['logical_id'] ?? 'shared');

        if ($request->query->has('LogicalId')) {
            $rawLogicalId = $request->query('LogicalId');
            if (! is_string($rawLogicalId) || preg_match('/\Alid:\/\/adasi\.portal\.[a-z0-9_.-]{1,32}\z/', $rawLogicalId) !== 1) {
                throw new HttpException(400, 'Malformed LogicalId.');
            }
        } else {
            $rawLogicalId = null;
        }

        if (! PortalSessionAuthorizer::canAccess($user, $routeName)) {
            throw new HttpException(404);
        }

        if ($rawLogicalId !== null && $rawLogicalId !== $expectedLogicalId) {
            throw new HttpException(400, 'Mismatched LogicalId.');
        }

        $sessionEntry = [
            'params' => array_values(array_filter($spec['params'] ?? [], 'is_string')),
            'queryAllowlist' => array_values(array_filter($spec['query_allowlist'] ?? [], 'is_string')),
            'hashedKeys' => self::computeHashedKeys(
                array_values(array_filter($spec['params'] ?? [], 'is_string')),
                array_values(array_filter($spec['query_allowlist'] ?? [], 'is_string')),
            ),
        ];

        $parsedArgument = self::parseAndValidateArgument($payload['argument'], $sessionEntry, decodeHashids: true);
        $routeParams = $parsedArgument['params'];
        $queryParams = $parsedArgument['query'];

        $routePath = PortalPath::httpPath(route($routeName, $routeParams, absolute: false), $request);
        $queryString = self::encodeQueryPairs($queryParams);
        $internalPath = $routePath.($queryString !== '' ? '?'.$queryString : '');
        $origin = $request->getSchemeAndHttpHost();
        $internalUrl = $origin.$internalPath;
        $internalEmbedUrl = WorkspaceShell::appendEmbedParam($internalUrl);

        $routeLabels = WorkspaceShell::menuRouteLabelMap();
        $description = (string) ($routeLabels[$routeName] ?? $spec['description'] ?? $action);
        $canonicalArgument = self::serializeArgument($routeParams, $queryParams, $sessionEntry['params']);
        $canonicalContextToken = self::encodeScv2Payload($description, $action, $canonicalArgument);

        $appUuid = strtolower((string) config('portal_urls.context_urls.app_uuid', '934f47ee-06a4-4f2d-a619-e7cf35e9d91b'));
        $canonicalContextPath = PortalPath::httpPath(route('portal.page', ['pageUuid' => $appUuid], absolute: false), $request)
            .'?'.self::buildContextQueryString($canonicalContextToken, $expectedLogicalId);

        return [
            'action' => $action,
            'routeName' => $routeName,
            'logicalId' => $expectedLogicalId,
            'params' => $routeParams,
            'query' => $queryParams,
            'requiredSupplierScope' => PortalSessionAuthorizer::requiredSupplierScope($routeName),
            'menuTitle' => $routeLabels[$routeName] ?? ($spec['description'] ?? null),
            'internalPath' => $internalPath,
            'internalUrl' => $internalUrl,
            'internalEmbedUrl' => $internalEmbedUrl,
            'canonicalContextPath' => $canonicalContextPath,
            'canonicalContextUrl' => $origin.$canonicalContextPath,
        ];
    }

    /**
     * Resolve and authorize a non-shell resource context request (`type: "resource"`).
     * Never returns an embeddable URL; callers must issue a top-level 302 Redirect so all target
     * middleware (`password.confirm`, `EnforceSupplierDomain`, `EnforceMaintenance`, rate limits) runs.
     *
     * @return array{
     *     action: string,
     *     routeName: string,
     *     logicalId: string,
     *     params: array<string, string>,
     *     query: array<string, string>,
     *     requiredSupplierScope: null|string,
     *     internalPath: string,
     *     internalUrl: string,
     * }
     */
    public static function resolveResource(Request $request, ?User $user = null): array
    {
        if (! self::linkProjectionEnabled()) {
            throw new HttpException(404);
        }

        $rawFavoriteContext = $request->query('favoriteContext');
        if (! is_string($rawFavoriteContext) || $rawFavoriteContext === '') {
            throw new HttpException(400, 'Missing favoriteContext.');
        }

        $payload = self::decodeScv2Payload($rawFavoriteContext, allowResource: true);
        if ($payload['type'] !== self::TYPE_RESOURCE) {
            throw new HttpException(400, 'Invalid resource context type.');
        }

        $action = $payload['action'];
        $spec = config('portal_resources.'.$action);
        if (! is_array($spec) || ! is_string($spec['route'] ?? null)) {
            throw new HttpException(404);
        }

        $routeName = $spec['route'];
        $route = RouteFacade::getRoutes()->getByName($routeName);
        if (! $route instanceof Route || WorkspaceShell::classifyRoute($route) === WorkspaceShell::CLASS_SHELL_PAGE) {
            throw new HttpException(404);
        }

        $logicalPrefix = (string) config('portal_urls.context_urls.logical_id_prefix', 'lid://adasi.portal.');
        $expectedLogicalId = $logicalPrefix.(string) ($spec['logical_id'] ?? 'shared');

        if ($request->query->has('LogicalId')) {
            $rawLogicalId = $request->query('LogicalId');
            if (! is_string($rawLogicalId) || preg_match('/\Alid:\/\/adasi\.portal\.[a-z0-9_.-]{1,32}\z/', $rawLogicalId) !== 1) {
                throw new HttpException(400, 'Malformed LogicalId.');
            }
        } else {
            $rawLogicalId = null;
        }

        if (! PortalSessionAuthorizer::canAccessResource($user, $routeName)) {
            throw new HttpException(404);
        }

        if ($rawLogicalId !== null && $rawLogicalId !== $expectedLogicalId) {
            throw new HttpException(400, 'Mismatched LogicalId.');
        }

        $paramsList = array_values(array_filter($spec['params'] ?? [], 'is_string'));
        $queryAllowlist = array_values(array_filter($spec['query_allowlist'] ?? [], 'is_string'));
        $resourceEntry = [
            'params' => $paramsList,
            'queryAllowlist' => $queryAllowlist,
            'hashedKeys' => self::computeHashedKeys($paramsList, $queryAllowlist),
        ];

        $parsedArgument = self::parseAndValidateArgument($payload['argument'], $resourceEntry, decodeHashids: true);
        $routeParams = $parsedArgument['params'];
        $queryParams = $parsedArgument['query'];

        $routePath = PortalPath::httpPath(route($routeName, $routeParams, absolute: false), $request);
        $queryString = self::encodeQueryPairs($queryParams);
        $internalPath = $routePath.($queryString !== '' ? '?'.$queryString : '');
        $origin = $request->getSchemeAndHttpHost();

        return [
            'action' => $action,
            'routeName' => $routeName,
            'logicalId' => $expectedLogicalId,
            'params' => $routeParams,
            'query' => $queryParams,
            'requiredSupplierScope' => PortalSessionAuthorizer::requiredSupplierScope($routeName),
            'internalPath' => $internalPath,
            'internalUrl' => $origin.$internalPath,
        ];
    }

    /**
     * Parse and strictly validate `argument` string against session parameter and allow-list policy (SEC-04, SEC-06, SEC-08).
     *
     * @param  array{params: list<string>, queryAllowlist: list<string>, hashedKeys: list<string>}  $sessionEntry
     * @return array{params: array<string, string>, query: array<string, string>}
     */
    public static function parseAndValidateArgument(string $argument, array $sessionEntry, bool $decodeHashids = true): array
    {
        $seen = [];
        $routeParams = [];
        $queryParams = [];

        if ($argument !== '') {
            if (strlen($argument) > self::MAX_ARGUMENT_LENGTH) {
                throw new HttpException(400, 'Argument exceeds max length.');
            }

            foreach (explode('&', $argument) as $pair) {
                if ($pair === '' || ! str_contains($pair, '=')) {
                    throw new HttpException(400, 'Malformed argument segment.');
                }

                [$rawKey, $rawVal] = explode('=', $pair, 2);
                $decodedKey = rawurldecode($rawKey);
                $decodedVal = rawurldecode($rawVal);

                if (
                    $decodedKey === ''
                    || preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $decodedKey) !== 1
                    || array_key_exists($decodedKey, $seen)
                ) {
                    throw new HttpException(400, 'Invalid or duplicate argument key.');
                }

                if (
                    ! mb_check_encoding($decodedVal, 'UTF-8')
                    || preg_match('/[\x00-\x1F\x7F]/', $decodedVal) === 1
                    || strlen($decodedVal) > self::MAX_VALUE_LENGTH
                ) {
                    throw new HttpException(400, 'Invalid argument value.');
                }

                $seen[$decodedKey] = true;

                if (in_array($decodedKey, $sessionEntry['params'], true)) {
                    if ($decodedVal === '' || str_contains($decodedVal, '/')) {
                        throw new HttpException(404);
                    }
                    $canonical = self::canonicalizeTypedValue($decodedKey, $decodedVal, $sessionEntry, $decodeHashids, notFoundOnInvalid: true);
                    $routeParams[$decodedKey] = $canonical;

                    continue;
                }

                if (! in_array($decodedKey, $sessionEntry['queryAllowlist'], true)) {
                    throw new HttpException(400, 'Disallowed query parameter.');
                }

                if ($decodedVal !== '') {
                    $canonical = self::canonicalizeTypedValue($decodedKey, $decodedVal, $sessionEntry, $decodeHashids, notFoundOnInvalid: in_array($decodedKey, self::HASHED_QUERY_KEYS, true));
                    $queryParams[$decodedKey] = $canonical;
                }
            }
        }

        foreach ($sessionEntry['params'] as $requiredParam) {
            if (! array_key_exists($requiredParam, $routeParams)) {
                throw new HttpException(404);
            }
        }

        if (count($queryParams) > self::MAX_QUERY_PARAMS) {
            throw new HttpException(400, 'Too many query parameters.');
        }

        ksort($queryParams, SORT_STRING);

        return [
            'params' => $routeParams,
            'query' => $queryParams,
        ];
    }

    /**
     * @param  list<string>  $params
     * @param  list<string>  $queryAllowlist
     * @return list<string>
     */
    private static function computeHashedKeys(array $params, array $queryAllowlist): array
    {
        $hashed = [];
        foreach ($params as $param) {
            if (! in_array($param, self::PLAIN_INT_KEYS, true)) {
                $hashed[] = $param;
            }
        }
        foreach ($queryAllowlist as $qKey) {
            if (in_array($qKey, self::HASHED_QUERY_KEYS, true) && ! in_array($qKey, $hashed, true)) {
                $hashed[] = $qKey;
            }
        }

        return $hashed;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function validateTypedValue(string $key, string $value, array $entry, bool $decodeHashids): bool
    {
        if (in_array($key, self::PLAIN_INT_KEYS, true)) {
            return preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1;
        }

        if (in_array($key, self::TOKEN_KEYS, true)) {
            return preg_match(self::TOKEN_PATTERN, $value) === 1;
        }

        if (in_array($key, self::BOOLEAN_FLAG_KEYS, true)) {
            return in_array($value, ['0', '1', 'true', 'false'], true);
        }

        $hashedKeys = $entry['hashedKeys'] ?? [];
        if (in_array($key, $hashedKeys, true)) {
            if (preg_match('/\A[A-Za-z0-9]{1,64}\z/', $value) !== 1 || ctype_digit($value)) {
                return false;
            }
            if ($decodeHashids) {
                return HashidCodec::decode($value) !== null;
            }
        }

        return strlen($value) <= self::MAX_VALUE_LENGTH
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private static function canonicalizeTypedValue(
        string $key,
        string $value,
        array $entry,
        bool $decodeHashids,
        bool $notFoundOnInvalid
    ): string {
        if (in_array($key, self::PLAIN_INT_KEYS, true)) {
            if (preg_match('/\A[1-9]\d{0,17}\z/', $value) !== 1) {
                throw new HttpException($notFoundOnInvalid ? 404 : 400, 'Invalid integer parameter.');
            }

            return $value;
        }

        if (in_array($key, self::TOKEN_KEYS, true)) {
            if (preg_match(self::TOKEN_PATTERN, $value) !== 1) {
                throw new HttpException(404);
            }

            return $value;
        }

        if (in_array($key, self::BOOLEAN_FLAG_KEYS, true)) {
            if (! in_array($value, ['0', '1', 'true', 'false'], true)) {
                throw new HttpException(400, 'Invalid flag parameter.');
            }

            return in_array($value, ['1', 'true'], true) ? '1' : '0';
        }

        $hashedKeys = $entry['hashedKeys'] ?? [];
        if (in_array($key, $hashedKeys, true)) {
            if (preg_match('/\A[A-Za-z0-9]{1,64}\z/', $value) !== 1 || ctype_digit($value)) {
                throw new HttpException(404);
            }
            if ($decodeHashids) {
                $decoded = HashidCodec::decode($value);
                if ($decoded === null) {
                    throw new HttpException(404);
                }

                return HashidCodec::encode($decoded);
            }
        }

        return $value;
    }

    /**
     * @param  list<array<string, mixed>>  $index
     * @return null|array{entry: array<string, mixed>, params: array<string, string>}
     */
    private static function matchPathAgainstIndex(string $path, array $index): ?array
    {
        $pathSegments = $path === '/' ? [] : explode('/', trim($path, '/'));
        $best = null;
        $bestScore = null;

        foreach ($index as $entry) {
            $template = (string) ($entry['pathTemplate'] ?? '');
            $tplSegments = $template === '/' ? [] : explode('/', trim($template, '/'));

            if (count($tplSegments) !== count($pathSegments)) {
                continue;
            }

            $matchedParams = [];
            $staticCount = 0;
            $ok = true;

            foreach ($tplSegments as $i => $tplSeg) {
                $actualSeg = $pathSegments[$i];
                if (str_starts_with($tplSeg, '{') && str_ends_with($tplSeg, '}')) {
                    if ($actualSeg === '') {
                        $ok = false;
                        break;
                    }
                    $paramName = substr($tplSeg, 1, -1);
                    $matchedParams[$paramName] = rawurldecode($actualSeg);
                } elseif ($tplSeg === $actualSeg) {
                    $staticCount++;
                } else {
                    $ok = false;
                    break;
                }
            }

            if (! $ok) {
                continue;
            }

            $paramCount = count($matchedParams);
            $score = ($staticCount * 1000) - ($paramCount * 100) + strlen($template);
            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $best = ['entry' => $entry, 'params' => $matchedParams];
            }
        }

        return $best;
    }

    /**
     * @param  AbstractRouteCollectionInterface  $routes
     */
    private static function sessionIndexMemoKey(
        object $routes,
        string $activePrefix,
        string $logicalPrefix,
        ?User $user,
        ?string $activeSupplierScope,
        ?string $prefixOverride
    ): string {
        $userKey = $user instanceof User
            ? implode(':', [
                (string) $user->getKey(),
                (string) ($user->role ?? ''),
                $user->is_active ? '1' : '0',
                (string) ($activeSupplierScope ?? ''),
                $user->isSupplier() ? implode(',', $user->supplierScopeValues()) : '',
                app(MenuAccessService::class)->versionTokenFor($user, $activeSupplierScope),
            ])
            : '__all__';

        return implode('|', [
            (string) spl_object_id($routes),
            WorkspaceShell::routeCountToken($routes),
            app()->getLocale(),
            $prefixOverride ?? '__null__',
            $activePrefix,
            $logicalPrefix,
            $userKey,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $index
     * @param  array<string, array{static: array<string, list<array<string, mixed>>>, parameterized: array<int, list<array{entry: array<string, mixed>, segments: list<string>, templateLen: int}>>}>  $cache
     * @param  (callable(array<string, mixed>): bool)|null  $authorize
     * @return null|array{entry: array<string, mixed>, params: array<string, string>}
     */
    private static function matchPathAgainstCompiledCache(string $path, string $memoKey, array $index, array &$cache, ?callable $authorize = null): ?array
    {
        if (! isset($cache[$memoKey])) {
            $static = [];
            $parameterized = [];

            foreach ($index as $entry) {
                $template = (string) ($entry['pathTemplate'] ?? '');
                if (! str_contains($template, '{')) {
                    $static[$template][] = $entry;

                    continue;
                }

                $tplSegments = $template === '/' ? [] : explode('/', trim($template, '/'));
                $parameterized[count($tplSegments)][] = [
                    'entry' => $entry,
                    'segments' => $tplSegments,
                    'templateLen' => strlen($template),
                ];
            }

            $cache[$memoKey] = [
                'static' => $static,
                'parameterized' => $parameterized,
            ];
        }

        $compiled = $cache[$memoKey];
        foreach ($compiled['static'][$path] ?? [] as $entry) {
            if ($authorize === null || $authorize($entry)) {
                return ['entry' => $entry, 'params' => []];
            }
        }

        $pathSegments = $path === '/' ? [] : explode('/', trim($path, '/'));
        $candidates = $compiled['parameterized'][count($pathSegments)] ?? [];
        if ($candidates === []) {
            return null;
        }

        $best = null;
        $bestScore = null;

        foreach ($candidates as $candidate) {
            $matchedParams = [];
            $staticCount = 0;
            $ok = true;

            foreach ($candidate['segments'] as $i => $tplSeg) {
                $actualSeg = $pathSegments[$i];
                if (str_starts_with($tplSeg, '{') && str_ends_with($tplSeg, '}')) {
                    if ($actualSeg === '') {
                        $ok = false;
                        break;
                    }
                    $matchedParams[substr($tplSeg, 1, -1)] = rawurldecode($actualSeg);
                } elseif ($tplSeg === $actualSeg) {
                    $staticCount++;
                } else {
                    $ok = false;
                    break;
                }
            }

            if (! $ok) {
                continue;
            }

            $score = ($staticCount * 1000) - (count($matchedParams) * 100) + $candidate['templateLen'];
            if (($bestScore === null || $score > $bestScore) && ($authorize === null || $authorize($candidate['entry']))) {
                $bestScore = $score;
                $best = ['entry' => $candidate['entry'], 'params' => $matchedParams];
            }
        }

        return $best;
    }

    private static function routePathTemplate(Route $route, ?string $prefixOverride = null, ?string $activePrefix = null): string
    {
        $uri = trim($route->uri(), '/');

        if ($prefixOverride !== null) {
            $activePrefix ??= trim(PortalPath::prefix(), '/');
            $bareUri = $uri;
            if ($activePrefix !== '' && str_starts_with($bareUri, $activePrefix.'/')) {
                $bareUri = substr($bareUri, strlen($activePrefix) + 1);
            } elseif ($activePrefix !== '' && $bareUri === $activePrefix) {
                $bareUri = '';
            }

            $cleanOverride = trim($prefixOverride, '/');
            $combined = trim(($cleanOverride !== '' ? $cleanOverride.'/' : '').$bareUri, '/');

            return $combined === '' ? '/' : '/'.$combined;
        }

        return $uri === '' ? '/' : '/'.$uri;
    }

    /**
     * @param  array<string, string>  $routeParams
     * @param  array<string, string>  $queryParams
     * @param  list<string>  $paramOrder
     */
    private static function serializeArgument(array $routeParams, array $queryParams, array $paramOrder): string
    {
        $ordered = [];
        foreach ($paramOrder as $key) {
            if (array_key_exists($key, $routeParams)) {
                $ordered[$key] = $routeParams[$key];
            }
        }
        foreach ($queryParams as $key => $val) {
            $ordered[$key] = $val;
        }

        return self::encodeQueryPairs($ordered);
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private static function encodeQueryPairs(array $pairs): string
    {
        if ($pairs === []) {
            return '';
        }

        $chunks = [];
        foreach ($pairs as $k => $v) {
            $chunks[] = rawurlencode((string) $k).'='.rawurlencode((string) $v);
        }

        return implode('&', $chunks);
    }

    private static function buildContextQueryString(string $favoriteContext, string $logicalId): string
    {
        return 'favoriteContext='.rawurlencode($favoriteContext).'&LogicalId='.rawurlencode($logicalId);
    }

    private static function normalizePath(string $path): string
    {
        $trimmed = rtrim($path, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }
}
