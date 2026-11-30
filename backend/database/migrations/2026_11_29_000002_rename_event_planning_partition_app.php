<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PartitionAppsSeeder seeded the event-planning app as 'event-plans-meta-app', but the routes
 * (partition.app:event-planning-meta-app), the plugin and the SPA all use 'event-planning-meta-app'.
 * A missing row counts as enabled, so disabling the seeded row (or making it admin-only) had no
 * effect. Rename the seeded rows, keeping their settings; where a partition already has a row
 * under the real id, that row wins and the stale one is removed. Idempotent.
 */
return new class extends Migration
{
    private const OLD = 'event-plans-meta-app';

    private const NEW = 'event-planning-meta-app';

    public function up(): void
    {
        if (! Schema::hasTable('partition_apps')) {
            return;
        }

        $stale = DB::table('partition_apps')->where('plugin_id', self::OLD)->get(['id', 'partition_id']);
        foreach ($stale as $row) {
            $hasReal = DB::table('partition_apps')
                ->where('partition_id', $row->partition_id)
                ->where('plugin_id', self::NEW)
                ->exists();

            if ($hasReal) {
                DB::table('partition_apps')->where('id', $row->id)->delete();
            } else {
                DB::table('partition_apps')->where('id', $row->id)->update(['plugin_id' => self::NEW]);
            }
        }
    }

    public function down(): void
    {
        // Not reversed: the old id never matched anything.
    }
};
