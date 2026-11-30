<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A new Vixeo account and its profile (the same row), once its address is proven and its profile
 * filled in: `POST /auth/register/profile`, after a code sent by e-mail or the first « Continuer
 * avec Google / Apple » (SocialLogin\SocialLogins).
 */
final class Accounts
{
    public function __construct(
        private readonly AvatarCatalog $avatars,
        private readonly CoverCatalog $covers,
    ) {}

    /**
     * Creates the account and its profile, with an avatar and a cover of the catalogs at random
     * unless [$profileData] chooses them. The registration is complete; the first launch (rate
     * known titles, accounts to follow) is still to do.
     */
    public function create(string $name, string $email, ?string $username = null, bool $emailVerified = false, array $profileData = []): User
    {
        return DB::transaction(function () use ($name, $email, $username, $emailVerified, $profileData) {
            $user = new User(['name' => $name, 'email' => $email]);
            $user->forceFill([
                'email_verified_at' => $emailVerified ? now() : null,
            ])->save();

            $user->forceFill(array_merge([
                'name' => $user->name,
                'username' => $username ?? self::uniqueUsername($user->name),
                'avatar' => $this->avatars->randomId(),
                'cover' => $this->covers->randomId(),
            ], $profileData, [
                'registration_completed_at' => now(),
                'onboarded_at' => null,
            ]))->save();

            return $user;
        });
    }

    /** A free username made from [$name]: « Léa Martin » → `lea_martin_x7k2qd`. */
    public static function uniqueUsername(string $name): string
    {
        $base = Str::limit(Str::lower(Str::slug($name, '_')) ?: 'membre', 22, '');
        do {
            $username = $base.'_'.Str::lower(Str::random(6));
        } while (Profile::query()->where('username', $username)->exists());

        return $username;
    }
}
