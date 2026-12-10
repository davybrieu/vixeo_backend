<?php

namespace App\Http\Requests\Api\V1;

/**
 * « Films vus par tes amis » / « Séries vues par tes amis » and their « Voir tout », filtered and
 * sorted like the other « Voir tout » (developer's request, 10/12/2026).
 */
class FriendsWatchedRequest extends FilteredPageRequest
{
    public function rules(): array
    {
        return [
            /** `movie` or `tv`. */
            'type' => ['required', 'string', 'in:movie,tv'],
            ...parent::rules(),
            'page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }
}
