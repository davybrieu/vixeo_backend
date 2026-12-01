<?php

namespace App\Services\Translation;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Translation by DeepL (developer's request, 01/12/2026: « Traduit depuis l'anglais » under a
 * comment, as in Bingers; docs/social.md). The only place that talks to DeepL; the key
 * (`DEEPL_API_KEY`) stays on the server. A key of the free plan ends with `:fx` and goes to
 * api-free.deepl.com (500,000 characters a month).
 */
class DeepL
{
    public function available(): bool
    {
        return (string) config('services.deepl.key') !== '';
    }

    /**
     * [text] in [target], with the language DeepL detected (`en`, `de`…); null when DeepL can't
     * answer (no key, quota used up, network).
     *
     * @return array{text: string, language: string}|null
     */
    public function translate(string $text, string $target = 'FR'): ?array
    {
        $key = (string) config('services.deepl.key');
        if ($key === '' || trim($text) === '') {
            return null;
        }
        $base = (string) (config('services.deepl.base_url')
            ?: (str_ends_with($key, ':fx') ? 'https://api-free.deepl.com' : 'https://api.deepl.com'));
        try {
            $response = Http::baseUrl($base)->withHeaders(['Authorization' => 'DeepL-Auth-Key '.$key])
                ->acceptJson()->timeout(10)
                ->post('/v2/translate', ['text' => [$text], 'target_lang' => $target]);
        } catch (Throwable) {
            return null;
        }
        $translation = $response->successful() ? $response->json('translations.0') : null;
        if (! is_array($translation) || ! is_string($translation['text'] ?? null) || ! is_string($translation['detected_source_language'] ?? null)) {
            return null;
        }

        return [
            'text' => $translation['text'],
            'language' => mb_strtolower(mb_substr($translation['detected_source_language'], 0, 8)),
        ];
    }
}
