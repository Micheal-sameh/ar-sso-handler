<?php

namespace Avarewase\SsoClient\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects back-channel webhook calls that aren't signed by the SSO *before*
 * the rate limiter runs, so unsigned junk (which behind an untrusted proxy
 * all shares one client IP) can't use up the throttle budget and cause
 * genuine, signed revocations to be answered with 429.
 *
 * The controller re-checks the signature too (see matches()), so an app that
 * overrides the route's middleware list still can't skip verification.
 */
class VerifyLogoutWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('avarewase-sso.logout_webhook.secret');

        if (! $secret) {
            Log::warning('Avarewase SSO webhook received but AVAREWASE_SSO_LOGOUT_SECRET is not configured — ignoring.');

            return response('', 501);
        }

        if (! static::matches($request, $secret)) {
            Log::warning('Avarewase SSO webhook: invalid signature.');

            return response('', 401);
        }

        return $next($request);
    }

    /**
     * The SSO signs the exact raw JSON body with HMAC-SHA256, so verify
     * against the raw bytes rather than a re-encoded payload.
     */
    public static function matches(Request $request, string $secret): bool
    {
        $header = (string) $request->header('X-SSO-Signature');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $header);
    }
}
