<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\TwoFactorAuthenticationProvider as FortifyTwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

final class ElevationService
{
    private const SESSION_KEY = 'security.elevation';

    private const DURATION_MINUTES = 30;

    public function __construct(
        private TwoFactorAuthenticationProvider $twoFactorAuthenticationProvider,
        private Google2FA $google2fa,
    ) {}

    public function hasElevationPermission(User $user): bool
    {
        return $user->is_active
            && ($user->permission_admin || $user->permission_setup);
    }

    public function canElevate(User $user): bool
    {
        return $this->hasElevationPermission($user)
            && $user->hasEnabledTwoFactorAuthentication()
            && is_string($user->two_factor_secret);
    }

    public function activate(User $user, string $code, Session $session): bool
    {
        $encryptedSecret = $user->two_factor_secret;

        if (! $this->canElevate($user) || ! is_string($encryptedSecret)) {
            return false;
        }

        $secret = decrypt($encryptedSecret);

        if (! is_string($secret) || ! $this->twoFactorAuthenticationProvider->verify($secret, $code)) {
            return false;
        }

        $session->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'session_id' => $session->getId(),
            'expires_at' => now()->addMinutes(self::DURATION_MINUTES)->timestamp,
        ]);

        return true;
    }

    public function isValidCodeIgnoringReuse(User $user, string $code): bool
    {
        $encryptedSecret = $user->two_factor_secret;

        if (! $this->canElevate($user) || ! is_string($encryptedSecret)) {
            return false;
        }

        $secret = decrypt($encryptedSecret);

        // This cache-free verification is only used to explain a rejected code.
        return is_string($secret)
            && (new FortifyTwoFactorAuthenticationProvider($this->google2fa))->verify($secret, $code);
    }

    public function activeUntil(User $user, Session $session): ?int
    {
        if (! $this->canElevate($user)) {
            $session->forget(self::SESSION_KEY);

            return null;
        }

        $elevation = $session->get(self::SESSION_KEY);

        if (
            ! is_array($elevation)
            || ($elevation['user_id'] ?? null) !== $user->id
            || ($elevation['session_id'] ?? null) !== $session->getId()
            || ! is_int($elevation['expires_at'] ?? null)
            || $elevation['expires_at'] <= now()->timestamp
        ) {
            $session->forget(self::SESSION_KEY);

            return null;
        }

        return $elevation['expires_at'];
    }

    public function deactivate(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }
}
