<?php

namespace App\Http\Requests\Api\V1\Cinemas;

use Illuminate\Foundation\Http\FormRequest;

class CinemaPlacesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** A town, a postcode or an address (3 characters at least). */
            'q' => ['required', 'string', 'min:3', 'max:200'],
        ];
    }

    public function search(): string
    {
        return trim((string) $this->validated('q'));
    }
}
