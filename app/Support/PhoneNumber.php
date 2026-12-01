<?php

namespace App\Support;

/**
 * Phone numbers in E.164 (`+33612345678`): what an account verifies by SMS and what the apps hash
 * for their contacts (docs/social.md, « Retrouver mes amis »). No library: the countries the
 * verification SMS are sent to (`services.sms.countries`), their calling code and whether a
 * national number starts with a trunk 0.
 */
final class PhoneNumber
{
    /**
     * Calling code and trunk prefix of each country an SMS may be sent to.
     *
     * @var array<string, array{0: string, 1: bool}>
     */
    public const COUNTRIES = [
        'FR' => ['33', true], 'BE' => ['32', true], 'CH' => ['41', true], 'LU' => ['352', false],
        'MC' => ['377', false], 'DE' => ['49', true], 'ES' => ['34', false], 'IT' => ['39', false],
        'PT' => ['351', false], 'NL' => ['31', true], 'GB' => ['44', true], 'IE' => ['353', true],
        'AT' => ['43', true], 'CA' => ['1', false], 'US' => ['1', false], 'MA' => ['212', true],
        'DZ' => ['213', true], 'TN' => ['216', false], 'SN' => ['221', false], 'CI' => ['225', false],
        'CM' => ['237', false], 'RE' => ['262', true], 'YT' => ['262', true], 'GP' => ['590', true],
        'MQ' => ['596', true], 'GF' => ['594', true], 'NC' => ['687', false], 'PF' => ['689', false],
    ];

    /** Names of the countries, as the app lists them. */
    public const NAMES = [
        'FR' => 'France', 'BE' => 'Belgique', 'CH' => 'Suisse', 'LU' => 'Luxembourg', 'MC' => 'Monaco',
        'DE' => 'Allemagne', 'ES' => 'Espagne', 'IT' => 'Italie', 'PT' => 'Portugal', 'NL' => 'Pays-Bas',
        'GB' => 'Royaume-Uni', 'IE' => 'Irlande', 'AT' => 'Autriche', 'CA' => 'Canada', 'US' => 'États-Unis',
        'MA' => 'Maroc', 'DZ' => 'Algérie', 'TN' => 'Tunisie', 'SN' => 'Sénégal', 'CI' => 'Côte d’Ivoire',
        'CM' => 'Cameroun', 'RE' => 'La Réunion', 'YT' => 'Mayotte', 'GP' => 'Guadeloupe',
        'MQ' => 'Martinique', 'GF' => 'Guyane', 'NC' => 'Nouvelle-Calédonie', 'PF' => 'Polynésie française',
    ];

    /**
     * The countries verification SMS are sent to (`SMS_COUNTRIES`), known ones only: each with its
     * name and calling code.
     *
     * @return list<array{code: string, name: string, calling_code: string}>
     */
    public static function countries(): array
    {
        $codes = array_map(fn (string $code) => strtoupper(trim($code)), explode(',', (string) config('services.sms.countries', 'FR')));

        return array_values(array_map(fn (string $code) => [
            'code' => $code,
            'name' => self::NAMES[$code],
            'calling_code' => self::COUNTRIES[$code][0],
        ], array_values(array_filter(array_unique($codes), fn (string $code) => isset(self::COUNTRIES[$code])))));
    }

    /**
     * [input] in E.164: an international number (`+33 6…`, `0033 6…`), or a national one
     * (`06 12 34 56 78`) of [country]. Null when it can't be one.
     */
    public static function normalize(string $input, ?string $country): ?string
    {
        $raw = preg_replace('/[\s.\-\/()\x{00A0}]+/u', '', trim($input)) ?? '';
        if (str_starts_with($raw, '00')) {
            $raw = '+'.substr($raw, 2);
        }
        if (str_starts_with($raw, '+')) {
            $number = $raw;
        } else {
            $known = self::COUNTRIES[strtoupper((string) $country)] ?? null;
            if ($known === null || ! ctype_digit($raw)) {
                return null;
            }
            [$code, $trunk] = $known;
            $number = '+'.$code.($trunk && str_starts_with($raw, '0') ? substr($raw, 1) : $raw);
        }

        return preg_match('/^\+[1-9]\d{7,14}$/', $number) === 1 ? $number : null;
    }

    /** Whether [number] (E.164) is of one of the countries SMS are sent to, and a mobile in France. */
    public static function allowed(string $number): bool
    {
        foreach (self::countries() as $country) {
            if (! str_starts_with($number, '+'.$country['calling_code'])) {
                continue;
            }
            // France: a mobile (06, 07), the only numbers that receive an SMS.
            if ($country['code'] === 'FR') {
                return preg_match('/^\+33[67]\d{8}$/', $number) === 1;
            }

            return true;
        }

        return false;
    }

    /** SHA-256 of the number, as the apps hash their contacts' numbers. */
    public static function hash(string $number): string
    {
        return hash('sha256', $number);
    }

    /** For people: `+33 6 12 34 56 78` in France, else the calling code then the rest. */
    public static function display(string $number): string
    {
        if (preg_match('/^\+33(\d)(\d{2})(\d{2})(\d{2})(\d{2})$/', $number, $m) === 1) {
            return "+33 {$m[1]} {$m[2]} {$m[3]} {$m[4]} {$m[5]}";
        }
        foreach (self::COUNTRIES as [$code]) {
            if (str_starts_with($number, '+'.$code)) {
                return '+'.$code.' '.substr($number, strlen($code) + 1);
            }
        }

        return $number;
    }
}
