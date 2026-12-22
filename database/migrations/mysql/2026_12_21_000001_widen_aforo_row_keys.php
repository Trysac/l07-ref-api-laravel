<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row keys up to 512 characters (ADR 0009, E013): "org|email" of an invitation is 36 + 1 + up to 254
 * characters, more than the 255 the first relational migration allowed (the full contract layer sent
 * a 251-character e-mail and got a 500). Forward-only; MODIFY is a no-op when already wide.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'aforo_users', 'aforo_users_by_email', 'aforo_orgs', 'aforo_memberships', 'aforo_invitations',
            'aforo_invitations_by_email', 'aforo_venues', 'aforo_events', 'aforo_bookings', 'aforo_webhooks',
            'aforo_deliveries', 'aforo_audit', 'aforo_calendar_tokens', 'aforo_refresh_tokens',
            'aforo_revoked_families', 'aforo_idempotency', 'aforo_limits',
        ] as $table) {
            DB::statement("ALTER TABLE {$table} MODIFY id VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL");
        }
    }

    public function down(): void
    {
        // Forward-only (ADR 0006).
    }
};
