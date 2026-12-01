<?php

namespace App\Services\Social;

use App\Models\Profile;
use Illuminate\Support\Facades\DB;

/**
 * « Retrouver mes amis » (docs/social.md): the accounts whose address or verified number is in
 * the contacts of the phone. The app sends only SHA-256 hashes of them (lower-case address,
 * number in E.164), nothing is kept. Only accounts that let their friends find them
 * (`discoverable_by_contacts`), with a username, neither suspended nor blocked either way.
 */
class ContactMatches
{
    /** Hashes in one request; a big address book is sent in several. */
    public const MAX_HASHES = 1000;

    /** Accounts in one answer. */
    public const MAX_RESULTS = 200;

    public function __construct(private Audience $audience) {}

    /**
     * Matching accounts, by name, with where [viewer] stands with each (`follow_status`).
     *
     * @param  list<string>  $hashes
     * @return list<array<string, mixed>>
     */
    public function find(Profile $viewer, array $hashes): array
    {
        $hashes = array_values(array_unique(array_map(strtolower(...), $hashes)));
        if ($hashes === []) {
            return [];
        }

        $profiles = Profile::query()
            ->whereNotNull('username')
            ->whereNull('suspended_at')
            ->where('discoverable_by_contacts', true)
            ->whereKeyNot($viewer->id)
            ->whereNotIn('id', $this->audience->blocked($viewer))
            ->where(fn ($query) => $query->whereIn('email_hash', $hashes)
                ->orWhere(fn ($query) => $query->whereNotNull('phone_verified_at')->whereIn('phone_hash', $hashes)))
            ->orderBy('name')
            ->limit(self::MAX_RESULTS)
            ->get();
        if ($profiles->isEmpty()) {
            return [];
        }

        $follows = DB::table('profile_follows')->where('follower_profile_id', $viewer->id)
            ->whereIn('followed_profile_id', $profiles->modelKeys())
            ->get(['followed_profile_id', 'accepted_at'])
            ->keyBy(fn (object $row) => (int) $row->followed_profile_id);

        return $profiles->map(function (Profile $profile) use ($follows) {
            $row = $follows->get((int) $profile->id);

            return [
                ...SocialCards::identity($profile),
                /** `none`, `requested` (a private account has not accepted yet) or `following`. */
                'follow_status' => $row === null ? Follows::NONE : ($row->accepted_at === null ? Follows::REQUESTED : Follows::FOLLOWING),
            ];
        })->values()->all();
    }
}
