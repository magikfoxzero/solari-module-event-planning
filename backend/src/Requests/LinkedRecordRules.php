<?php

namespace NewSolari\EventPlanning\Requests;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\Core\Validation\ReadableRecord;
use NewSolari\Core\Validation\UnlessUnchanged;
use NewSolari\EventPlanning\Models\EventPlan;

/**
 * The records a plan links to by id must be ones the caller can READ (core ReadableRecord:
 * owner, partition admin, system user, public, live share), not merely exist in the partition:
 * the responses load them (EventPlan::budget, SeatAssignment::person, SeatPlan::floorPlanImage),
 * so a link to a colleague's private budget, person or file handed it to the caller in full
 * (reproduced 2026-11-29).
 *
 * Table mode: the rule reads the record's row, so it needs neither the module enabled nor its model;
 * every table is in the shared database, and composer.json requires the packages that make them.
 * The share types are the morph aliases record_shares uses for each.
 */
final class LinkedRecordRules
{
    public static function budget(mixed $user, ?string $partitionId): ReadableRecord
    {
        return ReadableRecord::table('budgets', $user, $partitionId, ['budget', 'budgets']);
    }

    public static function person(mixed $user, ?string $partitionId): ReadableRecord
    {
        return ReadableRecord::table('people', $user, $partitionId, ['person', 'people']);
    }

    /**
     * A file of the plan's partition (where /api/files/upload stores one uploaded while working
     * there: FilesPlugin::newFilePartition()), owned by uploaded_by. Until 2026-12-22 a system user
     * could link a file of their home partition to another partition's plan.
     */
    public static function file(mixed $user, ?string $partitionId): ReadableRecord
    {
        return ReadableRecord::table('files', $user, $partitionId, ['file', 'files'])
            ->ownedBy('uploaded_by', 'created_by');
    }

    /** The authenticated user of a request (set by the authentication middleware). */
    public static function user(Request $request): mixed
    {
        return $request->attributes->get('authenticated_user');
    }

    /**
     * The partition of the plan a /api/event-plans/{id}/… request works on: linked records must
     * be in the plan's partition (for everyone but system users that is the request's partition,
     * which RequireEventPlanWriteAccess has checked).
     */
    public static function planPartition(Request $request): ?string
    {
        $planId = $request->route('id');
        // ->value() is untyped; partition_id is a string column (null: no such plan)
        $partitionId = is_string($planId)
            ? EventPlan::withoutGlobalScopes()->where('record_id', $planId)->value('partition_id')
            : null;

        return is_string($partitionId) ? $partitionId : PartitionContext::current($request);
    }

    /**
     * A seat_table_id must be a table of the seat plan in the route ({planId}): bulk assignment
     * and assignment updates never checked it, so guests could be seated at another plan's
     * tables through one's own plan.
     */
    public static function tableOfSeatPlan(Request $request): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('seat_tables', 'record_id')
            ->where('seat_plan_id', (string) $request->route('planId'))
            ->where('deleted', 0); // 0, not false: the rule stringifies false to '' (matches nothing)
    }

    /**
     * The rule for a field on an existing record: an unchanged value is not re-checked, so a
     * link made while the record was readable does not block saving the form's other fields
     * once it is not. Core's UnlessUnchanged (invoices and prompt chains use it too); its rules()
     * is typed list<mixed>, so the rule list is built here from its same().
     *
     * @return list<ReadableRecord>
     */
    public static function unlessUnchanged(mixed $value, mixed $current, ReadableRecord $rule): array
    {
        return UnlessUnchanged::same($value, $current) ? [] : [$rule];
    }
}
