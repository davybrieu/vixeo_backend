<?php

namespace App\Services\Cinemas;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The only place that calls API Cinéma (https://api-cinema.com, docs/cinemas.md), with Vixeo's key
 * (`API_CINEMA_KEY`). Its quota is small, so every request is counted: at most
 * `services.api_cinema.daily_requests` a day (in `services.api_cinema.timezone`), spread over the
 * day's runs, and never past what API Cinéma says is left this week (`X-Weekly-Quota-Remaining`).
 * After a 429 (per-minute or weekly quota), nothing until its `Retry-After`.
 */
class ApiCinema
{
    /** `cinemas:sync` runs every 30 minutes. */
    public const RUN_EVERY_MINUTES = 30;

    public function __construct(
        private SyncState $state,
    ) {}

    public static function configured(): bool
    {
        return trim((string) config('services.api_cinema.key')) !== '';
    }

    /**
     * How many requests this run may make: what is left today, spread evenly over the runs left
     * today (and this week, when API Cinéma said how much is left).
     */
    public function allowance(?CarbonImmutable $now = null): int
    {
        $now ??= $this->now();
        $budget = $this->budget($now);
        $blockedUntil = isset($budget['blocked_until']) ? CarbonImmutable::parse($budget['blocked_until']) : null;
        if ($blockedUntil !== null && $blockedUntil->isFuture()) {
            return 0;
        }

        $left = max(0, (int) config('services.api_cinema.daily_requests') - (int) ($budget['used'] ?? 0));
        $allowance = (int) ceil($left / $this->runsUntil($now, $now->endOfDay()));

        if (isset($budget['weekly_remaining'], $budget['weekly_reset'])) {
            $reset = CarbonImmutable::parse($budget['weekly_reset']);
            $weekly = max(0, (int) $budget['weekly_remaining']);
            if ($reset->isFuture()) {
                $allowance = min($allowance, (int) ceil($weekly / $this->runsUntil($now, $reset)));
            }
        }

        return $allowance;
    }

    /** Requests made today (in the configured timezone). */
    public function usedToday(): int
    {
        return (int) ($this->budget($this->now())['used'] ?? 0);
    }

    /**
     * One GET of API Cinéma, counted. Null when it could not be made (no key, no budget left,
     * network error, 429, server error): the run stops there and the next one carries on.
     *
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>|null the decoded body
     *
     * @throws PlanRequired when the plan doesn't include a parameter of [query]
     * @throws InvalidRequest when API Cinéma refuses the request itself (an expired cursor…)
     */
    public function get(string $path, array $query): ?array
    {
        if (! self::configured()) {
            return null;
        }

        $now = $this->now();
        $budget = $this->budget($now);
        $budget['used'] = (int) ($budget['used'] ?? 0) + 1;
        $this->state->put('budget', $budget);

        try {
            $response = Http::baseUrl(rtrim((string) config('services.api_cinema.base_url'), '/'))
                ->withToken((string) config('services.api_cinema.key'))
                ->acceptJson()
                ->timeout(60)
                ->get(ltrim($path, '/'), array_filter($query, fn ($value) => $value !== null && $value !== ''));
        } catch (ConnectionException $e) {
            Log::warning('API Cinéma unreachable', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }

        $this->remember($response, $budget);

        if ($response->status() === 429) {
            return null;
        }
        if ($response->status() === 403 && self::code($response) === 'plan_required') {
            throw new PlanRequired(self::message($response));
        }
        if (in_array($response->status(), [400, 404, 422], true)) {
            throw new InvalidRequest(self::message($response));
        }
        if (! $response->successful()) {
            Log::warning('API Cinéma error', ['path' => $path, 'status' => $response->status()]);

            return null;
        }

        $body = $response->json();

        return is_array($body) ? $body : null;
    }

    /**
     * The day's budget (a new day starts at 0); `blocked_until` and the weekly quota are kept.
     *
     * @return array<string, mixed>
     */
    private function budget(CarbonImmutable $now): array
    {
        $budget = $this->state->get('budget');
        $day = $now->toDateString();
        if (($budget['day'] ?? null) !== $day) {
            $budget = ['day' => $day, 'used' => 0] + array_intersect_key(
                $budget,
                array_flip(['blocked_until', 'weekly_remaining', 'weekly_reset']),
            );
        }

        return $budget;
    }

    /**
     * Keeps what API Cinéma said of its quota, and waits after a 429.
     *
     * @param  array<string, mixed>  $budget
     */
    private function remember(Response $response, array $budget): void
    {
        $remaining = $response->header('X-Weekly-Quota-Remaining');
        $reset = self::instant($response->header('X-Weekly-Quota-Reset'));
        if ($remaining !== '' && is_numeric($remaining) && $reset !== null) {
            $budget['weekly_remaining'] = (int) $remaining;
            $budget['weekly_reset'] = $reset->toIso8601String();
        }

        if ($response->status() === 429) {
            $retry = $response->header('Retry-After');
            $seconds = is_numeric($retry) ? max(60, (int) $retry) : 3600;
            $budget['blocked_until'] = $this->now()->addSeconds($seconds)->toIso8601String();
            if (self::code($response) === 'weekly_quota_exceeded') {
                $budget['weekly_remaining'] = 0;
            }
            Log::notice('API Cinéma quota reached', ['code' => self::code($response), 'retry_after' => $seconds]);
        } else {
            unset($budget['blocked_until']);
        }

        $this->state->put('budget', $budget);
    }

    /** The runs of `cinemas:sync` from [now] to [until], this one included. */
    private function runsUntil(CarbonImmutable $now, CarbonImmutable $until): int
    {
        $minutes = max(0, $now->diffInMinutes($until, false));

        return max(1, (int) ceil($minutes / self::RUN_EVERY_MINUTES));
    }

    /** A reset date: epoch seconds or an ISO 8601 instant. */
    private static function instant(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            return is_numeric($value) ? CarbonImmutable::createFromTimestamp((int) $value) : CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function code(Response $response): ?string
    {
        $error = $response->json('error');

        return is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : (is_string($response->json('code')) ? $response->json('code') : null);
    }

    private static function message(Response $response): string
    {
        $error = $response->json('error');

        return is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : 'HTTP '.$response->status();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('services.api_cinema.timezone', 'Europe/Paris'));
    }
}
