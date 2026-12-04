<?php

namespace App\Support;

use App\Models\Setting;
use Laravel\Socialite\Contracts\User as GoogleUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Google sign-in with the client ID, secret and domain saved in setup.
 */
class GoogleSignIn
{
    public static function configured(): bool
    {
        return Setting::get('google.client_id') !== null;
    }

    public static function domain(): ?string
    {
        return Setting::get('google.domain');
    }

    /** Other domains admins allow to sign in (lowercase, no @). */
    public static function allowedDomains(): array
    {
        return static::list('google.allowed_domains');
    }

    /** Individual outside addresses admins allow to sign in (lowercase). */
    public static function allowedEmails(): array
    {
        return static::list('google.allowed_emails');
    }

    /** Whether this address is on the school domain or on the allow list. */
    public static function allows(string $email): bool
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $host = substr($email, $at + 1);
        $domain = static::domain();

        return ($domain && $host === strtolower($domain))
            || in_array($host, static::allowedDomains(), true)
            || in_array($email, static::allowedEmails(), true);
    }

    public static function saveAllowed(array $domains, array $emails): void
    {
        Setting::put('google.allowed_domains', json_encode(array_values(array_unique($domains))));
        Setting::put('google.allowed_emails', json_encode(array_values(array_unique($emails))));
    }

    private static function list(string $key): array
    {
        $list = json_decode(Setting::get($key) ?? '[]', true);

        return is_array($list) ? $list : [];
    }

    public static function callbackUrl(): string
    {
        return (Setup::address() ?? rtrim(config('app.url'), '/')).'/auth/google/callback';
    }

    public function redirect(): RedirectResponse
    {
        return $this->provider()->redirect();
    }

    public function user(): GoogleUser
    {
        return $this->provider()->user();
    }

    private function provider(): GoogleProvider
    {
        return Socialite::buildProvider(GoogleProvider::class, [
            'client_id' => Setting::get('google.client_id'),
            'client_secret' => Setting::getSecret('google.client_secret'),
            'redirect' => static::callbackUrl(),
        ])->with(array_filter([
            // "hd" limits Google's account picker to one domain, so leave it off once outsiders are allowed.
            'hd' => static::allowedDomains() || static::allowedEmails() ? null : static::domain(),
            'prompt' => 'select_account',
        ]));
    }
}
