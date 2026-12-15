<?php

namespace App\Http\Requests\Api\V1\Social;

use App\Services\Social\ListBanners;
use Illuminate\Foundation\Http\FormRequest;

/** A list's banner imported from the device, as a multipart field `banner`. */
class ListBannerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** JPEG, PNG or WebP, 480 × 240 to 4,096 pixels a side, 8 MB at most. Its central 1.8:1 part is kept. */
            'banner' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:'.ListBanners::MAX_KILOBYTES,
                sprintf(
                    'dimensions:min_width=%d,min_height=%d,max_width=%d,max_height=%d',
                    ListBanners::MIN_WIDTH, ListBanners::MIN_HEIGHT, ListBanners::MAX_SIDE, ListBanners::MAX_SIDE,
                ),
            ],
        ];
    }
}
