<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * week_of_month is RFC 5545's ordinal BYDAY (decided 2026-11-30): 1-5 for the 1st to 5th weekday
 * of the month, -1 for the last ("the last Friday"). The rules (store, update, the model's) took
 * 1-5 only, so the last weekday could not be asked for; they take -1, 1-5 now (one list,
 * RecurringEventPattern::WEEK_OF_MONTH_RULE) and refuse 0, 6 and -2.
 *
 * A pattern with both a day_of_month and a week_of_month is refused (decided 2026-11-30): "the
 * 15th" or "the 2nd Tuesday", not both. day_of_month silently won (RFC 5545 would intersect
 * them); neither is what a user means. One rule, RecurringEventPattern::DAY_OF_MONTH_RULE
 * (prohibits:week_of_month), in the model, store and update; update checks the pattern it would
 * leave, so a week_of_month sent to a day_of_month pattern is refused unless day_of_month is
 * cleared with it.
 */
class RecurringPatternWeekOfMonthTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-wom', 'name' => 'WOM', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-wom', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-wom-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->mayCreateEvents($group);
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-wom-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'epwomplanner', 'email' => 'epwomplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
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
        return $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'timezone' => 'UTC'])->assertStatus(201)->json('result.event_plan.record_id');
    }

    private function create(string $planId, int $week)
    {
        return $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Last Friday', 'recurrence_type' => 'monthly', 'start_date' => '2026-01-01',
            'week_of_month' => $week, 'days_of_week' => [5],
        ]);
    }

    /**
     * The plan list's per_page and a pattern's preview and generation limit by core's rule
     * (NewSolari\Core\Support\Pagination; at most 100 and 50 here, as before): `integer|min:1`
     * took a JSON true as 1 and 5.0 as 5, and without bail handed "\f5" (a caller without
     * TrimStrings) to Brick\Math in min:1, a NumberFormatException: a 500. A limit above 50 is
     * now 50, as every page size above its maximum is (it was a 422).
     */
    public function test_page_sizes_and_limits_are_a_positive_integer_only(): void
    {
        $planId = $this->plan();
        $patternId = $this->create($planId, -1)->assertStatus(201)->json('result.pattern.record_id');
        $preview = "/api/event-plans/{$planId}/recurring-patterns/{$patternId}/preview";
        $generate = "/api/event-plans/{$planId}/recurring-patterns/{$patternId}/generate";

        $this->as()->getJson('/api/event-plans?per_page=5')->assertOk()->assertJsonPath('result.pagination.per_page', 5);
        $this->assertCount(3, $this->as()->getJson("{$preview}?limit=3")->assertOk()->json('result.instances'));
        foreach ([['GET', '/api/event-plans', 'per_page'], ['GET', $preview, 'limit'], ['POST', $generate, 'limit']] as [$method, $url, $field]) {
            $this->as()->json($method, $url, [$field => true])->assertStatus(422);
            $this->as()->json($method, $url, [$field => 5.0], [], JSON_PRESERVE_ZERO_FRACTION)->assertStatus(422);
        }
        $this->assertCount(50, $this->as()->getJson("{$preview}?limit=80")->assertOk()->json('result.instances'));
        $this->as()->getJson('/api/event-plans?per_page=5.0')->assertStatus(422);
        $this->as()->getJson("{$preview}?limit=5.0")->assertStatus(422);
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\TrimStrings::class);
        $this->as()->getJson('/api/event-plans?per_page=%0C5')->assertStatus(422);
        $this->as()->getJson("{$preview}?limit=%0C5")->assertStatus(422);
    }

    public function test_the_last_weekday_can_be_stored_and_previewed(): void
    {
        $planId = $this->plan();
        $created = $this->create($planId, -1);
        $this->assertSame(201, $created->status(), $created->getContent());
        $patternId = $created->json('result.pattern.record_id');
        $this->assertSame(-1, RecurringEventPattern::findOrFail($patternId)->week_of_month);

        $preview = $this->as()->getJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}/preview?limit=3");
        $this->assertSame(200, $preview->status(), $preview->getContent());
        $this->assertSame(['2026-01-30', '2026-02-27', '2026-03-27'], array_column($preview->json('result.instances'), 'date'));

        $updated = $this->as()->putJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}", ['week_of_month' => 2]);
        $this->assertSame(200, $updated->status(), $updated->getContent());
        $updated = $this->as()->putJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}", ['week_of_month' => -1]);
        $this->assertSame(200, $updated->status(), $updated->getContent());
    }

    public function test_other_ordinals_are_refused(): void
    {
        $planId = $this->plan();
        $patternId = $this->create($planId, 1)->assertStatus(201)->json('result.pattern.record_id');
        foreach ([0, 6, -2] as $week) {
            $this->assertSame(422, $this->create($planId, $week)->status(), "store {$week}");
            $response = $this->as()->putJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}", ['week_of_month' => $week]);
            $this->assertSame(422, $response->status(), "update {$week}");
        }

        $model = new class extends RecurringEventPattern
        {
            /** @return array<string, string> */
            public function rules(): array
            {
                return $this->validations;
            }
        };
        $rule = $model->rules()['week_of_month'];
        foreach ([-1, 1, 5, null] as $week) {
            $this->assertTrue(Validator::make(['week_of_month' => $week], ['week_of_month' => $rule])->passes(), 'model refused '.var_export($week, true));
        }
        foreach ([0, 6, -2] as $week) {
            $this->assertTrue(Validator::make(['week_of_month' => $week], ['week_of_month' => $rule])->fails(), "model took {$week}");
        }
    }

    public function test_a_day_of_month_and_a_week_of_month_together_are_refused(): void
    {
        $planId = $this->plan();
        $both = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Both', 'recurrence_type' => 'monthly', 'start_date' => '2026-01-01',
            'day_of_month' => 15, 'week_of_month' => 2, 'days_of_week' => [2],
        ]);
        $this->assertSame(422, $both->status(), $both->getContent());
        $this->assertStringContainsString('either a day of the month or a weekday of the month, not both', $both->getContent());
        $this->assertSame(0, RecurringEventPattern::count(), 'nothing stored');

        // update: the pattern it would leave
        $patternId = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'The 15th', 'recurrence_type' => 'monthly', 'start_date' => '2026-01-01', 'day_of_month' => 15,
        ])->assertStatus(201)->json('result.pattern.record_id');
        $url = "/api/event-plans/{$planId}/recurring-patterns/{$patternId}";
        $added = $this->as()->putJson($url, ['week_of_month' => 2, 'days_of_week' => [2]]);
        $this->assertSame(422, $added->status(), 'a week_of_month added to a day_of_month pattern: '.$added->getContent());
        $this->assertStringContainsString('not both', $added->getContent());
        $this->assertSame([15, null], [RecurringEventPattern::findOrFail($patternId)->day_of_month, RecurringEventPattern::findOrFail($patternId)->week_of_month]);

        $switched = $this->as()->putJson($url, ['day_of_month' => null, 'week_of_month' => 2, 'days_of_week' => [2]]);
        $this->assertSame(200, $switched->status(), 'cleared with it: '.$switched->getContent());
        $this->assertSame([null, 2], [RecurringEventPattern::findOrFail($patternId)->day_of_month, RecurringEventPattern::findOrFail($patternId)->week_of_month]);
        $this->assertSame(422, $this->as()->putJson($url, ['day_of_month' => 3])->status(), 'and back: a day_of_month added to it');

        // the model's rules (createWithValidation()) are the same one
        $model = new class extends RecurringEventPattern
        {
            /** @return array<string, string> */
            public function rules(): array
            {
                return $this->validations;
            }
        };
        $rules = array_intersect_key($model->rules(), ['day_of_month' => 0, 'week_of_month' => 0]);
        $this->assertTrue(Validator::make(['day_of_month' => 15, 'week_of_month' => 2], $rules)->fails(), 'the model took both');
        $this->assertTrue(Validator::make(['day_of_month' => 15, 'week_of_month' => null], $rules)->passes());
        $this->assertTrue(Validator::make(['day_of_month' => null, 'week_of_month' => -1], $rules)->passes());
    }
}
