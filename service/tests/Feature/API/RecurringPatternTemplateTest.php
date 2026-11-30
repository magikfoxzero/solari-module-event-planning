<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * event_template is optional (StoreRecurringPatternRequest and the model say nullable, the SPA's
 * input type marks it optional, and every reader treats a missing one as "no overrides": events
 * named after the pattern, all day, type 'other'), but the column is NOT NULL, so creating a
 * pattern without it — or updating it to null — was a 500 (reproduced 2026-11-29). A missing or
 * null template is now stored as the empty template.
 */
class RecurringPatternTemplateTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-rpt', 'name' => 'RPT', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-rpt', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-rpt-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-rpt-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'eprptplanner', 'email' => 'eprptplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    private function plan(): string
    {
        $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-10']);
        $response->assertStatus(201);

        return $response->json('result.event_plan.record_id');
    }

    public function test_a_pattern_without_an_event_template_is_created_with_the_empty_template(): void
    {
        $id = $this->plan();

        $response = $this->as()->postJson("/api/event-plans/{$id}/recurring-patterns", [
            'name' => 'Standup', 'recurrence_type' => 'weekly', 'start_date' => '2026-12-10',
        ]);
        $this->assertSame(201, $response->status(), 'no event_template: '.$response->getContent());
        $patternId = $response->json('result.pattern.record_id');
        $this->assertSame([], RecurringEventPattern::find($patternId)->event_template);
        $this->assertSame('[]', DB::table('recurring_event_patterns')->where('record_id', $patternId)->value('event_template'));

        // an explicit null is the same
        $response = $this->as()->postJson("/api/event-plans/{$id}/recurring-patterns", [
            'name' => 'Retro', 'recurrence_type' => 'monthly', 'start_date' => '2026-12-10', 'event_template' => null,
        ]);
        $this->assertSame(201, $response->status(), 'event_template null: '.$response->getContent());

        // the empty template means "no overrides": occurrences are named after the pattern
        $preview = $this->as()->getJson("/api/event-plans/{$id}/recurring-patterns/{$patternId}/preview?limit=2");
        $preview->assertOk();
        $this->assertSame(['Standup', 'Standup'], array_column($preview->json('result.instances'), 'title'));
        $this->assertSame([null, null], array_column($preview->json('result.instances'), 'start_time'));
    }

    public function test_updating_the_template_to_null_clears_it_instead_of_failing(): void
    {
        $id = $this->plan();
        $patternId = $this->as()->postJson("/api/event-plans/{$id}/recurring-patterns", [
            'name' => 'Weekly', 'recurrence_type' => 'weekly', 'start_date' => '2026-12-10',
            'event_template' => ['title' => 'Weekly meeting', 'start_time' => '09:00'],
        ])->assertStatus(201)->json('result.pattern.record_id');

        $response = $this->as()->putJson("/api/event-plans/{$id}/recurring-patterns/{$patternId}", ['event_template' => null]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame([], RecurringEventPattern::find($patternId)->event_template);

        // a template that is not an object is still refused
        $this->as()->putJson("/api/event-plans/{$id}/recurring-patterns/{$patternId}", ['event_template' => 'x'])->assertStatus(422);
        $this->as()->postJson("/api/event-plans/{$id}/recurring-patterns", [
            'name' => 'Bad', 'recurrence_type' => 'weekly', 'start_date' => '2026-12-10', 'event_template' => 'x',
        ])->assertStatus(422);
    }
}
