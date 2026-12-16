<?php

namespace Avarewase\SsoClient\Auth;

use Avarewase\SsoClient\Contracts\ProvisionsAvarewaseUsers;
use Avarewase\SsoClient\DataObjects\AvarewaseUserInfo;
use Avarewase\SsoClient\Exceptions\AvarewaseSsoException;
use Illuminate\Contracts\Auth\Authenticatable;
use Spatie\MediaLibrary\HasMedia;
use Throwable;

/**
 * Finds a local user by `avarewase_sub`, falling back to `email`
 * (and backfilling avarewase_sub), or creates one. Expects the user
 * model to have nullable `avarewase_sub`, `avarewase_avatar`, and
 * `avarewase_membership_code` columns — see the publishable migration stubs.
 *
 * If the user model implements Spatie's `HasMedia` (spatie/laravel-medialibrary
 * is optional and not a package dependency), the picture is additionally
 * downloaded into the model's `avatar` media collection instead of only
 * storing the remote URL in `avarewase_avatar`.
 */
class DefaultAvarewaseUserProvisioner implements ProvisionsAvarewaseUsers
{
    public function __construct(protected string $userModel)
    {
    }

    public function resolve(AvarewaseUserInfo $userInfo): Authenticatable
    {
        /** @var \Illuminate\Database\Eloquent\Model $model */
        $model = new $this->userModel;

        $user = $model->newQuery()->where('avarewase_sub', $userInfo->sub)->first();

        // Linking an existing local account by email is only safe when the SSO
        // vouches for that address (otherwise anyone able to register an
        // unverified email there could take over the matching local account),
        // and only for an account not already bound to a different SSO
        // identity — never silently re-point it at another `sub`.
        if (! $user && $userInfo->email && $userInfo->emailVerified) {
            $user = $model->newQuery()->where('email', $userInfo->email)->first();

            if ($user && filled($user->avarewase_sub) && $user->avarewase_sub !== $userInfo->sub) {
                throw new AvarewaseSsoException('A local account with this email is already linked to a different Avarewase identity.');
            }
        }

        // Only redownload when the picture actually changed, so a returning
        // user doesn't refetch the same avatar on every login.
        $pictureChanged = $userInfo->picture
            && (! $user || $user->avarewase_avatar !== $userInfo->picture);

        $attributes = array_filter([
            'name' => $userInfo->name,
            'email' => $userInfo->email,
            'avarewase_sub' => $userInfo->sub,
            'avarewase_avatar' => $userInfo->picture,
            'date_of_birth' => $userInfo->dateOfBirth,
            'avarewase_membership_code' => $userInfo->membershipCode,
            'email_verified_at' => $userInfo->emailVerified ? now() : null,
        ], fn ($value) => ! is_null($value));

        // Don't move a user onto an address another local account already
        // owns: it would collide on a unique email column and lock this user
        // out of logging in. They keep their current address instead.
        if ($user && isset($attributes['email']) && $attributes['email'] !== $user->email
            && $model->newQuery()->where('email', $attributes['email'])->whereKeyNot($user->getKey())->exists()) {
            unset($attributes['email']);
        }

        if ($user) {
            $user->forceFill($attributes)->save();
        } else {
            $user = $model->newQuery()->forceCreate($attributes);
        }

        if ($pictureChanged && $user instanceof HasMedia) {
            $this->syncAvatarMedia($user, $userInfo->picture);
        }

        return $user;
    }

    /**
     * The picture URL comes from the SSO payload, so it is untrusted input to
     * a server-side fetch: only https URLs whose host resolves exclusively to
     * public addresses are downloaded (no loopback, private, link-local or
     * cloud-metadata targets). Note the media library resolves the host again
     * when it downloads, so this narrows rather than fully eliminates DNS
     * rebinding; keep egress filtering at the network layer too.
     */
    protected function isSafePictureUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = trim($parts['host'] ?? '', '[]');

        if ($host === '') {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublicIp($host);
        }

        $ips = array_merge(
            gethostbynamel($host) ?: [],
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );

        if ($ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    private function isPublicIp(string $ip): bool
    {
        // IPv4-mapped IPv6 (::ffff:127.0.0.1) must be judged as its IPv4 part.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function syncAvatarMedia(HasMedia $user, string $pictureUrl): void
    {
        if (! $this->isSafePictureUrl($pictureUrl)) {
            return;
        }

        try {
            $user->addMediaFromUrl($pictureUrl)->toMediaCollection('avatar');
        } catch (Throwable) {
            // Network hiccups or an unreachable/invalid picture URL shouldn't
            // block login — the URL is still saved on avarewase_avatar above.
        }
    }
}
