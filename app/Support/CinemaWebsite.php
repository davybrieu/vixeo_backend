<?php

namespace App\Support;

/**
 * The website of a cinema reduced to its registrable domain (« https://cinema-semaphore.fr »), and
 * the address of its icon (Google's favicon service, docs/cinemas.md).
 */
final class CinemaWebsite
{
    /** Public suffixes of two labels, where the domain keeps three. */
    private const COMPOUND_SUFFIXES = [
        'co.uk', 'org.uk', 'gov.uk', 'ac.uk', 'com.au', 'net.au', 'org.au', 'co.nz', 'org.nz',
        'com.br', 'com.cn', 'com.sg', 'com.tr', 'co.jp', 'co.in',
    ];

    /** « https://achat.cinema-semaphore.fr/123 » → « https://cinema-semaphore.fr »; null when it is no address. */
    public static function origin(mixed $value): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }
        $value = mb_substr(trim((string) $value), 0, 1000);
        $candidate = preg_match('#^https?://#i', $value) ? $value : 'https://'.$value;
        $host = strtolower(rtrim((string) parse_url($candidate, PHP_URL_HOST), '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || ! str_contains($host, '.')) {
            return null;
        }

        return 'https://'.self::domain($host);
    }

    /** The icon of [website] (128 px), null without a website. */
    public static function faviconUrl(?string $website): ?string
    {
        $host = $website === null ? null : parse_url($website, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return 'https://www.google.com/s2/favicons?'.http_build_query(['domain' => self::domain(strtolower($host)), 'sz' => 128]);
    }

    private static function domain(string $host): string
    {
        $labels = explode('.', $host);
        $keep = in_array(implode('.', array_slice($labels, -2)), self::COMPOUND_SUFFIXES, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$keep));
    }
}
