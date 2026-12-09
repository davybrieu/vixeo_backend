<?php

namespace App\Http\Requests\Api\V1\Social;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A member's reviews, filtered and sorted (« Mes avis », developer's request, 09/12/2026).
 */
class MemberReviewsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            /** Movies or TV shows only. */
            'type' => ['sometimes', 'nullable', 'string', 'in:movie,tv'],
            /** A genre's name, among `meta.genres`. */
            'genre' => ['sometimes', 'nullable', 'string', 'max:60'],
            /** The review's rating, on 10 (0.5 to 10). */
            'min_rating' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10'],
            'max_rating' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10'],
            /** The title's year. */
            'year_from' => ['sometimes', 'nullable', 'integer', 'min:1800', 'max:2200'],
            'year_to' => ['sometimes', 'nullable', 'integer', 'min:1800', 'max:2200'],
            /** `recent` (default), `oldest`, `rating`, `rating_asc`, `year` (newest titles first), `year_asc`, `comments`, `likes`, `views`. */
            'sort' => ['sometimes', 'nullable', 'string', 'in:recent,oldest,rating,rating_asc,year,year_asc,comments,likes,views'],
        ];
    }

    /**
     * @return array{type: string|null, genre: string|null, min_rating: float|null, max_rating: float|null, year_from: int|null, year_to: int|null, sort: string}
     */
    public function filters(): array
    {
        $float = fn (string $key) => $this->filled($key) ? (float) $this->validated($key) : null;
        $int = fn (string $key) => $this->filled($key) ? (int) $this->validated($key) : null;

        return [
            'type' => $this->filled('type') ? (string) $this->validated('type') : null,
            'genre' => $this->filled('genre') ? trim((string) $this->validated('genre')) : null,
            'min_rating' => $float('min_rating'),
            'max_rating' => $float('max_rating'),
            'year_from' => $int('year_from'),
            'year_to' => $int('year_to'),
            'sort' => $this->filled('sort') ? (string) $this->validated('sort') : 'recent',
        ];
    }
}
