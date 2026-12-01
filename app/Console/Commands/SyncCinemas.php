<?php

namespace App\Console\Commands;

use App\Models\CinemaArea;
use App\Services\Cinemas\ApiCinema;
use App\Services\Cinemas\ShowtimeSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Copies API Cinéma's cinemas and showtimes (ShowtimeSync, docs/cinemas.md), every 30 minutes:
 * around the places the apps looked at (or the whole country, `API_CINEMA_SCOPE=country`), new
 * showtimes added, known ones updated, cancelled or removed ones deleted, past ones cleaned, with
 * the requests earned (the week's quota spread evenly).
 */
class SyncCinemas extends Command
{
    protected $signature = 'cinemas:sync
        {--requests= : At most this many API Cinéma requests (default: the ones earned)}
        {--full : Start the walks of the showtimes again}
        {--status : Only show where the copy stands (budget, places, last error), without any request}';

    protected $description = 'Copy the cinemas and showtimes of API Cinéma (new, updated, removed, past)';

    public function handle(ShowtimeSync $sync, ApiCinema $api): int
    {
        if ($this->option('status')) {
            $this->status($sync, $api);

            return self::SUCCESS;
        }

        $requests = $this->option('requests');
        try {
            $stats = $sync->run(
                is_numeric($requests) ? max(0, (int) $requests) : null,
                (bool) $this->option('full'),
            );
        } catch (Throwable $e) {
            report($e);
            $this->error('Synchronisation interrompue : '.($e->getMessage() ?: class_basename($e)).'.');

            return self::FAILURE;
        }

        if ($stats['stopped'] === 'no-key') {
            $this->warn(sprintf('API Cinéma n’est pas configuré (API_CINEMA_KEY) : %d anciennes séances supprimées.', $stats['cleaned']));

            return self::SUCCESS;
        }

        if ($stats['stopped'] === 'busy') {
            $this->warn('Une autre synchronisation est en cours.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%d requête(s) (%d aujourd’hui) : %d cinémas, %d séances ajoutées ou mises à jour, %d supprimées, %d anciennes nettoyées%s%s.',
            $stats['requests'],
            $api->usedToday(),
            $stats['cinemas'],
            $stats['showtimes'],
            $stats['removed'],
            $stats['cleaned'],
            match ($stats['mode']) {
                'nearby' => sprintf(' (%d lieu(x) à jour)', $stats['areas']),
                'full' => ' (parcours complet)',
                'incremental' => ' (changements)',
                default => '',
            },
            match ($stats['stopped']) {
                'budget' => ', budget de cette passe atteint',
                'api' => ', API Cinéma a refusé ou n’a pas répondu (voir --status)',
                default => $stats['completed'] ? ', à jour' : '',
            },
        ));

        return self::SUCCESS;
    }

    /** `--status`: the budget, the last request and error, the places and what is copied of them. */
    private function status(ShowtimeSync $sync, ApiCinema $api): void
    {
        $status = $api->status();
        $this->line(sprintf('Clé API Cinéma : %s ; portée : %s ; rayon : %d km.', ApiCinema::configured() ? 'oui' : 'non', ShowtimeSync::scope(), ShowtimeSync::radiusKm()));
        $this->line(sprintf(
            'Requêtes : %d aujourd’hui (sur %d) ; quota de la semaine : %s ; gagnées : %s%s.',
            $status['used_today'],
            $status['daily_requests'],
            $status['weekly_remaining'] === null
                ? 'pas encore connu'
                : sprintf('%d restante(s), remis à zéro le %s', $status['weekly_remaining'], self::when($status['weekly_reset'])),
            $status['credit'] === null ? '–' : number_format($status['credit'], 1, ',', ' '),
            $status['blocked_until'] !== null ? sprintf(' ; en pause jusqu’au %s (429)', self::when($status['blocked_until'])) : '',
        ));
        $last = $status['last_request'];
        $this->line($last === null
            ? 'Dernière requête : aucune.'
            : sprintf('Dernière requête : %s, %s → %s.', self::when($last['at'] ?? null), $last['path'] ?? '?', ($last['status'] ?? 0) ?: 'pas de réponse'));
        $error = $status['last_error'];
        $this->line($error === null
            ? 'Dernière erreur : aucune.'
            : sprintf('Dernière erreur : %s, %s → %s : %s', self::when($error['at'] ?? null), $error['path'] ?? '?', ($error['status'] ?? 0) ?: 'pas de réponse', $error['message'] ?? ''));

        $areas = CinemaArea::query()->orderByDesc('requested_at')->get();
        if ($areas->isEmpty()) {
            $this->line('Lieux : aucun (ouvrez « Sorties » dans l’appli).');

            return;
        }
        $this->table(
            ['Lieu', 'Regardé', 'Cinémas', 'Séances à venir', 'Copie'],
            $areas->map(function (CinemaArea $area) use ($sync) {
                $summary = $sync->areaSummary($area);

                return [
                    $area->lat.', '.$area->lng,
                    self::when($area->requested_at?->toIso8601String()),
                    $summary['cinemas'],
                    $summary['showtimes'] === 0
                        ? '0'
                        : sprintf('%d (%s → %s)', $summary['showtimes'], substr((string) $summary['first'], 5, 11), substr((string) $summary['last'], 5, 11)),
                    $area->walk !== null
                        ? sprintf('en cours (depuis %s)', str_replace('T', ' ', (string) $area->walk_from))
                        : ($area->completed_at === null ? 'jamais faite' : 'faite le '.self::when($area->completed_at->toIso8601String())),
                ];
            })->all(),
        );
    }

    private static function when(?string $at): string
    {
        if ($at === null || $at === '') {
            return '?';
        }

        return CarbonImmutable::parse($at)->setTimezone((string) config('services.api_cinema.timezone', 'Europe/Paris'))->format('d/m H:i');
    }
}
