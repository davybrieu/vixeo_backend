<?php

namespace App\Services;

use App\Models\User;
use App\Services\Sms\Sms;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * The account's phone number, verified by a six-digit code sent by SMS (« Retrouver mes amis »,
 * docs/social.md): people who have it in their contacts can find the account when it lets them
 * (`discoverable_by_contacts`). One account per number. Codes: 10 minutes, hashed, 5 wrong tries;
 * at most 5 a hour per account, 5 a day per number and `services.sms.daily_limit` a day in all.
 */
final class PhoneVerifications
{
    public const CODE_TTL = 600;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private Sms $sms) {}

    /**
     * Sends a code to [input] (a number of [country], or international).
     *
     * @return array{phone: string, display: string, expires_in: int}
     *
     * @throws ValidationException a number that isn't one, of a country not served, or taken
     */
    public function send(User $user, string $input, ?string $country): array
    {
        abort_unless(Sms::available(), 503, __('Phone verification by SMS is not available yet.'));
        $phone = PhoneNumber::normalize($input, $country);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => __('This phone number is not valid.')]);
        }
        if (! PhoneNumber::allowed($phone)) {
            throw ValidationException::withMessages(['phone' => __('Text messages are not sent to this number yet.')]);
        }
        if ($this->takenByAnother($user, $phone)) {
            throw ValidationException::withMessages(['phone' => __('This phone number is already used by another account.')]);
        }

        $account = 'phone-code:account:'.$user->id;
        $number = 'phone-code:number:'.PhoneNumber::hash($phone);
        $day = 'sms-sent:'.now()->toDateString();
        $limit = max(0, (int) config('services.sms.daily_limit', 100));
        abort_if(RateLimiter::tooManyAttempts($account, 5) || RateLimiter::tooManyAttempts($number, 5)
            || (int) Cache::get($day, 0) >= $limit, 429, __('Too many codes were sent. Try again later.'));

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $sent = $this->sms->send($phone, __('Your Vixeo code: :code. It expires in :minutes minutes.', [
            'code' => $code,
            'minutes' => self::CODE_TTL / 60,
        ]));
        abort_unless($sent, 503, __('The text message could not be sent. Try again in a moment.'));

        RateLimiter::hit($account, 3600);
        RateLimiter::hit($number, 86400);
        Cache::add($day, 0, 86400 * 2);
        Cache::increment($day);
        Cache::put(self::key($user), ['phone' => $phone, 'hash' => Hash::make($code), 'attempts' => 0], self::CODE_TTL);

        return ['phone' => $phone, 'display' => PhoneNumber::display($phone), 'expires_in' => self::CODE_TTL];
    }

    /**
     * Checks the code sent last; right, the number becomes the account's.
     *
     * @throws ValidationException a wrong or expired code
     */
    public function verify(User $user, string $code): User
    {
        return Cache::lock('phone-code:lock:'.$user->id, 5)->block(2, function () use ($user, $code): User {
            $key = self::key($user);
            $entry = Cache::get($key);
            if (! is_array($entry) || ! is_string($entry['phone'] ?? null) || ! is_string($entry['hash'] ?? null)) {
                throw ValidationException::withMessages(['code' => __('This code has expired. Ask for a new one.')]);
            }
            if (! Hash::check($code, $entry['hash'])) {
                $attempts = (int) ($entry['attempts'] ?? 0) + 1;
                if ($attempts >= self::MAX_ATTEMPTS) {
                    Cache::forget($key);
                    throw ValidationException::withMessages(['code' => __('Too many wrong codes. Ask for a new one.')]);
                }
                Cache::put($key, [...$entry, 'attempts' => $attempts], self::CODE_TTL);
                throw ValidationException::withMessages(['code' => __('This code is not right.')]);
            }

            Cache::forget($key);
            $phone = $entry['phone'];
            if ($this->takenByAnother($user, $phone)) {
                throw ValidationException::withMessages(['phone' => __('This phone number is already used by another account.')]);
            }
            $user->forceFill([
                'phone' => $phone,
                'phone_hash' => PhoneNumber::hash($phone),
                'phone_verified_at' => now(),
            ])->save();

            return $user;
        });
    }

    /** « Retirer le numéro ». */
    public function remove(User $user): void
    {
        Cache::forget(self::key($user));
        $user->forceFill(['phone' => null, 'phone_hash' => null, 'phone_verified_at' => null])->save();
    }

    private function takenByAnother(User $user, string $phone): bool
    {
        return User::query()->where('phone_hash', PhoneNumber::hash($phone))->whereKeyNot($user->id)->exists();
    }

    private static function key(User $user): string
    {
        return 'phone-code:pending:'.$user->id;
    }
}
