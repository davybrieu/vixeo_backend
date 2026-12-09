<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\PersonCreditsType;
use App\Enums\SearchSort;
use App\Http\Requests\Api\V1\Concerns\FiltersTitles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PersonCreditsRequest extends FormRequest
{
    use FiltersTitles;

    public function rules(): array
    {
        return $this->titleFilterRules() + [
            /** Without: by number of votes (the best known first). Filtered and sorted like the search page (09/12/2026). */
            'sort' => ['sometimes', Rule::enum(SearchSort::class)->except([SearchSort::Relevance])],
            /** Media type: movie or tv. */
            'type' => ['sometimes', Rule::enum(PersonCreditsType::class)],
            /** Page number: 20 titles a page. */
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ];
    }

    public function page(): int
    {
        return (int) $this->validated('page', 1);
    }

    /** The order asked; null: the best known first. */
    public function sort(): ?SearchSort
    {
        return $this->enum('sort', SearchSort::class);
    }

    public function mediaType(): PersonCreditsType
    {
        return $this->enum('type', PersonCreditsType::class) ?? PersonCreditsType::Movie;
    }
}
