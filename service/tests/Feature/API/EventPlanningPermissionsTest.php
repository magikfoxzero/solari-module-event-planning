<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use NewSolari\EventPlanning\EventPlanningPlugin;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Reproduced 2026-11-29: no install had an event-planning.* permission (core's seeder was deleted
 * with the module's extraction from the monolith), so every member who was not a partition admin
 * got 403 on /api/event-plans. The module's 2026_11_29_000001 migration creates the six rows and
 * grants each to the groups that hold the matching notes.* permission.
 */
class EventPlanningPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_11_29_000001_create_event_planning_permissions';

    private const ACTIONS = ['read', 'create', 'update', 'delete', 'manage', 'export'];

    private IdentityPartition $partition;

    /** "Users" as PartitionController::store makes it: notes.* except manage. */
    private Group $users;

    /** "Users" as IdentitySystemSeeder / fixtures make it (bob's): the *.read permissions. */
    private Group $readers;

    private Group $admins;

    private IdentityUser $member;

    private IdentityUser $reader;

    protected function setUp(): void
    {
        parent::setUp();

        // An installed system, as the migration finds one: notes' permissions, and a new
        // partition whose groups hold them
        foreach (self::ACTIONS as $action) {
            Permission::findOrCreateByName(['name' => "notes.{$action}"], [
                'description' => "notes {$action}",
                'permission_type' => 'plugin',
                'entity_type' => 'notes',
                'plugin_id' => 'notes-mini-app',
            ]);
        }
        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-perms', 'name' => 'Fresh', 'is_active' => true]);
        $this->users = $this->group('Users', ['read', 'create', 'update', 'delete', 'export']);
        $this->readers = $this->group('Readers', ['read']);
        $this->admins = $this->group('Partition Admins', self::ACTIONS);

        $this->member = $this->user('member', $this->users);
        $this->reader = $this->user('reader', $this->readers);
    }

    private function group(string $name, array $noteActions): Group
    {
        $group = Group::create([
            'record_id' => 'group-ep-perms-'.strtolower(str_replace(' ', '-', $name)),
            'name' => $name,
            'partition_id' => $this->partition->record_id,
            'is_active' => true,
        ]);
        foreach ($noteActions as $action) {
            $group->assignPermission(Permission::where('name', "notes.{$action}")->value('record_id'));
        }

        return $group;
    }

    private function user(string $name, Group $group): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-perms-{$name}",
            'partition_id' => $this->partition->record_id,
            'username' => "epperms{$name}",
            'email' => "epperms{$name}@example.com",
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $user->partitions()->attach($this->partition->record_id);
        $group->addUser($user->record_id);

        return $user;
    }

    /** The database as every install had it: no event-planning.* rows, migration not run. */
    private function runMigrationOnAnInstallWithoutThePermissions(): void
    {
        DB::table('permissions')->where('name', 'like', 'event-planning.%')->delete();
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
    }

    private function grantedActions(Group $group): array
    {
        return DB::table('group_permissions')
            ->join('permissions', 'permissions.record_id', '=', 'group_permissions.permission_id')
            ->where('group_permissions.group_id', $group->record_id)
            ->where('permissions.name', 'like', 'event-planning.%')
            ->orderBy('permissions.name')
            ->pluck('permissions.name')
            ->map(fn ($name) => substr($name, strlen('event-planning.')))
            ->all();
    }

    private function snapshot(): array
    {
        $permissions = DB::table('permissions')->where('name', 'like', 'event-planning.%')
            ->orderBy('name')->get(['record_id', 'name', 'partition_id', 'deleted'])->map(fn ($r) => (array) $r)->all();
        $grants = DB::table('group_permissions')
            ->whereIn('permission_id', array_column($permissions, 'record_id'))
            ->orderBy('group_id')->orderBy('permission_id')
            ->get(['group_id', 'permission_id'])->map(fn ($r) => (array) $r)->all();

        return [$permissions, $grants];
    }

    public function test_a_fresh_install_has_every_permission_the_routes_and_the_plugin_check(): void
    {
        $checked = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/event-plans'))
            ->flatMap(fn ($route) => $route->middleware())
            ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'permission:'))
            ->map(fn ($middleware) => substr($middleware, strlen('permission:')))
            ->reject(fn ($name) => $name === 'events.create') // the events app's own, which its migration creates (generating makes events)
            ->merge((new EventPlanningPlugin)->getPermissions())
            ->unique()->sort()->values()->all();

        $this->assertContains('event-planning.read', $checked, 'the routes check event-planning.read');
        foreach ($checked as $name) {
            $this->assertStringStartsWith('event-planning.', $name, 'one prefix, as the routes spell it');
        }

        // migrate on an empty database (RefreshDatabase) is a fresh install
        $created = DB::table('permissions')->whereNull('partition_id')->where('deleted', false)
            ->where('name', 'like', 'event-planning.%')->orderBy('name')->pluck('name')->all();
        $this->assertSame([], array_values(array_diff($checked, $created)), 'checked, but no migration creates it');
    }

    public function test_a_regular_member_of_a_fresh_partition_can_list_and_create_event_plans_after_the_migration(): void
    {
        $this->runMigrationOnAnInstallWithoutThePermissions();

        $this->authenticateAs($this->member, $this->partition->record_id)
            ->getJson('/api/event-plans')->assertStatus(200);
        $this->authenticateAs($this->member, $this->partition->record_id)
            ->postJson('/api/event-plans', ['title' => 'Member plan'])->assertStatus(201);
        $this->assertDatabaseHas('event_plans', ['title' => 'Member plan', 'created_by' => $this->member->record_id]);

        // a read-only member (notes.read only) reads, and still cannot write
        $this->authenticateAs($this->reader, $this->partition->record_id)
            ->getJson('/api/event-plans')->assertStatus(200);
        $this->authenticateAs($this->reader, $this->partition->record_id)
            ->postJson('/api/event-plans', ['title' => 'Reader plan'])->assertStatus(403);
        $this->assertDatabaseMissing('event_plans', ['title' => 'Reader plan']);
    }

    public function test_each_group_gets_the_actions_it_holds_on_notes(): void
    {
        $this->runMigrationOnAnInstallWithoutThePermissions();

        $this->assertSame(['create', 'delete', 'export', 'read', 'update'], $this->grantedActions($this->users));
        $this->assertSame(['read'], $this->grantedActions($this->readers));
        $this->assertSame(['create', 'delete', 'export', 'manage', 'read', 'update'], $this->grantedActions($this->admins));

        $rows = DB::table('permissions')->where('name', 'like', 'event-planning.%')->get();
        $this->assertCount(6, $rows);
        foreach ($rows as $row) {
            $this->assertNull($row->partition_id, 'system-wide, like every other module\'s permissions');
            $this->assertSame('event-planning-meta-app', $row->plugin_id);
        }
    }

    public function test_the_migration_is_idempotent(): void
    {
        $this->runMigrationOnAnInstallWithoutThePermissions();
        $before = $this->snapshot();
        $this->assertCount(6, $before[0]);
        $this->assertCount(5 + 1 + 6, $before[1]);

        $files = app('migrator')->getMigrationFiles(app('migrator')->paths());
        $this->assertArrayHasKey(self::MIGRATION, $files);
        (require $files[self::MIGRATION])->up();
        (require $files[self::MIGRATION])->up();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_permission_an_administrator_deleted_is_not_recreated(): void
    {
        $this->runMigrationOnAnInstallWithoutThePermissions();
        DB::table('group_permissions')->whereIn('permission_id',
            DB::table('permissions')->where('name', 'event-planning.delete')->pluck('record_id'))->delete();
        DB::table('permissions')->where('name', 'event-planning.delete')->update(['deleted' => true]);
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        $this->assertSame(1, DB::table('permissions')->where('name', 'event-planning.delete')->count());
        $this->assertNotContains('delete', $this->grantedActions($this->users));
    }
}
