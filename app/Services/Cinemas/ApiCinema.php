<?php

namespace App\Services\Cinemas;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The only place that calls API Cinéma (https://api-cinema.com, docs/cinemas.md), with Vixeo's key
 * (`API_CINEMA_KEY`). Its quota is small (100 requests a week on the free plan), so every request
 * is counted and the requests are **earned over time**: what is left this week
 * (`X-Weekly-Quota-Remaining`, until `X-Weekly-Quota-Reset`, Monday 00:00 UTC), or before API
 * Cinéma said it, what is left of `services.api_cinema.daily_requests` today, is spread evenly
 * until then; what a run doesn't use is kept for a later one (a place to copy at once), never more
 * than what is left. After a 429 (per-minute or weekly quota), nothing until its `Retry-After`.
 */
class ApiCinema
{
    /** `cinemas:sync` runs every 30 minutes. */
    public const RUN_EVERY_MINUTES = 30;

    /** Requests a first run may make, before any was earned. */
    public const FIRST_REQUESTS = 5;

    public function __construct(
        private SyncState $state,
    ) {}

    public static function configured(): bool
    {
        return trim((string) config('services.api_cinema.key')) !== '';
    }

    /**
     * How many requests this run may make: the ones earned since the last run (at the pace that
     * spends what is left by the end of the week, or of the day before API Cinéma said its quota),
     * plus what earlier runs didn't use, within what is left today and this week. [urgent] (a
     * place never copied, someone waiting for it): everything left today and this week.
     */
    public function allowance(?CarbonImmutable $now = null, bool $urgent = false): int
    {
        $now ??= $this->now();
        $budget = $this->budget($now);
        $blockedUntil = isset($budget['blocked_until']) ? CarbonImmutable::parse($budget['blocked_until']) : null;
        if ($blockedUntil !== null && $blockedUntil->isFuture()) {
            return 0;
        }

        $dailyLeft = max(0, (int) config('services.api_cinema.daily_requests') - (int) ($budget['used'] ?? 0));
        $left = $dailyLeft;
        $until = $now->endOfDay();
        $reset = isset($budget['weekly_reset']) ? CarbonImmutable::parse($budget['weekly_reset']) : null;
        if (isset($budget['weekly_remaining']) && $reset !== null && $reset->gt($now)) {
            $left = min($dailyLeft, max(0, (int) $budget['weekly_remaining']));
            $until = $reset;
        }

        $credit = isset($budget['credit']) ? (float) $budget['credit'] : (float) self::FIRST_REQUESTS;
        $since = isset($budget['credit_at']) ? CarbonImmutable::parse($budget['credit_at']) : null;
        if ($since !== null) {
            $elapsed = max(0, $now->getTimestamp() - $since->getTimestamp());
            $period = max(60, $until->getTimestamp() - $since->getTimestamp());
            $credit += $left * min(1.0, $elapsed / $period);
        }
        $credit = min($credit, (float) $left);

        $budget['credit'] = round($credit, 4);
        $budget['credit_at'] = $now->toIso8601String();
        $this->state->put('budget', $budget);

        // Someone waits for a place never copied: every request left, at once. The credit earned
        // stays as it is (spent first, never below 0): the rest of the week is paced again after.
        return $urgent ? $left : (int) floor($credit);
    }

    /** Requests made today (in the configured timezone). */
    public function usedToday(): int
    {
        return (int) ($this->budget($this->now())['used'] ?? 0);
    }

    /**
     * What `cinemas:sync --status` shows: the budget, the last request and the last error.
     *
     * @return array{used_today: int, daily_requests: int, weekly_remaining: int|null, weekly_reset: string|null, credit: float|null, blocked_until: string|null, last_request: array<string, mixed>|null, last_error: array<string, mixed>|null}
     */
    public function status(): array
    {
        $budget = $this->budget($this->now());
        $last = $this->state->get('last_request');
        $error = $this->state->get('last_error');

        return [
            'used_today' => (int) ($budget['used'] ?? 0),
            'daily_requests' => (int) config('services.api_cinema.daily_requests'),
            'weekly_remaining' => isset($budget['weekly_remaining']) ? (int) $budget['weekly_remaining'] : null,
            'weekly_reset' => isset($budget['weekly_reset']) ? (string) $budget['weekly_reset'] : null,
            'credit' => isset($budget['credit']) ? (float) $budget['credit'] : null,
            'blocked_until' => isset($budget['blocked_until']) ? (string) $budget['blocked_until'] : null,
            'last_request' => $last === [] ? null : $last,
            'last_error' => $error === [] ? null : $error,
        ];
    }

    /** Keeps the last request's answer, and the last failure, for `cinemas:sync --status`. */
    private function note(string $path, int $status, ?string $error = null): void
    {
        $at = $this->now()->toIso8601String();
        $this->state->put('last_request', ['at' => $at, 'path' => $path, 'status' => $status]);
        if ($error !== null) {
            $this->state->put('last_error', ['at' => $at, 'path' => $path, 'status' => $status, 'message' => $error]);
        }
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
        if (isset($budget['credit'])) {
            $budget['credit'] = max(0, (float) $budget['credit'] - 1);
        }
        $this->state->put('budget', $budget);

        try {
            $response = Http::baseUrl(rtrim((string) config('services.api_cinema.base_url'), '/'))
                ->withToken((string) config('services.api_cinema.key'))
                ->acceptJson()
                ->timeout(60)
                ->get(ltrim($path, '/'), array_filter($query, fn ($value) => $value !== null && $value !== ''));
        } catch (ConnectionException $e) {
            Log::warning('API Cinéma unreachable', ['path' => $path, 'error' => $e->getMessage()]);
            $this->note($path, 0, $e->getMessage());

            return null;
        }

        $this->remember($response, $budget);
        $status = $response->status();
        $this->note($path, $status, $response->successful() ? null : self::message($response));

        if ($status === 429) {
            return null;
        }
        if ($status === 403 && self::code($response) === 'plan_required') {
            throw new PlanRequired(self::message($response));
        }
        if (in_array($status, [400, 404, 422], true)) {
            Log::warning('API Cinéma refused a request', ['path' => $path, 'status' => $status, 'error' => self::message($response)]);
            throw new InvalidRequest(self::message($response));
        }
        if (! $response->successful()) {
            Log::warning('API Cinéma error', ['path' => $path, 'status' => $status]);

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
                array_flip(['blocked_until', 'weekly_remaining', 'weekly_reset', 'credit', 'credit_at']),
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
        $reset = $this->instant($response->header('X-Weekly-Quota-Reset'));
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

    /**
     * A reset moment: API Cinéma gives the seconds left until it (« 302400 »); an epoch timestamp
     * or an ISO 8601 instant are read too.
     */
    private function instant(string $value): ?CarbonImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                $seconds = (int) $value;

                return $seconds < 1_000_000_000 ? $this->now()->addSeconds(max(0, $seconds)) : CarbonImmutable::createFromTimestamp($seconds);
            }

            return CarbonImmutable::parse($value);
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

        if (is_array($error) && is_string($error['message'] ?? null)) {
            $code = is_string($error['code'] ?? null) ? $error['code'].' : ' : '';

            return $code.$error['message'];
        }

        return is_string($response->json('message')) ? $response->json('message') : 'HTTP '.$response->status();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('services.api_cinema.timezone', 'Europe/Paris'));
    }
}
