<?php

namespace App\Services\Concerns;

use GdImage;
use Illuminate\Validation\ValidationException;

/**
 * Reading an image sent by a member and writing it again (WebP, else JPEG): nothing of the
 * original file is kept, neither its metadata (location, camera) nor what could hide in it.
 * Profile photos and covers (`ProfileImages`), photos of comments (`CommentPhotos`).
 */
trait EncodesImages
{
    /** The image at [path], upright. */
    protected function read(string $path, string $field): GdImage
    {
        $info = @getimagesize($path);
        $image = $info === false ? false : @imagecreatefromstring((string) file_get_contents($path));
        if (! $image instanceof GdImage) {
            throw ValidationException::withMessages([$field => __('This image cannot be read.')]);
        }

        return $info[2] === IMAGETYPE_JPEG ? $this->upright($image, $path) : $image;
    }

    /** A photo taken sideways (EXIF orientation of a JPEG) turned upright. */
    protected function upright(GdImage $image, string $path): GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        // Angles counterclockwise (GD), then a mirror for the mirrored orientations.
        [$angle, $mirror] = match ($orientation) {
            2 => [0, true],
            3 => [180, false],
            4 => [180, true],
            5 => [270, true],
            6 => [270, false],
            7 => [90, true],
            8 => [90, false],
            default => [0, false],
        };
        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);
            if ($rotated instanceof GdImage) {
                $image = $rotated;
            }
        }
        if ($mirror) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /** @return array{string, string} The bytes and the extension. */
    protected function encode(GdImage $image): array
    {
        ob_start();
        $webp = function_exists('imagewebp') && imagewebp($image, null, 86);
        if (! $webp) {
            ob_clean();
            imagejpeg($image, null, 88);
        }

        return [(string) ob_get_clean(), $webp ? 'webp' : 'jpg'];
    }
}
