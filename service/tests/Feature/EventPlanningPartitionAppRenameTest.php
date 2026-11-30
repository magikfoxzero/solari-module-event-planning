<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\Identity\Models\IdentityPartition;
use Tests\TestCase;

/**
 * The partition-app row for event planning was seeded as 'event-plans-meta-app' while every check
 * uses 'event-planning-meta-app', so an admin disabling the app changed nothing. The migration
 * renames the seeded rows (keeping their settings) and drops a stale duplicate.
 */
class EventPlanningPartitionAppRenameTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_11_29_000002_rename_event_planning_partition_app';

    private function row(string $partitionId, string $pluginId, bool $enabled): string
    {
        $id = (string) Str::uuid();
        DB::table('partition_apps')->insert([
            'id' => $id, 'partition_id' => $partitionId, 'plugin_id' => $pluginId,
            'is_enabled' => $enabled, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function migrate(): void
    {
        $files = app('migrator')->getMigrationFiles(app('migrator')->paths());
        $this->assertArrayHasKey(self::MIGRATION, $files);
        (require $files[self::MIGRATION])->up();
    }

    public function test_seeded_rows_are_renamed_with_their_settings_and_duplicates_dropped(): void
    {
        $a = IdentityPartition::create(['record_id' => 'epr-a', 'name' => 'EPR A', 'description' => 'x']);
        $b = IdentityPartition::create(['record_id' => 'epr-b', 'name' => 'EPR B', 'description' => 'x']);
        $disabled = $this->row($a->record_id, 'event-plans-meta-app', false);
        $this->row($b->record_id, 'event-plans-meta-app', false);
        $real = $this->row($b->record_id, 'event-planning-meta-app', true);

        $this->migrate();
        $this->migrate(); // idempotent

        $this->assertSame(0, DB::table('partition_apps')->where('plugin_id', 'event-plans-meta-app')->count());
        $rowA = DB::table('partition_apps')->where('id', $disabled)->first();
        $this->assertSame('event-planning-meta-app', $rowA->plugin_id);
        $this->assertFalse((bool) $rowA->is_enabled, 'the admin\'s setting is kept');
        $this->assertSame([$real], DB::table('partition_apps')->where('partition_id', $b->record_id)->pluck('id')->all(),
            'where the real id already exists, it wins');
    }
}
