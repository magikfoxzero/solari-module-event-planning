<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * GET /api/event-plans read its filters unchecked: ?search[]=x reached escapeLikePattern(string)
 * and ?sort_dir[]=x strtolower() as arrays, TypeErrors that catch (\Exception) does not catch, so
 * a 500 (reproduced 2026-11-29); ?from_date[]=x went to whereDate(). The filters are validated
 * now: a malformed one is a 422 naming it, and the well-formed ones filter as before.
 */
class EventPlanListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-lf', 'name' => 'LF', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-lf', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-lf-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-lf-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'eplfplanner', 'email' => 'eplfplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    public function test_a_malformed_filter_is_a_422_not_a_500(): void
    {
        $queries = ['search[]=x', 'sort_dir[]=x', 'sort_by[]=x', 'status[]=x', 'event_type[]=x', 'from_date[]=x',
            'to_date[]=x', 'per_page[]=1', 'from_date=not-a-date', 'per_page=abc', 'per_page=0'];
        $statuses = [];
        foreach ($queries as $query) {
            $response = $this->as()->getJson("/api/event-plans?{$query}");
            $statuses[$query] = $response->status();
            if ($response->status() === 422) {
                // handleValidationException() answers with the first message, which names the field
                $field = str_replace('_', ' ', strtok($query, '[='));
                $this->assertStringContainsString($field, (string) $response->json('result'), $query);
            }
        }

        $this->assertSame(array_fill_keys($queries, 422), $statuses);
    }

    public function test_the_filters_still_filter(): void
    {
        foreach ([['Harbour gala', '2026-12-10', 'active'], ['Winter fair', '2026-12-20', 'planning']] as [$title, $date, $status]) {
            $this->as()->postJson('/api/event-plans', ['title' => $title, 'start_date' => $date, 'status' => $status])->assertStatus(201);
        }
        $titles = fn (string $query): array => array_column($this->as()->getJson("/api/event-plans?{$query}")->assertOk()->json('result.event_plans'), 'title');

        $this->assertSame(['Harbour gala'], $titles('search=harbour'));
        $this->assertSame(['Winter fair'], $titles('status=planning'));
        $this->assertSame(['Harbour gala', 'Winter fair'], $titles('status=all&sort_by=start_date&sort_dir=asc'));
        $this->assertSame(['Winter fair', 'Harbour gala'], $titles('sort_by=start_date'));
        $this->assertSame(['Winter fair'], $titles('from_date=2026-12-15'));
        $this->assertSame(['Harbour gala'], $titles('to_date=2026-12-15'));
        $this->assertSame(['Harbour gala', 'Winter fair'], $titles('search=&status=&sort_by=nonsense&sort_dir=asc'));

        $page = $this->as()->getJson('/api/event-plans?per_page=1')->assertOk();
        $this->assertCount(1, $page->json('result.event_plans'));
        $this->assertSame(2, $page->json('result.pagination.total'));
        $this->assertSame(100, $this->as()->getJson('/api/event-plans?per_page=500')->assertOk()->json('result.pagination.per_page'));
    }
}
