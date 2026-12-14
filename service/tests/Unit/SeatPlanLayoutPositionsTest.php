<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Services\SeatPlanLayoutService;
use NewSolari\Identity\Models\IdentityPartition;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where "auto-arrange" puts a seat plan's tables, per layout: theater rows of up to five, each
 * row centred; classroom rows of three; conference tables on an ellipse around (400, 300), the
 * first at the top; anything else a square grid. A plan without tables is left alone. Which
 * table takes which place is not stated: autoArrangeTables() reads the tables without an order
 * (SQLite gives them in insertion order, MySQL by record_id), so the test compares the places.
 */
class SeatPlanLayoutPositionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array{x: float|int, y: float|int}>  $actual
     * @param  list<array{0: float|int, 1: float|int}>  $expected
     */
    private function assertPositions(array $expected, array $actual): void
    {
        $this->assertCount(count($expected), $actual);
        foreach ($expected as $i => [$x, $y]) {
            $this->assertEqualsWithDelta($x, $actual[$i]['x'], 1e-9, "x of table {$i}");
            $this->assertEqualsWithDelta($y, $actual[$i]['y'], 1e-9, "y of table {$i}");
        }
    }

    #[Test]
    public function test_theater_rows_of_five_each_row_centred(): void
    {
        $layout = new SeatPlanLayoutService;
        $this->assertPositions([[150, 200], [330, 200], [510, 200], [690, 200], [870, 200], [420, 380], [600, 380]], $layout->generateTheaterLayout(7));
        $this->assertPositions([[150, 200], [330, 200], [510, 200]], $layout->generateTheaterLayout(3));
    }

    #[Test]
    public function test_classroom_rows_of_three(): void
    {
        $this->assertPositions([[100, 150], [350, 150], [600, 150], [100, 300]], (new SeatPlanLayoutService)->generateClassroomLayout(4));
    }

    #[Test]
    public function test_conference_tables_on_an_ellipse_from_the_top(): void
    {
        $layout = new SeatPlanLayoutService;
        $this->assertPositions([[400, 300]], $layout->generateConferenceLayout(1));
        $this->assertPositions([[400, 300]], $layout->generateConferenceLayout(0));
        $this->assertPositions([[400, 100], [400, 500]], $layout->generateConferenceLayout(2));
        $this->assertPositions([[400, 100], [700, 300], [400, 500], [100, 300]], $layout->generateConferenceLayout(4));
    }

    /** Banquet and theater divided by a column count of 0 here: a DivisionByZeroError until 2026-12-12. */
    #[Test]
    public function test_a_layout_of_no_tables_has_no_positions(): void
    {
        $layout = new SeatPlanLayoutService;
        $this->assertSame([], $layout->generateBanquetLayout(0));
        $this->assertSame([], $layout->generateTheaterLayout(0));
        $this->assertSame([], $layout->generateClassroomLayout(0));
        $this->assertSame([], $layout->generateGridLayout(0));
    }

    #[Test]
    public function test_a_square_grid_otherwise(): void
    {
        $this->assertPositions([[100, 100], [280, 100], [460, 100], [100, 280], [280, 280]], (new SeatPlanLayoutService)->generateGridLayout(5));
    }

    #[Test]
    public function test_auto_arrange_moves_each_table_to_its_layouts_place(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-layout', 'name' => 'L', 'is_active' => true]);
        $plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $partition->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'someone',
        ]);
        $expected = [
            'theater' => [[150, 200], [330, 200]],
            'classroom' => [[100, 150], [350, 150]],
            'conference' => [[400, 100], [400, 500]],
            'cabaret' => [[100, 100], [280, 100]], // no layout of its own: the grid
        ];
        foreach ($expected as $layoutType => $positions) {
            $seatPlan = SeatPlan::create([
                'record_id' => "sp-layout-{$layoutType}", 'partition_id' => $partition->record_id,
                'event_plan_id' => $plan->record_id, 'name' => $layoutType, 'layout_type' => $layoutType,
            ]);
            foreach ([1, 2] as $n) {
                SeatTable::create([
                    'record_id' => "st-layout-{$layoutType}-{$n}", 'partition_id' => $partition->record_id, 'seat_plan_id' => $seatPlan->record_id,
                    'name' => "T{$n}", 'table_number' => $n, 'table_type' => 'round', 'capacity' => 8, 'x' => 0, 'y' => 0,
                ]);
            }

            (new SeatPlanLayoutService)->autoArrangeTables($seatPlan);

            $places = SeatTable::where('seat_plan_id', $seatPlan->record_id)->get()
                ->map(fn (SeatTable $t): array => ['x' => (float) $t->x, 'y' => (float) $t->y])
                ->sortBy([['x', 'asc'], ['y', 'asc']])->values()->all();
            usort($positions, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $this->assertPositions($positions, $places);
        }

        $empty = SeatPlan::create([
            'record_id' => 'sp-layout-empty', 'partition_id' => $partition->record_id,
            'event_plan_id' => $plan->record_id, 'name' => 'Empty', 'layout_type' => 'theater',
        ]);
        (new SeatPlanLayoutService)->autoArrangeTables($empty);
        $this->assertSame(0, SeatTable::where('seat_plan_id', $empty->record_id)->count());
    }
}
