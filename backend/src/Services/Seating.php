<?php

namespace NewSolari\EventPlanning\Services;

use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatTable;

/**
 * The seat rules every route that seats, moves or removes a guest, or changes or deletes a table,
 * keeps (EVP-06: verification/smt/m18_seats.py, SeatAssignmentPropertyTest):
 *
 *  - no seat holds two guests: at most one live assignment per (table, seat number);
 *  - no table is over its capacity: every live assignment's seat number is 1..capacity, so a
 *    table never has more live guests than seats.
 *
 * Each such change runs in one transaction that first locks the rows of the tables it touches
 * (lockTables(), FOR UPDATE, in record_id order so two requests never wait on each other in a
 * cycle): two requests on one table are serialised, and the checks and the write see the same
 * seats and the same capacity (SeatAssignmentConcurrencyMySqlTest). Before 2026-12-02 the routes
 * checked, then wrote, with nothing in between: two requests could both find a seat free (the
 * unique index then made the second a 500) or a capacity change and an assignment could pass each
 * other's check.
 */
final class Seating
{
    public const SEAT_TAKEN = 'Seat is already assigned';

    public const OVER_CAPACITY = 'Seat number exceeds table capacity';

    public const BELOW_A_SEAT = 'Capacity is below an assigned seat number';

    /** archived_by of a removed guest's row archived to free its seat (releaseRemoved()). */
    public const ARCHIVED_BY = 'event-planning-reseat';

    /**
     * The live tables of seat plan $seatPlanId among $tableIds, keyed by record_id, their rows
     * locked FOR UPDATE until the transaction ends (call it inside DB::transaction()). Lock first,
     * then read: the reads that follow see every assignment committed by the lock's last holder.
     *
     * @param  iterable<string>  $tableIds
     * @return array<string, SeatTable>
     */
    public static function lockTables(string $seatPlanId, iterable $tableIds): array
    {
        $ids = [];
        foreach ($tableIds as $id) {
            $ids[$id] = true;
        }
        $ids = array_keys($ids);
        sort($ids, SORT_STRING);

        $locked = [];
        foreach (SeatTable::where('seat_plan_id', $seatPlanId)->whereIn('record_id', $ids)
            ->orderBy('record_id')->lockForUpdate()->get() as $table) {
            $locked[$table->record_id] = $table;
        }

        return $locked;
    }

    /**
     * Every live table of seat plan $seatPlanId, locked as lockTables() locks them (auto-assign
     * and the deletes of a seat plan or a plan).
     *
     * @return array<string, SeatTable>
     */
    public static function lockTablesOf(string $seatPlanId): array
    {
        $locked = [];
        foreach (SeatTable::where('seat_plan_id', $seatPlanId)->orderBy('record_id')->lockForUpdate()->get() as $table) {
            $locked[$table->record_id] = $table;
        }

        return $locked;
    }

    /**
     * Why seat $seat of $table cannot take a guest (null: it can): a number outside 1..capacity,
     * or a live guest there. $except: the assignment being moved, which may stay where it is.
     */
    public static function refusal(SeatTable $table, int $seat, ?string $except = null): ?string
    {
        if ($seat < 1 || $seat > $table->capacity) {
            return self::OVER_CAPACITY;
        }

        $taken = SeatAssignment::where('seat_table_id', $table->record_id)
            ->where('seat_number', $seat)
            ->when($except !== null, fn ($query) => $query->where('record_id', '!=', $except))
            ->exists();

        return $taken ? self::SEAT_TAKEN : null;
    }

    /** The highest seat number a live guest has at $table (0: none): its capacity cannot go below it. */
    public static function highestSeat(SeatTable $table): int
    {
        $highest = SeatAssignment::where('seat_table_id', $table->record_id)->max('seat_number');

        return is_numeric($highest) ? (int) $highest : 0; // an int column: int, or the driver's digits
    }

    /**
     * Free seat $seat of table $tableId from the guests removed from it. A removed guest is a
     * soft-deleted row, and seat_assignments' unique (seat_table_id, seat_number) covers deleted
     * rows, so a removed guest kept the seat for good: seating anyone there was a 500. Their rows
     * go to seat_assignments_archive now, as ArchiveService::archiveBatch() moves a deleted row
     * there after the retention period (the same columns, plus original_record_id, archived_at,
     * archived_by), and leave the table. Only deleted rows are touched; call it with the table
     * locked (lockTables()), right before the guest is seated.
     */
    public static function releaseRemoved(string $tableId, int $seat): void
    {
        $removed = DB::table('seat_assignments')
            ->where('seat_table_id', $tableId)
            ->where('seat_number', $seat)
            ->where('deleted', true)
            ->get();

        foreach ($removed as $row) {
            $data = (array) $row;
            $id = $data['record_id'] ?? null;
            if (! is_string($id)) {
                continue; // record_id is the string primary key
            }
            unset($data['record_id']);
            $data['original_record_id'] = $id;
            $data['archived_at'] = now();
            $data['archived_by'] = self::ARCHIVED_BY;

            DB::table('seat_assignments_archive')->insert($data);
            DB::table('seat_assignments')->where('record_id', $id)->where('deleted', true)->delete();
        }
    }
}
