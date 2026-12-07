<?php

namespace Tests\Feature\API;

use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use NewSolari\Identity\Models\Group;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\EventPlanConnection;
use NewSolari\EventPlanning\Models\EventPlanDrawing;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Models\SeatAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class EventPlanningControllerTest extends TestCase
{
    use RefreshDatabase;

    protected $systemUser;
    protected $regularUser;
    protected $readOnlyUser;
    protected $partition;
    protected $otherPartition;
    protected $eventPlan;

    /**
     * Clean up after each test to prevent transaction state issues.
     */
    protected function tearDown(): void
    {
        // Ensure any stale transactions are rolled back
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        } catch (\Exception $e) {
            // Ignore cleanup errors
        }

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Create partitions
        $this->partition = IdentityPartition::create([
            'record_id' => 'partition-ep-test-01',
            'name' => 'Test Partition',
            'description' => 'Test partition for event planning',
        ]);

        $this->otherPartition = IdentityPartition::create([
            'record_id' => 'partition-ep-test-02',
            'name' => 'Other Partition',
            'description' => 'Other partition for isolation tests',
        ]);

        // Create system user
        $this->systemUser = IdentityUser::create([
            'record_id' => 'user-ep-system-01',
            'partition_id' => $this->partition->record_id,
            'username' => 'systemuser',
            'email' => 'system@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->systemUser->setSystemUser(true);

        // Create regular user
        $this->regularUser = IdentityUser::create([
            'record_id' => 'user-ep-regular-01',
            'partition_id' => $this->partition->record_id,
            'username' => 'regularuser',
            'email' => 'regular@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);

        $this->regularUser->partitions()->attach($this->partition->record_id);

        // Permissions for event planning, named as the routes check them (permission:event-planning.*).
        // They were created as event_planning.*, which no route checks: the regular user had no
        // permission at all, so the authorization tests got their 403 from the permission
        // middleware, never from the partition / ownership checks they claim to test.
        $permissions = [];
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permissions[$action] = Permission::create([
                'record_id' => "perm-ep-{$action}",
                'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
        }

        // Create group and assign permissions
        $regularUserGroup = Group::create([
            'record_id' => 'group-ep-regular-users',
            'name' => 'Regular Users',
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);

        foreach ($permissions as $permission) {
            $regularUserGroup->assignPermission($permission->record_id);
        }
        $regularUserGroup->addUser($this->regularUser->record_id);

        // A member with event-planning.read only
        $this->readOnlyUser = IdentityUser::create([
            'record_id' => 'user-ep-readonly-01',
            'partition_id' => $this->partition->record_id,
            'username' => 'readonlyuser',
            'email' => 'readonly@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->readOnlyUser->partitions()->attach($this->partition->record_id);
        $readersGroup = Group::create([
            'record_id' => 'group-ep-readers',
            'name' => 'Readers',
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);
        $readersGroup->assignPermission($permissions['read']->record_id);
        $readersGroup->addUser($this->readOnlyUser->record_id);

        // Create test event plan
        $this->eventPlan = EventPlan::create([
            'record_id' => 'event-plan-test-01',
            'partition_id' => $this->partition->record_id,
            'title' => 'Test Event',
            'description' => 'Test event description',
            'event_type' => 'wedding',
            'status' => 'planning',
            'start_date' => now()->addDays(30),
            'end_date' => now()->addDays(30),
            'start_time' => '14:00',
            'end_time' => '22:00',
            'timezone' => 'America/New_York',
            'expected_guests' => 100,
            'is_public' => false,
            'created_by' => $this->systemUser->record_id,
        ]);
    }

    // ============================================
    // SECURITY TESTS - SQL INJECTION
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    #[\PHPUnit\Framework\Attributes\Group('sql_injection')]
    public function test_sql_injection_in_event_plan_title()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson('/api/event-plans', [
                'title' => "'; DROP TABLE event_plans; --",
                'start_date' => now()->addDays(30)->format('Y-m-d'),
            ]);

        $this->assertContains($response->status(), [201, 422, 500]);
        $this->assertDatabaseHas('event_plans', ['record_id' => $this->eventPlan->record_id]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    #[\PHPUnit\Framework\Attributes\Group('sql_injection')]
    public function test_sql_injection_in_search_query()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/search?q=' . urlencode("' OR '1'='1"));

        $this->assertContains($response->status(), [200, 400, 500]);
        $this->assertDatabaseHas('event_plans', ['record_id' => $this->eventPlan->record_id]);
    }

    // ============================================
    // SECURITY TESTS - XSS PREVENTION
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    #[\PHPUnit\Framework\Attributes\Group('xss')]
    public function test_xss_in_event_plan_title()
    {
        $xssPayload = 'Safe text <script>alert("XSS")</script>';

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson('/api/event-plans', [
                'title' => $xssPayload,
                'start_date' => now()->addDays(30)->format('Y-m-d'),
            ]);

        $response->assertStatus(201);

        $data = $response->json();
        $title = $data['result']['event_plan']['title'] ?? '';
        $this->assertStringContainsString('Safe text', $title);
        $this->assertStringNotContainsString('<script>', $title);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    #[\PHPUnit\Framework\Attributes\Group('xss')]
    public function test_xss_in_event_plan_description()
    {
        $xssPayload = '<img src=x onerror=alert("XSS")>';

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson('/api/event-plans', [
                'title' => 'Test Event',
                'description' => $xssPayload,
                'start_date' => now()->addDays(30)->format('Y-m-d'),
            ]);

        $response->assertStatus(201);
    }

    // ============================================
    // PARTITION ISOLATION TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    #[\PHPUnit\Framework\Attributes\Group('partition_isolation')]
    public function test_user_cannot_access_other_partition_event_plans()
    {
        // Create event plan in other partition
        $otherEventPlan = EventPlan::create([
            'record_id' => 'event-plan-other-01',
            'partition_id' => $this->otherPartition->record_id,
            'title' => 'Other Partition Event',
            'status' => 'planning',
            'start_date' => now()->addDays(30),
            'created_by' => $this->regularUser->record_id,
        ]);

        // regularUser (system users reach every partition). The same request for a plan of their
        // own partition succeeds, so the refusal below is the partition check, not a missing
        // permission (with the old permission names every request here was a 403).
        $own = $this->memberPlan('event-plan-own-01');
        $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->getJson("/api/event-plans/{$own->record_id}")
            ->assertStatus(200);

        // Another partition's plan, even one they created there, is "not found" (404), like any
        // plan the caller cannot read: its existence is not revealed.
        $response = $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->getJson("/api/event-plans/{$otherEventPlan->record_id}");

        $response->assertStatus(404);
        $this->assertStringNotContainsString('Other Partition Event', $response->getContent());
    }

    /** A plan in the test partition owned by the regular member. */
    protected function memberPlan(string $id, bool $public = false, ?IdentityUser $owner = null): EventPlan
    {
        return EventPlan::create([
            'record_id' => $id,
            'partition_id' => $this->partition->record_id,
            'title' => "Member plan {$id}",
            'status' => 'planning',
            'start_date' => now()->addDays(10),
            'is_public' => $public,
            'created_by' => ($owner ?? $this->regularUser)->record_id,
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    #[\PHPUnit\Framework\Attributes\Group('partition_isolation')]
    public function test_user_cannot_update_other_partition_event_plan()
    {
        $otherEventPlan = EventPlan::create([
            'record_id' => 'event-plan-other-02',
            'partition_id' => $this->otherPartition->record_id,
            'title' => 'Other Partition Event',
            'status' => 'planning',
            'start_date' => now()->addDays(30),
            'created_by' => $this->regularUser->record_id,
        ]);

        // regularUser can update their own plan in this partition ...
        $own = $this->memberPlan('event-plan-own-02');
        $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$own->record_id}", ['title' => 'Renamed'])
            ->assertStatus(200);
        $this->assertDatabaseHas('event_plans', ['record_id' => $own->record_id, 'title' => 'Renamed']);

        // ... not another partition's (404: not found from this partition)
        $response = $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$otherEventPlan->record_id}", [
                'title' => 'Hacked Title',
            ]);

        $response->assertStatus(404);
        $this->assertDatabaseHas('event_plans', [
            'record_id' => $otherEventPlan->record_id,
            'title' => 'Other Partition Event',
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    #[\PHPUnit\Framework\Attributes\Group('partition_isolation')]
    public function test_user_cannot_delete_other_partition_event_plan()
    {
        $otherEventPlan = EventPlan::create([
            'record_id' => 'event-plan-other-03',
            'partition_id' => $this->otherPartition->record_id,
            'title' => 'Other Partition Event',
            'status' => 'planning',
            'start_date' => now()->addDays(30),
            'created_by' => $this->regularUser->record_id,
        ]);

        // regularUser can delete their own plan in this partition ...
        $own = $this->memberPlan('event-plan-own-03');
        $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->deleteJson("/api/event-plans/{$own->record_id}")
            ->assertStatus(200);

        // ... not another partition's (404)
        $response = $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->deleteJson("/api/event-plans/{$otherEventPlan->record_id}");

        $response->assertStatus(404);
        $this->assertDatabaseHas('event_plans', ['record_id' => $otherEventPlan->record_id, 'deleted' => false]);
    }

    /**
     * Without a partition header a regular user works in their home partition
     * (AuthenticationMiddleware falls back to it; only system users may go without one). This
     * asserted a 403 that came from the missing permission, not from anything partition-related.
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_request_without_partition_id_works_in_the_regular_users_home_partition()
    {
        $own = $this->memberPlan('event-plan-own-04');
        EventPlan::create([
            'record_id' => 'event-plan-other-nohdr',
            'partition_id' => $this->otherPartition->record_id,
            'title' => 'Other Partition Event',
            'status' => 'planning',
            'created_by' => $this->regularUser->record_id,
        ]);

        $response = $this->authenticateAs($this->regularUser)
            ->getJson('/api/event-plans');

        $response->assertStatus(200);
        $ids = collect($response->json('result.event_plans'))->pluck('record_id')->all();
        $this->assertContains($own->record_id, $ids);
        $this->assertNotContains('event-plan-other-nohdr', $ids, 'never another partition');
        $this->assertNotContains($this->eventPlan->record_id, $ids, "not a colleague's private plan either");
    }

    // ============================================
    // REGULAR MEMBER (permission-sensitive): these run as a member with the real permissions,
    // not as a system user, who bypasses every check
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_member_can_create_list_show_and_search_their_own_plan()
    {
        $as = fn () => $this->authenticateAs($this->regularUser, $this->partition->record_id);

        $create = $as()->postJson('/api/event-plans', ['title' => 'Member Gala', 'start_date' => now()->addDays(5)->format('Y-m-d')]);
        $create->assertStatus(201);
        $id = $create->json('result.event_plan.record_id');
        $this->assertDatabaseHas('event_plans', ['record_id' => $id, 'created_by' => $this->regularUser->record_id]);

        $this->assertContains($id, collect($as()->getJson('/api/event-plans')->assertStatus(200)->json('result.event_plans'))->pluck('record_id')->all());
        $as()->getJson("/api/event-plans/{$id}")->assertStatus(200)->assertJsonPath('result.event_plan.title', 'Member Gala');
        $this->assertContains($id, collect($as()->getJson('/api/event-plans/search?q=Gala')->assertStatus(200)->json('result.event_plans'))->pluck('record_id')->all());
        $as()->getJson('/api/event-plans/stats')->assertStatus(200)->assertJsonPath('result.total', 1);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_member_cannot_read_or_change_a_colleagues_private_plan()
    {
        // $this->eventPlan: private, created by another user (the system user)
        $as = fn () => $this->authenticateAs($this->regularUser, $this->partition->record_id);
        $id = $this->eventPlan->record_id;

        $this->assertNotContains($id, collect($as()->getJson('/api/event-plans')->json('result.event_plans'))->pluck('record_id')->all());
        $as()->getJson("/api/event-plans/{$id}")->assertStatus(404);
        $as()->getJson("/api/event-plans/{$id}/graph")->assertStatus(404);
        $as()->putJson("/api/event-plans/{$id}", ['title' => 'Hijacked'])->assertStatus(404);
        $as()->deleteJson("/api/event-plans/{$id}")->assertStatus(404);
        $as()->postJson("/api/event-plans/{$id}/seat-plans", ['name' => 'Sneaky'])->assertStatus(404);
        $this->assertDatabaseHas('event_plans', ['record_id' => $id, 'title' => 'Test Event', 'deleted' => false]);
        $this->assertSame(0, SeatPlan::where('event_plan_id', $id)->count());
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_member_can_read_but_not_change_a_colleagues_public_plan()
    {
        $this->eventPlan->update(['is_public' => true]);
        $as = fn () => $this->authenticateAs($this->regularUser, $this->partition->record_id);
        $id = $this->eventPlan->record_id;

        $as()->getJson("/api/event-plans/{$id}")->assertStatus(200);
        $as()->getJson("/api/event-plans/{$id}/seat-plans")->assertStatus(200);
        // the plan itself: owner or admin only (canWriteEventPlan answers 404)
        $as()->putJson("/api/event-plans/{$id}", ['title' => 'Hijacked'])->assertStatus(404);
        $as()->deleteJson("/api/event-plans/{$id}")->assertStatus(404);
        // its contents: a reader is refused with 403 (RequireEventPlanWriteAccess)
        $as()->postJson("/api/event-plans/{$id}/seat-plans", ['name' => 'Sneaky'])->assertStatus(403);
        $this->assertDatabaseHas('event_plans', ['record_id' => $id, 'title' => 'Test Event', 'deleted' => false]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_read_only_member_can_read_but_not_create_update_or_delete()
    {
        $this->eventPlan->update(['is_public' => true]);
        $as = fn () => $this->authenticateAs($this->readOnlyUser, $this->partition->record_id);
        $id = $this->eventPlan->record_id;

        $as()->getJson('/api/event-plans')->assertStatus(200);
        $as()->getJson("/api/event-plans/{$id}")->assertStatus(200);
        // the permission middleware: event-planning.create / .update / .delete are missing
        $as()->postJson('/api/event-plans', ['title' => 'Nope'])->assertStatus(403);
        $as()->putJson("/api/event-plans/{$id}", ['title' => 'Nope'])->assertStatus(403);
        $as()->deleteJson("/api/event-plans/{$id}")->assertStatus(403);
        $this->assertDatabaseMissing('event_plans', ['title' => 'Nope']);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_partition_member_without_event_planning_permissions_is_refused()
    {
        $outsider = IdentityUser::create([
            'record_id' => 'user-ep-noperm-01',
            'partition_id' => $this->partition->record_id,
            'username' => 'nopermuser',
            'email' => 'noperm@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $outsider->partitions()->attach($this->partition->record_id);
        $this->eventPlan->update(['is_public' => true]);

        $this->authenticateAs($outsider, $this->partition->record_id)->getJson('/api/event-plans')->assertStatus(403);
        $this->authenticateAs($outsider, $this->partition->record_id)->getJson("/api/event-plans/{$this->eventPlan->record_id}")->assertStatus(403);
    }

    // ============================================
    // VALIDATION TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('validation')]
    public function test_create_event_plan_requires_title()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson('/api/event-plans', [
                'description' => 'Test description',
                'start_date' => now()->addDays(30)->format('Y-m-d'),
            ]);

        $response->assertStatus(422);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('validation')]
    public function test_create_event_plan_validates_status()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson('/api/event-plans', [
                'title' => 'Test Event',
                'status' => 'invalid_status',
                'start_date' => now()->addDays(30)->format('Y-m-d'),
            ]);

        $response->assertStatus(422);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('validation')]
    public function test_update_event_plan_validates_end_date_after_start_date()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$this->eventPlan->record_id}", [
                'start_date' => now()->addDays(30)->format('Y-m-d'),
                'end_date' => now()->addDays(29)->format('Y-m-d'),
            ]);

        // Should reject invalid dates with 422 or 500 (error is logged)
        $this->assertTrue(
            in_array($response->status(), [422, 500]),
            "Expected 422 or 500, got {$response->status()}"
        );
    }

    // ============================================
    // FUNCTIONAL TESTS - CRUD
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_list_event_plans()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'value',
            'code',
            'result' => [
                'event_plans',
                'pagination' => [
                    'total',
                    'per_page',
                    'current_page',
                    'last_page',
                ],
            ],
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_create_event_plan()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson('/api/event-plans', [
                'title' => 'New Event Plan',
                'description' => 'Description of new event',
                'event_type' => 'conference',
                'status' => 'planning',
                'start_date' => now()->addDays(60)->format('Y-m-d'),
                'end_date' => now()->addDays(61)->format('Y-m-d'),
                'start_time' => '09:00',
                'end_time' => '17:00',
                'expected_guests' => 200,
                'is_public' => false,
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('event_plans', [
            'title' => 'New Event Plan',
            'partition_id' => $this->partition->record_id,
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_show_event_plan()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson("/api/event-plans/{$this->eventPlan->record_id}");

        $response->assertStatus(200);
        $response->assertJsonPath('result.event_plan.title', 'Test Event');
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_update_event_plan()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$this->eventPlan->record_id}", [
                'title' => 'Updated Event Title',
                'status' => 'active', // 'confirmed' was update's old list, retired 2026-11-29 (see EventPlanFieldValuesTest)
                'expected_guests' => 150,
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('event_plans', [
            'record_id' => $this->eventPlan->record_id,
            'title' => 'Updated Event Title',
            'status' => 'active',
            'expected_guests' => 150,
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_delete_event_plan()
    {
        $eventPlan = EventPlan::create([
            'record_id' => 'event-plan-to-delete',
            'partition_id' => $this->partition->record_id,
            'title' => 'Event to Delete',
            'status' => 'planning',
            'start_date' => now()->addDays(30),
            'created_by' => $this->systemUser->record_id,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->deleteJson("/api/event-plans/{$eventPlan->record_id}");

        $response->assertStatus(200);
        // soft deletes set the boolean `deleted`: assertSoftDeleted() checks a deleted_at column
        // this table does not have (SQLite read "deleted_at" as a string and passed, MySQL: 1054)
        $this->assertDatabaseHas('event_plans', ['record_id' => $eventPlan->record_id, 'deleted' => true]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_search_event_plans()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/search?q=Test');

        $response->assertStatus(200);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_get_statistics()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/stats');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'value',
            'code',
            'result' => [
                'total',
                'by_status',
                'by_type',
                'total_nodes',
                'upcoming',
            ],
        ]);
    }

    // ============================================
    // FILTER AND PAGINATION TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_filter_event_plans_by_status()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans?status=planning');

        $response->assertStatus(200);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_filter_event_plans_by_event_type()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans?event_type=wedding');

        $response->assertStatus(200);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_filter_event_plans_by_date_range()
    {
        $fromDate = now()->format('Y-m-d');
        $toDate = now()->addDays(60)->format('Y-m-d');

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson("/api/event-plans?from_date={$fromDate}&to_date={$toDate}");

        $response->assertStatus(200);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_pagination_works_correctly()
    {
        // Create additional event plans
        for ($i = 1; $i <= 25; $i++) {
            EventPlan::create([
                'record_id' => "event-plan-page-{$i}",
                'partition_id' => $this->partition->record_id,
                'title' => "Event {$i}",
                'status' => 'planning',
                'start_date' => now()->addDays($i),
                'created_by' => $this->systemUser->record_id,
            ]);
        }

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans?per_page=10&page=1');

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertCount(10, $data['result']['event_plans']);
    }

    // ============================================
    // NODE TESTS
    // ============================================

    /** A node must name a record that exists in the plan's partition (storeNode checks it). */
    protected function createPerson(string $id = 'person-test-01', ?string $partitionId = null): void
    {
        DB::table('people')->insert([
            'record_id' => $id,
            'first_name' => 'Node',
            'last_name' => 'Target',
            'partition_id' => $partitionId ?? $this->partition->record_id,
            'created_by' => $this->systemUser->record_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_add_node_to_event_plan()
    {
        $this->createPerson();
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/nodes", [
                'entity_type' => 'person',
                'entity_id' => 'person-test-01',
                'x' => 100,
                'y' => 100,
            ]);

        $response->assertStatus(201);
        $response->assertJsonStructure([
            'value',
            'code',
            'result' => [
                'node' => [
                    'record_id',
                    'entity_type',
                    'entity_id',
                    'x',
                    'y',
                ],
            ],
        ]);
        $this->assertDatabaseHas('event_plan_nodes', [
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-test-01',
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_cannot_add_duplicate_node()
    {
        $this->createPerson();
        EventPlanNode::create([
            'record_id' => 'node-test-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-test-01',
            'x' => 100,
            'y' => 100,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/nodes", [
                'entity_type' => 'person',
                'entity_id' => 'person-test-01',
            ]);

        $response->assertStatus(422);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_update_node()
    {
        $node = EventPlanNode::create([
            'record_id' => 'node-test-02',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-test-02',
            'x' => 100,
            'y' => 100,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$this->eventPlan->record_id}/nodes/{$node->record_id}", [
                'x' => 200,
                'y' => 300,
                'is_pinned' => true,
            ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'value',
            'code',
            'result' => [
                'node' => [
                    'record_id',
                    'x',
                    'y',
                    'is_pinned',
                ],
            ],
        ]);
        $this->assertDatabaseHas('event_plan_nodes', [
            'record_id' => $node->record_id,
            'x' => 200,
            'y' => 300,
            'is_pinned' => true,
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_delete_node()
    {
        $node = EventPlanNode::create([
            'record_id' => 'node-test-03',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-test-03',
            'x' => 100,
            'y' => 100,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->deleteJson("/api/event-plans/{$this->eventPlan->record_id}/nodes/{$node->record_id}");

        $response->assertStatus(200);
        // Soft delete means record still exists with deleted = true
        $this->assertDatabaseHas('event_plan_nodes', [
            'record_id' => $node->record_id,
            'deleted' => true,
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_cannot_add_node_to_other_partition_event_plan()
    {
        $otherEventPlan = EventPlan::create([
            'record_id' => 'event-plan-other-node-test',
            'partition_id' => $this->otherPartition->record_id,
            'title' => 'Other Event',
            'status' => 'planning',
            'start_date' => now()->addDays(30),
            'created_by' => $this->regularUser->record_id,
        ]);

        // regularUser can add their own person to their own plan ...
        $this->createPerson();
        DB::table('people')->where('record_id', 'person-test-01')->update(['created_by' => $this->regularUser->record_id]);
        $own = $this->memberPlan('event-plan-own-node');
        $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$own->record_id}/nodes", ['entity_type' => 'person', 'entity_id' => 'person-test-01'])
            ->assertStatus(201);

        // ... not to another partition's plan (404 from RequireEventPlanWriteAccess)
        $response = $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$otherEventPlan->record_id}/nodes", [
                'entity_type' => 'person',
                'entity_id' => 'person-test-01',
            ]);

        $response->assertStatus(404);
        $this->assertSame(0, EventPlanNode::where('event_plan_id', $otherEventPlan->record_id)->count());
    }

    // ============================================
    // CONNECTION TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_create_connection()
    {
        $node1 = EventPlanNode::create([
            'record_id' => 'node-conn-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-01',
            'x' => 100,
            'y' => 100,
        ]);

        $node2 = EventPlanNode::create([
            'record_id' => 'node-conn-02',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'place',
            'entity_id' => 'place-01',
            'x' => 300,
            'y' => 100,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/connections", [
                'from_node_id' => $node1->record_id,
                'to_node_id' => $node2->record_id,
                'relationship_type' => 'assigned_to',
            ]);

        $response->assertStatus(201);
        $response->assertJsonStructure([
            'value',
            'code',
            'result' => [
                'connection' => [
                    'record_id',
                    'from_node_id',
                    'to_node_id',
                ],
            ],
        ]);
        $this->assertDatabaseHas('event_plan_connections', [
            'event_plan_id' => $this->eventPlan->record_id,
            'from_node_id' => $node1->record_id,
            'to_node_id' => $node2->record_id,
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_delete_connection()
    {
        $node1 = EventPlanNode::create([
            'record_id' => 'node-del-conn-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-del-01',
            'x' => 100,
            'y' => 100,
        ]);

        $node2 = EventPlanNode::create([
            'record_id' => 'node-del-conn-02',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'place',
            'entity_id' => 'place-del-01',
            'x' => 300,
            'y' => 100,
        ]);

        $connection = EventPlanConnection::create([
            'record_id' => 'conn-to-delete',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'from_node_id' => $node1->record_id,
            'to_node_id' => $node2->record_id,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->deleteJson("/api/event-plans/{$this->eventPlan->record_id}/connections/{$connection->record_id}");

        $response->assertStatus(200);
        // Soft delete means record still exists with deleted = true
        $this->assertDatabaseHas('event_plan_connections', [
            'record_id' => $connection->record_id,
            'deleted' => true,
        ]);
    }

    // ============================================
    // SEAT PLAN TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_create_seat_plan()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans", [
                'name' => 'Main Seating',
                'description' => 'Main seating arrangement',
                'layout_type' => 'banquet',
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('seat_plans', [
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Main Seating',
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_add_table_to_seat_plan()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-table-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Test Seating',
            'layout_type' => 'banquet',
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/tables", [
                'name' => 'Table 1',
                'table_type' => 'round',
                'capacity' => 10,
                'x' => 100,
                'y' => 100,
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('seat_tables', [
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_assign_guest_to_seat()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-assign-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-assign-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
            'table_number' => 1,
            'table_type' => 'round',
            'capacity' => 10,
            'x' => 100,
            'y' => 100,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/assignments", [
                'seat_table_id' => $table->record_id,
                'seat_number' => 1,
                'guest_name' => 'John Doe',
                'rsvp_status' => 'confirmed',
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('seat_assignments', [
            'seat_table_id' => $table->record_id,
            'seat_number' => 1,
            'guest_name' => 'John Doe',
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('validation')]
    public function test_cannot_assign_to_seat_exceeding_capacity()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-capacity-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-capacity-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Small Table',
            'table_number' => 1,
            'table_type' => 'round',
            'capacity' => 4,
            'x' => 100,
            'y' => 100,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/assignments", [
                'seat_table_id' => $table->record_id,
                'seat_number' => 10,
                'guest_name' => 'John Doe',
            ]);

        $response->assertStatus(422);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('validation')]
    public function test_cannot_assign_to_already_taken_seat()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-taken-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-taken-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
            'table_number' => 1,
            'table_type' => 'round',
            'capacity' => 10,
            'x' => 100,
            'y' => 100,
        ]);

        // Create first assignment
        SeatAssignment::create([
            'record_id' => 'seat-assignment-taken-test',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'seat_number' => 1,
            'guest_name' => 'Jane Doe',
        ]);

        // Try to assign same seat
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/assignments", [
                'seat_table_id' => $table->record_id,
                'seat_number' => 1,
                'guest_name' => 'John Doe',
            ]);

        $response->assertStatus(422);
    }

    // ============================================
    // GRAPH DATA TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_get_graph_data()
    {
        // Create some nodes and connections
        $node1 = EventPlanNode::create([
            'record_id' => 'node-graph-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-graph-01',
            'x' => 100,
            'y' => 100,
        ]);

        $node2 = EventPlanNode::create([
            'record_id' => 'node-graph-02',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'place',
            'entity_id' => 'place-graph-01',
            'x' => 300,
            'y' => 100,
        ]);

        EventPlanConnection::create([
            'record_id' => 'conn-graph-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'from_node_id' => $node1->record_id,
            'to_node_id' => $node2->record_id,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson("/api/event-plans/{$this->eventPlan->record_id}/graph");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'value',
            'code',
            'result' => [
                'nodes',
                'connections',
                'drawings',
            ],
        ]);
    }

    // ============================================
    // BATCH OPERATIONS TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_bulk_add_nodes()
    {
        // (places is not installed in this test app, so all three are people)
        foreach (['person-bulk-01', 'person-bulk-02', 'person-bulk-03'] as $id) {
            $this->createPerson($id);
        }
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/nodes/bulk", [
                'nodes' => [
                    ['entity_type' => 'person', 'entity_id' => 'person-bulk-01'],
                    ['entity_type' => 'person', 'entity_id' => 'person-bulk-02'],
                    ['entity_type' => 'person', 'entity_id' => 'person-bulk-03'],
                ],
            ]);

        $response->assertStatus(201);
        $data = $response->json();
        $this->assertEquals(3, $data['result']['created']);
    }

    /**
     * A regular user may link their own, public or shared records, not a colleague's private
     * one (canLinkEntity is private; called directly so the rule itself is pinned).
     */
    #[Test]
    public function test_link_rule_for_a_regular_user_owner_public_shared_private()
    {
        $check = new \ReflectionMethod(\NewSolari\EventPlanning\Controllers\EventPlanningController::class, 'canLinkEntity');
        $controller = app(\NewSolari\EventPlanning\Controllers\EventPlanningController::class);
        $user = $this->regularUser->fresh();
        $p = $this->partition->record_id;

        $this->createPerson('person-private-other');                  // created by the system user
        DB::table('people')->where('record_id', 'person-private-other')->update(['is_public' => false]);
        $this->createPerson('person-own');
        DB::table('people')->where('record_id', 'person-own')->update(['created_by' => $user->record_id]);
        $this->createPerson('person-shared');
        DB::table('record_shares')->insert([
            'record_id' => 'share-01', 'shareable_type' => 'person', 'shareable_id' => 'person-shared',
            'shared_with_user_id' => $user->record_id, 'permission' => 'read', 'shared_by' => $this->systemUser->record_id,
            'partition_id' => $p, 'created_by' => $this->systemUser->record_id, 'deleted' => 0,
        ]);

        $this->assertTrue($check->invoke($controller, 'person', 'person-own', $p, $user), 'own');
        $this->assertTrue($check->invoke($controller, 'person', 'person-shared', $p, $user), 'shared');
        $this->assertFalse($check->invoke($controller, 'person', 'person-private-other', $p, $user), 'private, not shared');
    }

    /**
     * Bulk add went around storeNode's check: any id was accepted, and nodes resolve and
     * display the record, so another partition's (or a missing) record must be refused here too.
     */
    #[Test]
    public function test_bulk_add_refuses_records_outside_the_plan_partition()
    {
        $this->createPerson('person-bulk-ok');
        $this->createPerson('person-bulk-foreign', 'partition-not-this-one');

        foreach (['other partition' => 'person-bulk-foreign', 'missing' => 'person-bulk-nope'] as $case => $bad) {
            $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
                ->postJson("/api/event-plans/{$this->eventPlan->record_id}/nodes/bulk", [
                    'nodes' => [
                        ['entity_type' => 'person', 'entity_id' => 'person-bulk-ok'],
                        ['entity_type' => 'person', 'entity_id' => $bad],
                    ],
                ]);
            $this->assertSame(404, $response->status(), $case);
        }
        $this->assertSame(0, EventPlanNode::where('event_plan_id', $this->eventPlan->record_id)->count(), 'all or nothing');
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_batch_update_positions()
    {
        $node1 = EventPlanNode::create([
            'record_id' => 'node-batch-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-batch-pos-01',
            'x' => 100,
            'y' => 100,
        ]);

        $node2 = EventPlanNode::create([
            'record_id' => 'node-batch-02',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'place',
            'entity_id' => 'place-batch-pos-01',
            'x' => 200,
            'y' => 200,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$this->eventPlan->record_id}/nodes/positions", [
                'positions' => [
                    ['node_id' => $node1->record_id, 'x' => 500, 'y' => 500],
                    ['node_id' => $node2->record_id, 'x' => 600, 'y' => 600],
                ],
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('event_plan_nodes', [
            'record_id' => $node1->record_id,
            'x' => 500,
            'y' => 500,
        ]);
        $this->assertDatabaseHas('event_plan_nodes', [
            'record_id' => $node2->record_id,
            'x' => 600,
            'y' => 600,
        ]);
    }

    // ============================================
    // EDGE CASES
    // ============================================

    /**
     * 0 characters: core's rule for every search route (the owner's answer 9) is a 400 "Search term
     * is required" for a blank term (absent, empty or only whitespace). This type-ahead had a rule
     * of its own until wave 6 (A-62): under 2 characters, blank included, it answered 200 [].
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('edge_case')]
    public function test_search_with_a_blank_term_is_refused()
    {
        foreach (['/api/event-plans/search', '/api/event-plans/search?q=', '/api/event-plans/search?q='.urlencode('   ')] as $url) {
            $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)->getJson($url);

            $response->assertStatus(400);
            $this->assertSame('Search term is required', $response->json('result'), $url);
        }
    }

    /**
     * 1 and 2 characters: any term that is not blank searches (A-62: a one-character term
     * answered 200 [] whatever matched). "Test Event" (setUp) has no "z"; the plan below has.
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('edge_case')]
    #[\PHPUnit\Framework\Attributes\DataProvider('shortSearchTerms')]
    public function test_search_with_a_short_term_finds_what_matches(string $term)
    {
        EventPlan::create([
            'record_id' => 'event-plan-zq-01',
            'partition_id' => $this->partition->record_id,
            'title' => 'Zq gala',
            'event_type' => 'party',
            'status' => 'planning',
            'start_date' => now()->addDays(30),
            'is_public' => false,
            'created_by' => $this->systemUser->record_id,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/search?q='.urlencode($term));

        $response->assertStatus(200);
        $this->assertSame(['event-plan-zq-01'], collect($response->json('result.event_plans'))->pluck('record_id')->all());
    }

    /** @return array<string, array{0: string}> */
    public static function shortSearchTerms(): array
    {
        return ['1 character' => ['z'], '2 characters' => ['zQ'], '1 character, padded' => [' Z ']];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('edge_case')]
    public function test_show_non_existent_event_plan_returns_404()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/non-existent-id');

        $response->assertStatus(404);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('edge_case')]
    public function test_deleting_node_also_deletes_associated_connections()
    {
        $node1 = EventPlanNode::create([
            'record_id' => 'node-cascade-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'person',
            'entity_id' => 'person-cascade-01',
            'x' => 100,
            'y' => 100,
        ]);

        $node2 = EventPlanNode::create([
            'record_id' => 'node-cascade-02',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'entity_type' => 'place',
            'entity_id' => 'place-cascade-01',
            'x' => 300,
            'y' => 100,
        ]);

        $connection = EventPlanConnection::create([
            'record_id' => 'conn-cascade-01',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'from_node_id' => $node1->record_id,
            'to_node_id' => $node2->record_id,
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->deleteJson("/api/event-plans/{$this->eventPlan->record_id}/nodes/{$node1->record_id}");

        $response->assertStatus(200);
        // Cascade delete may delete or soft-delete the connection
        // Check that the connection is either missing or soft-deleted
        $this->assertTrue(
            !EventPlanConnection::where('record_id', $connection->record_id)->exists() ||
            EventPlanConnection::withDeleted()->where('record_id', $connection->record_id)->where('deleted', true)->exists(),
            'Connection should be deleted or soft-deleted'
        );
    }

    // ============================================
    // SECURITY TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    public function test_sort_by_uses_whitelist_to_prevent_sql_injection()
    {
        // Create event plans with known dates
        EventPlan::create([
            'record_id' => 'ep-sort-test-01',
            'partition_id' => $this->partition->record_id,
            'title' => 'Sort Test Event 1',
            'start_date' => '2025-01-01',
            'status' => 'planning',
            'event_type' => 'conference',
            'created_by' => $this->systemUser->record_id,
        ]);

        EventPlan::create([
            'record_id' => 'ep-sort-test-02',
            'partition_id' => $this->partition->record_id,
            'title' => 'Sort Test Event 2',
            'start_date' => '2025-01-15',
            'status' => 'planning',
            'event_type' => 'meeting',
            'created_by' => $this->systemUser->record_id,
        ]);

        // Test with malicious sort_by value - should fallback to default (start_date)
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans?sort_by=record_id;DROP TABLE event_plans--');

        // Should not cause SQL error - falls back to safe column
        $response->assertStatus(200);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    public function test_sort_dir_is_sanitized()
    {
        // Test with malicious sort_dir value - should fallback to 'desc'
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans?sort_dir=DROP TABLE event_plans');

        // Should not cause SQL error
        $response->assertStatus(200);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    public function test_search_with_special_characters_does_not_cause_errors()
    {
        // Create event plans with special characters in title
        EventPlan::create([
            'record_id' => 'ep-like-test-01',
            'partition_id' => $this->partition->record_id,
            'title' => 'ABC_Conference',  // Contains underscore (LIKE wildcard)
            'start_date' => now()->format('Y-m-d'),
            'status' => 'planning',
            'event_type' => 'conference',
            'created_by' => $this->systemUser->record_id,
        ]);

        EventPlan::create([
            'record_id' => 'ep-like-test-02',
            'partition_id' => $this->partition->record_id,
            'title' => 'ABC%Conference',  // Contains percent (LIKE wildcard)
            'start_date' => now()->format('Y-m-d'),
            'status' => 'planning',
            'event_type' => 'conference',
            'created_by' => $this->systemUser->record_id,
        ]);

        // Search with special LIKE characters - should not cause SQL errors
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/search?q=%25%25');

        $response->assertStatus(200);

        // Search with underscore - should not cause SQL errors
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/search?q=test_value');

        $response->assertStatus(200);

        // Search with backslash - should not cause SQL errors
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans/search?q=test\\\\value');

        $response->assertStatus(200);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    public function test_valid_sort_columns_work_correctly()
    {
        // Test that valid sort columns work
        $validColumns = ['start_date', 'end_date', 'title', 'status', 'event_type', 'expected_guests'];

        foreach ($validColumns as $column) {
            $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
                ->getJson("/api/event-plans?sort_by={$column}&sort_dir=asc");

            $response->assertStatus(200);
        }
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('security')]
    public function test_invalid_sort_column_falls_back_to_default()
    {
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson('/api/event-plans?sort_by=invalid_column');

        // Should return 200 with default sorting (start_date)
        $response->assertStatus(200);
    }

    // ============================================
    // SEAT POSITION TESTS
    // ============================================

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_update_seat_position()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-position-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Position Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-position-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
            'table_type' => 'round',
            'capacity' => 10,
            'width' => 100,
            'height' => 100,
            'x' => 100,
            'y' => 100,
        ]);

        $assignment = SeatAssignment::create([
            'record_id' => 'seat-assignment-position-test',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'guest_name' => 'John Doe',
            'seat_number' => 1,
            'rsvp_status' => 'confirmed',
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/assignments/{$assignment->record_id}/position", [
                'seat_x' => 75.5,
                'seat_y' => 25.5,
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('seat_assignments', [
            'record_id' => $assignment->record_id,
            'seat_x' => 75.5,
            'seat_y' => 25.5,
            'custom_position' => true,
        ]);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_reset_seat_position()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-reset-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Reset Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-reset-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
            'table_type' => 'round',
            'capacity' => 8,
            'width' => 100,
            'height' => 100,
            'x' => 100,
            'y' => 100,
        ]);

        $assignment = SeatAssignment::create([
            'record_id' => 'seat-assignment-reset-test',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'guest_name' => 'Jane Doe',
            'seat_number' => 1,
            'seat_x' => 999,
            'seat_y' => 999,
            'custom_position' => true,
            'rsvp_status' => 'confirmed',
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/assignments/{$assignment->record_id}/reset-position");

        $response->assertStatus(200);

        $assignment->refresh();
        $this->assertFalse($assignment->custom_position);
        $this->assertNotEquals(999, $assignment->seat_x);
        $this->assertNotEquals(999, $assignment->seat_y);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_get_table_with_resolved_seat_positions()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-resolved-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Resolved Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-resolved-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
            'table_type' => 'round',
            'capacity' => 4,
            'width' => 100,
            'height' => 100,
            'x' => 100,
            'y' => 100,
        ]);

        SeatAssignment::create([
            'record_id' => 'seat-assignment-resolved-1',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'guest_name' => 'Guest 1',
            'seat_number' => 1,
            'rsvp_status' => 'confirmed',
        ]);

        SeatAssignment::create([
            'record_id' => 'seat-assignment-resolved-2',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'guest_name' => 'Guest 2',
            'seat_number' => 2,
            'seat_x' => 80,
            'seat_y' => 30,
            'custom_position' => true,
            'rsvp_status' => 'pending',
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->getJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/tables/{$table->record_id}/seats");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'value',
            'code',
            'result' => [
                'table',
                'seat_positions' => [
                    '*' => ['seat_number', 'x', 'y', 'is_custom', 'assignment'],
                ],
            ],
        ]);

        $data = $response->json();
        $positions = $data['result']['seat_positions'];

        // Should have 4 positions for 4 capacity
        $this->assertCount(4, $positions);

        // Seat 2 should have custom position
        $seat2 = collect($positions)->firstWhere('seat_number', 2);
        $this->assertTrue($seat2['is_custom']);
        $this->assertEquals(80, $seat2['x']);
        $this->assertEquals(30, $seat2['y']);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_can_apply_preset_positions_to_table()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-preset-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Preset Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-preset-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
            'table_type' => 'round',
            'capacity' => 4,
            'width' => 100,
            'height' => 100,
            'x' => 100,
            'y' => 100,
        ]);

        // Create assignments with custom positions
        $assignment1 = SeatAssignment::create([
            'record_id' => 'seat-assignment-preset-1',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'guest_name' => 'Guest 1',
            'seat_number' => 1,
            'seat_x' => 999,
            'seat_y' => 999,
            'custom_position' => true,
            'rsvp_status' => 'confirmed',
        ]);

        $assignment2 = SeatAssignment::create([
            'record_id' => 'seat-assignment-preset-2',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'guest_name' => 'Guest 2',
            'seat_number' => 2,
            'seat_x' => 888,
            'seat_y' => 888,
            'custom_position' => true,
            'rsvp_status' => 'pending',
        ]);

        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->postJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/tables/{$table->record_id}/apply-preset");

        $response->assertStatus(200);

        // Refresh and check positions were reset
        $assignment1->refresh();
        $assignment2->refresh();

        $this->assertFalse($assignment1->custom_position);
        $this->assertFalse($assignment2->custom_position);
        $this->assertNotEquals(999, $assignment1->seat_x);
        $this->assertNotEquals(888, $assignment2->seat_x);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('validation')]
    public function test_update_seat_position_requires_coordinates()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-validation-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Validation Test Seating',
            'layout_type' => 'banquet',
        ]);

        $table = SeatTable::create([
            'record_id' => 'seat-table-validation-test',
            'partition_id' => $this->partition->record_id,
            'seat_plan_id' => $seatPlan->record_id,
            'name' => 'Table 1',
            'table_type' => 'round',
            'capacity' => 10,
            'width' => 100,
            'height' => 100,
            'x' => 100,
            'y' => 100,
        ]);

        $assignment = SeatAssignment::create([
            'record_id' => 'seat-assignment-validation-test',
            'partition_id' => $this->partition->record_id,
            'seat_table_id' => $table->record_id,
            'guest_name' => 'Test Guest',
            'seat_number' => 1,
            'rsvp_status' => 'confirmed',
        ]);

        // Test missing seat_x
        $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/assignments/{$assignment->record_id}/position", [
                'seat_y' => 25.5,
            ]);

        $response->assertStatus(422);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('authorization')]
    public function test_cannot_update_seat_position_in_other_partition()
    {
        $otherEventPlan = EventPlan::create([
            'record_id' => 'event-plan-other-pos-test',
            'partition_id' => $this->otherPartition->record_id,
            'title' => 'Other Partition Event',
            'status' => 'planning',
            'created_by' => $this->regularUser->record_id,
        ]);

        $otherSeatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-other-pos-test',
            'partition_id' => $this->otherPartition->record_id,
            'event_plan_id' => $otherEventPlan->record_id,
            'name' => 'Other Seating',
            'layout_type' => 'banquet',
        ]);

        $otherTable = SeatTable::create([
            'record_id' => 'seat-table-other-pos-test',
            'partition_id' => $this->otherPartition->record_id,
            'seat_plan_id' => $otherSeatPlan->record_id,
            'name' => 'Other Table',
            'table_type' => 'round',
            'capacity' => 10,
            'width' => 100,
            'height' => 100,
            'x' => 100,
            'y' => 100,
        ]);

        $otherAssignment = SeatAssignment::create([
            'record_id' => 'seat-assignment-other-pos-test',
            'partition_id' => $this->otherPartition->record_id,
            'seat_table_id' => $otherTable->record_id,
            'guest_name' => 'Other Guest',
            'seat_number' => 1,
            'rsvp_status' => 'confirmed',
        ]);

        // regularUser can move a seat on their own plan ...
        $own = $this->memberPlan('event-plan-own-pos');
        $ownSeatPlan = SeatPlan::create([
            'partition_id' => $this->partition->record_id, 'event_plan_id' => $own->record_id,
            'name' => 'Own Seating', 'layout_type' => 'banquet',
        ]);
        $ownTable = SeatTable::create([
            'partition_id' => $this->partition->record_id, 'seat_plan_id' => $ownSeatPlan->record_id, 'name' => 'Own Table',
            'table_type' => 'round', 'capacity' => 10, 'width' => 100, 'height' => 100, 'x' => 100, 'y' => 100,
        ]);
        $ownAssignment = SeatAssignment::create([
            'partition_id' => $this->partition->record_id, 'seat_table_id' => $ownTable->record_id,
            'guest_name' => 'Own Guest', 'seat_number' => 1, 'rsvp_status' => 'confirmed',
        ]);
        $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$own->record_id}/seat-plans/{$ownSeatPlan->record_id}/assignments/{$ownAssignment->record_id}/position", [
                'seat_x' => 10.5,
                'seat_y' => 20.5,
            ])
            ->assertStatus(200);

        // ... not on another partition's plan (404 from RequireEventPlanWriteAccess)
        $response = $this->authenticateAs($this->regularUser, $this->partition->record_id)
            ->putJson("/api/event-plans/{$otherEventPlan->record_id}/seat-plans/{$otherSeatPlan->record_id}/assignments/{$otherAssignment->record_id}/position", [
                'seat_x' => 75.5,
                'seat_y' => 25.5,
            ]);

        $response->assertStatus(404);
        $this->assertNull($otherAssignment->fresh()->seat_x);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('functional')]
    public function test_seat_positions_for_different_table_types()
    {
        $seatPlan = SeatPlan::create([
            'record_id' => 'seat-plan-types-test',
            'partition_id' => $this->partition->record_id,
            'event_plan_id' => $this->eventPlan->record_id,
            'name' => 'Types Test Seating',
            'layout_type' => 'banquet',
        ]);

        $tableTypes = ['round', 'rectangular', 'square'];

        foreach ($tableTypes as $index => $type) {
            $table = SeatTable::create([
                'record_id' => "seat-table-type-{$type}-test",
                'partition_id' => $this->partition->record_id,
                'seat_plan_id' => $seatPlan->record_id,
                'name' => "Table {$type}",
                'table_type' => $type,
                'capacity' => 8,
                'width' => 100,
                'height' => $type === 'rectangular' ? 60 : 100,
                'x' => 100 + ($index * 150),
                'y' => 100,
            ]);

            $response = $this->authenticateAs($this->systemUser, $this->partition->record_id)
                ->getJson("/api/event-plans/{$this->eventPlan->record_id}/seat-plans/{$seatPlan->record_id}/tables/{$table->record_id}/seats");

            $response->assertStatus(200);

            $data = $response->json();
            $positions = $data['result']['seat_positions'];

            // Should have 8 positions for 8 capacity
            $this->assertCount(8, $positions, "Table type {$type} should have 8 seat positions");

            // All positions should have valid coordinates
            foreach ($positions as $pos) {
                $this->assertArrayHasKey('seat_number', $pos);
                $this->assertArrayHasKey('x', $pos);
                $this->assertArrayHasKey('y', $pos);
                $this->assertArrayHasKey('is_custom', $pos);
            }
        }
    }
}
