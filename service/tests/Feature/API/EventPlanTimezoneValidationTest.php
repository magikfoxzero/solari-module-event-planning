<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use NewSolari\EventPlanning\EventPlanningPlugin;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * A plan's timezone was validated as 'nullable|string|max:50' (store, update, the plugin's and
 * the model's rules): any text was stored. The plan's times and its generated events' are wall
 * clocks in that zone, so a plan in "Mars/Olympus" was silently read in the app's timezone
 * (EventPlan::timezoneName()) while the SPA showed "Times are in the plan's timezone
 * (Mars/Olympus)". Every rule for the field now takes only the zone names PHP knows: core
 * WallClock::ZONE_RULE, 'timezone:all_with_bc'. The backward-compatible names are in on purpose:
 * the SPA sends the browser's zone (Intl...resolvedOptions().timeZone), and Chrome reports ICU's
 * canonical names, several of them old ("Asia/Calcutta", "Europe/Kiev"), which 'timezone:all'
 * refuses. Offsets ('+05:30') and a wrong case ('america/chicago') are refused: PHP reads them,
 * but they are not names.
 */
class EventPlanTimezoneValidationTest extends TestCase
{
    use RefreshDatabase;

    private const UNKNOWN = ['Not/AZone', 'Mars/Olympus', '+05:30', 'america/chicago', 'CST6'];

    private const KNOWN = ['America/Chicago', 'UTC', 'Asia/Calcutta', 'Europe/Kyiv', 'Etc/GMT-14'];

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-tz', 'name' => 'TZ', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-tz', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-tz-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-tz-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'eptzplanner', 'email' => 'eptzplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    public function test_create_refuses_a_timezone_php_does_not_know(): void
    {
        foreach (self::UNKNOWN as $zone) {
            $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-10', 'timezone' => $zone]);
            $this->assertSame(422, $response->status(), json_encode($zone).': '.$response->getContent());
            $this->assertStringContainsString('timezone', $response->getContent(), json_encode($zone));
        }
        $this->assertSame(0, EventPlan::count(), 'nothing stored');

        foreach (self::KNOWN as $zone) {
            $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-10', 'timezone' => $zone]);
            $this->assertSame(201, $response->status(), $zone.': '.$response->getContent());
            $this->assertSame($zone, $response->json('result.event_plan.timezone'));
        }
        // none: the default, UTC
        $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-10']);
        $this->assertSame(201, $response->status(), $response->getContent());
        $this->assertSame('UTC', $response->json('result.event_plan.timezone'));
    }

    public function test_update_refuses_a_timezone_php_does_not_know(): void
    {
        $created = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'start_date' => '2026-12-10', 'timezone' => 'America/Chicago']);
        $created->assertStatus(201);
        $id = $created->json('result.event_plan.record_id');

        foreach (self::UNKNOWN as $zone) {
            $response = $this->as()->putJson("/api/event-plans/{$id}", ['timezone' => $zone]);
            $this->assertSame(422, $response->status(), json_encode($zone).': '.$response->getContent());
        }
        $this->assertSame('America/Chicago', EventPlan::findOrFail($id)->timezone, 'unchanged');

        $this->as()->putJson("/api/event-plans/{$id}", ['timezone' => 'Asia/Calcutta'])->assertStatus(200);
        $this->assertSame('Asia/Calcutta', EventPlan::findOrFail($id)->timezone);
    }

    /**
     * A null timezone (the rule takes it) is the default, UTC, as store gives a plan sent without
     * one. event_plans.timezone is NOT NULL: an update with null was a 500 (found 2026-11-30).
     */
    public function test_a_null_timezone_is_the_default_utc(): void
    {
        $created = $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'timezone' => 'America/Chicago']);
        $created->assertStatus(201);
        $id = $created->json('result.event_plan.record_id');

        $response = $this->as()->putJson("/api/event-plans/{$id}", ['timezone' => null]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame('UTC', EventPlan::findOrFail($id)->timezone);
    }

    /** The plugin's and the model's rules (MetaAppBase, createWithValidation()) take the same zones. */
    public function test_the_plugin_and_model_rules_take_only_known_zones(): void
    {
        $model = new class extends EventPlan
        {
            /** @return array<string, string> */
            public function rules(): array
            {
                return $this->validations;
            }
        };
        $sources = [
            'EventPlanningPlugin' => (new EventPlanningPlugin())->getValidationRules()['timezone'],
            'EventPlan::$validations' => $model->rules()['timezone'],
        ];
        foreach ($sources as $source => $rule) {
            foreach (self::UNKNOWN as $zone) {
                $this->assertTrue(Validator::make(['timezone' => $zone], ['timezone' => $rule])->fails(), "{$source} took ".json_encode($zone));
            }
            foreach ([...self::KNOWN, null] as $zone) {
                $this->assertTrue(Validator::make(['timezone' => $zone], ['timezone' => $rule])->passes(), "{$source} refused ".json_encode($zone));
            }
        }
    }
}
