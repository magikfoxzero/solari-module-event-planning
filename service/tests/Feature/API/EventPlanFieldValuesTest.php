<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * The plan's field values must match what the SPA sends (modules/event-planning/frontend/types.ts):
 *  - update accepted only planning,confirmed,in_progress,completed,cancelled while store, the
 *    model and the SPA use draft,planning,active,on_hold,completed,cancelled, so saving a draft,
 *    active or on-hold plan was a 422 (and the stack holds 'confirmed' rows the SPA cannot show);
 *  - default_view refused 'timeline', which the SPA offers;
 *  - the SPA form sends `venue` and the canvas page shows it, but there was no column: it was
 *    silently dropped;
 *  - EventPlan::$validations lacked the SPA's 'social' and 'fundraiser' event types.
 */
class EventPlanFieldValuesTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityUser $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-fv', 'name' => 'FV', 'is_active' => true]);
        $group = Group::create(['record_id' => 'group-ep-fv', 'name' => 'Planners', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-fv-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id, 'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $this->planner = IdentityUser::create([
            'record_id' => 'user-ep-fv-planner', 'partition_id' => $this->partition->record_id,
            'username' => 'epfvplanner', 'email' => 'epfvplanner@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->planner->partitions()->attach($this->partition->record_id);
        $group->addUser($this->planner->record_id);
    }

    private function as()
    {
        return $this->authenticateAs($this->planner, $this->partition->record_id);
    }

    private function create(array $fields = []): string
    {
        $response = $this->as()->postJson('/api/event-plans', ['title' => 'Plan'] + $fields);
        $response->assertStatus(201);

        return $response->json('result.event_plan.record_id');
    }

    public function test_every_status_the_spa_uses_can_be_saved_on_update(): void
    {
        $id = $this->create(['status' => 'draft']);
        foreach (['draft', 'planning', 'active', 'on_hold', 'completed', 'cancelled'] as $status) {
            $response = $this->as()->putJson("/api/event-plans/{$id}", ['status' => $status]);
            $this->assertSame(200, $response->status(), "update to {$status}: ".$response->getContent());
            $this->assertSame($status, EventPlan::find($id)->status);
        }
        foreach (['confirmed', 'in_progress', 'bogus'] as $status) {
            $this->as()->putJson("/api/event-plans/{$id}", ['status' => $status])->assertStatus(422);
        }
    }

    public function test_the_timeline_view_can_be_the_default(): void
    {
        $id = $this->create(['default_view' => 'timeline']);
        $this->assertSame('timeline', EventPlan::find($id)->default_view);
        $this->as()->putJson("/api/event-plans/{$id}", ['default_view' => 'seats'])->assertOk();
        $this->as()->putJson("/api/event-plans/{$id}", ['default_view' => 'timeline'])->assertOk();
        $this->assertSame('timeline', EventPlan::find($id)->default_view);
        $this->as()->putJson("/api/event-plans/{$id}", ['default_view' => 'bogus'])->assertStatus(422);
    }

    public function test_the_venue_is_stored_and_returned(): void
    {
        $id = $this->create(['venue' => 'Grand Hall']);
        $this->as()->getJson("/api/event-plans/{$id}")->assertOk()->assertJsonPath('result.event_plan.venue', 'Grand Hall');

        $this->as()->putJson("/api/event-plans/{$id}", ['venue' => 'Garden Pavilion'])
            ->assertOk()->assertJsonPath('result.event_plan.venue', 'Garden Pavilion');
        $this->as()->putJson("/api/event-plans/{$id}", ['venue' => null])->assertOk();
        $this->assertNull(EventPlan::find($id)->venue);
        $this->as()->putJson("/api/event-plans/{$id}", ['venue' => str_repeat('x', 256)])->assertStatus(422);
        $this->as()->postJson('/api/event-plans', ['title' => 'Plan', 'venue' => ['not', 'a', 'string']])->assertStatus(422);

        // the archive table mirrors event_plans column for column (ArchiveService copies rows as-is)
        $this->assertTrue(Schema::hasColumn('event_plans_archive', 'venue'));
    }

    public function test_the_models_event_types_include_the_spas(): void
    {
        foreach (['conference', 'meeting', 'wedding', 'party', 'corporate', 'social', 'fundraiser', 'other'] as $type) {
            try {
                EventPlan::createWithValidation([
                    'partition_id' => $this->partition->record_id, 'title' => "A {$type}", 'event_type' => $type,
                    'status' => 'draft', 'created_by' => $this->planner->record_id,
                ]);
            } catch (ValidationException $e) {
                $this->fail("event_type {$type}: ".json_encode($e->errors()));
            }
        }
        $this->expectException(ValidationException::class);
        EventPlan::createWithValidation([
            'partition_id' => $this->partition->record_id, 'title' => 'x', 'event_type' => 'bogus', 'created_by' => $this->planner->record_id,
        ]);
    }

    /** ?q[]=x reached strlen() with an array: a TypeError, 500. */
    public function test_search_refuses_a_non_string_term(): void
    {
        $this->as()->getJson('/api/event-plans/search?q[]=x')->assertStatus(422);
        $this->as()->getJson('/api/event-plans/search?q=Plan')->assertOk();
    }

    public function test_the_migration_maps_retired_statuses_to_active(): void
    {
        foreach (['confirmed' => 'ep-fv-a', 'in_progress' => 'ep-fv-b', 'planning' => 'ep-fv-c'] as $status => $id) {
            DB::table('event_plans')->insert([
                'record_id' => $id, 'partition_id' => $this->partition->record_id, 'title' => $status,
                'status' => $status, 'created_by' => $this->planner->record_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration = require __DIR__.'/../../../../backend/database/migrations/2026_11_29_000000_add_venue_and_align_statuses_on_event_plans.php';
        $migration->up(); // already ran with the schema; running it again must be harmless

        $this->assertSame(
            ['ep-fv-a' => 'active', 'ep-fv-b' => 'active', 'ep-fv-c' => 'planning'],
            DB::table('event_plans')->whereIn('record_id', ['ep-fv-a', 'ep-fv-b', 'ep-fv-c'])->orderBy('record_id')->pluck('status', 'record_id')->all()
        );
    }
}
