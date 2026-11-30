<?php

namespace App\Services\Cinemas;

use Illuminate\Support\Facades\DB;

/**
 * What `cinemas:sync` remembers between two runs (docs/cinemas.md): where each walk stands, the
 * day's budget of API Cinéma requests. One JSON value per key in `api_cinema_states`.
 */
class SyncState
{
    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        $value = DB::table('api_cinema_states')->where('key', $key)->value('value');
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  array<string, mixed>  $value */
    public function put(string $key, array $value): void
    {
        $now = now();
        DB::table('api_cinema_states')->upsert(
            [['key' => $key, 'value' => json_encode($value), 'created_at' => $now, 'updated_at' => $now]],
            ['key'],
            ['value', 'updated_at'],
        );
    }

    public function forget(string $key): void
    {
        DB::table('api_cinema_states')->where('key', $key)->delete();
    }
}
