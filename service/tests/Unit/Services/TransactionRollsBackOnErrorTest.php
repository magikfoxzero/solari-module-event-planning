<?php

namespace Tests\Unit\Services;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Services\EventInstanceGeneratorService;
use NewSolari\Events\Models\Event;
use Tests\TestCase;

/**
 * EventInstanceGeneratorService::generateFromPattern() (and deleteGeneratedEvents()) opened its
 * transaction with DB::beginTransaction() and rolled it back in catch (\Exception): an \Error
 * inside it (a TypeError, a call to a missing method, ...) skipped the rollback and left the
 * transaction open. In a queue worker, a scheduler or any long-lived process the next job's writes
 * then joined it and its locks stayed held; in tests the next one failed with "There is already
 * an active transaction". It uses DB::transaction() now, which rolls back on any Throwable.
 * RefreshDatabase's own transaction is the level to return to.
 */
class TransactionRollsBackOnErrorTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_error_while_generating_events_leaves_no_transaction_open(): void
    {
        $pattern = new class extends RecurringEventPattern {
            public function getNextOccurrences(int $limit = 10, ?Carbon $startFrom = null): array
            {
                return [Carbon::now()];
            }
        };
        $pattern->setRelation('eventPlan', new EventPlan());
        $service = new class extends EventInstanceGeneratorService {
            protected function createEventFromPattern(RecurringEventPattern $pattern, Carbon $date, EventPlan $eventPlan): Event
            {
                throw new \Error('simulated TypeError inside the transaction');
            }
        };

        $level = DB::transactionLevel();
        $error = null;
        try {
            $service->generateFromPattern($pattern, 1);
        } catch (\Error $e) {
            $error = $e;
        }
        $leftOpen = DB::transactionLevel() - $level;
        while (DB::transactionLevel() > $level) {
            DB::rollBack(); // not left to the next test
        }

        $this->assertNotNull($error, 'the simulated \Error did not propagate');
        $this->assertSame('simulated TypeError inside the transaction', $error->getMessage());
        $this->assertSame(0, $leftOpen, 'the \Error left the transaction open');
    }
}
