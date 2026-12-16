<?php

namespace Avarewase\SsoClient\Http\Middleware;

use Avarewase\SsoClient\Client\AvarewaseClient;
use Avarewase\SsoClient\Contracts\ProvisionsAvarewaseUsers;
use Avarewase\SsoClient\DataObjects\AvarewaseUserInfo;
use Avarewase\SsoClient\Exceptions\AvarewaseSsoException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resource-server guard for apps that are OAuth2 *clients* of avarewase-sso
 * rather than the OAuth server: validates the request's Bearer token via
 * AvarewaseClient::userInfo(), short-caching the result by token hash since
 * that's otherwise a network round trip on every request, resolves the local
 * user through the app's bound ProvisionsAvarewaseUsers, and sets it as the
 * authenticated user for the rest of the request.
 */
class AuthenticateWithSso
{
    /** Cache key prefix the revocation webhook writes to; see AvarewaseLogoutWebhookController. */
    public const REVOKED_KEY_PREFIX = 'avarewase-sso:revoked-at:';

    public function __construct(
        protected AvarewaseClient $client,
        protected ProvisionsAvarewaseUsers $provisioner,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (! $token) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $cacheKey = 'avarewase-sso:userinfo:'.hash('sha256', $token);

        $ttl = (int) config('avarewase-sso.cache_ttl', 60);
        $entry = Cache::get($cacheKey);

        // An entry cached before the SSO's revocation webhook fired for this
        // user must not keep a revoked token alive until the TTL runs out.
        if (is_array($entry) && $this->revokedSince($entry)) {
            Cache::forget($cacheKey);
            $entry = null;
        }

        if (! is_array($entry)) {
            try {
                $entry = ['raw' => $this->client->userInfo($token)->raw, 'at' => time()];
            } catch (AvarewaseSsoException) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            Cache::put($cacheKey, $entry, $ttl);
        }

        $raw = $entry['raw'];

        if (! $this->audienceMatches($raw)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $user = $this->provisioner->resolve(AvarewaseUserInfo::fromResponse($raw));

        Auth::guard(config('avarewase-sso.guard'))->setUser($user);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }

    /**
     * True when the SSO's revocation webhook fired for this entry's user at or
     * after the entry was cached.
     */
    protected function revokedSince(array $entry): bool
    {
        $sub = $entry['raw']['sub'] ?? null;

        if (! is_string($sub)) {
            return false;
        }

        $revokedAt = Cache::get(self::REVOKED_KEY_PREFIX.$sub);

        return is_int($revokedAt) && $revokedAt >= ($entry['at'] ?? 0);
    }

    /**
     * Rejects tokens issued to a different OAuth client of the same SSO: the
     * userinfo response must name this app's client_id in `aud` (string or
     * list) or `client_id`. A missing claim is rejected too unless
     * `avarewase-sso.require_audience` is turned off.
     */
    protected function audienceMatches(array $raw): bool
    {
        $claim = $raw['aud'] ?? $raw['client_id'] ?? null;

        if ($claim === null) {
            return ! config('avarewase-sso.require_audience', true);
        }

        $clientId = config('avarewase-sso.client_id');

        if (! is_string($clientId) || $clientId === '') {
            return false;
        }

        return in_array($clientId, array_map('strval', (array) $claim), true);
    }
}
