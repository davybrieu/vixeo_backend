<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class PhoneVerifyRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The six digits received by SMS. */
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ];
    }
}
