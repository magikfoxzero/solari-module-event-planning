<?php

namespace Tests\Feature\API;

use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use NewSolari\Core\Entity\BaseEntity;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanConnection;
use NewSolari\EventPlanning\Models\EventPlanDrawing;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Support\LinkedRecords;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

/**
 * Whoever may open or edit an event plan learns nothing from it about a record on it that they may not
 * read: not the record, and not what is written about it on its node (label, notes) or on the connections
 * it is an end of (type, label, notes). The graph gave the node's and the connections' text to every reader,
 * a change to a node or connection answered with it, and whoever could edit the plan could write over text
 * they were not shown (LEAK-MAP, 2026-12-24).
 *
 * The first test asks EVERY route of the module, from the route list: a route that is added needs a line in
 * calls() and is then held to the same rule.
 */
class EventPlanMaskedOnEveryRouteTest extends TestCase
{
    use RefreshDatabase {
        beginDatabaseTransaction as private beginTheTestsTransaction;
    }

    /** A notes and a tasks table, which the stack's database has and this service's tests do not: made before the test's transaction (MySQL commits them). */
    public function beginDatabaseTransaction(): void
    {
        $pdo = DB::connection()->getPdo();
        foreach (['notes', 'tasks'] as $table) {
            $pdo->exec("drop table if exists {$table}");
            Schema::create($table, static function (Blueprint $t): void {
                $t->string('record_id', 36)->primary();
                $t->string('partition_id', 36);
                $t->string('created_by', 36);
                $t->string('title');
                $t->text('content')->nullable();
                $t->date('due_date')->nullable();
                $t->boolean('is_public');
                $t->boolean('deleted');
                $t->timestamps();
            });
        }
        $this->beginTheTestsTransaction();
        $this->beforeApplicationDestroyed(static function () use ($pdo): void { // after the transaction's rollback
            $pdo->exec('drop table notes');
            $pdo->exec('drop table tasks');
        });
    }

    /** @var array<string, class-string> */
    private array $morphMap = [];

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    private const P = 'partition-ep-mask';

    /** In every text the planner and the reader may not see. */
    private const MARK = 'Zanzibar';

    private IdentityUser $colleague;

    private IdentityUser $planner;

    private IdentityUser $reader;

    /** Has a write share on the plan. */
    private IdentityUser $writer;

    private IdentityUser $admin;

    private IdentityUser $system;

    private const NODES = 'event_plan_nodes';

    private const CONNECTIONS = 'event_plan_connections';

    /** What is written on a node and on a connection (ID: its id), and what a caller writes there. */
    private const NODE_TEXT = ['label_override' => 'Mk.ID.', 'notes' => 'Mk.ID.'];

    private const CONNECTION_TEXT = ['relationship_type' => 'Mk.ID.', 'relationship_label' => 'Mk.ID.', 'notes' => 'Mk.ID.'];

    private const NODE_WRITES = ['label_override' => 'Mine', 'notes' => 'Mine'];

    private const CONNECTION_WRITES = ['relationship_type' => 'mine', 'relationship_label' => 'Mine', 'notes' => 'Mine'];

    private const RECORDS = [
        'person-private' => ['table' => 'people', 'type' => 'person', 'title' => 'first_name'],
        'note-private' => ['table' => 'notes', 'type' => 'note', 'title' => 'title'],
        'event-private' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'event-plain' => ['table' => 'events', 'type' => 'event', 'title' => 'title'],
        'task-private' => ['table' => 'tasks', 'type' => 'task', 'title' => 'title'],
        'person-deleted' => ['table' => 'people', 'type' => 'person', 'title' => 'first_name'],
        'person-public' => ['table' => 'people', 'type' => 'person', 'title' => 'first_name'],
        'person-other' => ['table' => 'people', 'type' => 'person', 'title' => 'first_name'],
        'person-new' => ['table' => 'people', 'type' => 'person', 'title' => 'first_name'],
        'person-newer' => ['table' => 'people', 'type' => 'person', 'title' => 'first_name'],
    ];

    /** Routes that may answer either way in the generated test: none here. */
    private const EITHER = [];

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Mask', 'is_active' => true]);
        $this->colleague = $this->user('colleague', ['event-planning.read']);
        $this->planner = $this->user('planner', ['event-planning.read', 'event-planning.create', 'event-planning.update', 'event-planning.delete', 'events.create']);
        $this->reader = $this->user('reader', ['event-planning.read', 'event-planning.update']);
        $this->writer = $this->user('writer', ['event-planning.read', 'event-planning.update']);
        $this->admin = $this->user('admin', ['event-planning.read', 'event-planning.create', 'event-planning.update', 'event-planning.delete', 'events.create', 'partitions.admin']);
        $admins = Group::create(['record_id' => 'mask-admins', 'name' => 'Administrators', 'partition_id' => self::P, 'is_active' => true]);
        $admins->assignPermission(Permission::where('name', 'partitions.admin')->valueOrFail('record_id'));
        $admins->addUser($this->admin->record_id);

        $this->system = $this->user('system', []);
        $this->system->setSystemUser(true);

        // the colleague's records: private; private and of a module this service has no models of; private and
        // deleted; two events and a task, on the calendar; and four that everybody may read
        $this->morphMap = Relation::morphMap();
        Relation::morphMap(['task' => MaskedTask::class]); // the tasks module's model is not loadable here
        $marked = ['first_name' => self::MARK, 'last_name' => self::MARK];
        $this->record('people', 'person-private', false, $marked);
        $this->record('notes', 'note-private', false, ['title' => self::MARK, 'content' => self::MARK]);
        $this->record('people', 'person-deleted', false, $marked + ['deleted' => 1]);
        foreach (['event-private', 'event-plain'] as $id) {
            $this->record('events', $id, false, ['title' => self::MARK, 'description' => self::MARK, 'start_date' => '2030-06-10', 'end_date' => '2030-06-10']);
        }
        $this->record('tasks', 'task-private', false, ['title' => self::MARK, 'due_date' => '2030-06-10']);
        foreach (['person-public', 'person-other', 'person-new', 'person-newer'] as $id) {
            $this->record('people', $id, true, ['first_name' => 'Polly', 'last_name' => $id]);
        }

        EventPlan::create([
            'record_id' => 'plan', 'partition_id' => self::P, 'title' => 'Plan', 'status' => 'planning', 'is_public' => false,
            'created_by' => $this->planner->record_id, 'start_date' => '2030-06-01',
        ])->shareWith($this->reader, $this->planner, 'read');
        EventPlan::findOrFail('plan')->shareWith($this->writer, $this->planner, 'write');
        $marked = ['label_override' => self::MARK.' label', 'notes' => self::MARK.' notes'];
        foreach ([
            ['n-private', 'person', 'person-private', $marked],
            ['n-note', 'note', 'note-private', $marked],
            ['n-deleted', 'person', 'person-deleted', $marked],
            ['n-event', 'event', 'event-private', $marked],
            ['n-plain', 'event', 'event-plain', []], // no text of its own: the calendar would show the event's title
            ['n-task', 'task', 'task-private', []],
            ['n-public', 'person', 'person-public', ['label_override' => 'Best man', 'notes' => 'Has the rings']],
            ['n-other', 'person', 'person-other', []],
        ] as [$id, $type, $record, $text]) {
            EventPlanNode::create($text + [
                'record_id' => $id, 'partition_id' => self::P, 'event_plan_id' => 'plan', 'entity_type' => $type, 'entity_id' => $record, 'x' => 0, 'y' => 0,
            ]);
        }
        $marked = ['relationship_type' => self::MARK, 'relationship_label' => self::MARK.' label', 'notes' => self::MARK.' notes'];
        foreach ([
            ['c-from', 'n-private', 'n-public', $marked],
            ['c-to', 'n-public', 'n-note', $marked],
            ['c-both', 'n-private', 'n-deleted', $marked],
            ['c-open', 'n-public', 'n-other', ['relationship_type' => 'friend', 'relationship_label' => 'Old friends', 'notes' => 'Since school']],
        ] as [$id, $from, $to, $text]) {
            EventPlanConnection::create($text + [
                'record_id' => $id, 'partition_id' => self::P, 'event_plan_id' => 'plan', 'from_node_id' => $from, 'to_node_id' => $to,
            ]);
        }
        EventPlanDrawing::forceCreate(['record_id' => 'drawing', 'partition_id' => self::P, 'event_plan_id' => 'plan', 'tool' => 'line', 'points' => [[0, 0], [1, 1]]]);
        RecurringEventPattern::forceCreate([
            'record_id' => 'pattern', 'partition_id' => self::P, 'event_plan_id' => 'plan', 'name' => 'Weekly', 'recurrence_type' => 'weekly',
            'interval_value' => 1, 'days_of_week' => [1], 'start_date' => '2030-06-03', 'end_date' => '2030-07-30',
        ]);
        SeatPlan::forceCreate(['record_id' => 'seating', 'partition_id' => self::P, 'event_plan_id' => 'plan', 'name' => 'Seating', 'layout_type' => 'banquet']);
        SeatTable::forceCreate([
            'record_id' => 'table', 'partition_id' => self::P, 'seat_plan_id' => 'seating', 'name' => 'T1', 'table_number' => 1,
            'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
        ]);
        SeatAssignment::forceCreate([
            'record_id' => 'seat', 'partition_id' => self::P, 'seat_table_id' => 'table', 'seat_number' => 1, 'guest_name' => 'Guest one',
            'person_id' => 'person-private', 'rsvp_status' => 'pending',
        ]);
    }

    /** @param list<string> $permissions */
    private function user(string $name, array $permissions): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => "user-ep-mask-{$name}", 'partition_id' => self::P, 'username' => "epmask{$name}", 'email' => "epmask{$name}@example.com",
            'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->partitions()->attach(self::P);
        foreach ($permissions as $permission) {
            [$entity, $action] = explode('.', $permission);
            if (! Permission::where('name', $permission)->exists()) {
                Permission::create([
                    'record_id' => "perm-epm-{$permission}", 'name' => $permission, 'permission_type' => $action, 'entity_type' => $entity,
                    'partition_id' => $permission === 'partitions.admin' ? null : self::P,
                ]);
            }
            $user->assignPermission(Permission::where('name', $permission)->valueOrFail('record_id'));
        }

        return $user;
    }

    /** @param array<string, mixed> $columns */
    private function record(string $table, string $id, bool $public, array $columns): void
    {
        DB::table($table)->insert($columns + [
            'record_id' => $id, 'partition_id' => self::P, 'is_public' => $public, 'created_by' => $this->colleague->record_id,
            'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Every route of the module: METHOD uri => the calls to make, each [path parameters other than the
     * usual ones (path()), body or query]. The bodies change what they may; none sends a mark.
     *
     * @return array<string, list<array{array<string, string>, array<string, mixed>}>>
     */
    private static function calls(): array
    {
        $one = static fn (array $body = [], array $path = []): array => [[$path, $body]];
        // sent back as they are shown, with a move: the empty text wipes nothing
        $node = ['x' => 5, 'label_override' => null, 'notes' => ''];
        $connection = ['color' => '#123456', 'relationship_type' => null, 'relationship_label' => '', 'notes' => null];
        $seat = ['{assignmentId}' => 'seat'];

        return [
            'GET api/event-plans' => $one(),
            'GET api/event-plans/search' => $one(['q' => 'Plan']),
            'GET api/event-plans/stats' => $one(),
            'GET api/event-plans/{id}' => $one(),
            'GET api/event-plans/{id}/graph' => $one(),
            'GET api/event-plans/{id}/calendar' => $one(['start_date' => '2030-06-01', 'end_date' => '2030-06-30']),
            'GET api/event-plans/{id}/calendar/day/{date}' => $one(),
            'GET api/event-plans/{id}/calendar/week/{date}' => $one(),
            'GET api/event-plans/{id}/calendar/month/{year}/{month}' => $one(),
            'GET api/event-plans/{id}/recurring-patterns' => $one(),
            'GET api/event-plans/{id}/recurring-patterns/{patternId}/preview' => $one(),
            'GET api/event-plans/{id}/seat-plans' => $one(),
            'GET api/event-plans/{id}/seat-plans/{planId}' => $one(),
            'GET api/event-plans/{id}/seat-plans/{planId}/stats' => $one(),
            'GET api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/seats' => $one(),
            'POST api/event-plans' => $one(['title' => 'New plan']),
            'PUT api/event-plans/{id}' => $one(['title' => 'Renamed']),
            'DELETE api/event-plans/{id}' => $one(),
            'POST api/event-plans/{id}/nodes' => $one(['entity_type' => 'person', 'entity_id' => 'person-new', 'label_override' => 'New']),
            'POST api/event-plans/{id}/nodes/bulk' => $one(['nodes' => [['entity_type' => 'person', 'entity_id' => 'person-new'], ['entity_type' => 'person', 'entity_id' => 'person-newer']]]),
            'PUT api/event-plans/{id}/nodes/positions' => $one(['positions' => [['node_id' => 'n-private', 'x' => 7, 'y' => 7], ['node_id' => 'n-public', 'x' => 8, 'y' => 8]]]),
            'PUT api/event-plans/{id}/nodes/{nodeId}' => [
                [['{nodeId}' => 'n-private'], $node], [['{nodeId}' => 'n-private'], ['x' => 5]], [['{nodeId}' => 'n-note'], $node], [['{nodeId}' => 'n-deleted'], $node], [['{nodeId}' => 'n-public'], ['x' => 5]],
            ],
            'DELETE api/event-plans/{id}/nodes/{nodeId}' => $one([], ['{nodeId}' => 'n-other']),
            'POST api/event-plans/{id}/connections' => $one(['from_node_id' => 'n-private', 'to_node_id' => 'n-other', 'color' => '#123456']),
            'PUT api/event-plans/{id}/connections/{connId}' => [
                [['{connId}' => 'c-from'], $connection], [['{connId}' => 'c-from'], ['color' => '#123456']], [['{connId}' => 'c-to'], $connection], [['{connId}' => 'c-both'], $connection], [['{connId}' => 'c-open'], ['notes' => 'Changed']],
            ],
            'DELETE api/event-plans/{id}/connections/{connId}' => $one([], ['{connId}' => 'c-open']),
            'POST api/event-plans/{id}/drawings' => $one(['tool' => 'line', 'points' => [['x' => 0, 'y' => 0], ['x' => 1, 'y' => 1]]]),
            'DELETE api/event-plans/{id}/drawings/{drawingId}' => $one(),
            'POST api/event-plans/{id}/recurring-patterns' => $one(['name' => 'Daily', 'recurrence_type' => 'daily', 'start_date' => '2030-06-01']),
            'PUT api/event-plans/{id}/recurring-patterns/{patternId}' => $one(['name' => 'Renamed']),
            'DELETE api/event-plans/{id}/recurring-patterns/{patternId}' => $one(),
            'POST api/event-plans/{id}/recurring-patterns/{patternId}/generate' => $one(['limit' => 2]),
            'POST api/event-plans/{id}/seat-plans' => $one(['name' => 'Another']),
            'PUT api/event-plans/{id}/seat-plans/{planId}' => $one(['name' => 'Renamed']),
            'DELETE api/event-plans/{id}/seat-plans/{planId}' => $one(),
            'POST api/event-plans/{id}/seat-plans/{planId}/auto-arrange' => $one(),
            'POST api/event-plans/{id}/seat-plans/{planId}/tables' => $one(['name' => 'T2', 'capacity' => 4]),
            'PUT api/event-plans/{id}/seat-plans/{planId}/tables/positions' => $one(['positions' => [['table_id' => 'table', 'x' => 3, 'y' => 3]]]),
            'PUT api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}' => $one(['name' => 'T1b']),
            'DELETE api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}' => $one(),
            'POST api/event-plans/{id}/seat-plans/{planId}/assignments' => $one(['seat_table_id' => 'table', 'seat_number' => 2, 'person_id' => 'person-public']),
            'POST api/event-plans/{id}/seat-plans/{planId}/assignments/bulk' => $one(['assignments' => [['seat_table_id' => 'table', 'seat_number' => 3, 'guest_name' => 'Guest three']]]),
            'POST api/event-plans/{id}/seat-plans/{planId}/auto-assign' => $one(['guest_ids' => ['person-public']]),
            'PUT api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}' => $one(['rsvp_status' => 'confirmed'], $seat),
            'DELETE api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}' => $one([], $seat),
            'POST api/event-plans/{id}/seat-plans/{planId}/check-in/{assignmentId}' => $one([], $seat),
            'POST api/event-plans/{id}/seat-plans/{planId}/undo-check-in/{assignmentId}' => $one([], $seat),
            'PUT api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}/position' => $one(['seat_x' => 1, 'seat_y' => 2], $seat),
            'POST api/event-plans/{id}/seat-plans/{planId}/assignments/{assignmentId}/reset-position' => $one([], $seat),
            'POST api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/apply-preset' => $one(),
            'PUT api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/seat-position' => $one(['seat_number' => 1, 'x' => 1, 'y' => 2]),
            'POST api/event-plans/{id}/seat-plans/{planId}/tables/{tableId}/reset-seat-positions' => $one(),
        ];
    }

    /** @param array<string, string> $path */
    private static function path(string $uri, array $path): string
    {
        return '/'.strtr($uri, $path + [
            '{id}' => 'plan', '{date}' => '2030-06-10', '{year}' => '2030', '{month}' => '6', '{patternId}' => 'pattern',
            '{planId}' => 'seating', '{tableId}' => 'table', '{drawingId}' => 'drawing',
        ]);
    }

    /** @param array<string, mixed> $data */
    private function send(IdentityUser $user, string $method, string $path, array $data = []): TestResponse
    {
        $this->authenticateAs($user, self::P);

        return $method === 'GET' ? $this->getJson($path.'?'.http_build_query($data)) : $this->json($method, $path, $data);
    }

    /** What is written about the records nobody but the admin and the colleague may read, as stored. */
    private static function hiddenText(): string
    {
        return json_encode([
            DB::table('event_plan_nodes')->whereIn('record_id', ['n-private', 'n-note', 'n-deleted', 'n-event'])->orderBy('record_id')->get(['record_id', 'label_override', 'notes']),
            DB::table('event_plan_connections')->whereIn('record_id', ['c-from', 'c-to', 'c-both'])->orderBy('record_id')
                ->get(['record_id', 'relationship_type', 'relationship_label', 'notes']),
        ], JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function test_no_route_of_the_module_tells_or_changes_what_is_written_about_an_unreadable_record(): void
    {
        $routes = array_filter(
            array_map(static fn (RoutingRoute $route): string => $route->methods()[0].' '.$route->uri(), Route::getRoutes()->getRoutes()),
            static fn (string $route): bool => (bool) preg_match('#^\S+ api/event-plans(/|$)#', $route),
        );
        $calls = self::calls();
        $this->assertEqualsCanonicalizing(array_values($routes), array_keys($calls), 'every route of the module has its line in calls(), and no other');

        $live = [];
        Event::listen('*', static function (string $name, array $payload) use (&$live): void {
            if (($payload[0] ?? null) instanceof ShouldBroadcast) {
                $live[] = method_exists($payload[0], 'broadcastWith') ? $payload[0]->broadcastWith() : get_object_vars($payload[0]);
            }
        });
        $hidden = self::hiddenText();
        $this->assertSame(4 * 2 + 3 * 3, substr_count($hidden, self::MARK));

        $found = [];
        foreach ($calls as $route => $list) {
            [$method, $uri] = explode(' ', $route);
            foreach ($list as [$path, $data]) {
                foreach ($method === 'GET' ? [$this->planner, $this->reader] : [$this->planner] as $user) {
                    if ($user === $this->reader && str_ends_with($uri, '/seats')) {
                        continue; // an editor's route
                    }
                    DB::beginTransaction(); // each call on the plan as setUp() made it
                    $live = [];
                    $response = $this->send($user, $method, self::path($uri, $path), $data);
                    $what = "{$route} ".json_encode($path)." as {$user->username}";
                    if (! $response->isSuccessful()) {
                        $found[] = "{$what}: {$response->status()} {$response->getContent()}";
                    }
                    if (str_contains($response->getContent(), self::MARK)) {
                        $found[] = "{$what}: the answer";
                    }
                    if (str_contains(json_encode($live, JSON_THROW_ON_ERROR), self::MARK)) {
                        $found[] = "{$what}: a live message";
                    }
                    if ($method !== 'GET' && self::hiddenText() !== $hidden) {
                        $found[] = "{$what}: the text was changed";
                    }
                    DB::rollBack();
                }
            }
        }
        $this->assertSame([], $found);
    }

    #[Test]
    public function test_whoever_may_read_the_records_is_told_all_of_it(): void
    {
        DB::table('event_plans')->where('record_id', 'plan')->update(['is_public' => true]);
        // the partition's admin and the records' creator; a deleted record is no one's (core RecordAccess)
        foreach ([$this->admin, $this->colleague] as $user) {
            $graph = $this->send($user, 'GET', '/api/event-plans/plan/graph')->assertOk();
            $nodes = array_column($graph->json('result.nodes'), null, 'record_id');
            $this->assertSame([null, null, 'Person (Unknown)'], [$nodes['n-deleted']['label_override'], $nodes['n-deleted']['notes'], $nodes['n-deleted']['display_label']]);
            foreach (['n-private', 'n-note', 'n-event'] as $id) {
                $this->assertSame([self::MARK.' label', self::MARK.' notes', self::MARK.' label'],
                    [$nodes[$id]['label_override'], $nodes[$id]['notes'], $nodes[$id]['display_label']], "{$user->username} {$id}");
            }
            $connections = array_column($graph->json('result.connections'), null, 'record_id');
            $this->assertNull($connections['c-both']['relationship_label'], 'one end is the deleted record');
            foreach (['c-from', 'c-to'] as $id) {
                $this->assertSame([self::MARK, self::MARK.' label', self::MARK.' notes'],
                    [$connections[$id]['relationship_type'], $connections[$id]['relationship_label'], $connections[$id]['notes']], "{$user->username} {$id}");
            }
        }
    }

    #[Test]
    public function test_a_masked_node_and_connection_keep_what_draws_them(): void
    {
        $graph = $this->send($this->reader, 'GET', '/api/event-plans/plan/graph')->assertOk();
        $nodes = array_column($graph->json('result.nodes'), null, 'record_id');
        $connections = array_column($graph->json('result.connections'), null, 'record_id');
        $this->assertCount(8, $nodes);
        $this->assertCount(4, $connections);
        foreach (['n-private' => 'Person (Unknown)', 'n-note' => 'Note (Unknown)', 'n-deleted' => 'Person (Unknown)',
            'n-event' => 'Event (Unknown)', 'n-plain' => 'Event (Unknown)', 'n-task' => 'Task (Unknown)'] as $id => $label) {
            $node = $nodes[$id];
            $this->assertSame([null, null, null, $label], [$node['label_override'], $node['notes'], $node['resolved_entity'], $node['display_label']], $id);
            $this->assertSame(['plan', '0.00'], [$node['event_plan_id'], $node['x']]);
        }
        $this->assertSame(['Best man', 'Has the rings', 'Best man'], [$nodes['n-public']['label_override'], $nodes['n-public']['notes'], $nodes['n-public']['display_label']]);
        foreach (['c-from', 'c-to', 'c-both'] as $id) {
            $connection = $connections[$id];
            $this->assertSame([null, null, null], [$connection['relationship_type'], $connection['relationship_label'], $connection['notes']], $id);
            $this->assertNotNull($connection['from_node_id']);
        }
        $this->assertSame(['friend', 'Old friends', 'Since school'],
            [$connections['c-open']['relationship_type'], $connections['c-open']['relationship_label'], $connections['c-open']['notes']]);

        // a change answers with the same: the nodes at a connection's ends are not in the answer, so they are looked up
        $moved = $this->send($this->planner, 'PUT', '/api/event-plans/plan/nodes/n-private', ['x' => 5])->assertOk()->json('result.node');
        $this->assertSame(['n-private', '5.00', null, null], [$moved['record_id'], $moved['x'], $moved['label_override'], $moved['notes']]);
        $drawn = $this->send($this->planner, 'PUT', '/api/event-plans/plan/connections/c-to', ['color' => '#123456'])->assertOk()->json('result.connection');
        $this->assertSame(['c-to', '#123456', null], [$drawn['record_id'], $drawn['color'], $drawn['relationship_label']]);
        $drawn = $this->send($this->planner, 'PUT', '/api/event-plans/plan/connections/c-open', ['color' => '#123456'])->assertOk()->json('result.connection');
        $this->assertSame('Old friends', $drawn['relationship_label']);
    }

    #[Test]
    public function test_nobody_writes_over_text_they_are_not_shown(): void
    {
        $hidden = self::hiddenText();
        foreach (['label_override', 'notes'] as $field) {
            foreach (['n-private', 'n-note', 'n-deleted', 'n-event', 'n-plain'] as $id) {
                $this->send($this->planner, 'PUT', "/api/event-plans/plan/nodes/{$id}", ['x' => 5, $field => 'Mine'])->assertForbidden();
            }
            $this->send($this->planner, 'PUT', '/api/event-plans/plan/nodes/n-public', [$field => 'Mine'])->assertOk()->assertJsonPath("result.node.{$field}", 'Mine');
            $this->send($this->planner, 'PUT', '/api/event-plans/plan/nodes/n-public', [$field => null])->assertOk()->assertJsonPath("result.node.{$field}", null);
        }
        foreach (['relationship_type', 'relationship_label', 'notes'] as $field) {
            foreach (['c-from', 'c-to', 'c-both'] as $id) {
                $this->send($this->planner, 'PUT', "/api/event-plans/plan/connections/{$id}", ['color' => '#000000', $field => 'Mine'])->assertForbidden();
            }
            $this->send($this->planner, 'PUT', '/api/event-plans/plan/connections/c-open', [$field => 'Mine'])->assertOk()->assertJsonPath("result.connection.{$field}", 'Mine');
            // nor writes it on a new connection of such a node
            $this->send($this->planner, 'POST', '/api/event-plans/plan/connections', ['from_node_id' => 'n-other', 'to_node_id' => 'n-private', $field => 'Mine'])->assertForbidden();
        }
        $this->assertSame($hidden, self::hiddenText());
        $this->assertSame(0, DB::table('event_plan_nodes')->where('x', 5)->count(), 'a refused change changes nothing');
        $this->assertSame(4, DB::table('event_plan_connections')->count());

        // whoever may read the record writes about it
        $this->send($this->admin, 'PUT', '/api/event-plans/plan/nodes/n-private', ['label_override' => 'Caterer'])->assertOk()->assertJsonPath('result.node.display_label', 'Caterer');
        $this->send($this->admin, 'PUT', '/api/event-plans/plan/connections/c-from', ['notes' => null])->assertOk();
        $this->assertNull(DB::table('event_plan_connections')->where('record_id', 'c-from')->value('notes'));
    }

    /** An event and a task are on the calendar with their title or the node's own label: for whoever may read them. */
    #[Test]
    public function test_the_calendar_has_the_linked_events_and_tasks_the_caller_may_read(): void
    {
        DB::table('event_plans')->where('record_id', 'plan')->update(['is_public' => true]);
        $shown = function (IdentityUser $user): array {
            $found = $this->send($user, 'GET', '/api/event-plans/plan/calendar', ['start_date' => '2030-06-01', 'end_date' => '2030-06-30'])->assertOk()->json('result.events');

            return array_column(array_filter($found, static fn (array $e): bool => ($e['type'] ?? null) === 'linked_entity'), 'title', 'entity_id');
        };
        foreach ([$this->planner, $this->reader, $this->writer] as $user) {
            $this->assertSame([], $shown($user));
        }
        foreach ([$this->colleague, $this->admin, $this->system] as $user) {
            $all = $shown($user);
            ksort($all);
            $this->assertSame(['event-plain' => self::MARK, 'event-private' => self::MARK.' label', 'task-private' => self::MARK], $all, $user->username);
        }
    }

    /** Removing a node or connection throws away what is written on it: not for a writer who is not shown it. */
    #[Test]
    public function test_a_node_or_connection_whose_text_the_caller_is_not_shown_is_removed_by_the_owner_only(): void
    {
        $plan = '/api/event-plans/plan';
        $hidden = self::hiddenText();
        // the same answer for a private, a deleted and an unloadable record; n-public is readable and its connections are not
        $answers = [];
        foreach (['nodes/n-private', 'nodes/n-deleted', 'nodes/n-note', 'nodes/n-event', 'nodes/n-plain', 'nodes/n-public', 'connections/c-from', 'connections/c-to', 'connections/c-both'] as $row) {
            $answers[] = $this->send($this->writer, 'DELETE', "{$plan}/{$row}")->assertForbidden()->getContent();
        }
        $this->assertCount(1, array_unique($answers));
        $this->assertSame([8, 4], [EventPlanNode::count(), EventPlanConnection::count()]);
        $this->assertSame($hidden, self::hiddenText());

        // one that another request took off between the find and the row lock is not found, and stays as it was left
        DB::beginTransaction();
        $raced = false;
        EventPlanConnection::retrieved(static function (EventPlanConnection $c) use (&$raced): void {
            if (! $raced && $c->record_id === 'c-open') {
                $raced = true;
                DB::table('event_plan_connections')->where('record_id', 'c-open')->update(['deleted' => 1, 'notes' => 'Taken off by another']);
            }
        });
        $this->send($this->planner, 'DELETE', "{$plan}/connections/c-open")->assertNotFound()->assertJsonPath('result', 'Connection not found');
        $this->assertTrue($raced);
        $this->assertSame('Taken off by another', DB::table('event_plan_connections')->where('record_id', 'c-open')->value('notes'));
        DB::rollBack();

        // they move and resize them as before, and remove what they may read
        $this->send($this->writer, 'PUT', "{$plan}/nodes/n-deleted", ['x' => 5, 'width' => 300])->assertOk();
        $this->send($this->writer, 'DELETE', "{$plan}/connections/c-open")->assertOk();
        $this->send($this->writer, 'DELETE', "{$plan}/nodes/n-other")->assertOk();

        // the owner and the administrators remove any, the node of a deleted record too
        $this->send($this->planner, 'DELETE', "{$plan}/connections/c-both")->assertOk();
        $this->send($this->planner, 'DELETE', "{$plan}/nodes/n-deleted")->assertOk();
        $this->send($this->admin, 'DELETE', "{$plan}/nodes/n-note")->assertOk();
        $this->send($this->system, 'DELETE', "{$plan}/nodes/n-private")->assertOk();
        $this->assertEqualsCanonicalizing(['n-event', 'n-plain', 'n-public', 'n-task'], EventPlanNode::pluck('record_id')->all());
        $this->assertSame(0, EventPlanConnection::count());
    }

    /** Every removal, for records in any state and every kind of caller who may change the plan; the reference is mayRead(). */
    #[Test]
    public function test_every_removal_agrees_with_the_rule_for_records_in_any_state(): void
    {
        IdentityPartition::create(['record_id' => self::P.'-2', 'name' => 'Elsewhere', 'is_active' => true]);
        $seed = (int) (getenv('PBT_SEED') ?: 20261225);
        $r = new Randomizer(new Mt19937($seed));
        $seen = ['removed' => 0, 'removed unread' => 0, 'refused' => 0];
        for ($i = 0, $n = max(6, (int) ((int) (getenv('PBT_ITERATIONS') ?: 100) / 10)); $i < $n; $i++) {
            DB::beginTransaction();
            $viewer = [$this->writer, $this->writer, $this->writer, $this->planner, $this->admin, $this->system][$r->getInt(0, 5)];
            $states = $this->draw($r, $viewer, self::RECORDS);
            $nodes = DB::table(self::NODES)->pluck('entity_id', 'record_id')->map(fn (string $record): bool => $this->mayRead($viewer, $states[$record]))->all();
            $connections = DB::table(self::CONNECTIONS)->get(['record_id', 'from_node_id', 'to_node_id'])->keyBy('record_id')->all();
            foreach ([...array_keys($nodes), ...array_keys($connections)] as $id) {
                $its = array_filter($connections, static fn (object $c): bool => in_array($id, [$c->record_id, $c->from_node_id, $c->to_node_id], true));
                $readable = ($nodes[$id] ?? true) && array_filter($its, static fn (object $c): bool => ! $nodes[$c->from_node_id] || ! $nodes[$c->to_node_id]) === [];
                $done = $viewer !== $this->writer || $readable;
                DB::beginTransaction();
                $response = $this->send($viewer, 'DELETE', '/api/event-plans/plan/'.(isset($nodes[$id]) ? 'nodes' : 'connections')."/{$id}");
                $what = "{$id}: {$response->status()} {$response->getContent()}, seed {$seed}, iteration {$i}, {$viewer->username}: ".json_encode($states);
                $this->assertSame($done ? 200 : 403, $response->status(), $what);
                $this->assertEqualsCanonicalizing(array_keys($done ? array_diff_key($nodes, [$id => 1]) : $nodes), EventPlanNode::pluck('record_id')->all(), $what);
                $this->assertEqualsCanonicalizing(array_keys($done ? array_diff_key($connections, $its) : $connections), EventPlanConnection::pluck('record_id')->all(), $what);
                $seen[$done ? 'removed' : 'refused']++;
                $seen['removed unread'] += (int) ($done && ! $readable);
                DB::rollBack();
            }
            DB::rollBack();
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what}");
        }
    }

    /** A record the caller may not read, one that is deleted and an id of nothing are answered alike wherever a record is named. */
    #[Test]
    public function test_a_hidden_a_deleted_and_an_unknown_record_are_answered_alike(): void
    {
        $plan = '/api/event-plans/plan';
        $node = static fn (string $id): array => ['entity_type' => 'person', 'entity_id' => $id];
        foreach ([
            'nodes' => ['POST', "{$plan}/nodes", $node, 404],
            'nodes/bulk' => ['POST', "{$plan}/nodes/bulk", static fn (string $id): array => ['nodes' => [$node($id)]], 404],
            'a seat' => ['POST', "{$plan}/seat-plans/seating/assignments", static fn (string $id): array => ['seat_table_id' => 'table', 'seat_number' => 4, 'person_id' => $id], 422],
        ] as $what => [$method, $url, $data, $status]) {
            $answers = array_map(function (string $id) use ($method, $url, $data): string {
                $response = $this->send($this->planner, $method, $url, $data($id));

                return $response->status().' '.$response->getContent();
            }, ['person-private', 'person-deleted', 'no-such-person']);
            $this->assertStringStartsWith((string) $status, $answers[0]);
            $this->assertCount(1, array_unique($answers), $what.implode("
", $answers));
        }
    }

    /**
     * What is written about a seat's guest who is a person the caller may not read (their address, what they
     * may eat, what they need) is for whoever may change the plan: the guest list is theirs, and a form
     * filled without it would blank it. A reader is told the guest's name alone.
     */
    #[Test]
    public function test_a_seats_guest_details_are_for_whoever_may_read_the_person_or_change_the_plan(): void
    {
        $details = ['guest_email' => 'guest@example.com', 'dietary_requirements' => 'No nuts', 'accessibility_needs' => 'A ramp', 'notes' => 'Arrives late'];
        DB::table('seat_assignments')->where('record_id', 'seat')->update($details);
        SeatAssignment::forceCreate($details + [
            'record_id' => 'seat-guest', 'partition_id' => self::P, 'seat_table_id' => 'table', 'seat_number' => 2, 'guest_name' => "Nobody's person", 'rsvp_status' => 'pending',
        ]);
        $hidden = array_fill_keys(array_keys($details), null);
        $plan = '/api/event-plans/plan/seat-plans/seating';
        $seats = fn (IdentityUser $user): array => array_map(
            static fn (array $seat): array => ['guest_name' => $seat['guest_name'], 'person' => $seat['person'] ?? null, 'details' => array_intersect_key($seat, $details)],
            array_column($this->send($user, 'GET', $plan)->assertOk()->json('result.seat_plan.tables.0.assignments'), null, 'record_id'),
        );
        IdentityPartition::create(['record_id' => self::P.'-2', 'name' => 'Elsewhere', 'is_active' => true]);
        $r = new Randomizer(new Mt19937($seed = (int) (getenv('PBT_SEED') ?: 20261225)));
        $seen = ['hidden' => 0, 'read' => 0, 'theirs to change' => 0];
        for ($i = 0; $i < 40; $i++) {
            DB::beginTransaction();
            $viewer = [$this->reader, $this->reader, $this->writer, $this->planner, $this->admin, $this->system][$r->getInt(0, 5)];
            $state = $this->draw($r, $viewer, array_intersect_key(self::RECORDS, ['person-private' => 1]))['person-private'];
            $may = $viewer === $this->reader ? $this->mayRead($viewer, $state) : null;
            $shown = $seats($viewer);
            $what = "seed {$seed}, iteration {$i}, {$viewer->username}: ".json_encode($state);
            $this->assertEquals($may === false ? $hidden : $details, $shown['seat']['details'], $what);
            $this->assertSame('Guest one', $shown['seat']['guest_name'], $what);
            if ($may === false) {
                $this->assertNull($shown['seat']['person'], $what);
            }
            $this->assertEquals($details, $shown['seat-guest']['details'], 'a guest who is no person of the database: '.$what);
            $seen[match ($may) { false => 'hidden', true => 'read', null => 'theirs to change' }]++;
            DB::rollBack();
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what}");
        }

        // a writer's form, saved as it was filled, and a writer's change of something else blank nothing
        $kept = static fn (): array => (array) DB::table('seat_assignments')->where('record_id', 'seat')->first(['person_id', 'guest_name', ...array_keys($details)]);
        $before = $kept();
        $form = array_column($this->send($this->writer, 'GET', $plan)->assertOk()->json('result.seat_plan.tables.0.assignments'), null, 'record_id')['seat'];
        $this->assertNull($form['person']);
        $sent = array_intersect_key($form, ['person_id' => 1, 'guest_name' => 1, 'rsvp_status' => 1] + $details);
        $this->assertCount(7, $sent);
        $this->send($this->writer, 'PUT', "{$plan}/assignments/seat", $sent)->assertOk();
        $this->assertSame($before, $kept());
        $this->send($this->writer, 'PUT', "{$plan}/assignments/seat", ['rsvp_status' => 'confirmed'])->assertOk()->assertJsonPath('result.assignment.guest_email', 'guest@example.com');
        $this->assertSame($before, $kept());
        // a seat whose table or seat plan is gone is no plan's: its details are for nobody, and nothing fails
        foreach (['seat_tables' => 'table', 'seat_plans' => 'seating'] as $table => $id) {
            DB::beginTransaction();
            DB::table($table)->where('record_id', $id)->update(['deleted' => 1]);
            $seat = SeatAssignment::findOrFail('seat');
            (new LinkedRecords($this->planner))->hideUnreadable($seat);
            $this->assertEquals($hidden, array_intersect_key($seat->toArray(), $details), $table);
            DB::rollBack();
        }
        // a reader has no way to
        $this->send($this->reader, 'PUT', "{$plan}/assignments/seat", ['rsvp_status' => 'declined'])->assertForbidden();
    }

    /** Whoever uploaded a file may read it (LinkedRecordRules::file(), core's rule for files), so they may put it on a plan. */
    #[Test]
    public function test_a_file_is_linked_by_whoever_uploaded_it(): void
    {
        foreach (['mine' => $this->planner, 'theirs' => $this->colleague] as $id => $uploader) {
            DB::table('files')->insert([
                'record_id' => "file-{$id}", 'partition_id' => self::P, 'original_filename' => 'plan.pdf', 'storage_path' => "{$id}.pdf", 'storage_disk' => 'local', 'file_size' => 1,
                'file_type' => 'document', 'file_extension' => 'pdf', 'mime_type' => 'application/pdf', 'file_hash' => str_repeat('a', 64), 'uploaded_by' => $uploader->record_id, 'created_by' => $this->colleague->record_id, 'updated_by' => $this->planner->record_id,
                'is_public' => false, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->send($this->planner, 'POST', '/api/event-plans/plan/nodes', ['entity_type' => 'file', 'entity_id' => 'file-mine', 'notes' => 'Mine'])->assertCreated()->assertJsonPath('result.node.notes', 'Mine');
        $this->send($this->planner, 'POST', '/api/event-plans/plan/nodes', ['entity_type' => 'file', 'entity_id' => 'file-theirs'])->assertNotFound();
    }

    /** The generate creates events: only for whoever may create one, in a partition where the app is on. */
    #[Test]
    public function test_generating_events_asks_what_creating_an_event_asks(): void
    {
        $gates = static function (string $method, string $uri): array {
            $found = array_filter(Route::getRoutes()->getRoutes(), static fn (RoutingRoute $r): bool => $r->uri() === $uri && in_array($method, $r->methods(), true));

            return array_values(array_diff(array_first($found)->gatherMiddleware(), ['auth.api']));
        };
        $create = $gates('POST', 'api/events');
        $this->assertContains('permission:events.create', $create);
        $this->assertSame([], array_diff($create, $gates('POST', 'api/event-plans/{id}/recurring-patterns/{patternId}/generate')), "every gate of an event's create");

        // whoever may edit the plan but not create events is refused, and no event is there
        DB::table('event_plans')->where('record_id', 'plan')->update(['created_by' => $this->reader->record_id]);
        $url = '/api/event-plans/plan/recurring-patterns/pattern/generate';
        $this->send($this->reader, 'POST', $url, ['limit' => 2])->assertForbidden();
        $this->assertSame(0, DB::table('events')->whereNotNull('source_pattern_id')->count());
    }

    /**
     * The routes that link a record: refused for one the caller may not read (a system user links one of
     * this partition that is not deleted, as everybody else).
     *
     * @param  \Closure(string): bool  $may
     * @return array<string, bool> route => refused
     */
    private function refusals(IdentityUser $viewer, \Closure $may): array
    {
        return [
            'PUT api/event-plans/{id}/connections/{connId} c-open' => $viewer !== $this->system && (! $may('person-public') || ! $may('person-other')), // sends a text
            'POST api/event-plans/{id}/nodes' => ! $may('person-new'),
            'POST api/event-plans/{id}/nodes/bulk' => ! $may('person-new') || ! $may('person-newer'),
            'POST api/event-plans/{id}/seat-plans/{planId}/assignments' => ! $may('person-public'),
            'POST api/event-plans/{id}/seat-plans/{planId}/auto-assign' => ! $may('person-public'),
        ];
    }

    /** How a record may lie in the database: whose, public or not, shared with the viewer or not (any more), deleted, elsewhere. */
    private const STATES = ['mine' => [false, true], 'public' => [false, true], 'share' => ['none', 'live', 'expired', 'withdrawn', 'other'], 'deleted' => [false, false, false, true], 'elsewhere' => [false, false, false, true]];

    /**
     * Lays the records in the states drawn and marks every text with the id of what it is written on.
     *
     * @param  array<string, array{table: string, type: string, title: string}> $records
     * @return array<string, array<string, bool|string>> record id => its state
     */
    private function draw(Randomizer $r, IdentityUser $viewer, array $records): array
    {
        $states = [];
        foreach ($records as $id => ['table' => $table, 'type' => $type, 'title' => $title]) {
            $states[$id] = $s = array_map(static fn (array $of): mixed => $of[$r->getInt(0, count($of) - 1)], self::STATES);
            DB::table($table)->where('record_id', $id)->update([
                $title => "Mk.{$id}.", 'created_by' => ($s['mine'] ? $viewer : $this->colleague)->record_id, 'is_public' => $s['public'],
                'deleted' => $s['deleted'], 'partition_id' => $s['elsewhere'] ? self::P.'-2' : self::P,
            ]);
            if ($s['share'] !== 'none') {
                DB::table('record_shares')->insert([
                    'record_id' => "share-{$id}", 'shareable_type' => $type, 'shareable_id' => $id, 'permission' => 'read', 'partition_id' => self::P,
                    'shared_with_user_id' => ($s['share'] === 'other' ? $this->colleague : $viewer)->record_id, 'shared_by' => $this->colleague->record_id,
                    'created_by' => $this->colleague->record_id, 'deleted' => $s['share'] === 'withdrawn', 'expires_at' => $s['share'] === 'expired' ? now()->subMinute() : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        foreach ([[self::NODES, self::NODE_TEXT], [self::CONNECTIONS, self::CONNECTION_TEXT]] as [$table, $fields]) {
            foreach (DB::table($table)->pluck('record_id') as $id) {
                DB::table($table)->where('record_id', $id)->update(array_map(static fn (string $text): string => str_replace('ID', $id, $text), $fields));
            }
        }

        return $states;
    }

    /**
     * The reference, written from the rule and not from the code: a record is read by a system user, the
     * partition's administrators, its creator, everybody when it is public and whoever it is shared with, and
     * by nobody once it is deleted, nor from another partition.
     *
     * @param array<string, bool|string> $state
     */
    private function mayRead(IdentityUser $viewer, array $state): bool
    {
        return ! $state['deleted'] && ! $state['elsewhere']
            && (in_array($viewer, [$this->admin, $this->system], true) || $state['mine'] || $state['public'] || $state['share'] === 'live');
    }

    /**
     * Every route of the module, for records that lie in any state, and three kinds of viewer: what is written
     * about a record is in an answer, a live message only for whoever may read it (the reference above;
     * for a connection: both records); the graph and the plan itself show them all of it; and it is
     * written only by them.
     */
    #[Test]
    public function test_every_route_agrees_with_the_rule_for_records_in_any_state(): void
    {
        IdentityPartition::create(['record_id' => self::P.'-2', 'name' => 'Elsewhere', 'is_active' => true]);
        $seed = (int) (getenv('PBT_SEED') ?: 20261224);
        $r = new Randomizer(new Mt19937($seed));
        $live = [];
        Event::listen('*', static function (string $name, array $payload) use (&$live): void {
            if (($payload[0] ?? null) instanceof ShouldBroadcast) {
                $live[] = $payload[0]->broadcastWith();
            }
        });
        $seen = ['shown' => 0, 'hidden' => 0, 'refused' => 0, 'written' => 0];
        for ($i = 0, $n = max(3, (int) ((int) (getenv('PBT_ITERATIONS') ?: 100) / 10)); $i < $n; $i++) {
            DB::beginTransaction();
            $viewer = [$this->planner, $this->planner, $this->admin, $this->system][$r->getInt(0, 3)];
            $states = $this->draw($r, $viewer, self::RECORDS);
            $context = "seed {$seed}, iteration {$i}, {$viewer->username}: ".json_encode($states);
            $nodes = $connections = [];
            foreach (DB::table(self::NODES)->get(['record_id', 'entity_id']) as $node) {
                $nodes[$node->record_id] = $viewer === $this->system || $this->mayRead($viewer, $states[$node->entity_id]);
            }
            foreach (DB::table(self::CONNECTIONS)->get(['record_id', 'from_node_id', 'to_node_id']) as $connection) {
                $connections[$connection->record_id] = $nodes[$connection->from_node_id] && $nodes[$connection->to_node_id];
            }
            $told = $nodes + $connections + array_map(fn (array $state): bool => $viewer === $this->system || $this->mayRead($viewer, $state), $states);
            $refused = $this->refusals($viewer, fn (string $record): bool => $this->mayRead($viewer, $states[$record]));
            $hidden = fn (): string => json_encode([
                DB::table(self::NODES)->whereIn('record_id', array_keys($nodes, false, true))->orderBy('record_id')->get(['record_id', ...array_keys(self::NODE_TEXT)]),
                DB::table(self::CONNECTIONS)->whereIn('record_id', array_keys($connections, false, true))->orderBy('record_id')->get(['record_id', ...array_keys(self::CONNECTION_TEXT)]),
            ], JSON_THROW_ON_ERROR);
            $before = $hidden();

            foreach (self::calls() as $route => $list) {
                [$method, $uri] = explode(' ', $route);
                foreach ($list as [$path, $data]) {
                    DB::beginTransaction();
                    $live = [];
                    $response = $this->send($viewer, $method, self::path($uri, $path), $data);
                    $what = "{$route} ".json_encode($path)." ({$context})";
                    $refusal = $refused["{$route} ".implode('', $path)] ?? $refused[$route] ?? null;
                    if ($refusal !== null) {
                        $this->assertSame($refusal, ! $response->isSuccessful(), "{$what}: {$response->status()} {$response->getContent()}");
                        $seen['refused'] += (int) $refusal;
                    } elseif (! in_array($route, self::EITHER, true)) {
                        $this->assertTrue($response->isSuccessful(), "{$what}: {$response->status()} {$response->getContent()}");
                    }
                    preg_match_all('/Mk\.([\w-]+)\./', $response->getContent().json_encode($live, JSON_THROW_ON_ERROR), $marks);
                    foreach (array_unique($marks[1]) as $id) {
                        $this->assertTrue($told[$id], "{$id} is told: {$what}");
                        $seen['shown']++;
                    }
                    if (! in_array($method, ['GET', 'DELETE'], true)) {
                        $this->assertSame($before, $hidden(), "text the caller is not shown was changed: {$what}");
                    }
                    DB::rollBack();
                }
            }

            // nothing readable is hidden, and everything else is, on the graph and on the plan
            foreach ([['/graph', 'result'], ['', 'result.event_plan']] as [$url, $at]) {
                $shown = $this->send($viewer, 'GET', self::path('api/event-plans/{id}', []).$url)->assertOk()->json($at);
                foreach ([['nodes', $nodes, self::NODE_TEXT], ['connections', $connections, self::CONNECTION_TEXT]] as [$key, $readable, $fields]) {
                    $this->assertCount(count($readable), $shown[$key], $context);
                    foreach ($shown[$key] as $row) {
                        foreach ($fields as $field => $text) {
                            $stored = str_replace('ID', $row['record_id'], $text);
                            $this->assertEquals($readable[$row['record_id']] ? (json_decode($stored, true) ?? $stored) : null, $row[$field], "{$key} {$row['record_id']} {$field}: {$context}");
                        }
                        $seen['hidden'] += (int) ! $readable[$row['record_id']];
                    }
                }
            }
            // and it is written by whoever is shown it
            foreach ([['nodes', $nodes, self::NODE_WRITES], ['connections', $connections, self::CONNECTION_WRITES]] as [$key, $readable, $writes]) {
                foreach ($readable as $id => $may) {
                    $field = array_keys($writes)[$r->getInt(0, count($writes) - 1)];
                    $response = $this->send($viewer, 'PUT', self::path('api/event-plans/{id}', [])."/{$key}/{$id}", [$field => $writes[$field]]);
                    $this->assertSame($may ? 200 : 403, $response->status(), "{$key} {$id} {$field}: {$context}");
                    $seen['written'] += (int) $may;
                }
            }
            $this->assertSame($before, $hidden(), $context);
            DB::rollBack();
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThan(0, $count, "non-vacuous: {$what}");
        }
    }
}

/** A task of the tasks module, whose model this service does not load. */
class MaskedTask extends BaseEntity
{
    protected $table = 'tasks';

    protected $casts = ['due_date' => 'date'];
}
