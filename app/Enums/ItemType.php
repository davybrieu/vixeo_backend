<?php

namespace App\Enums;

/** Kind of content a profile item points to (any source: TMDb…). */
enum ItemType: string
{
    case Movie = 'movie';
    /** A whole TV show (e.g. favorite series). */
    case Tv = 'tv';
    case Episode = 'episode';
    /** Any other video (local file…). */
    case Video = 'video';
}
