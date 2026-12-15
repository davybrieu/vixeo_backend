<?php

namespace App\Services\Social;

use App\Services\ProfileImages;

/**
 * A list's own banner, imported from the member's device (developer's request, 15/12/2026: « choisir
 * une photo »), shown instead of the automatic one or of a title's backdrop. Its central 1.8:1 part,
 * 1,440 × 800 pixels at most, re-encoded without the metadata of the file (`ProfileImages`), served
 * by `GET /list-banners/{name}`; `profile_lists.banner_file`.
 */
class ListBanners extends ProfileImages
{
    public const DIRECTORY = 'list-banners';

    public const WIDTH = 1440;

    public const HEIGHT = 800;

    public const MIN_WIDTH = 480;

    public const MIN_HEIGHT = 240;

    /** Public address of a banner, null without one. */
    public static function url(?string $name): ?string
    {
        return $name === null || $name === '' ? null : route('v1.list-banners.show', ['name' => $name]);
    }

    protected function directory(): string
    {
        return self::DIRECTORY;
    }

    protected function column(): string
    {
        return 'banner_file';
    }

    protected function field(): string
    {
        return 'banner';
    }

    protected function size(): array
    {
        return [self::WIDTH, self::HEIGHT];
    }
}
