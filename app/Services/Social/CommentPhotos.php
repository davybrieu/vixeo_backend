<?php

namespace App\Services\Social;

use App\Models\TitleComment;
use App\Services\Concerns\EncodesImages;
use App\Services\ProfileImages;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The photo of a comment (developer's request, 01/12/2026, as in Bingers; docs/social.md): its
 * shape kept, 1,600 pixels on its longest side at most, re-encoded without the metadata of the file
 * (`EncodesImages`), stored on the private disk under a random name and served publicly by
 * `GET /comment-photos/{name}` (like a profile photo: images load without a bearer token). Deleted
 * with its comment, its review or its author's account.
 */
class CommentPhotos
{
    use EncodesImages;

    public const DIRECTORY = 'comment-photos';

    /** Longest side of the stored photo, in pixels. */
    public const MAX_STORED_SIDE = 1600;

    /** Smallest side accepted, in pixels. */
    public const MIN_SIDE = 32;

    public const NAME_PATTERN = ProfileImages::NAME_PATTERN;

    /**
     * [file] stored as the photo of a comment to write.
     *
     * @return array{kind: string, name: string, width: int, height: int}
     */
    public function store(UploadedFile $file): array
    {
        $image = $this->fit($this->read((string) $file->getRealPath(), 'photo'));
        [$bytes, $extension] = $this->encode($image);
        $name = Str::random(40).'.'.$extension;
        Storage::disk(ProfileImages::DISK)->put(self::DIRECTORY.'/'.$name, $bytes);

        return ['kind' => 'photo', 'name' => $name, 'width' => imagesx($image), 'height' => imagesy($image)];
    }

    /** Public address of a photo. */
    public static function url(string $name): string
    {
        return route('v1.comment-photos.show', ['name' => $name]);
    }

    /**
     * Deletes the photos of [comments] (their rows are being deleted).
     *
     * @param  iterable<TitleComment|array<string, mixed>|null>  $attachments  comments, or their `attachment`
     */
    public function forget(iterable $attachments): void
    {
        $paths = [];
        foreach ($attachments as $attachment) {
            if ($attachment instanceof TitleComment) {
                $attachment = $attachment->attachment;
            } elseif (is_string($attachment)) {
                $attachment = json_decode($attachment, true);
            }
            $name = is_array($attachment) && ($attachment['kind'] ?? null) === 'photo' ? ($attachment['name'] ?? null) : null;
            if (is_string($name) && preg_match('/^'.self::NAME_PATTERN.'$/', $name)) {
                $paths[] = self::DIRECTORY.'/'.$name;
            }
        }
        foreach (array_chunk($paths, 500) as $chunk) {
            Storage::disk(ProfileImages::DISK)->delete($chunk);
        }
    }

    /**
     * Deletes the photos of the comments written by [profileIds] and of the comments on their
     * reviews (an account deleted: the rows go by foreign key).
     *
     * @param  list<int>  $profileIds
     */
    public function forgetProfiles(array $profileIds): void
    {
        if ($profileIds === []) {
            return;
        }
        $query = TitleComment::query()->whereNotNull('attachment')
            ->where(fn ($q) => $q->whereIn('profile_id', $profileIds)
                ->orWhereIn('tmdb_rating_id', fn ($q) => $q->select('id')->from('tmdb_ratings')->whereIn('profile_id', $profileIds)));
        $this->forget($query->pluck('attachment')->all());
    }

    /** The photo [name], cached for a year (a new photo has a new name). */
    public function response(string $name): Response
    {
        $path = self::DIRECTORY.'/'.$name;
        $disk = Storage::disk(ProfileImages::DISK);
        abort_unless(preg_match('/^'.self::NAME_PATTERN.'$/', $name) && $disk->exists($path), 404);

        return response((string) $disk->get($path), 200, [
            'Content-Type' => str_ends_with($name, '.webp') ? 'image/webp' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** [image] with its longest side at [MAX_STORED_SIDE] pixels at most (never enlarged). */
    private function fit(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_STORED_SIDE / max($width, $height));
        $outWidth = max(1, (int) round($width * $scale));
        $outHeight = max(1, (int) round($height * $scale));

        $out = imagecreatetruecolor($outWidth, $outHeight);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $outWidth, $outHeight, $width, $height);

        return $out;
    }
}
