<?php

namespace App\Services\Cinemas;

use App\Models\Cinema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The logo of a cinema (docs/cinemas.md): API Cinéma gives none, so it is the icon of its website
 * (the chain's for a Pathé, a UGC, a CGR…), asked once to a favicon service
 * (`services.api_cinema.logo_service`, never the website itself) and kept on the private disk.
 * Looked for again after 30 days when there was none.
 */
class CinemaLogos
{
    public const DISK = 'local';

    public const DIRECTORY = 'cinema-logos';

    /** Smaller is the service's « no icon » globe. */
    private const MIN_SIZE = 32;

    private const MAX_BYTES = 300_000;

    /** Whether [cinema] may have a logo: a website, and not looked for in vain lately. */
    public static function maybe(Cinema $cinema): bool
    {
        if ($cinema->logo_path !== null) {
            return true;
        }

        return $cinema->website !== null
            && ($cinema->logo_checked_at === null || $cinema->logo_checked_at->lt(now()->subDays(30)));
    }

    public function response(Cinema $cinema): Response
    {
        $disk = Storage::disk(self::DISK);
        if ($cinema->logo_path === null || ! $disk->exists($cinema->logo_path)) {
            abort_unless(self::maybe($cinema) && $this->fetch($cinema), 404);
        }

        $bytes = (string) $disk->get((string) $cinema->logo_path);
        $info = @getimagesizefromstring($bytes);

        return response($bytes, 200, [
            'Content-Type' => is_array($info) ? $info['mime'] : 'image/png',
            'Cache-Control' => 'public, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Asks the favicon service for the icon of [cinema]'s website; true when it is kept. */
    private function fetch(Cinema $cinema): bool
    {
        $host = is_string($cinema->website) ? parse_url($cinema->website, PHP_URL_HOST) : null;
        $cinema->forceFill(['logo_checked_at' => now()]);
        if (! is_string($host) || $host === '') {
            $cinema->save();

            return false;
        }

        try {
            $response = Http::timeout(6)->get((string) config('services.api_cinema.logo_service'), ['domain' => $host, 'sz' => 128]);
        } catch (ConnectionException) {
            $cinema->save();

            return false;
        }

        $bytes = $response->successful() ? $response->body() : '';
        $info = $bytes === '' || strlen($bytes) > self::MAX_BYTES ? false : @getimagesizefromstring($bytes);
        $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
        if (! is_array($info) || ! isset($types[$info[2]]) || $info[0] < self::MIN_SIZE) {
            $cinema->save();

            return false;
        }

        $path = self::DIRECTORY.'/'.sha1($cinema->id).'.'.$types[$info[2]];
        Storage::disk(self::DISK)->put($path, $bytes);
        $cinema->forceFill(['logo_path' => $path])->save();

        return true;
    }
}
