<?php

namespace App\Http\Requests\Api\V1\Social;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A page of lists, sorted (« Mes listes », a member's lists; developer's request, 09/12/2026).
 */
class ListsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            /** `movie:550`: which lists have it (`contains`). */
            'item' => ['sometimes', 'nullable', 'string', 'max:30'],
            /** `recent` (most recently changed, default), `oldest` (created first), `title` (A to Z), `items` (most titles), `likes`, `comments`. */
            'sort' => ['sometimes', 'nullable', 'string', 'in:recent,oldest,title,items,likes,comments'],
        ];
    }

    public function sort(): string
    {
        return $this->filled('sort') ? (string) $this->validated('sort') : 'recent';
    }
}
