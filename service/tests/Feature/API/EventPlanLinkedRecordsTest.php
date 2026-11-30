<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Reproduced 2026-11-29: a plan's budget_id, an assignment's person_id and a seat plan's
 * floor_plan_image_id were checked only for existence in the partition (the image not at all),
 * and the responses load the linked row (budget, person, floorPlanImage) — so a member could
 * attach a colleague's private budget, person or file and read it back in full. Each must now
 * name a record the caller can read (core ReadableRecord: owner, partition admin, system user,
 * public, live share).
 */
class EventPlanLinkedRecordsTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $colleague;

    private IdentityUser $member;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-lr', 'name' => 'LR', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-lr', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-lr-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->colleague = $this->user('colleague');
        $this->member = $this->user('member');
        $group->addUser($this->member->record_id);

        $this->plan = EventPlan::create([
            'record_id' => 'ep-lr-plan', 'partition_id' => $this->partition->record_id, 'title' => 'Mine',
            'status' => 'planning', 'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        $this->seatPlan = SeatPlan::create([
            'record_id' => 'ep-lr-seating', 'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet',
        ]);
        $this->table = SeatTable::create([
            'record_id' => 'ep-lr-table', 'partition_id' => $this->partition->record_id, 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'T1', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 20, 'x' => 0, 'y' => 0,
        ]);
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-lr-{$name}", 'partition_id' => $this->partition->record_id,
            'username' => "eplr{$name}", 'email' => "eplr{$name}@example.com",
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach($this->partition->record_id);

        return $user;
    }

    private function as()
    {
        return $this->authenticateAs($this->member, $this->partition->record_id);
    }

    private function shareWithMember(string $type, string $id): void
    {
        DB::table('record_shares')->insert([
            'record_id' => (string) Str::uuid(), 'shareable_type' => $type, 'shareable_id' => $id,
            'shared_with_user_id' => $this->member->record_id, 'permission' => 'read',
            'shared_by' => $this->colleague->record_id, 'partition_id' => $this->partition->record_id,
            'created_by' => $this->colleague->record_id, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * private (colleague's), public (colleague's), own, shared (colleague's, shared with the member).
     *
     * @return array{private: string, public: string, own: string, shared: string}
     */
    private function fourOf(string $type, \Closure $insert): array
    {
        $ids = [];
        foreach (['private' => [$this->colleague, false], 'public' => [$this->colleague, true], 'own' => [$this->member, false], 'shared' => [$this->colleague, false]] as $case => [$owner, $public]) {
            $ids[$case] = "{$type}-lr-{$case}";
            $insert($ids[$case], $owner->record_id, $public);
        }
        $this->shareWithMember($type, $ids['shared']);

        return $ids;
    }

    private function budgets(): array
    {
        return $this->fourOf('budget', fn ($id, $owner, $public) => DB::table('budgets')->insert([
            'record_id' => $id, 'partition_id' => $this->partition->record_id, 'name' => "Budget {$id}",
            'is_public' => $public, 'created_by' => $owner, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function people(): array
    {
        return $this->fourOf('person', fn ($id, $owner, $public) => DB::table('people')->insert([
            'record_id' => $id, 'partition_id' => $this->partition->record_id, 'first_name' => 'Secret', 'last_name' => $id,
            'is_public' => $public, 'created_by' => $owner, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function files(): array
    {
        return $this->fourOf('file', fn ($id, $owner, $public) => DB::table('files')->insert([
            'record_id' => $id, 'original_filename' => "{$id}.png", 'file_size' => 10, 'file_type' => 'image',
            'file_extension' => 'png', 'mime_type' => 'image/png', 'storage_path' => "files/{$id}.png", 'storage_disk' => 'local',
            'file_hash' => md5($id), 'uploaded_by' => $owner, 'is_public' => $public, 'partition_id' => $this->partition->record_id,
            'created_by' => $owner, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    public function test_an_event_plan_budget_must_be_one_the_caller_can_read(): void
    {
        $budgets = $this->budgets();

        $store = fn (string $budgetId) => $this->as()->postJson('/api/event-plans', ['title' => 'P '.$budgetId, 'budget_id' => $budgetId]);
        $this->assertSame(422, $store($budgets['private'])->status(), 'store: a colleague\'s private budget');
        foreach (['public', 'own', 'shared'] as $case) {
            $this->assertSame(201, $store($budgets[$case])->status(), "store: {$case} budget");
        }

        $update = fn (string $budgetId) => $this->as()->putJson("/api/event-plans/{$this->plan->record_id}", ['budget_id' => $budgetId]);
        $this->assertSame(422, $update($budgets['private'])->status(), 'update: a colleague\'s private budget');
        $this->assertNull($this->plan->fresh()->budget_id);
        $this->assertSame(200, $update($budgets['shared'])->status(), 'update: shared budget');
        $this->assertSame($budgets['shared'], $this->plan->fresh()->budget_id);
    }

    public function test_a_seat_assignment_person_must_be_one_the_caller_can_read(): void
    {
        $people = $this->people();
        $base = "/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}";
        $seat = 0;
        $store = function (string $personId) use ($base, &$seat) {
            return $this->as()->postJson("{$base}/assignments", ['seat_table_id' => $this->table->record_id, 'seat_number' => ++$seat, 'person_id' => $personId]);
        };

        $this->assertSame(422, $store($people['private'])->status(), 'store: a colleague\'s private person');
        foreach (['public', 'own', 'shared'] as $case) {
            $this->assertSame(201, $store($people[$case])->status(), "store: {$case} person");
        }

        $bulk = $this->as()->postJson("{$base}/assignments/bulk", ['assignments' => [
            ['seat_table_id' => $this->table->record_id, 'seat_number' => 10, 'person_id' => $people['own']],
            ['seat_table_id' => $this->table->record_id, 'seat_number' => 11, 'person_id' => $people['private']],
        ]]);
        $this->assertSame(422, $bulk->status(), 'bulk: a colleague\'s private person');

        $assignment = SeatAssignment::where('person_id', $people['own'])->firstOrFail();
        $update = $this->as()->putJson("{$base}/assignments/{$assignment->record_id}", ['person_id' => $people['private']]);
        $this->assertSame(422, $update->status(), 'update: a colleague\'s private person');

        $this->assertSame(0, SeatAssignment::where('person_id', $people['private'])->count());
        $this->assertStringNotContainsString($people['private'], $this->as()->getJson("{$base}")->getContent());
    }

    public function test_a_floor_plan_image_must_be_a_file_the_caller_can_read(): void
    {
        $files = $this->files();
        $base = "/api/event-plans/{$this->plan->record_id}/seat-plans";
        $store = fn (string $fileId) => $this->as()->postJson($base, ['name' => 'S '.$fileId, 'floor_plan_image_id' => $fileId]);

        $this->assertSame(422, $store($files['private'])->status(), 'store: a colleague\'s private file');
        $this->assertSame(422, $store('file-that-does-not-exist')->status(), 'store: a missing file');
        foreach (['public', 'own', 'shared'] as $case) {
            $this->assertSame(201, $store($files[$case])->status(), "store: {$case} file");
        }

        $update = $this->as()->putJson("{$base}/{$this->seatPlan->record_id}", ['floor_plan_image_id' => $files['private']]);
        $this->assertSame(422, $update->status(), 'update: a colleague\'s private file');
        $this->assertNull($this->seatPlan->fresh()->floor_plan_image_id);
        $this->assertSame(0, SeatPlan::where('floor_plan_image_id', $files['private'])->count());
    }

    /** A link made earlier stays saveable after the record becomes unreadable (the form resends it). */
    public function test_resending_an_unchanged_link_is_not_refused(): void
    {
        $budgets = $this->budgets();
        $this->plan->update(['budget_id' => $budgets['private']]); // linked before it went private
        $this->as()->putJson("/api/event-plans/{$this->plan->record_id}", ['title' => 'Renamed', 'budget_id' => $budgets['private']])
            ->assertStatus(200);
        $this->assertSame('Renamed', $this->plan->fresh()->title);
    }
}
