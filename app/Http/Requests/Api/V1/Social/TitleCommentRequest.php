<?php

namespace App\Http\Requests\Api\V1\Social;

use App\Models\TitleComment;
use Illuminate\Foundation\Http\FormRequest;

class TitleCommentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The comment (spaces around it removed), 500 characters at most. */
            'body' => ['required', 'string', 'max:'.TitleComment::MAX_BODY],
            /** It reveals the story: hidden behind « Afficher » for the others. */
            'contains_spoilers' => ['sometimes', 'boolean'],
            /** The comment it answers (on the same title); left out: a comment on the title. */
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim($this->input('body'))]);
        }
    }

    public function body(): string
    {
        return (string) $this->validated('body');
    }

    public function parentId(): ?int
    {
        $id = $this->validated('parent_id');

        return $id === null ? null : (int) $id;
    }
}
