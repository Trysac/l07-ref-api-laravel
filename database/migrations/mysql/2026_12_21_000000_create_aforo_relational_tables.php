<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Relational MySQL 8.4 schema (ADR 0009, amending ADR 0008): one table per store collection, each
 * row `id`, `ver` (optimistic version), `body` (the serialized entry) and the columns queries,
 * unique keys and TTL deletes need. Keys and indexed text are utf8mb4_bin, as PHP compares them.
 * The ADR 0008 `aforo_bookings` mirror (no `ver`) is dropped: `aforo:prepare` rebuilds the rows
 * from the old snapshot row, which stays untouched. Forward-only.
 */
return new class extends Migration
{
    private const KEY = 'id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY, ver INT UNSIGNED NOT NULL, body MEDIUMBLOB NOT NULL';

    private const TEXT = 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';

    public function up(): void
    {
        if (Schema::hasTable('aforo_bookings') && ! Schema::hasColumn('aforo_bookings', 'ver')) {
            Schema::drop('aforo_bookings');
        }
        $t = self::TEXT;
        $tables = [
            'aforo_users' => '',
            'aforo_users_by_email' => '',
            'aforo_orgs' => ", slug {$t} NULL, UNIQUE KEY aforo_orgs_slug_unique (slug)",
            'aforo_memberships' => ", org_id {$t} NULL, user_id {$t} NULL, KEY aforo_memberships_org (org_id), KEY aforo_memberships_user (user_id)",
            'aforo_invitations' => ", org_id {$t} NULL, email {$t} NULL, KEY aforo_invitations_org (org_id), KEY aforo_invitations_email (email)",
            'aforo_invitations_by_email' => '',
            'aforo_venues' => ", org_id {$t} NULL, KEY aforo_venues_org (org_id)",
            'aforo_events' => ", org_id {$t} NULL, KEY aforo_events_org (org_id)",
            // ADR 0002: NULL for rows that are not active; NULLs never collide in a UNIQUE index.
            'aforo_bookings' => ", org_id {$t} NULL, event_id {$t} NULL, user_id {$t} NULL, status VARCHAR(16) NULL, seats INT UNSIGNED NULL, seq BIGINT NULL"
                .", active_key VARCHAR(520) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (IF(status IN ('confirmed','waitlisted'), CONCAT(event_id, ':', user_id), NULL)) STORED"
                .', UNIQUE KEY aforo_bookings_active_key_unique (active_key), KEY aforo_bookings_event_status (event_id, status), KEY aforo_bookings_user (user_id)',
            'aforo_webhooks' => ", org_id {$t} NULL, KEY aforo_webhooks_org (org_id)",
            'aforo_deliveries' => ", webhook_id {$t} NULL, status VARCHAR(16) NULL, KEY aforo_deliveries_webhook (webhook_id), KEY aforo_deliveries_status (status)",
            'aforo_audit' => ", org_id {$t} NULL, seq BIGINT NULL, at DATETIME(6) NULL, KEY aforo_audit_org_seq (org_id, seq), KEY aforo_audit_at (at)",
            'aforo_calendar_tokens' => '',
            // TTL indexes (docker phase D7): aforo:prune deletes by range on them.
            'aforo_refresh_tokens' => ", family_id {$t} NULL, expires_at DATETIME(6) NULL, KEY aforo_refresh_family (family_id), KEY aforo_refresh_expires (expires_at)",
            'aforo_revoked_families' => '',
            'aforo_idempotency' => ', expires_at DATETIME(6) NULL, KEY aforo_idempotency_expires (expires_at)',
            'aforo_limits' => ', started DOUBLE NULL, KEY aforo_limits_started (started)',
        ];
        foreach ($tables as $name => $extra) {
            DB::statement("CREATE TABLE IF NOT EXISTS {$name} (".self::KEY.$extra.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        }
        DB::statement("CREATE TABLE IF NOT EXISTS aforo_metrics (id VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL PRIMARY KEY, name {$t} NOT NULL, labels TEXT NOT NULL, value BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB");
        DB::statement('CREATE TABLE IF NOT EXISTS aforo_meta (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, body MEDIUMBLOB NOT NULL) ENGINE=InnoDB');
        DB::statement('CREATE TABLE IF NOT EXISTS aforo_seq (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, taken_at DATETIME NOT NULL) ENGINE=InnoDB');
    }

    public function down(): void
    {
        // Forward-only (ADR 0006): rollback = stop the stack and run the previous image on the old snapshot row.
    }
};
