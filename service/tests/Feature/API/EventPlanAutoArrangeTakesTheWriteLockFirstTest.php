<?php

namespace Tests\Feature\API;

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
 * The auto-arrangement on a FILE SQLite database with webos's SQLite settings (WAL, DEFERRED) takes the database's
 * write lock first, ahead of its reads (D8C-R, lane R-C: its transaction reads the tables under their locks, then
 * the seat plan, then writes, so WriteLock::takeFirst() is its first statement; HELPER.md "SQLite: the write lock
 * first"). Right after the tables' read, another connection writes: it must wait for the lock, and the
 * arrangement is stored. In one process the other connection cannot wait, so it gives up after its own
 * busy_timeout of 100 ms, where a real request would wait.
 *
 * Without takeFirst() the tables' read only opened a snapshot, the other connection committed, and the first
 * table's write failed at once ("database is locked", SQLITE_BUSY_SNAPSHOT; busy_timeout does not wait for it): a
 * 500. (Before D8C-R the arrangement had no transaction: each table's write committed on its own.) The template is
 * folders' FolderRenameTakesTheWriteLockFirstTest. It runs in both suites, on a SQLite file of its own (the
 * module's migrations), through the real route. Core's SqliteWriteWindow opens the file database, the second
 * connection and the window.
 */
#[RequiresPhpExtension('pdo_sqlite')]
class EventPlanAutoArrangeTakesTheWriteLockFirstTest extends TestCase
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
        foreach (['read', 'update'] as $action) {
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
    public function test_no_other_connection_commits_between_the_tables_read_and_the_arrangements_write_and_it_is_stored(): void
    {
        // right after the tables' read (Seating::lockTablesOf()), inside the arrangement's transaction
        $this->commitFromAnotherConnectionAfter('select * from "seat_tables" where "seat_plan_id" = ?');

        $response = $this->authenticateAs($this->owner, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->plan}/seat-plans/{$this->seatPlan}/auto-arrange");

        $other = $this->otherSqliteConnection();
        $afterTheLock = $this->otherConnectionWritesAfter(); // the lock ends with the transaction
        $table = $other->table('seat_tables')->where('record_id', $this->table)->first(['x', 'y']);
        $journal = $other->selectOne('pragma journal_mode');
        $this->assertSame(
            [200, null, true, 'waits for the lock', ['after'], 'wal'],
            [
                $response->getStatusCode(), $this->loggedError('Failed to auto-arrange tables'), is_object($table) && [(float) $table->x, (float) $table->y] !== [7.0, 7.0], $this->otherConnectionsWrite(),
                $afterTheLock,
                is_object($journal) ? ($journal->journal_mode ?? null) : null,
            ],
        );
    }
}
