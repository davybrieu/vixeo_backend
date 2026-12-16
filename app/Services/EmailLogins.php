<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\EmailChangeLink;
use App\Notifications\EmailLoginCode;
use App\Notifications\EmailLoginLink;
use App\Services\SocialLogin\SocialLogins;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

final class EmailLogins
{
    public const LINK_TTL = 900;

    public const CODE_TTL = 300;

    public const OTP_TTL = 600;

    /** Send a six-digit, one-time code. Unknown addresses are handled identically. */
    public function sendCode(string $email): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::otpKey($email), ['hash' => Hash::make($code)], self::OTP_TTL);
        Notification::route('mail', $email)->notify(new EmailLoginCode($code, self::OTP_TTL / 60));
    }

    /** Verify a code once; create an account only after the address has been proven. */
    public function verifyCode(string $email, string $code): ?array
    {
        return Cache::lock('email-login:otp-lock:'.hash('sha256', mb_strtolower($email)), 5)
            ->block(2, function () use ($email, $code): ?array {
                $key = self::otpKey($email);
                $entry = Cache::get($key);
                if (! is_array($entry) || ! is_string($entry['hash'] ?? null) || ! Hash::check($code, $entry['hash'])) {
                    return null;
                }

                Cache::forget($key);

                return $this->proven($email);
            });
    }

    /**
     * Send a one-time sign-in link (docs/compte.md). Only the device that asked can use it: it
     * keeps the PKCE secret whose S256 [$challenge] goes with the link. The link opens the app
     * (Android App Link, the web app: VIXEO_APP_URL/auth/email), or, with a loopback [$redirect]
     * (Windows), the API, which sends the browser to the app's little server on that device.
     */
    public function sendLink(string $email, string $challenge, ?string $redirect = null): void
    {
        $token = Str::random(64);
        Cache::put(self::linkKey($token), [
            'email' => mb_strtolower($email),
            'type' => 'login',
            'challenge' => $challenge,
            'redirect' => $redirect,
        ], self::LINK_TTL);

        $url = $redirect === null
            ? self::appLink($token)
            : route('v1.auth.email.open', ['token' => $token]);
        Notification::route('mail', $email)->notify(new EmailLoginLink($url, self::LINK_TTL / 60));
    }

    /** Where `GET auth/email/open` sends the browser: the app, with the token; null for a dead link. */
    public function open(string $token): ?string
    {
        $entry = Cache::get(self::linkKey($token));
        if (! is_array($entry) || ($entry['type'] ?? null) !== 'login') {
            return null;
        }
        $redirect = $entry['redirect'] ?? null;

        return is_string($redirect) && $redirect !== ''
            ? $redirect.'?'.http_build_query(['token' => $token], '', '&', PHP_QUERY_RFC3986)
            : self::appLink($token);
    }

    /**
     * Sign in with the link's [$token] and the device's PKCE [$verifier]: same answer as
     * [verifyCode], 'device' when the link was opened on another device (it stays usable on the
     * right one), null when it is dead.
     *
     * @return array<string, mixed>|'device'|null
     */
    public function verifyLink(string $token, string $verifier): array|string|null
    {
        return Cache::lock('email-login:link-lock:'.hash('sha256', $token), 5)
            ->block(2, function () use ($token, $verifier): array|string|null {
                $key = self::linkKey($token);
                $entry = Cache::get($key);
                if (! is_array($entry) || ($entry['type'] ?? null) !== 'login' || ! is_string($entry['email'] ?? null)) {
                    return null;
                }
                if (! hash_equals((string) ($entry['challenge'] ?? ''), SocialLogins::challenge($verifier))) {
                    return 'device';
                }

                Cache::forget($key);

                return $this->proven($entry['email']);
            });
    }

    /** The address is proven: its account, or a ticket to create it (no account before that). */
    private function proven(string $email): array
    {
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();
        if ($user === null) {
            $ticket = Str::random(64);
            Cache::put(self::registrationKey($ticket), [
                'email' => mb_strtolower($email),
                'email_verified' => true,
            ], self::OTP_TTL);

            return ['registration_ticket' => $ticket, 'created' => true];
        }

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return ['user' => $user, 'created' => false];
    }

    private static function appLink(string $token): string
    {
        return config('vixeo.app_url').'/auth/email?'.http_build_query(['token' => $token], '', '&', PHP_QUERY_RFC3986);
    }

    /** Consume a short-lived ticket issued only after successful e-mail verification. */
    public function consumeRegistrationTicket(string $ticket): ?array
    {
        $entry = Cache::pull(self::registrationKey($ticket));

        return is_array($entry) ? $entry : null;
    }

    public function sendEmailChange(User $user, string $email, string $redirect, string $challenge): void
    {
        $token = Str::random(64);
        Cache::put(self::linkKey($token), [
            'user' => $user->id,
            'email' => $email,
            'type' => 'email_change',
            'redirect' => $redirect,
            'challenge' => $challenge,
        ], self::LINK_TTL);

        $url = route('v1.auth.email.consume', ['token' => $token]);
        $recipient = clone $user;
        $recipient->email = $email;
        $recipient->notify(new EmailChangeLink($url, self::LINK_TTL / 60, $user->name));
    }

    /** Consume the emailed link once and return the app redirect with a short-lived PKCE code. */
    public function consume(string $token): ?string
    {
        $entry = Cache::get(self::linkKey($token));
        if (! is_array($entry) || ($entry['type'] ?? null) !== 'email_change') {
            return null;
        }
        Cache::forget(self::linkKey($token));

        $user = User::query()->find($entry['user'] ?? null);
        if ($user === null) {
            return null;
        }

        if (($entry['type'] ?? null) === 'email_change') {
            $email = (string) ($entry['email'] ?? '');
            $taken = User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->where('id', '!=', $user->id)->exists();
            if ($email === '' || $taken) {
                return null;
            }

            $user->forceFill(['email' => $email, 'email_verified_at' => now()])->save();
        }

        $code = Str::random(48);
        Cache::put(self::codeKey($code), [
            'user' => $user->id,
            'challenge' => (string) ($entry['challenge'] ?? ''),
        ], self::CODE_TTL);

        return (string) $entry['redirect'].'?'.http_build_query(['code' => $code], '', '&', PHP_QUERY_RFC3986);
    }

    public function redeem(string $code, string $verifier): ?User
    {
        $entry = Cache::pull(self::codeKey($code));
        if (! is_array($entry)
            || ! hash_equals((string) ($entry['challenge'] ?? ''), SocialLogins::challenge($verifier))) {
            return null;
        }

        $user = User::query()->find($entry['user'] ?? null);
        if ($user !== null && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    private static function registrationKey(string $ticket): string
    {
        return 'email-login:registration:'.hash('sha256', $ticket);
    }

    private static function linkKey(string $token): string
    {
        return 'email-login:link:'.hash('sha256', $token);
    }

    private static function otpKey(string $email): string
    {
        return 'email-login:otp:'.hash('sha256', mb_strtolower($email));
    }

    private static function codeKey(string $code): string
    {
        return 'email-login:code:'.hash('sha256', $code);
    }
}
