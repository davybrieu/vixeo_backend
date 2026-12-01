<?php

namespace App\Http\Requests\Api\V1\Social;

use App\Services\Social\ContactMatches;
use Illuminate\Foundation\Http\FormRequest;

class ContactMatchRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /**
             * SHA-256 (hexadecimal) of the contacts' addresses (trimmed, lower case) and numbers
             * (E.164, `+33612345678`); 1,000 at most per request.
             *
             * @var list<string>
             */
            'hashes' => ['required', 'array', 'max:'.ContactMatches::MAX_HASHES],
            'hashes.*' => ['string', 'regex:/^[a-fA-F0-9]{64}$/'],
        ];
    }
}
