<?php

namespace App\Services\Cinemas;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The only place that calls the public, read-only MesSéances API (docs/cinemas.md). Its costly
 * reads are limited to about one per second per client: the calls are spaced by a second, and a
 * 429 waits for its `Retry-After` (4 times at most).
 */
class MesSeancesClient
{
    /** `page_size` of `/movies`, its maximum. */
    public const PAGE_SIZE = 100;

    private const SPACING_US = 1_050_000;

    private const RETRIES = 4;

    private ?float $lastCall = null;

    /** @return list<array<string, mixed>> */
    public function theaters(): array
    {
        return array_values(array_filter($this->get('/theaters'), 'is_array'));
    }

    /**
     * The showtimes of one day for at most 100 theaters.
     *
     * @param  list<string>  $theaterIds
     * @return array<string, mixed>
     */
    public function timeline(string $date, array $theaterIds): array
    {
        return $this->get('/timeline', ['date' => $date, 'theaters' => implode(',', $theaterIds)]);
    }

    /**
     * The films [theaterIds] show between two days (a page of 100), without the facets.
     *
     * @param  list<string>  $theaterIds
     * @return array<string, mixed>
     */
    public function movies(array $theaterIds, string $from, string $to, int $page = 1): array
    {
        return $this->get('/movies', [
            'date' => $from,
            'date_to' => $to,
            'theaters' => implode(',', $theaterIds),
            'facets' => 'none',
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
        ]);
    }

    /**
     * @param  array<string, scalar>  $query
     * @return array<array-key, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        for ($attempt = 0; ; $attempt++) {
            $this->space();
            $response = $this->request()->get('/'.ltrim($path, '/'), $query);
            if ($response->status() === 429 && $attempt < self::RETRIES) {
                sleep(max(1, min(60, (int) ($response->header('Retry-After') ?: 1))));

                continue;
            }
            if (! $response->successful()) {
                throw new RuntimeException(sprintf('MesSéances API returned HTTP %d for %s', $response->status(), $path));
            }
            $data = $response->json();
            if (! is_array($data)) {
                throw new RuntimeException('MesSéances API returned invalid JSON for '.$path);
            }

            return $data;
        }
    }

    /** Waits until a second went by since the last call (never in the tests). */
    private function space(): void
    {
        $now = microtime(true);
        if ($this->lastCall !== null && ! app()->runningUnitTests()) {
            $wait = (int) (self::SPACING_US - ($now - $this->lastCall) * 1_000_000);
            if ($wait > 0) {
                usleep($wait);
            }
        }
        $this->lastCall = microtime(true);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.messeances.base_url'), '/'))
            ->acceptJson()
            ->withUserAgent('Vixeo (+https://vixeo.app)')
            ->timeout(30)
            ->connectTimeout(10);
    }
}
