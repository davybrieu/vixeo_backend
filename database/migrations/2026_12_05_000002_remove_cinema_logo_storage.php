<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = array_values(array_filter(
            ['image_url', 'logo_path', 'logo_checked_at'],
            fn (string $column): bool => Schema::hasColumn('cinemas', $column),
        ));

        if ($columns !== []) {
            Schema::table('cinemas', function ($table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }

    public function down(): void
    {
        $columns = [];
        if (! Schema::hasColumn('cinemas', 'image_url')) {
            $columns[] = 'image_url';
        }
        if (! Schema::hasColumn('cinemas', 'logo_path')) {
            $columns[] = 'logo_path';
        }
        if (! Schema::hasColumn('cinemas', 'logo_checked_at')) {
            $columns[] = 'logo_checked_at';
        }

        if ($columns !== []) {
            Schema::table('cinemas', function ($table) use ($columns) {
                foreach ($columns as $column) {
                    if ($column === 'image_url') {
                        $table->string('image_url', 1000)->nullable();
                    } elseif ($column === 'logo_path') {
                        $table->string('logo_path')->nullable();
                    } else {
                        $table->timestamp('logo_checked_at')->nullable();
                    }
                }
            });
        }
    }
};
