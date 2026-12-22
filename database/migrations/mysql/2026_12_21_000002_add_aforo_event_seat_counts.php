<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seat counts on the event row (ADR 0010): `seats_taken` and `waitlist_taken`, kept in step with
 * `aforo_bookings` inside every unit that writes bookings, so a list of events is one query.
 * Forward-only; the backfill counts the bookings already stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('aforo_events', 'seats_taken')) {
            DB::statement('ALTER TABLE aforo_events ADD COLUMN seats_taken INT NOT NULL DEFAULT 0, ADD COLUMN waitlist_taken INT NOT NULL DEFAULT 0');
        }
        DB::statement(<<<'SQL'
            UPDATE aforo_events e SET
              seats_taken = (SELECT COALESCE(SUM(b.seats), 0) FROM aforo_bookings b WHERE b.event_id = e.id AND b.status IN ('confirmed', 'checked_in')),
              waitlist_taken = (SELECT COALESCE(SUM(b.seats), 0) FROM aforo_bookings b WHERE b.event_id = e.id AND b.status = 'waitlisted')
            SQL);
    }

    public function down(): void
    {
        // Forward-only (ADR 0006).
    }
};
