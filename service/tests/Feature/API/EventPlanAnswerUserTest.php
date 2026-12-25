<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Whose answer successResponse() prepares: the request's authenticated user (the attribute the
 * authentication sets), and only a user who is not a system user has the answer walked by
 * LinkedRecords::hideUnreadable(), which loads every guest's person to check it. A system user's seat plan
 * list therefore carries what the list loads (tables and guests; a walk-in has no person key),
 * while a member's carries person: null on a walk-in.
 * (Pins the present shape; the difference between the two is noted for the owner.)
 */
class EventPlanAnswerUserTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $member;

    private IdentityUser $root;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-aus', 'name' => 'Answers', 'is_active' => true]);
        foreach (['member' => false, 'root' => true] as $name => $system) {
            $user = IdentityUser::create([
                'record_id' => "user-ep-aus-{$name}",
                'partition_id' => $this->partition->record_id,
                'username' => "epaus{$name}",
                'email' => "epaus{$name}@example.com",
                'password_hash' => 'password',
                'is_active' => true,
            ]);
            $user->partitions()->attach($this->partition->record_id);
            if ($system) {
                $user->setSystemUser(true);
            }
            $this->{$name} = $user;
        }
        $group = Group::create(['record_id' => 'group-ep-aus', 'name' => 'Readers', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        $permission = Permission::create([
            'record_id' => 'perm-ep-aus-read',
            'name' => 'event-planning.read',
            'permission_type' => 'Read',
            'entity_type' => 'EventPlan',
            'partition_id' => $this->partition->record_id,
            'plugin_id' => 'event-planning-meta-app',
        ]);
        $group->assignPermission($permission->record_id);
        $group->addUser($this->member->record_id);
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(),
            'partition_id' => $this->partition->record_id,
            'title' => 'Plan',
            'status' => 'planning',
            'is_public' => false,
            'created_by' => $this->member->record_id,
        ]);
        $seatPlan = SeatPlan::create(['partition_id' => $this->partition->record_id, 'event_plan_id' => $this->plan->record_id, 'name' => 'Seating', 'layout_type' => 'banquet']);
        $table = SeatTable::create(['partition_id' => $this->partition->record_id, 'seat_plan_id' => $seatPlan->record_id, 'name' => 'T', 'table_type' => 'round', 'capacity' => 4, 'table_number' => 1, 'x' => 1, 'y' => 1, 'width' => 120, 'height' => 120, 'rotation' => 0, 'color' => '#e5e7eb']);
        SeatAssignment::create(['partition_id' => $this->partition->record_id, 'seat_table_id' => $table->record_id, 'seat_number' => 1, 'guest_name' => 'Walk-in', 'rsvp_status' => 'pending']);
    }

    /** @param array<string, mixed> $answer @return array<string, mixed> */
    private function walkIn(array $answer): array
    {
        return $answer['result']['seat_plans'][0]['tables'][0]['assignments'][0];
    }

    #[Test]
    public function test_a_system_users_seat_plan_list_is_not_walked_and_a_members_is(): void
    {
        $url = "/api/event-plans/{$this->plan->record_id}/seat-plans";

        $asRoot = $this->authenticateAs($this->root, $this->partition->record_id)->getJson($url)->assertOk()->json();
        $this->assertSame('Walk-in', $this->walkIn($asRoot)['guest_name']);
        $this->assertArrayNotHasKey('person', $this->walkIn($asRoot), 'a system user\'s list is not walked');

        $asMember = $this->authenticateAs($this->member, $this->partition->record_id)->getJson($url)->assertOk()->json();
        $this->assertArrayHasKey('person', $this->walkIn($asMember), 'a member\'s list is walked');
        $this->assertNull($this->walkIn($asMember)['person']);
    }

    #[Test]
    public function test_the_answer_is_prepared_for_the_requests_user_not_the_guards(): void
    {
        // The action called directly: the request's user (a system user) and the default guard's
        // user (a member) differ, which the authentication middleware never lets happen.
        $request = Request::create("/api/event-plans/{$this->plan->record_id}/seat-plans", 'GET');
        $request->attributes->set('authenticated_user', $this->root);
        $request->attributes->set('partition_id', $this->partition->record_id);
        $this->app->instance('request', $request);
        Auth::setUser($this->member);

        $answer = app(EventPlanningController::class)->listSeatPlans($request, $this->plan->record_id)->getData(true);

        $this->assertSame('Walk-in', $this->walkIn($answer)['guest_name']);
        $this->assertArrayNotHasKey('person', $this->walkIn($answer), 'prepared for the request\'s user (a system user)');
    }
}
