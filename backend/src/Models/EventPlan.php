<?php

namespace NewSolari\EventPlanning\Models;

use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Entity\Traits\HasUnifiedRelationships;
use NewSolari\Core\Entity\Traits\Shareable;
use NewSolari\Core\Support\WallClock;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NewSolari\Budgets\Models\Budget;
use NewSolari\Identity\Models\IdentityUser;

/**
 * @property string|null $venue added by 2026_11_29_000000_add_venue_and_align_statuses_on_event_plans,
 *                              which names its tables in a constant, so Larastan's migration reader
 *                              does not see the column
 */
class EventPlan extends BaseEntity
{
    use HasUnifiedRelationships, Shareable;

    /**
     * Relationships to cascade soft delete: the seating too (seat plans, and through theirs their
     * tables and guests), which stayed live under a deleted plan until 2026-12-02.
     *
     * @var list<string>
     */
    protected static array $cascadeOnDelete = ['nodes', 'connections', 'drawings', 'recurringPatterns', 'seatPlans'];

    protected $table = 'event_plans';
    protected $primaryKey = 'record_id';
    public $incrementing = false;
    protected $keyType = 'string';

    /**
     * Default views, as the SPA has them (frontend/types.ts ViewType). Store and update validate
     * against these and against array_keys(self::STATUSES): update had its own older status list
     * (planning,confirmed,in_progress,...), so saving a draft, active or on-hold plan was a 422.
     */
    public const DEFAULT_VIEWS = ['calendar', 'seats', 'canvas', 'timeline'];

    protected $fillable = [
        'record_id',
        'partition_id',
        'title',
        'description',
        'event_type',
        'status',
        'start_date',
        'end_date',
        'start_time',
        'end_time',
        'timezone',
        'venue_place_id',
        'venue',
        'organizer_entity_id',
        'expected_guests',
        'budget_id',
        'canvas_state',
        'default_view',
        'is_public',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'canvas_state' => 'array',
        'expected_guests' => 'integer',
        'is_public' => 'boolean',
    ];

    protected $validations = [
        'record_id' => 'nullable|string|max:36',
        'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
        'title' => 'required|string|max:255',
        'description' => 'nullable|string',
        // = keys of self::EVENT_TYPES: the SPA's types (frontend/types.ts EventType) and older ones stored plans use
        'event_type' => 'nullable|string|in:wedding,conference,party,corporate,birthday,anniversary,meeting,workshop,seminar,reception,gala,social,fundraiser,other',
        'status' => 'nullable|string|in:draft,planning,active,on_hold,completed,cancelled', // = keys of self::STATUSES
        'start_date' => 'nullable|date',
        'end_date' => 'nullable|date|after_or_equal:start_date',
        'start_time' => 'nullable|string|max:8',
        'end_time' => 'nullable|string|max:8',
        // a zone name PHP knows (any text was taken until 2026-11-30): WallClock::ZONE_RULE
        'timezone' => 'nullable|string|'.WallClock::ZONE_RULE,
        'venue_place_id' => 'nullable|string|max:36|exists:places,record_id',
        'venue' => 'nullable|string|max:255',
        'organizer_entity_id' => 'nullable|string|max:36|exists:entities,record_id',
        'expected_guests' => 'nullable|integer|min:0',
        'budget_id' => 'nullable|string|max:36|exists:budgets,record_id',
        'canvas_state' => 'nullable|array',
        'default_view' => 'nullable|string|max:50',
        'is_public' => 'boolean',
        'notes' => 'nullable|string',
        'created_by' => 'sometimes|string|max:36|exists:identity_users,record_id',
        'updated_by' => 'nullable|string|max:36|exists:identity_users,record_id',
    ];

    /**
     * Event types
     */
    public const EVENT_TYPES = [
        'wedding' => 'Wedding',
        'conference' => 'Conference',
        'party' => 'Party',
        'corporate' => 'Corporate Event',
        'birthday' => 'Birthday',
        'anniversary' => 'Anniversary',
        'meeting' => 'Meeting',
        'workshop' => 'Workshop',
        'seminar' => 'Seminar',
        'reception' => 'Reception',
        'gala' => 'Gala',
        'social' => 'Social Gathering', // the SPA offers these two (frontend/types.ts EventType)
        'fundraiser' => 'Fundraiser',
        'other' => 'Other',
    ];

    /**
     * Status options
     */
    public const STATUSES = [
        'draft' => 'Draft',
        'planning' => 'Planning',
        'active' => 'Active',
        'on_hold' => 'On Hold',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];

    /**
     * A null timezone is the default, UTC, as store gives a plan sent without one: the rules take
     * null ('nullable') but the column is NOT NULL, so an update with timezone null was a 500
     * (found 2026-11-30, EventPlanTimezoneValidationTest).
     */
    protected static function booted(): void
    {
        static::saving(function (self $plan): void {
            if ($plan->getAttribute('timezone') === null) {
                $plan->setAttribute('timezone', 'UTC');
            }
        });
    }

    /**
     * Get canvas nodes
     *
     * @return HasMany<EventPlanNode, $this>
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(EventPlanNode::class, 'event_plan_id', 'record_id');
    }

    /**
     * Get canvas connections
     *
     * @return HasMany<EventPlanConnection, $this>
     */
    public function connections(): HasMany
    {
        return $this->hasMany(EventPlanConnection::class, 'event_plan_id', 'record_id');
    }

    /**
     * Get canvas drawings
     *
     * @return HasMany<EventPlanDrawing, $this>
     */
    public function drawings(): HasMany
    {
        return $this->hasMany(EventPlanDrawing::class, 'event_plan_id', 'record_id');
    }

    /**
     * Get recurring patterns
     *
     * @return HasMany<RecurringEventPattern, $this>
     */
    public function recurringPatterns(): HasMany
    {
        return $this->hasMany(RecurringEventPattern::class, 'event_plan_id', 'record_id');
    }

    /**
     * Get seat plans
     *
     * @return HasMany<SeatPlan, $this>
     */
    public function seatPlans(): HasMany
    {
        return $this->hasMany(SeatPlan::class, 'event_plan_id', 'record_id');
    }

    /**
     * Get linked budget
     *
     * @return BelongsTo<Budget, $this>
     */
    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class, 'budget_id', 'record_id');
    }

    /**
     * Get creator user
     *
     * @return BelongsTo<IdentityUser, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(IdentityUser::class, 'created_by', 'record_id');
    }

    /**
     * Get updater user
     *
     * @return BelongsTo<IdentityUser, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(IdentityUser::class, 'updated_by', 'record_id');
    }

    /**
     * Update canvas state
     *
     * @param array<string, mixed> $state
     */
    public function updateCanvasState(array $state): void
    {
        $this->canvas_state = array_merge($this->canvas_state ?? [], $state);
        $this->save();
    }

    /**
     * Get graph data (nodes, connections, drawings)
     *
     * @return array{nodes: \Illuminate\Database\Eloquent\Collection<int, EventPlanNode>, connections: \Illuminate\Database\Eloquent\Collection<int, EventPlanConnection>, drawings: \Illuminate\Database\Eloquent\Collection<int, EventPlanDrawing>}
     */
    public function getGraphData(): array
    {
        return [
            'nodes' => $this->nodes()->get(),
            'connections' => $this->connections()->get(),
            'drawings' => $this->drawings()->get(),
        ];
    }

    /**
     * Check if user can read this event plan (partition admins and system users are let in by
     * the callers): owner, public, or a live share — an expired one counted too until 2026-11-29.
     */
    public function canAccess(string $userId): bool
    {
        if ($this->created_by === $userId) {
            return true;
        }

        if ($this->is_public) {
            return true;
        }

        return $this->activeShares()
            ->where('shared_with_user_id', $userId)
            ->exists();
    }

    /**
     * Check if user can change this plan's contents — nodes, connections, drawings, recurring
     * patterns, seat plans, tables, assignments (partition admins and system users are let in by
     * the callers): the owner or a live write share. Being able to read it (public, read share)
     * is not enough.
     */
    public function canEditContent(\NewSolari\Core\Contracts\IdentityUserContract $user): bool
    {
        return $this->created_by === $user->getRecordId()
            || $this->userHasShareAccess($user, 'update');
    }

    /**
     * The plan's timezone, the zone its dates and times (and its generated events') are in: the
     * app's when it has none or PHP doesn't know it (WallClock::zoneOrAppZone(), which an event's
     * Event::startsAt() reads its zone with too). CalendarService::planTimezone() was this;
     * EventInstanceGeneratorService::deleteGeneratedEvents() needs it too.
     */
    public function timezoneName(): string
    {
        return WallClock::zoneOrAppZone($this->timezone); // NOT NULL, default 'UTC'
    }

    /**
     * Get source plugin ID
     */
    public function getSourcePluginId(): string
    {
        return 'event-planning-meta-app';
    }
}
