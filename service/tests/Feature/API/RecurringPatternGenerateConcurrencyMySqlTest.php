<?php

namespace Tests\Feature\API;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Services\EventInstanceGeneratorService;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * Two generate calls for the same pattern and range at once (decided 2026-11-30: generation is
 * serialised per pattern). generateFromPattern() skips the dates the pattern already has
 * (generatedDays()), but two calls that both read before either wrote both saw none and both
 * created every date. It now takes the pattern row FOR UPDATE first in its transaction, before
 * that read, so the second call waits for the first to commit and then finds its dates.
 *
 * Generate A runs on `ep_gen_a`; when A's transaction reads the pattern's events, generate B runs
 * to its end on `ep_gen_b`, as another request meanwhile. With the lock B waits for A's, and as A
 * cannot go on while B runs in this one process, B's wait times out (innodb_lock_wait_timeout 2 s)
 * and B is run again after A, as it would have gone on after its wait. Either way there must be
 * exactly one event per date. Rows are committed and deleted afterwards. Run with
 * `docker/bin/solari test-backend event-planning --db=mysql` (pattern:
 * iap PaymentsModelConcurrencyMySqlTest).
 */
class RecurringPatternGenerateConcurrencyMySqlTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'ep_gen_a';

    private const B = 'ep_gen_b';

    private string $defaultConnection = '';

    private string $suffix = '';

    private string $partitionId = '';

    private string $planId = '';

    private string $patternId = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('needs MySQL row locks and a second connection: run `docker/bin/solari test-backend event-planning --db=mysql`');
        }

        $this->defaultConnection = DB::getDefaultConnection();
        $base = config("database.connections.{$this->defaultConnection}");
        config(['database.connections.'.self::A => $base, 'database.connections.'.self::B => $base]);
        DB::connection(self::B)->statement('SET SESSION innodb_lock_wait_timeout = 2');
        DB::setDefaultConnection(self::A);

        $this->suffix = substr(uniqid(), -8);
        $this->partitionId = 'gen-race-part-'.$this->suffix;
        IdentityPartition::create(['record_id' => $this->partitionId, 'name' => 'Generate Race '.$this->suffix, 'is_active' => true]);
        $user = IdentityUser::create([
            'record_id' => 'gen-race-user-'.$this->suffix, 'partition_id' => $this->partitionId, 'username' => 'genrace'.$this->suffix,
            'email' => 'genrace'.$this->suffix.'@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $plan = EventPlan::create([
            'partition_id' => $this->partitionId, 'title' => 'Race', 'timezone' => 'UTC', 'created_by' => $user->record_id,
        ]);
        $this->planId = $plan->record_id;
        $this->patternId = RecurringEventPattern::create([
            'partition_id' => $this->partitionId, 'event_plan_id' => $this->planId, 'name' => 'Standup',
            'recurrence_type' => 'daily', 'interval_value' => 1, 'start_date' => '2026-12-10',
            'event_template' => ['title' => 'Standup', 'start_time' => '09:00'],
        ])->record_id;
    }

    protected function tearDown(): void
    {
        if ($this->defaultConnection !== '') {
            DB::setDefaultConnection(self::A);
            $a = DB::connection(self::A);
            $a->table('event_plan_nodes')->where('event_plan_id', $this->planId)->delete();
            $a->table('events')->where('partition_id', $this->partitionId)->delete();
            $a->table('recurring_event_patterns')->where('partition_id', $this->partitionId)->delete();
            $a->table('event_plans')->where('partition_id', $this->partitionId)->delete();
            $a->table('identity_users')->where('partition_id', $this->partitionId)->delete();
            $a->table('identity_partitions')->where('record_id', $this->partitionId)->delete();
            DB::disconnect(self::A);
            DB::disconnect(self::B);
            DB::setDefaultConnection($this->defaultConnection);
        }

        parent::tearDown();
    }

    public function test_two_generates_of_the_same_range_at_once_make_one_event_per_date(): void
    {
        $during = ['ran' => false, 'made' => null, 'waited' => null];
        DB::listen(function (QueryExecuted $query) use (&$during): void {
            if ($during['ran'] || $query->connectionName !== self::A || DB::connection(self::A)->transactionLevel() < 1
                || ! str_contains(strtolower($query->sql), 'from `events`')) {
                return;
            }
            $during['ran'] = true; // A has read the pattern's events: B now
            try {
                $during['made'] = count($this->on(self::B, fn (): array => $this->generate()));
            } catch (QueryException $e) {
                $during['waited'] = $e; // B waited for A's lock on the pattern
            }
        });

        $made = count($this->generate());

        $this->assertTrue($during['ran'], 'generate B never ran');
        if ($during['waited'] !== null) {
            $this->assertStringContainsString('Lock wait timeout', $during['waited']->getMessage());
            $during['made'] = count($this->on(self::B, fn (): array => $this->generate())); // after A, as after its wait
        }

        $perDate = [];
        foreach (DB::connection(self::A)->table('events')->where('source_pattern_id', $this->patternId)->where('deleted', false)->pluck('start_date') as $date) {
            $day = substr((string) $date, 0, 10);
            $perDate[$day] = ($perDate[$day] ?? 0) + 1;
        }
        ksort($perDate);
        $this->assertSame(['2026-12-10' => 1, '2026-12-11' => 1, '2026-12-12' => 1], $perDate, 'events per date');
        $this->assertSame(3, $made + $during['made'], "the two calls' events");
    }

    /** generateFromPattern() for the first 3 dates, on the default connection (A, or B in on()). */
    private function generate(): array
    {
        $pattern = RecurringEventPattern::findOrFail($this->patternId);

        return (new EventInstanceGeneratorService())->generateFromPattern($pattern, 3, null, false);
    }

    /**
     * Run $work as another request: every query on $connection.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function on(string $connection, callable $work): mixed
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);
        try {
            return $work();
        } finally {
            DB::setDefaultConnection($previous);
        }
    }
}
