<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An import of another app's history (docs/import.md), run by `vixeo:imports`
 * (App\Services\Imports\Importer).
 *
 * @property int $id
 * @property int $profile_id
 * @property string $source
 * @property string $status pending, running, done or failed
 * @property string|null $file_path
 * @property string|null $file_name
 * @property array<string, int>|null $counts
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
class ProfileImport extends Model
{
    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Where the files wait for their import (private disk). */
    public const DIRECTORY = 'imports';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'counts' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Profile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }
}
