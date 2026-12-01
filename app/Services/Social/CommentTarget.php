<?php

namespace App\Services\Social;

use App\Enums\MediaType;
use App\Enums\RatedType;
use App\Models\TitleComment;
use App\Models\TmdbRating;
use Illuminate\Database\Eloquent\Builder;

/**
 * What comments are about (docs/social.md): a movie or a TV show, or a review of one (its comments
 * keep the reviewed title with them).
 */
final readonly class CommentTarget
{
    private function __construct(public MediaType $type, public int $id, public ?TmdbRating $review) {}

    public static function title(MediaType $type, int $id): self
    {
        return new self($type, $id, null);
    }

    /** The comments of [review] (the show of an episode's review). */
    public static function review(TmdbRating $review): self
    {
        return new self($review->type === RatedType::Movie ? MediaType::Movie : MediaType::Tv, (int) $review->tmdb_id, $review);
    }

    /**
     * [query] narrowed to the comments of the target.
     *
     * @param  Builder<TitleComment>  $query
     * @return Builder<TitleComment>
     */
    public function constrain(Builder $query): Builder
    {
        return $this->review !== null
            ? $query->where('tmdb_rating_id', $this->review->id)
            : $query->where('media_type', $this->type->value)->where('tmdb_id', $this->id)->whereNull('tmdb_rating_id');
    }

    /** [comment] is one of the target's. */
    public function contains(TitleComment $comment): bool
    {
        return $this->review !== null
            ? (int) $comment->tmdb_rating_id === (int) $this->review->id
            : $comment->tmdb_rating_id === null && $comment->media_type === $this->type->value && (int) $comment->tmdb_id === $this->id;
    }
}
