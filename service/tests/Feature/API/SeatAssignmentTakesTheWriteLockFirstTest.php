<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use NewSolari\Core\Testing\SqliteWriteWindow;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Seating a guest (POST .../seat-plans/{id}/assignments) on a FILE SQLite database with production's
 * settings (core's SqliteWriteWindow; SQLITE-SWEEP-PLAN, lane S-REST-A). The seat's transaction
 * (EventPlanningController::storeSeatAssignment()) read the table under its lock first (Seating::
 * lockTables(): lockForUpdate(), a plain SELECT on SQLite) and then checked and inserted. Another
 * connection's commit right after that read made the insert fail at once ("database is locked",
 * SQLITE_BUSY_SNAPSHOT: busy_timeout does not wait for it): a 500 'Failed to assign guest'. The
 * transaction now takes the write lock first (WriteLock::transaction), so the other connection waits and the
 * guest is seated.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class SeatAssignmentTakesTheWriteLockFirstTest extends TestCase
{
    use SqliteWriteWindow;

    private IdentityUser $owner;

    private IdentityPartition $partition;

    private string $plan = '';

    private string $seatPlan = '';

    private string $table = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSqliteWindow('ep');

        $this->partition = IdentityPartition::create(['record_id' => 'partition-eplock-01', 'name' => 'Lock', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-eplock-01', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-eplock-{$action}", 'name' => "event-planning.{$action}", 'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan', 'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-eplock-01', 'partition_id' => $this->partition->record_id,
            'username' => 'eplock', 'email' => 'eplock@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->owner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->owner->record_id);
        $p = $this->partition->record_id;
        // (the models give the records their ids: a record_id sent to create() is not kept)
        $this->plan = EventPlan::create(['partition_id' => $p, 'title' => 'Plan', 'status' => 'planning', 'is_public' => false,
            'created_by' => $this->owner->record_id])->record_id;
        $this->seatPlan = SeatPlan::create(['partition_id' => $p, 'event_plan_id' => $this->plan, 'name' => 'Seating', 'layout_type' => 'banquet'])->record_id;
        $this->table = SeatTable::create(['partition_id' => $p, 'seat_plan_id' => $this->seatPlan, 'name' => 'T1', 'table_number' => 1,
            'table_type' => 'round', 'capacity' => 10, 'x' => 7, 'y' => 7])->record_id;
    }

    #[Test]
    public function test_a_guest_is_seated_while_another_connection_writes_after_the_tables_locked_read(): void
    {
        // the table's read inside the seat's transaction (Seating::lockTables())
        $this->commitFromAnotherConnectionAfter(static fn (QueryExecuted $q): bool => str_starts_with($q->sql, 'select') && str_contains($q->sql, 'from "seat_tables"'));

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->plan}/seat-plans/{$this->seatPlan}/assignments", [
                'seat_table_id' => $this->table, 'seat_number' => 3, 'guest_name' => 'Ada',
            ]);

        $this->assertSame(
            [201, null, [3], 'waits for the lock', ['after']],
            [
                $response->getStatusCode(),
                $this->loggedError('Failed to assign guest'),
                $this->otherSqliteConnection()->table('seat_assignments')->where('seat_table_id', $this->table)->pluck('seat_number')->map(fn ($n): int => (int) $n)->all(),
                $this->otherConnectionsWrite(),
                $this->otherConnectionWritesAfter(),
            ],
            (string) $response->getContent(),
        );
    }

    #[Test]
    public function test_an_event_plan_delete_is_stored_while_another_connection_writes_after_its_seat_plans_locked_read(): void
    {
        // the delete's outer transaction (destroy()) reads the plan's seat plans first, then its tables, and
        // the generator's own transaction inside it deletes the events: the lock is the OUTER one's first statement
        $this->commitFromAnotherConnectionAfter(static fn (QueryExecuted $q): bool => str_starts_with($q->sql, 'select') && str_contains($q->sql, 'from "seat_plans"'));

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)->deleteJson("/api/event-plans/{$this->plan}");

        $this->assertSame(
            [200, null, true, 'waits for the lock', ['after']],
            [
                $response->getStatusCode(),
                $this->loggedError('Failed to delete event plan'),
                (bool) $this->otherSqliteConnection()->table('event_plans')->where('record_id', $this->plan)->value('deleted'),
                $this->otherConnectionsWrite(),
                $this->otherConnectionWritesAfter(),
            ],
            (string) $response->getContent(),
        );
    }
}
