<?php

namespace App\Http\Requests\Api\V1\Social;

use App\Models\TitleComment;
use App\Services\ProfileImages;
use App\Services\Social\CommentPhotos;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A comment on a title or on a review, or a reply: JSON, or multipart with a photo.
 */
class TitleCommentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The comment (spaces around it removed), 500 characters at most; may be left out with a photo, a GIF or a rating. */
            'body' => ['nullable', 'string', 'max:'.TitleComment::MAX_BODY, 'required_without_all:photo,gif_id,rating'],
            /** It reveals the story: hidden behind « Afficher » for the others. */
            'contains_spoilers' => ['sometimes', 'boolean'],
            /** The comment it answers (of the same title or review); left out: a comment on the title or the review. */
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            /** A photo (multipart): JPEG, PNG or WebP, 32 to 4,096 pixels a side, 8 MB at most; kept 1,600 pixels on its longest side at most, without its metadata. */
            'photo' => [
                'sometimes',
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:'.ProfileImages::MAX_KILOBYTES,
                sprintf(
                    'dimensions:min_width=%d,min_height=%d,max_width=%d,max_height=%d',
                    CommentPhotos::MIN_SIDE, CommentPhotos::MIN_SIDE, ProfileImages::MAX_SIDE, ProfileImages::MAX_SIDE,
                ),
                'prohibits:gif_id',
            ],
            /**
             * Its author's rating of the title, 0.5 to 10 by half points (« Commentaires et avis »):
             * also saved as its review's rating (which marks the title watched). Not on a reply nor
             * on a comment of a review.
             */
            'rating' => ['sometimes', 'nullable', 'numeric', 'min:0.5', 'max:10', 'multiple_of:0.5', 'prohibits:parent_id'],
            /** Or a GIF: its id in the results of `GET /social/gifs`. */
            'gif_id' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,64}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'body.required_without_all' => __('Write a comment, or add a rating, a photo or a GIF.'),
            'photo.prohibits' => __('Add a photo or a GIF, not both.'),
            'rating.prohibits' => __('A reply cannot have a rating.'),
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
