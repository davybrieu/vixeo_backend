<?php

namespace App\Http\Resources\V1;

use App\Enums\MessagesFrom;
use App\Models\Profile;
use App\Support\SocialLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Profile */
class ProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'bio' => $this->bio,
            /** Private account: its lists and reviews are seen by its accepted followers only. */
            'is_private' => (bool) $this->is_private,
            /** Its page on vixeo.app may be indexed by search engines (never for a private account). */
            'show_in_search_engines' => (bool) ($this->show_in_search_engines ?? true),
            /** People who have its address or verified number in their contacts find it (« Retrouver mes amis »). */
            'discoverable_by_contacts' => (bool) ($this->discoverable_by_contacts ?? true),
            /**
             * Who may write to it (« Paramètres » → « Messages »): `everyone` (the default), `following`
             * (the accounts it follows) or `nobody`; conversations it already accepted go on.
             */
            'messages_from' => ($this->messages_from ?? MessagesFrom::Everyone)->value,
            /**
             * Accounts on social networks, in the order of the profile page.
             *
             * @var list<array{network: string, label: string, handle: string, url: string}>
             */
            'social_links' => SocialLinks::present($this->social_links),
            /** Avatar id (GET /avatars), null = initial letter. */
            'avatar' => $this->avatar,
            /** Its own photo (POST /profiles/{id}/photo), shown instead of the avatar; null = the avatar. */
            'photo_url' => $this->photoUrl(),
            /** Cover id (GET /covers): the banner of its page. */
            'cover' => $this->cover,
            /** Its own cover (POST /profiles/{id}/cover), shown instead of `cover`; null = `cover`. */
            'cover_url' => $this->coverUrl(),
            /** Preferred audio language, null = original version. */
            'audio_language' => $this->audio_language,
            /** Preferred subtitles, null = none. */
            'subtitle_language' => $this->subtitle_language,
            /** Hide episode artwork, titles and descriptions until selected. */
            'no_spoiler' => (bool) $this->no_spoiler,
            /** Segments the player skips by itself (TheIntroDB timestamps, see GET …/segments). */
            'skip_intro' => (bool) $this->skip_intro,
            'skip_recap' => (bool) $this->skip_recap,
            'skip_credits' => (bool) $this->skip_credits,
            'skip_preview' => (bool) $this->skip_preview,
            /** At the end of a movie or an episode, the player proposes to rate it. */
            'rate_after_watching' => (bool) $this->rate_after_watching,
            'position' => $this->position,
            /** The first launch (rate known titles, accounts to follow) was done or skipped. */
            'onboarded' => $this->onboarded_at !== null,
            /** The profile of a new account was filled in (name, username, avatar, cover). */
            'registration_completed' => $this->registration_completed_at !== null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
