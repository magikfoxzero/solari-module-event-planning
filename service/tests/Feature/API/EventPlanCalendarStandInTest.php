<?php

namespace Tests\Feature\API;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Contracts\ConstrainsRecordAccess;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Services\CalendarService;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The calendar's linked records, for record types this service does not install: a stand-in model under the
 * 'invoice' alias (the morph map's Invoices model is not loadable here, so resolveModelClass() falls back to the
 * morph map), over a temporary table. MUT-8 "Who can reach a method" (2026-12-12): "every record type with a date
 * field casts it" and "no date type has its own access rule" do not make CalendarService's or calendarFor()'s
 * mutants equivalent, a stand-in reaches them.
 *
 *  - the default calendar (no entity types asked for) shows events and tasks only, not an invoice;
 *  - a date field stored as text (no date cast) is read: the record is on its day;
 *  - a system user's calendar is not filtered (calendarFor(): as every response for them, successResponse() leaves
 *    LinkedRecords::hideUnreadable() out): a linked record whose own rule (ConstrainsRecordAccess) refuses every reader is
 *    on it, while the plan's owner, filtered, does not get it.
 */
class EventPlanCalendarStandInTest extends TestCase
{
    use RefreshDatabase;

    private const P = 'partition-ep-cal-standin';

    private const TABLE = 'ep_cal_standin_records';

    /** @var array<string, class-string> */
    private array $morphMap = [];

    private IdentityUser $owner;

    private IdentityUser $root;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        IdentityPartition::create(['record_id' => self::P, 'name' => 'Cal', 'is_active' => true]);
        $planners = Group::create(['record_id' => 'group-ep-cal-standin', 'name' => 'Planners', 'partition_id' => self::P, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $planners->assignPermission(Permission::create([
                'record_id' => "perm-ep-cal-standin-{$action}", 'name' => "event-planning.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'EventPlan', 'partition_id' => self::P,
                'plugin_id' => 'event-planning-meta-app',
            ])->record_id);
        }
        $this->owner = IdentityUser::create([
            'record_id' => 'user-ep-cal-standin', 'partition_id' => self::P, 'username' => 'epcalstandin',
            'email' => 'epcalstandin@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->owner->partitions()->attach(self::P);
        $planners->addUser($this->owner->record_id);
        $this->root = IdentityUser::create([
            'record_id' => 'user-ep-cal-standin-root', 'partition_id' => self::P, 'username' => 'epcalstandinroot',
            'email' => 'epcalstandinroot@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->root->setSystemUser(true);

        $this->plan = EventPlan::create([
            'record_id' => 'ep-cal-standin-plan', 'partition_id' => self::P, 'title' => 'Plan', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->owner->record_id,
        ]);

        DB::statement(DB::getDriverName() === 'mysql' ? 'drop temporary table if exists `'.self::TABLE.'`' : 'drop table if exists "'.self::TABLE.'"');
        Schema::create(self::TABLE, static function (Blueprint $t): void {
            $t->temporary();
            $t->string('record_id', 36)->primary();
            $t->string('partition_id', 36);
            $t->string('created_by', 36);
            $t->string('name');
            $t->date('due_date');
        });
        DB::table(self::TABLE)->insert([
            'record_id' => 'standin-invoice-1', 'partition_id' => self::P, 'created_by' => $this->owner->record_id,
            'name' => 'Venue deposit', 'due_date' => '2030-06-15',
        ]);
        EventPlanNode::create([
            'record_id' => 'node-standin-invoice-1', 'partition_id' => self::P, 'event_plan_id' => $this->plan->record_id,
            'entity_type' => 'invoice', 'entity_id' => 'standin-invoice-1', 'x' => 0, 'y' => 0,
        ]);
        $this->morphMap = Relation::morphMap();
    }

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    /** @param class-string<Model> $class */
    private function invoiceIs(string $class): void
    {
        Relation::morphMap(['invoice' => $class]);
    }

    /**
     * @param  list<string>  $types
     * @return list<array<string, mixed>>
     */
    private function linked(array $types = []): array
    {
        $events = (new CalendarService)->getEventsForDateRange($this->plan, Carbon::parse('2030-06-01'), Carbon::parse('2030-06-30'), $types);

        return array_values(array_filter($events, static fn (array $e): bool => ($e['type'] ?? null) === 'linked_entity'));
    }

    #[Test]
    public function test_the_default_calendar_shows_events_and_tasks_but_not_an_invoice(): void
    {
        $this->invoiceIs(CalendarStandInDatedInvoice::class);

        $this->assertSame([], $this->linked(), 'no entity types asked for: events and tasks only');

        $asked = $this->linked(['invoice']);
        $this->assertCount(1, $asked, 'asked for, the stand-in invoice resolves and is on its day');
        $this->assertSame('standin-invoice-1', $asked[0]['entity_id']);
        $this->assertSame('2030-06-15 00:00:00', $asked[0]['start_date']);
    }

    #[Test]
    public function test_a_date_stored_as_text_puts_the_record_on_its_day(): void
    {
        $this->invoiceIs(CalendarStandInTextInvoice::class);
        $this->assertIsString(CalendarStandInTextInvoice::query()->findOrFail('standin-invoice-1')->getAttribute('due_date'));

        $asked = $this->linked(['invoice']);
        $this->assertCount(1, $asked);
        $this->assertSame('standin-invoice-1', $asked[0]['entity_id']);
        $this->assertSame('2030-06-15 00:00:00', $asked[0]['start_date']);
    }

    #[Test]
    public function test_a_system_users_calendar_is_not_filtered_by_the_records_own_rule(): void
    {
        $this->invoiceIs(CalendarStandInGuardedInvoice::class);
        $url = "/api/event-plans/{$this->plan->record_id}/calendar?start_date=2030-06-01&end_date=2030-06-30&entity_types[]=invoice";

        $root = $this->authenticateAs($this->root, self::P)->getJson($url)->assertOk();
        $this->assertSame(['standin-invoice-1'], collect($root->json('result.events'))->where('type', 'linked_entity')->pluck('entity_id')->all());

        $owner = $this->authenticateAs($this->owner, self::P)->getJson($url)->assertOk();
        $this->assertSame([], collect($owner->json('result.events'))->where('type', 'linked_entity')->pluck('entity_id')->all(),
            "the owner's calendar is filtered: the record's own rule refuses them");
    }
}

/** A record type with a date field cast to a date, as an invoice's due_date. */
class CalendarStandInDatedInvoice extends Model
{
    protected $table = 'ep_cal_standin_records';

    protected $primaryKey = 'record_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $casts = ['due_date' => 'date'];
}

/** The same record with its date field read as stored (no cast): a string. */
class CalendarStandInTextInvoice extends Model
{
    protected $table = 'ep_cal_standin_records';

    protected $primaryKey = 'record_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;
}

/** The dated record with its own access rule, which refuses every reader. */
class CalendarStandInGuardedInvoice extends CalendarStandInDatedInvoice implements ConstrainsRecordAccess
{
    public function allowsRecordAccess(IdentityUserContract $user, string $action): bool
    {
        return false;
    }
}
