<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Event plans, aligned with what the SPA sends (modules/event-planning/frontend/types.ts):
 *
 *  - `venue`: the plan form sends a free-text venue and the canvas page shows it, but there was
 *    no column, so it was dropped on save. Added to event_plans and to event_plans_archive, which
 *    ArchiveService fills by copying rows column for column.
 *  - statuses: plan update accepted planning,confirmed,in_progress,completed,cancelled while store,
 *    the model and the SPA use draft,planning,active,on_hold,completed,cancelled. Rows saved as
 *    'confirmed' or 'in_progress' (the stack had 15 'confirmed') have no place in the SPA: they are
 *    plans under way, i.e. 'active'. Not reversible: down() leaves them active.
 *
 * Idempotent: the column is added only when missing, and the status update only touches the two
 * retired values.
 */
return new class extends Migration
{
    private const TABLES = ['event_plans', 'event_plans_archive'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (! Schema::hasColumn($table, 'venue')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('venue', 255)->nullable()->after('venue_place_id');
                });
            }
            DB::table($table)->whereIn('status', ['confirmed', 'in_progress'])->update(['status' => 'active']);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'venue')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('venue');
                });
            }
        }
    }
};
