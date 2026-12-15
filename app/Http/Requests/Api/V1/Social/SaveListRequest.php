<?php

namespace App\Http\Requests\Api\V1\Social;

use App\Models\ProfileList;
use Illuminate\Foundation\Http\FormRequest;

class SaveListRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:'.ProfileList::MAX_TITLE],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.ProfileList::MAX_DESCRIPTION],
            /**
             * The titles, in order (`movie:550`, `tv:1399`), 100 at most. Left out when changing a
             * list: kept.
             *
             * @var list<string>
             */
            'items' => ['sometimes', 'array', 'max:'.ProfileList::MAX_ITEMS],
            'items.*' => ['string', 'regex:/^(movie|tv):\d{1,9}$/'],
            /** The titles it takes: both (`all`, by default), TV shows or movies. */
            'title_type' => ['sometimes', 'string', 'in:all,tv,movie'],
            /** « Autoriser les ajouts de tous »: any member who sees the list adds titles. */
            'open_to_all' => ['sometimes', 'boolean'],
            /** The banner: a title (`movie:550`), whose backdrop is shown; null: automatic. Left out: kept. */
            'banner' => ['sometimes', 'nullable', 'string', 'regex:/^(movie|tv):\d{1,9}$/'],
            /**
             * With `banner`: which of the title's images (a `file_path` of
             * `GET /catalog/{type}/{id}/images`, `/abc.jpg`); left out: its usual backdrop.
             */
            'banner_image' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^\/[A-Za-z0-9_-]+\.(jpg|jpeg|png)$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['title', 'description'] as $field) {
            if (is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $value === '' && $field === 'description' ? null : $value]);
            }
        }
    }

    /** @return array{title_type?: string, open_to_all?: bool, banner?: string|null, banner_image?: string|null} */
    public function options(): array
    {
        $validated = $this->validated();
        $options = [];
        if (isset($validated['title_type'])) {
            $options['title_type'] = (string) $validated['title_type'];
        }
        if (array_key_exists('open_to_all', $validated)) {
            $options['open_to_all'] = (bool) $validated['open_to_all'];
        }
        if (array_key_exists('banner', $validated)) {
            $options['banner'] = $validated['banner'] === null ? null : (string) $validated['banner'];
            $options['banner_image'] = isset($validated['banner_image']) ? (string) $validated['banner_image'] : null;
        }

        return $options;
    }

    /** @return list<string>|null */
    public function items(): ?array
    {
        $items = $this->validated('items');

        return is_array($items) ? array_values(array_map('strval', $items)) : null;
    }
}
