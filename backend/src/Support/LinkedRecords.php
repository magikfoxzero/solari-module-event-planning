<?php

namespace NewSolari\EventPlanning\Support;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanConnection;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;

/**
 * The records a plan links to, as one user may see and link them: whoever may open or edit a plan
 * learns nothing from it about a record they may not read. Every success answer of the module goes
 * through hideUnreadable() (EventPlanningController::successResponse()); EventPlanMaskedOnEveryRouteTest
 * asks every route for what is hidden.
 */
final class LinkedRecords
{
    /** What is written on a node about its record. */
    public const NODE_TEXT = ['label_override', 'notes'];

    /** What is written on a connection about the relationship of its two ends. */
    public const CONNECTION_TEXT = ['relationship_type', 'relationship_label', 'notes'];

    /**
     * Tables behind StoreNodeRequest's entity types. The event-planning service installs only
     * a few of those modules, so their models are not loadable here, but every table is in
     * the shared database.
     */
    private const LINKABLE_TABLES = [
        'person' => 'people', 'place' => 'places', 'event' => 'events', 'note' => 'notes', 'task' => 'tasks',
        'file' => 'files', 'entity' => 'entities', 'inventory_object' => 'inventory_objects', 'budget' => 'budgets',
        'invoice' => 'invoices', 'tag' => 'tags', 'hypothesis' => 'hypotheses', 'motive' => 'motives',
    ];

    /** @var array<string, bool> node id => whether the user may read its record */
    private array $readable = [];

    /** @var array<string, bool> seat table id => whether the user may change its plan */
    private array $changes = [];

    public function __construct(private readonly IdentityUserContract $user) {}

    /**
     * Take out of a response the records a plan links to that the user may not read (core
     * RecordAccess: owner, partition admin, system user, public, live share): a plan's budget, a
     * seat's person, a seat plan's floor-plan file and a canvas node's linked record (all of them
     * reported 2026-11-29). The links themselves (budget_id, person_id, floor_plan_image_id,
     * entity_id) stay. The write-time checks (LinkedRecordRules, canLink()) stop new links to
     * unreadable records; this covers links made before them, and records made private since —
     * as InvoicesController::hideUnreadableBudget() does for an invoice's budget. With a node's record
     * goes what is written about it: NODE_TEXT, and CONNECTION_TEXT of the connections it is an end of
     * (they stayed in the graph for every reader of the plan, 2026-12-24). With a seat's person goes what
     * is written about them (SeatAssignment::GUEST_DETAILS), but not from whoever may change the plan: the
     * plan's own guest list is theirs to keep, and a form filled without it would blank it.
     *
     * Walks arrays, collections and paginators, so every endpoint is covered. Relations the
     * models' appended attributes would load anyway (SeatPlan -> tables -> assignments, and an
     * assignment's person through display_name) are loaded here first, then checked: display_name
     * lazy-loaded the person and serialised it in full, even where no endpoint asked for it.
     */
    public function hideUnreadable(mixed $value): void
    {
        if ($this->user->isSystemUser()) {
            return;
        }
        if ($value instanceof Paginator) {
            $value = $value->items();
        }
        if (is_iterable($value)) {
            foreach ($value as $item) {
                $this->hideUnreadable($item);
            }

            return;
        }

        if ($value instanceof EventPlan) {
            $budget = $value->relationLoaded('budget') ? $value->getRelation('budget') : null;
            if ($budget instanceof Model && ! $this->canRead($budget, 'budget')) {
                $value->setRelation('budget', null);
            }
            if ($value->relationLoaded('nodes')) {
                $this->hideUnreadable($value->getRelation('nodes')); // before the connections: their ends are known then
            }
            if ($value->relationLoaded('connections')) {
                $this->hideUnreadable($value->getRelation('connections'));
            }
        } elseif ($value instanceof SeatPlan) {
            $file = $value->relationLoaded('floorPlanImage') ? $value->getRelation('floorPlanImage') : null;
            if ($file instanceof Model && ! $this->canRead($file, 'file')) {
                $value->setRelation('floorPlanImage', null);
            }
            $value->loadMissing(class_exists(\NewSolari\People\Models\Person::class) ? 'tables.assignments.person' : 'tables.assignments');
            $this->hideUnreadable($value->getRelation('tables'));
        } elseif ($value instanceof SeatTable) {
            $value->loadMissing(class_exists(\NewSolari\People\Models\Person::class) ? 'assignments.person' : 'assignments');
            $this->hideUnreadable($value->getRelation('assignments'));
        } elseif ($value instanceof SeatAssignment) {
            if ($value->person_id) {
                if (! class_exists(\NewSolari\People\Models\Person::class)) {
                    $value->setRelation('person', null); // nothing to load (and display_name would throw)
                }
                $value->loadMissing('person');
                $person = $value->getRelation('person');
                // not loaded: by its row, and a deleted person is no one's, as RecordAccess has it
                if (! ($person instanceof Model ? $this->canRead($person, 'person') : $this->canLink('person', (string) $value->person_id, (string) $value->partition_id))) {
                    $value->setRelation('person', null); // display_name falls back to guest_name
                    if (! $this->mayChangePlanOf($value)) {
                        $value->hideGuestDetails();
                    }
                }
            }
        } elseif ($value instanceof EventPlanNode) {
            if (! $this->canReadEndsOf($value)) {
                $value->hideLinkedEntity();
            }
        } elseif ($value instanceof EventPlanConnection && ! $this->canReadEndsOf($value)) {
            $value->hideRelationship();
        }
    }

    /** Whether the user may change the plan the seat is on: RequireEventPlanWriteAccess's rule (system users are not asked). */
    private function mayChangePlanOf(SeatAssignment $seat): bool
    {
        // through queries: a relation read as a property would be loaded into the answer
        return $this->changes[$seat->seat_table_id] ??= ($plan = $seat->seatTable()->first()?->seatPlan()->first()?->eventPlan()->first()) !== null
            && ($this->user->isPartitionAdmin($plan->partition_id) || $plan->canEditContent($this->user));
    }

    /**
     * Whether the user, who may change the plan, may take the node or connection off it: one whose text
     * they may not read is not theirs to throw away unseen. The plan's owner and the administrators always
     * may: the node of a deleted record is no one's to read, and somebody must be able to remove it.
     */
    public function removable(EventPlan $plan, EventPlanNode|EventPlanConnection $row): bool
    {
        return $this->user->isSystemUser() || $this->canReadEndsOf($row)
            || $this->user->isPartitionAdmin($plan->partition_id) || $plan->created_by === $this->user->getRecordId();
    }

    /**
     * What of $fields the user may write to this row; null when they wrote text (NODE_TEXT,
     * CONNECTION_TEXT) where they are not shown it. An empty value is what they are shown there: sent
     * back with a move, it says nothing and is left out, and it does not wipe what they cannot see.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function writable(EventPlanNode|EventPlanConnection $row, array $fields): ?array
    {
        if ($this->user->isSystemUser() || $this->canReadEndsOf($row)) {
            return $fields;
        }
        foreach ($row instanceof EventPlanNode ? self::NODE_TEXT : self::CONNECTION_TEXT as $name) {
            if (! in_array($fields[$name] ?? null, [null, ''], true)) {
                return null;
            }
            unset($fields[$name]);
        }

        return $fields;
    }

    /** Whether the user may read a record a plan links to. */
    public function canRead(Model $record, string $type): bool
    {
        return RecordAccess::canRead($record, $this->user, self::ownerColumns($type));
    }

    /**
     * The columns that name a record's owner; a file's also is who uploaded it (LinkedRecordRules::file()).
     *
     * @return list<string>
     */
    private static function ownerColumns(string $type): array
    {
        return $type === 'file' ? ['uploaded_by', 'created_by'] : ['created_by'];
    }

    /** Whether the user may read the node's record, or the records at both ends of the connection. */
    private function canReadEndsOf(EventPlanNode|EventPlanConnection $row): bool
    {
        if ($row instanceof EventPlanNode) {
            return $this->readable[$row->record_id] ??= ($entity = $row->resolveEntity()) !== null
                ? $this->canRead($entity, (string) $row->entity_type)
                // of a module this service does not load: by its row; deleted: no one's, as RecordAccess has it
                : $this->canLink((string) $row->entity_type, (string) $row->entity_id, (string) $row->partition_id);
        }
        foreach ([$row->from_node_id, $row->to_node_id] as $end) {
            // an end that is no live node is no record they may read
            if (! ($this->readable[$end] ??= ($node = EventPlanNode::find($end)) !== null && $this->canReadEndsOf($node))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the user may put the record on a plan in $partitionId: it exists there, is not
     * deleted, and the user is a system user, the partition's admin, its creator, it is
     * public, or it is shared with them (the owning modules' read rule).
     */
    public function canLink(string $type, string $id, string $partitionId): bool
    {
        $table = self::LINKABLE_TABLES[$type] ?? null;
        if (! $table || ! Schema::hasTable($table)) {
            return false;
        }
        $columns = Schema::getColumnListing($table);
        $query = DB::table($table)->where('record_id', $id);
        if (in_array('partition_id', $columns, true)) {
            $query->where('partition_id', $partitionId);
        }
        if (in_array('deleted', $columns, true)) {
            $query->where('deleted', 0);
        }
        if (! $this->user->isSystemUser() && ! $this->user->isPartitionAdmin($partitionId)) {
            $shares = Schema::hasTable('record_shares');
            $query->where(function ($q) use ($columns, $type, $table, $shares) {
                $q->whereRaw('1 = 0');
                foreach (self::ownerColumns($type) as $owner) {
                    $q->orWhere($owner, $this->user->getRecordId());
                }
                if (in_array('is_public', $columns, true)) {
                    $q->orWhere('is_public', 1);
                }
                // shared with the user (Shareable::userHasShareAccess: shareable_type is the
                // morph alias, which is this entity_type key; any live share allows 'view')
                if ($shares) {
                    $q->orWhereExists(function ($s) use ($type, $table) {
                        $s->from('record_shares')
                            ->whereColumn('record_shares.shareable_id', "{$table}.record_id")
                            ->where('record_shares.shareable_type', $type)
                            ->where('record_shares.shared_with_user_id', $this->user->getRecordId())
                            ->where('record_shares.deleted', 0)
                            ->where(fn ($e) => $e->whereNull('record_shares.expires_at')->orWhere('record_shares.expires_at', '>', now()));
                    });
                }
            });
        }

        return $query->exists();
    }
}
