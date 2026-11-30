<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * A recurring pattern's event_template is stored whole and read by the expansion (preview,
 * generate, the calendar): title, description, start_time, end_time, duration_hours, event_type,
 * location, color, tags. updateRecurringPattern() accepted any array ('nullable|array') and
 * store checked only the listed keys, so a template with other keys, a title that is not text
 * or a time Carbon cannot parse was stored as sent. Both now take that shape only (422).
 */
class RecurringPatternTemplateShapeTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    /** @var array<string, mixed> */
    private array $template = [
        'title' => 'Weekly standup',
        'description' => 'Sprint sync',
        'start_time' => '09:30',
        'end_time' => '10:00',
        'color' => '#3b82f6',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-rpshape', 'name' => 'RPS', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-rpshape', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-rpshape-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-rpshape-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'eprpshapeplanner', 'email' => 'eprpshapeplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as(): self
    {
        $this->flushHeaders();

        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    /** @return array{0: string, 1: string} plan id, pattern id */
    private function pattern(): array
    {
        $planId = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-10'])
            ->assertStatus(201)->json('result.event_plan.record_id');
        $patternId = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
            'name' => 'Standup', 'recurrence_type' => 'weekly', 'start_date' => '2026-12-10',
            'event_template' => $this->template,
        ])->assertStatus(201)->json('result.pattern.record_id');

        return [$planId, $patternId];
    }

    /** @return list<array{0: string, 1: array<mixed>}> */
    private function badTemplates(): array
    {
        return [
            ['an unknown key', [...$this->template, 'created_by' => 'someone-else']],
            ['a list, not an object', ['Weekly standup', '09:30']],
            ['a title that is not text', [...$this->template, 'title' => ['Weekly standup']]],
            ['a start time out of range', [...$this->template, 'start_time' => '25:99']],
            ['a start time Carbon reads as a date', [...$this->template, 'start_time' => 'tomorrow']],
            ['a duration that is not a number', [...$this->template, 'duration_hours' => 'two']],
            ['a color that is not a hex colour', [...$this->template, 'color' => 'red;x']],
        ];
    }

    public function test_an_update_takes_every_key_the_expansion_reads(): void
    {
        [$planId, $patternId] = $this->pattern();
        $full = [
            ...$this->template,
            'title' => 'Standup on {day}',
            'duration_hours' => 1.5,
            'event_type' => 'meeting',
            'location' => 'Room 4',
            'tags' => 'team,weekly',
        ];

        $this->as()->putJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}", ['event_template' => $full])
            ->assertStatus(200);

        $this->assertEquals($full, RecurringEventPattern::find($patternId)->event_template);
        $preview = $this->as()->getJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}/preview?limit=1");
        $preview->assertOk();
        $this->assertStringStartsWith('Standup on ', $preview->json('result.instances.0.title'));
        $this->assertSame('09:30', $preview->json('result.instances.0.start_time'));
    }

    public function test_an_update_refuses_a_template_of_another_shape(): void
    {
        [$planId, $patternId] = $this->pattern();

        foreach ($this->badTemplates() as [$case, $template]) {
            $response = $this->as()->putJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}", ['event_template' => $template]);
            $this->assertSame(422, $response->status(), $case.': '.$response->getContent());
        }
        $this->assertEquals($this->template, RecurringEventPattern::find($patternId)->event_template, 'nothing stored');

        $response = $this->as()->putJson("/api/event-plans/{$planId}/recurring-patterns/{$patternId}", [
            'event_template' => [...$this->template, 'record_id' => 'x'],
        ]);
        $this->assertStringContainsString('only these keys', (string) $response->json('result'));
    }

    public function test_a_create_refuses_a_template_of_another_shape(): void
    {
        [$planId] = $this->pattern();

        foreach ($this->badTemplates() as [$case, $template]) {
            $response = $this->as()->postJson("/api/event-plans/{$planId}/recurring-patterns", [
                'name' => 'Bad', 'recurrence_type' => 'weekly', 'start_date' => '2026-12-10', 'event_template' => $template,
            ]);
            $this->assertSame(422, $response->status(), $case.': '.$response->getContent());
        }
        $this->assertSame(1, RecurringEventPattern::where('event_plan_id', $planId)->count());
    }
}
