<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Links made before the write-time checks (EventPlanLinkedRecordsTest), or to a record that went
 * private later, still came back in full on read: the plan's budget, a seat's person (also through
 * the appended display_name, which lazy-loads it), the seat plan's floor-plan file, a canvas
 * node's resolved_entity / display_label, and a linked event on the calendar. Responses now leave
 * out the linked records the viewer cannot read (core RecordAccess: owner, partition admin,
 * system user, public, live share), like InvoicesController::hideUnreadableBudget().
 *
 * The links here are written straight into the database, as old data is.
 */
class EventPlanLinkedRecordReadTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'Zanzibar';

    private IdentityPartition $partition;

    private IdentityUser $colleague;

    private IdentityUser $member;

    private IdentityUser $admin;

    private EventPlan $plan;

    private SeatPlan $seatPlan;

    private SeatTable $table;

    private SeatAssignment $privateSeat;

    protected function setUp(): void
    {
        parent::setUp();

        $p = 'partition-ep-lrr';
        $this->partition = IdentityPartition::create(['record_id' => $p, 'name' => 'LRR', 'is_active' => true]);
        $planners = Group::create(['record_id' => 'group-ep-lrr', 'name' => 'Planners', 'partition_id' => $p, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-lrr-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan', 'partition_id' => $p,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $planners->assignPermission($permission->record_id);
        }
        $this->colleague = $this->user('colleague');
        $this->member = $this->user('member');
        $this->admin = $this->user('admin');
        $planners->addUser($this->member->record_id);
        $planners->addUser($this->admin->record_id);
        $admins = Group::create(['record_id' => 'group-ep-lrr-admins', 'name' => 'Partition Admins', 'partition_id' => $p, 'is_active' => true]);
        $adminPermission = Permission::create([
            'record_id' => 'perm-ep-lrr-padmin', 'name' => 'partitions.admin', 'permission_type' => 'action', 'entity_type' => 'partitions',
        ]);
        $admins->assignPermission($adminPermission->record_id);
        $admins->addUser($this->admin->record_id);

        // the colleague's private records, and readable ones (public / the member's own)
        $this->insert('budgets', 'budget-private', $this->colleague, false, ['name' => self::SECRET.' budget']);
        $this->insert('people', 'person-private', $this->colleague, false, ['first_name' => self::SECRET, 'last_name' => 'Person']);
        $this->insert('people', 'person-public', $this->colleague, true, ['first_name' => 'Polly', 'last_name' => 'Public']);
        $this->insert('files', 'file-private', $this->colleague, false, [
            'original_filename' => self::SECRET.'-floor.png', 'file_size' => 10, 'file_type' => 'image', 'file_extension' => 'png',
            'mime_type' => 'image/png', 'storage_path' => 'files/x.png', 'storage_disk' => 'local', 'file_hash' => md5('x'),
            'uploaded_by' => $this->colleague->record_id,
        ]);
        $this->insert('events', 'event-private', $this->colleague, false, [
            'title' => self::SECRET.' event', 'start_date' => '2030-06-10', 'end_date' => '2030-06-10',
        ]);

        // the member's plan, linked (directly in the DB) to all of them
        $this->plan = EventPlan::create([
            'record_id' => 'ep-lrr-plan', 'partition_id' => $p, 'title' => 'Member plan', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->member->record_id, 'start_date' => '2030-06-01',
        ]);
        DB::table('event_plans')->where('record_id', $this->plan->record_id)->update(['budget_id' => 'budget-private']);
        $this->seatPlan = SeatPlan::create([
            'record_id' => 'ep-lrr-seating', 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id,
            'name' => 'Seating', 'layout_type' => 'banquet',
        ]);
        DB::table('seat_plans')->where('record_id', $this->seatPlan->record_id)->update(['floor_plan_image_id' => 'file-private']);
        $this->table = SeatTable::create([
            'record_id' => 'ep-lrr-table', 'partition_id' => $p, 'seat_plan_id' => $this->seatPlan->record_id,
            'name' => 'T1', 'table_number' => 1, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
        ]);
        $this->privateSeat = SeatAssignment::create([
            'record_id' => 'ep-lrr-seat-private', 'partition_id' => $p, 'seat_table_id' => $this->table->record_id,
            'seat_number' => 1, 'guest_name' => 'Guest one', 'rsvp_status' => 'pending',
        ]);
        DB::table('seat_assignments')->where('record_id', $this->privateSeat->record_id)->update(['person_id' => 'person-private']);
        SeatAssignment::create([
            'record_id' => 'ep-lrr-seat-public', 'partition_id' => $p, 'seat_table_id' => $this->table->record_id,
            'seat_number' => 2, 'person_id' => 'person-public', 'rsvp_status' => 'pending',
        ]);
        foreach (['person' => 'person-private', 'budget' => 'budget-private', 'file' => 'file-private', 'event' => 'event-private'] as $type => $id) {
            EventPlanNode::create([
                'record_id' => "ep-lrr-node-{$type}", 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id,
                'entity_type' => $type, 'entity_id' => $id, 'x' => 0, 'y' => 0,
            ]);
        }
        EventPlanNode::create([
            'record_id' => 'ep-lrr-node-public', 'partition_id' => $p, 'event_plan_id' => $this->plan->record_id,
            'entity_type' => 'person', 'entity_id' => 'person-public', 'x' => 0, 'y' => 0,
        ]);
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-lrr-{$name}", 'partition_id' => $this->partition->record_id,
            'username' => "eplrr{$name}", 'email' => "eplrr{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach($this->partition->record_id);

        return $user;
    }

    private function insert(string $table, string $id, IdentityUser $owner, bool $public, array $columns): void
    {
        DB::table($table)->insert($columns + [
            'record_id' => $id, 'partition_id' => $this->partition->record_id, 'is_public' => $public,
            'created_by' => $owner->record_id, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition->record_id);
    }

    private function base(): string
    {
        return "/api/event-plans/{$this->plan->record_id}";
    }

    private function assertNoSecret($response, string $what): void
    {
        $response->assertSuccessful();
        $this->assertStringNotContainsString(self::SECRET, $response->getContent(), $what);
    }

    public function test_the_plan_does_not_hand_out_an_unreadable_budget(): void
    {
        $show = $this->as($this->member)->getJson($this->base());
        $this->assertNoSecret($show, 'show');
        $this->assertSame('budget-private', $show->json('result.event_plan.budget_id'), 'the id stays');
        $this->assertNull($show->json('result.event_plan.budget'));

        $this->assertNoSecret($this->as($this->member)->getJson('/api/event-plans'), 'index');
        $this->assertNoSecret($this->as($this->member)->putJson($this->base(), ['title' => 'Renamed', 'budget_id' => 'budget-private']), 'update');
    }

    public function test_seats_do_not_hand_out_an_unreadable_person_or_floor_plan_file(): void
    {
        $seating = "{$this->base()}/seat-plans/{$this->seatPlan->record_id}";

        $show = $this->as($this->member)->getJson($seating);
        $this->assertNoSecret($show, 'seat plan');
        $this->assertSame('file-private', $show->json('result.seat_plan.floor_plan_image_id'));
        $this->assertNull($show->json('result.seat_plan.floor_plan_image'));
        $seats = collect($show->json('result.seat_plan.tables.0.assignments'))->keyBy('seat_number');
        $this->assertSame('person-private', $seats[1]['person_id'], 'the id stays');
        $this->assertNull($seats[1]['person']);
        $this->assertSame('Guest one', $seats[1]['display_name'], 'display_name falls back to the guest name');
        $this->assertSame('Polly', $seats[2]['person']['first_name'], 'a readable person still shows');

        // display_name lazy-loaded the person wherever an assignment is serialised
        $this->assertNoSecret($this->as($this->member)->getJson("{$this->base()}/seat-plans"), 'seat plan list');
        $this->assertNoSecret($this->as($this->member)->getJson("{$seating}/tables/{$this->table->record_id}/seats"), 'table seats');
        $this->assertNoSecret($this->as($this->member)->putJson("{$seating}/assignments/{$this->privateSeat->record_id}", ['rsvp_status' => 'confirmed']), 'assignment update');
        $this->assertNoSecret($this->as($this->member)->postJson("{$seating}/check-in/{$this->privateSeat->record_id}"), 'check-in');
        $this->assertNoSecret($this->as($this->member)->putJson($seating, ['name' => 'Seating 2']), 'seat plan update');
    }

    public function test_canvas_nodes_and_the_calendar_do_not_name_unreadable_records(): void
    {
        $graph = $this->as($this->member)->getJson("{$this->base()}/graph");
        $this->assertNoSecret($graph, 'graph');
        $nodes = collect($graph->json('result.nodes'))->keyBy('record_id');
        foreach (['person', 'budget', 'file', 'event'] as $type) {
            $this->assertNull($nodes["ep-lrr-node-{$type}"]['resolved_entity'], $type);
        }
        $this->assertStringContainsString('Polly', $nodes['ep-lrr-node-public']['display_label'], 'a readable record still shows');
        $this->assertSame('person-public', $nodes['ep-lrr-node-public']['resolved_entity']['record_id']);

        $this->assertNoSecret($this->as($this->member)->getJson($this->base()), 'show (nodes)');
        $this->assertNoSecret($this->as($this->member)->putJson("{$this->base()}/nodes/ep-lrr-node-person", ['x' => 5]), 'node update');
        $this->assertNoSecret($this->as($this->member)->getJson("{$this->base()}/calendar/month/2030/6"), 'calendar month');
        $this->assertNoSecret($this->as($this->member)->getJson("{$this->base()}/calendar?start_date=2030-06-01&end_date=2030-06-30"), 'calendar');
    }

    public function test_someone_who_can_read_the_records_still_gets_them(): void
    {
        $show = $this->as($this->admin)->getJson($this->base());
        $show->assertStatus(200)->assertJsonPath('result.event_plan.budget.name', self::SECRET.' budget');

        $seating = $this->as($this->admin)->getJson("{$this->base()}/seat-plans/{$this->seatPlan->record_id}");
        $seating->assertStatus(200)->assertJsonPath('result.seat_plan.floor_plan_image.record_id', 'file-private');
        $this->assertStringContainsString(self::SECRET, $seating->getContent());

        $calendar = $this->as($this->admin)->getJson("{$this->base()}/calendar?start_date=2030-06-01&end_date=2030-06-30");
        $this->assertContains(self::SECRET.' event', collect($calendar->json('result.events'))->pluck('title')->all());

        // a share makes it readable for the member too
        DB::table('record_shares')->insert([
            'record_id' => (string) Str::uuid(), 'shareable_type' => 'budget', 'shareable_id' => 'budget-private',
            'shared_with_user_id' => $this->member->record_id, 'permission' => 'read', 'shared_by' => $this->colleague->record_id,
            'partition_id' => $this->partition->record_id, 'created_by' => $this->colleague->record_id, 'deleted' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->as($this->member)->getJson($this->base())->assertJsonPath('result.event_plan.budget.name', self::SECRET.' budget');
    }

    public function test_auto_assign_refuses_people_the_caller_cannot_read(): void
    {
        // the one seat-linking path the write-time checks missed: guest_ids are person ids
        $response = $this->as($this->member)->postJson("{$this->base()}/seat-plans/{$this->seatPlan->record_id}/auto-assign", [
            'guest_ids' => ['person-private'],
        ]);
        $response->assertStatus(422);
        $this->assertSame(1, SeatAssignment::where('person_id', 'person-private')->count(), 'no new seat for the private person');

        $this->as($this->member)->postJson("{$this->base()}/seat-plans/{$this->seatPlan->record_id}/auto-assign", [
            'guest_ids' => ['person-public'],
        ])->assertStatus(200);
        $this->as($this->member)->postJson("{$this->base()}/seat-plans/{$this->seatPlan->record_id}/auto-assign", [
            'guest_ids' => ['Walk-in guest'], 'by_person' => false,
        ])->assertStatus(200);
    }
}
