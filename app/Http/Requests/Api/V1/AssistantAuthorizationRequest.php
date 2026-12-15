<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class AssistantAuthorizationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The `request` of the app's address (VIXEO_APP_URL/assistants/authorize?request=…). */
            'request' => ['required', 'string', 'max:100'],
        ];
    }
}
