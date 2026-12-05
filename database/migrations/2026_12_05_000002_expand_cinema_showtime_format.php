<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cinema_showtimes', function (Blueprint $table) {
            $table->string('format', 32)->default('UNKNOWN')->change();
            $table->string('version', 32)->default('UNKNOWN')->change();
        });
    }

    public function down(): void
    {
        Schema::table('cinema_showtimes', function (Blueprint $table) {
            $table->string('format', 12)->default('UNKNOWN')->change();
            $table->string('version', 8)->default('UNKNOWN')->change();
        });
    }
};
