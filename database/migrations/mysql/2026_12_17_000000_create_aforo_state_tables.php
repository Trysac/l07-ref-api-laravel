<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL 8.4 schema of the compose stack (ADR 0008): the snapshot row (ADR 0006) and the bookings
 * mirror with the `active_key` generated column and its UNIQUE index (ADR 0002).
 * Run by `php artisan aforo:prepare` when AFORO_DB_DRIVER=mysql. Forward-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE TABLE IF NOT EXISTS aforo_snapshot (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, body LONGBLOB NOT NULL) ENGINE=InnoDB');

        if (! Schema::hasTable('aforo_bookings')) {
            Schema::create('aforo_bookings', function (Blueprint $table): void {
                $table->char('id', 36)->primary();
                $table->char('event_id', 36);
                $table->char('user_id', 36);
                $table->string('status', 16);
                $table->unsignedInteger('seats');
                // NULL for cancelled bookings: NULLs never collide in a UNIQUE index (MySQL has no partial index).
                $table->string('active_key', 80)->nullable()
                    ->storedAs("IF(status IN ('confirmed','waitlisted'), CONCAT(event_id, ':', user_id), NULL)");
                $table->unique('active_key', 'aforo_bookings_active_key_unique');
                $table->index(['event_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        // Forward-only (ADR 0006): rollback = stop the stack and drop the volume.
    }
};
