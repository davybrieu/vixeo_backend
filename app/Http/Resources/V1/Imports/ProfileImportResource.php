<?php

namespace App\Http\Resources\V1\Imports;

use App\Models\ProfileImport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An import of another app's history and where it stands.
 *
 * @property ProfileImport $resource
 */
class ProfileImportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $import = $this->resource;
        $counts = $import->counts ?? [];

        return [
            'id' => (int) $import->id,
            'source' => (string) $import->source,
            /** pending (waits its turn), running, done or failed. */
            'status' => (string) $import->status,
            'file_name' => $import->file_name === null ? null : (string) $import->file_name,
            /** Rows read, titles found and not found on TMDb, and what was written. */
            'counts' => [
                'rows' => (int) ($counts['rows'] ?? 0),
                'found' => (int) ($counts['found'] ?? 0),
                'not_found' => (int) ($counts['not_found'] ?? 0),
                'watched' => (int) ($counts['watched'] ?? 0),
                'episodes' => (int) ($counts['episodes'] ?? 0),
                'ratings' => (int) ($counts['ratings'] ?? 0),
                'watchlist' => (int) ($counts['watchlist'] ?? 0),
                'liked' => (int) ($counts['liked'] ?? 0),
            ],
            /** Why it failed, in French. */
            'error' => $import->error === null ? null : (string) $import->error,
            'created_at' => $import->created_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
        ];
    }
}
