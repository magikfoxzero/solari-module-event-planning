<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Controllers\EventPlanningController;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Which plans a caller sees (EventPlanningController::applyAccessControl(), escapeLikePattern();
 * MUT8-INV, 2026-12-08: mutation testing found these rules unchecked):
 *
 * - the list and the search show a member her own plans, public plans and plans shared with her
 *   by a live share (not deleted, not expired); not a colleague's private plan, nor one whose
 *   share is deleted or expired;
 * - a search term is matched literally: % and _ are no wildcards, and the escape character is
 *   escaped itself.
 */
class EventPlanListVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-lor';

    private IdentityUser $member;

    private IdentityUser $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'LOR', 'is_active' => true]);
        $planners = Group::create(['record_id' => 'group-ep-lor', 'name' => 'Planners', 'partition_id' => self::P, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $planners->assignPermission(Permission::create([
                'record_id' => "perm-ep-lor-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan', 'partition_id' => self::P,
                'plugin_id' => 'event-planning-meta-app',
            ])->record_id);
        }
        $this->member = $this->user('member');
        $this->colleague = $this->user('colleague');
        $planners->addUser($this->member->record_id);
        $planners->addUser($this->colleague->record_id);
    }

    private function user(string $name): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-lor-{$name}", 'partition_id' => self::P,
            'username' => "eplor{$name}", 'email' => "eplor{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach(self::P);

        return $user;
    }

    private function plan(string $title, IdentityUser $creator, bool $public = false): EventPlan
    {
        return EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => self::P, 'title' => $title, 'status' => 'planning',
            'is_public' => $public, 'created_by' => $creator->record_id,
        ]);
    }

    private function share(EventPlan $plan, IdentityUser $with, bool $deleted = false, ?\DateTimeInterface $expiresAt = null): void
    {
        DB::table('record_shares')->insert([
            'record_id' => (string) Str::uuid(), 'shareable_type' => $plan->getMorphClass(), 'shareable_id' => $plan->record_id,
            'shared_with_user_id' => $with->record_id, 'permission' => 'read', 'shared_by' => $this->colleague->record_id,
            'partition_id' => self::P, 'created_by' => $this->colleague->record_id, 'deleted' => $deleted ? 1 : 0,
            'expires_at' => $expiresAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return list<string> sorted titles of a list or search response's event_plans */
    private function titles(IdentityUser $user, string $uri): array
    {
        $titles = array_column($this->authenticateAs($user, self::P)->getJson($uri)->assertOk()->json('result.event_plans'), 'title');
        sort($titles);

        return $titles;
    }

    #[Test]
    public function test_the_list_and_search_show_own_public_and_live_shared_plans_only(): void
    {
        $this->plan('Member own', $this->member);
        $this->plan('Colleague public', $this->colleague, true);
        $this->plan('Colleague private', $this->colleague);
        $this->share($this->plan('Colleague shared', $this->colleague), $this->member);
        $this->share($this->plan('Colleague shared until later', $this->colleague), $this->member, false, now()->addDay());
        $this->share($this->plan('Colleague share deleted', $this->colleague), $this->member, true);
        $this->share($this->plan('Colleague share expired', $this->colleague), $this->member, false, now()->subDay());

        $this->assertSame(
            ['Colleague public', 'Colleague shared', 'Colleague shared until later', 'Member own'],
            $this->titles($this->member, '/api/event-plans')
        );
        $this->assertSame(
            ['Colleague public', 'Colleague shared', 'Colleague shared until later'],
            $this->titles($this->member, '/api/event-plans/search?q=Colleague')
        );
        // the colleague's own list has all of his
        $this->assertCount(6, $this->titles($this->colleague, '/api/event-plans/search?q=Colleague'));
    }

    #[Test]
    public function test_a_search_term_is_matched_literally(): void
    {
        $this->plan('Alpha', $this->member);
        $this->plan('Beta', $this->member);

        foreach (['%', '_'] as $term) {
            $this->assertSame([], $this->titles($this->member, '/api/event-plans/search?q='.rawurlencode($term)), "search {$term}");
            $this->assertSame([], $this->titles($this->member, '/api/event-plans?search='.rawurlencode($term)), "list search {$term}");
        }

        // the escape character first, then the wildcards (MySQL's LIKE escapes with a backslash)
        $escape = new \ReflectionMethod(EventPlanningController::class, 'escapeLikePattern');
        $this->assertSame('C:\\\\50\\%\\_x', $escape->invoke(app(EventPlanningController::class), 'C:\\50%_x'));
    }
}
