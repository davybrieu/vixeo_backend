<?php

namespace App\Http\Requests\Api\V1\Social;

use App\Models\TitleComment;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A comment edited by its author (JSON): its text, spoilers, rating and attachment.
 */
class TitleCommentUpdateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The comment (spaces around it removed), 500 characters at most; may be empty with an attachment or a rating. */
            'body' => ['present', 'nullable', 'string', 'max:'.TitleComment::MAX_BODY],
            /** It reveals the story. */
            'contains_spoilers' => ['sometimes', 'boolean'],
            /** Its author's rating of the title (0.5 to 10 by half points); null: a comment without a review. Not on a reply nor on a comment of a review. */
            'rating' => ['present', 'nullable', 'numeric', 'min:0.5', 'max:10', 'multiple_of:0.5'],
            /** Remove its photo or GIF. */
            'remove_attachment' => ['sometimes', 'boolean'],
            /** Or a GIF in its place: its id in the results of `GET /social/gifs`. */
            'gif_id' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,64}$/'],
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

    public function rating(): ?float
    {
        $rating = $this->validated('rating');

        return $rating === null ? null : (float) $rating;
    }

    public function gifId(): ?string
    {
        $id = $this->validated('gif_id');

        return is_string($id) && $id !== '' ? $id : null;
    }
}
