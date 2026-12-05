<?php

namespace App\Services\Cinemas;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Read-only client for the public MesSéances API.
 *
 * The API is rate-limited to roughly one costly request per second per client.
 */
class MesSeancesClient
{
    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.messeances.base_url'), '/'))
            ->acceptJson()
            ->timeout(30)
            ->connectTimeout(10);
    }

    /** @return array<string, mixed>|list<array<string, mixed>> */
    public function get(string $path, array $query = []): array
    {
        $attempt = 0;
        while (true) {
            try {
                $response = $this->request()->get('/'.ltrim($path, '/'), $query);
            } catch (Throwable $e) {
                usleep(1_050_000);
                throw $e;
            }
            if ($response->status() === 429 && $attempt < 4) {
                $retryAfter = (int) ($response->header('Retry-After') ?: 1);
                sleep(max(1, min(60, $retryAfter)));
                $attempt++;
                continue;
            }

            if (! $response->successful()) {
                usleep(1_050_000);
                throw new RuntimeException(sprintf(
                    'MesSéances API returned HTTP %d for %s: %s',
                    $response->status(),
                    $path,
                    $response->body()
                ));
            }

            $data = $response->json();
            if (! is_array($data)) {
                throw new RuntimeException('MesSéances API returned invalid JSON for '.$path);
            }

            // Keep a minimum spacing between costly calls, including separate command batches.
            usleep(1_050_000);

            return $data;
        }
    }

    /** @return list<array<string, mixed>> */
    public function theaters(): array
    {
        $data = $this->get('/theaters');
        return array_values(array_filter($data, 'is_array'));
    }

    /** @return array<string, mixed> */
    public function timeline(string $date, array $theaterIds): array
    {
        return $this->get('/timeline', [
            'date' => $date,
            'theaters' => implode(',', $theaterIds),
        ]);
    }

    /** @return array<string, mixed> */
    public function movies(array $theaterIds, string $from, string $to, int $page = 1): array
    {
        return $this->get('/movies', [
            'date' => $from,
            'date_to' => $to,
            'theaters' => implode(',', $theaterIds),
            'page' => $page,
            'page_size' => 100,
        ]);
    }
}
