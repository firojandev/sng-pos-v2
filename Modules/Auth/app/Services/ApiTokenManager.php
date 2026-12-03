<?php

namespace Modules\Auth\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use JsonException;

/**
 * Issues and checks the bearer tokens the mobile app signs in with, without
 * a token table: a token is the encrypted (and so tamper-proof) user id,
 * expiry and a fingerprint of the user's password and PIN. Changing either
 * secret signs every device out; signing out one device puts its token id
 * on a revocation list in the cache until the token would have expired.
 */
class ApiTokenManager
{
    private const REVOKED_KEY_PREFIX = 'api-token-revoked:';

    public function __construct(private Encrypter $encrypter) {}

    /**
     * @return array{token: string, expires_at: CarbonImmutable}
     */
    public function issue(User $user, ?string $deviceName = null): array
    {
        $expiresAt = CarbonImmutable::now()->addDays($this->ttlDays());

        $payload = [
            'uid' => $user->getKey(),
            'jti' => (string) Str::uuid(),
            'exp' => $expiresAt->getTimestamp(),
            'fp' => $this->fingerprint($user),
            'dev' => $deviceName,
        ];

        return [
            'token' => $this->encrypter->encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * The user a valid, unexpired and unrevoked token belongs to.
     */
    public function userFromToken(?string $token): ?User
    {
        $payload = $this->decode($token);

        if ($payload === null) {
            return null;
        }

        $user = User::find($payload['uid']);

        if (! $user || ! hash_equals($this->fingerprint($user), (string) $payload['fp'])) {
            return null;
        }

        return $user;
    }

    /**
     * Sign one device out: the token stops working before it expires.
     */
    public function revoke(?string $token): void
    {
        $payload = $this->decode($token);

        if ($payload === null) {
            return;
        }

        Cache::put(self::REVOKED_KEY_PREFIX.$payload['jti'], true, CarbonImmutable::createFromTimestamp($payload['exp']));
    }

    /**
     * @return array{uid: int, jti: string, exp: int, fp: string}|null
     */
    private function decode(?string $token): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }

        try {
            $payload = json_decode($this->encrypter->decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($payload) || ! isset($payload['uid'], $payload['jti'], $payload['exp'], $payload['fp'])) {
            return null;
        }

        if ((int) $payload['exp'] <= CarbonImmutable::now()->getTimestamp()) {
            return null;
        }

        if (Cache::has(self::REVOKED_KEY_PREFIX.$payload['jti'])) {
            return null;
        }

        return $payload;
    }

    /**
     * Changes whenever the user's password or PIN changes.
     */
    private function fingerprint(User $user): string
    {
        $secrets = $user->getKey().'|'.$user->getAuthPassword().'|'.($user->getAttributes()['pin'] ?? '');

        return substr(hash_hmac('sha256', $secrets, (string) config('app.key')), 0, 32);
    }

    private function ttlDays(): int
    {
        return max(1, (int) config('auth.guards.api.ttl_days', 30));
    }
}
