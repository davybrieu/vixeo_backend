<?php

namespace App\Services;

use App\Services\Concerns\EncodesImages;
use GdImage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * An image a profile chose for itself: its photo (`ProfilePhotos`) or its cover (`ProfileCovers`).
 *
 * The API keeps the central part of the image with the expected shape, re-encoded (WebP, else
 * JPEG): nothing of the original file is kept, neither its metadata (location, camera) nor what
 * could hide in it. Stored on the private disk under a random name, which changes with each image
 * (cached for a year by the apps), and served by the API (public, like the name of the profile).
 */
abstract class ProfileImages
{
    use EncodesImages;

    public const DISK = 'local';

    /** Largest side accepted, in pixels (larger: the decoded image would weigh too much). */
    public const MAX_SIDE = 4096;

    /** Largest file accepted, in kilobytes. */
    public const MAX_KILOBYTES = 8192;

    /** A stored image's name. */
    public const NAME_PATTERN = '[A-Za-z0-9]{40}\.(webp|jpg)';

    /** Folder of the images on the disk. */
    abstract protected function directory(): string;

    /** Column of the profile that holds the image's name. */
    abstract protected function column(): string;

    /** Field of the upload, named in the errors. */
    abstract protected function field(): string;

    /** @return array{int, int} Width and height of the stored image, at most. */
    abstract protected function size(): array;

    /** [file] becomes the image of [profile] (or of another model: a list's banner); the previous one is deleted. */
    public function store(Model $profile, UploadedFile $file): void
    {
        [$width, $height] = $this->size();
        [$bytes, $extension] = $this->encode($this->crop($this->read((string) $file->getRealPath(), $this->field()), $width, $height));
        $name = Str::random(40).'.'.$extension;
        Storage::disk(self::DISK)->put($this->directory().'/'.$name, $bytes);

        $previous = $profile->getAttribute($this->column());
        $profile->forceFill([$this->column() => $name])->save();
        $this->forget([$previous]);
    }

    /** The image is removed and deleted. */
    public function remove(Model $profile): void
    {
        $previous = $profile->getAttribute($this->column());
        if ($previous === null) {
            return;
        }
        $profile->forceFill([$this->column() => null])->save();
        $this->forget([$previous]);
    }

    /**
     * Deletes image files (a profile or an account deleted: the rows go by foreign key).
     *
     * @param  iterable<string|null>  $names
     */
    public function forget(iterable $names): void
    {
        $paths = [];
        foreach ($names as $name) {
            if (is_string($name) && preg_match('/^'.self::NAME_PATTERN.'$/', $name)) {
                $paths[] = $this->directory().'/'.$name;
            }
        }
        if ($paths !== []) {
            Storage::disk(self::DISK)->delete($paths);
        }
    }

    /** The image [name], cached for a year (its name changes with it). */
    public function response(string $name): Response
    {
        $path = $this->directory().'/'.$name;
        $disk = Storage::disk(self::DISK);
        abort_unless(preg_match('/^'.self::NAME_PATTERN.'$/', $name) && $disk->exists($path), 404);

        return response((string) $disk->get($path), 200, [
            'Content-Type' => str_ends_with($name, '.webp') ? 'image/webp' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The central part of [image] with the shape [width]:[height], [width] × [height] pixels at most. */
    private function crop(GdImage $image, int $width, int $height): GdImage
    {
        $sourceWidth = imagesx($image);
        $sourceHeight = imagesy($image);
        // The largest part with the expected shape.
        if ($sourceWidth * $height > $sourceHeight * $width) {
            $cropHeight = $sourceHeight;
            $cropWidth = max(1, intdiv($sourceHeight * $width, $height));
        } else {
            $cropWidth = $sourceWidth;
            $cropHeight = max(1, intdiv($sourceWidth * $height, $width));
        }
        // Never enlarged.
        $scale = min(1, $width / $cropWidth);
        $outWidth = max(1, (int) round($cropWidth * $scale));
        $outHeight = max(1, (int) round($cropHeight * $scale));

        $out = imagecreatetruecolor($outWidth, $outHeight);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled(
            $out, $image, 0, 0, intdiv($sourceWidth - $cropWidth, 2), intdiv($sourceHeight - $cropHeight, 2),
            $outWidth, $outHeight, $cropWidth, $cropHeight,
        );

        return $out;
    }
}
