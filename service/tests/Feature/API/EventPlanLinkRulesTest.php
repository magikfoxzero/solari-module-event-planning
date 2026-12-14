<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The records a plan may link and show (EventPlanningController::canLinkEntity(), canReadLinked(),
 * RequireEventPlanWriteAccess; MUT8-INV, 2026-12-08: mutation testing found
 * these cases unchecked):
 *
 * - a canvas node links a live record the caller may read: a colleague's public record, or for a
 *   partition admin a colleague's private one; a deleted record is not found, own or not;
 * - a floor-plan file is shown to the user who uploaded it, whoever is its created_by;
 * - a system user is let through the write check: the action's own request checks answer.
 */
class EventPlanLinkRulesTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-lnk';

    private IdentityUser $member;

    private IdentityUser $colleague;

    private IdentityUser $admin;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'LNK', 'is_active' => true]);
        $planners = Group::create(['record_id' => 'group-ep-lnk', 'name' => 'Planners', 'partition_id' => self::P, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $planners->assignPermission(Permission::create([
                'record_id' => "perm-ep-lnk-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan', 'partition_id' => self::P,
                'plugin_id' => 'event-planning-meta-app',
            ])->record_id);
        }
        $this->member = $this->user('member');
        $this->colleague = $this->user('colleague');
        $this->admin = $this->user('admin');
        foreach ([$this->member, $this->colleague, $this->admin] as $user) {
            $planners->addUser($user->record_id);
        }
        $admins = Group::create(['record_id' => 'group-ep-lnk-admins', 'name' => 'Partition Admins', 'partition_id' => self::P, 'is_active' => true]);
        $admins->assignPermission(Permission::create([
            'record_id' => 'perm-ep-lnk-padmin', 'name' => 'partitions.admin', 'permission_type' => 'action', 'entity_type' => 'partitions',
        ])->record_id);
        $admins->addUser($this->admin->record_id);

        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'title' => 'Member plan', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->member->record_id,
        ]);
        $this->seatPlan = SeatPlan::create([
            'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet',
        ]);
        $this->table = SeatTable::create([
            'partition_id' => self::P, 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'T1', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
        ]);
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-lnk-{$name}", 'partition_id' => self::P,
            'username' => "eplnk{$name}", 'email' => "eplnk{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach(self::P);

        return $user;
    }

    /** @param array<string, mixed> $columns */
    private function insert(string $table, string $id, IdentityUser $owner, bool $public, array $columns): void
    {
        DB::table($table)->insert($columns + [
            'record_id' => $id, 'partition_id' => self::P, 'is_public' => $public,
            'created_by' => $owner->record_id, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function person(string $id, IdentityUser $owner, bool $public, bool $deleted = false): void
    {
        $this->insert('people', $id, $owner, $public, ['first_name' => 'Linked', 'last_name' => 'Person', 'deleted' => $deleted ? 1 : 0]);
    }

    private function file(string $id, IdentityUser $creator, IdentityUser $uploader): void
    {
        $this->insert('files', $id, $creator, false, [
            'original_filename' => "{$id}.png", 'file_size' => 10, 'file_type' => 'image', 'file_extension' => 'png',
            'mime_type' => 'image/png', 'storage_path' => "files/{$id}.png", 'storage_disk' => 'local', 'file_hash' => md5($id),
            'uploaded_by' => $uploader->record_id,
        ]);
    }

    private function addNode(IdentityUser $as, string $personId)
    {
        return $this->authenticateAs($as, self::P)
            ->postJson("/api/event-plans/{$this->plan->record_id}/nodes", ['entity_type' => 'person', 'entity_id' => $personId]);
    }

    #[Test]
    public function test_a_canvas_node_links_a_live_record_the_caller_may_read(): void
    {
        $this->person('person-lnk-public', $this->colleague, true);
        $this->person('person-lnk-private', $this->colleague, false);
        $this->person('person-lnk-own-deleted', $this->member, false, true);
        $this->person('person-lnk-public-deleted', $this->colleague, true, true);

        $this->addNode($this->member, 'person-lnk-public')->assertStatus(201);
        $this->addNode($this->member, 'person-lnk-private')->assertStatus(404)->assertJsonPath('result', 'Entity not found');
        foreach (['person-lnk-own-deleted', 'person-lnk-public-deleted'] as $deleted) {
            $this->addNode($this->member, $deleted)->assertStatus(404)->assertJsonPath('result', 'Entity not found');
            $this->addNode($this->admin, $deleted)->assertStatus(404)->assertJsonPath('result', 'Entity not found');
        }
        $this->addNode($this->admin, 'person-lnk-private')->assertStatus(201);

        $this->assertEqualsCanonicalizing(
            ['person-lnk-public', 'person-lnk-private'],
            EventPlanNode::where('event_plan_id', $this->plan->record_id)->pluck('entity_id')->all()
        );
    }

    #[Test]
    public function test_a_floor_plan_file_is_shown_to_its_uploader(): void
    {
        $this->file('file-lnk-uploaded', $this->colleague, $this->member); // created_by the colleague, uploaded_by the member
        DB::table('seat_plans')->where('record_id', $this->seatPlan->record_id)->update(['floor_plan_image_id' => 'file-lnk-uploaded']);

        $this->authenticateAs($this->member, self::P)
            ->getJson("/api/event-plans/{$this->plan->record_id}/seat-plans/{$this->seatPlan->record_id}")
            ->assertOk()
            ->assertJsonPath('result.seat_plan.floor_plan_image.record_id', 'file-lnk-uploaded');
    }

    #[Test]
    public function test_a_system_user_is_let_through_the_write_check(): void
    {
        $root = $this->user('root');
        $root->setSystemUser(true);

        // the write check would answer 404 (no such plan); the action's request checks answer first
        $this->authenticateAs($root, self::P)->postJson('/api/event-plans/plan-that-is-not-there/nodes', [])
            ->assertStatus(422);
    }
}
