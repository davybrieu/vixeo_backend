<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\SearchSort;
use App\Http\Requests\Api\V1\Concerns\FiltersTitles;
use Illuminate\Validation\Rule;

/**
 * A page of a « Voir tout » list (a home row, recommendations), filtered and sorted like the
 * search page (developer's request, 09/12/2026).
 */
class FilteredPageRequest extends CatalogPageRequest
{
    use FiltersTitles;

    public function rules(): array
    {
        return parent::rules() + $this->titleFilterRules() + [
            /** Without: the list's own order. */
            'sort' => ['sometimes', Rule::enum(SearchSort::class)->except([SearchSort::Relevance])],
        ];
    }

    /** The order asked; null: the list's own. */
    public function sort(): ?SearchSort
    {
        return $this->enum('sort', SearchSort::class);
    }

    /** A filter or an order: the API filters and sorts the titles itself. */
    public function filtered(): bool
    {
        return ! $this->titleFilters()->isEmpty() || $this->sort() !== null;
    }
}
