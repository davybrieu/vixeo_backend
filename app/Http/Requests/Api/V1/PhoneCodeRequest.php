<?php

namespace App\Http\Requests\Api\V1;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PhoneCodeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The number: national (`06 12 34 56 78`, with `country`) or international (`+33 6…`). */
            'phone' => ['required', 'string', 'max:32'],
            /** Country of a national number (ISO 3166-1, `FR`): one of GET /me/phone `countries`. */
            'country' => ['nullable', 'string', Rule::in(array_keys(PhoneNumber::COUNTRIES))],
        ];
    }
}
