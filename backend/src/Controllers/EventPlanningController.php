<?php

namespace NewSolari\EventPlanning\Controllers;

use NewSolari\Core\Http\BaseController;
use NewSolari\Core\Http\Traits\RelationshipControllerTrait;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Security\RecordAccess;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\MalformedDataException;
use NewSolari\Core\Support\WallClock;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\EventPlanning\Models\EventPlanConnection;
use NewSolari\EventPlanning\Models\EventPlanDrawing;
use NewSolari\EventPlanning\Models\RecurringEventPattern;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\EventPlanning\Models\SeatTable;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\EventPlanning\Requests\DateOrder;
use NewSolari\EventPlanning\Requests\LinkedRecordRules;
use NewSolari\EventPlanning\Requests\StoreEventPlanRequest;
use NewSolari\EventPlanning\Requests\StoreNodeRequest;
use NewSolari\EventPlanning\Requests\StoreConnectionRequest;
use NewSolari\EventPlanning\Requests\StoreRecurringPatternRequest;
use NewSolari\EventPlanning\Requests\StoreSeatPlanRequest;
use NewSolari\EventPlanning\Requests\UpdateSeatPlanRequest;
use NewSolari\EventPlanning\Requests\StoreSeatTableRequest;
use NewSolari\EventPlanning\Requests\UpdateSeatTableRequest;
use NewSolari\EventPlanning\Requests\StoreSeatAssignmentRequest;
use NewSolari\EventPlanning\Requests\UpdateSeatAssignmentRequest;
use NewSolari\EventPlanning\Services\CalendarService;
use NewSolari\EventPlanning\Services\EventInstanceGeneratorService;
use NewSolari\EventPlanning\Services\SeatPlanLayoutService;
use NewSolari\EventPlanning\Services\Seating;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;

class EventPlanningController extends BaseController
{
    use RelationshipControllerTrait;

    /**
     * List event plans with pagination and filtering
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
            $user = $this->getAuthenticatedUser($request);

            if (!$partitionId && !$user->isSystemUser()) {
                return $this->errorResponse('Partition ID is required', 400);
            }

            // The filters are client input: ?search[]=x reached escapeLikePattern() and
            // ?sort_dir[]=x strtolower() as arrays (TypeErrors, 500s), ?from_date[]=x whereDate()
            // (EventPlanListFiltersTest). An empty filter is no filter.
            $request->validate([
                'status' => 'nullable|string|max:50',
                'event_type' => 'nullable|string|max:50',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date',
                'search' => 'nullable|string|max:255',
                'sort_by' => 'nullable|string',
                'sort_dir' => 'nullable|string',
            ]);
            // core's rule: 20 a page when absent, at most 100 (`integer|min:1` took a JSON true as 1)
            $perPage = \NewSolari\Core\Support\Pagination::perPage($request, 20, 100);

            $query = EventPlan::with(['budget', 'creator']);

            // System admins see all; others are filtered by partition and access control
            if (!$user->isSystemUser()) {
                $query->where('partition_id', $partitionId);
                $this->applyAccessControl($query, $user, $partitionId);
            }

            // Status filter
            $status = $request->string('status')->toString();
            if ($status !== '' && $status !== 'all') {
                $query->where('status', $status);
            }

            // Event type filter
            $eventType = $request->string('event_type')->toString();
            if ($eventType !== '') {
                $query->where('event_type', $eventType);
            }

            // Date range filter
            $fromDate = $request->date('from_date');
            if ($fromDate !== null) {
                $query->whereDate('start_date', '>=', $fromDate);
            }
            $toDate = $request->date('to_date');
            if ($toDate !== null) {
                $query->whereDate('start_date', '<=', $toDate);
            }

            // Search - escape LIKE wildcards to prevent pattern injection
            $search = $request->string('search')->toString();
            if ($search !== '') {
                $search = $this->escapeLikePattern($search);
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                      ->orWhere('description', 'like', "%{$search}%")
                      ->orWhere('notes', 'like', "%{$search}%");
                });
            }

            // Sorting - whitelist allowed columns to prevent SQL injection
            $allowedSortColumns = [
                'start_date', 'end_date', 'title', 'status', 'event_type',
                'expected_guests', 'created_at', 'updated_at'
            ];
            $sortBy = $request->string('sort_by', 'start_date')->toString();
            $sortBy = in_array($sortBy, $allowedSortColumns, true) ? $sortBy : 'start_date';
            $sortDir = strtolower($request->string('sort_dir', 'desc')->toString()) === 'asc' ? 'asc' : 'desc';
            $query->orderBy($sortBy, $sortDir);

            $eventPlans = $query->paginate($perPage);

            return $this->successResponse([
                'event_plans' => $eventPlans->items(),
                'pagination' => [
                    'total' => $eventPlans->total(),
                    'per_page' => $eventPlans->perPage(),
                    'current_page' => $eventPlans->currentPage(),
                    'last_page' => $eventPlans->lastPage(),
                ],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to list event plans', [
                'error' => $e->getMessage(),
                'user_id' => Auth::id(),
            ]);
            return $this->errorResponse('Failed to list event plans', 500);
        }
    }

    /**
     * Create a new event plan
     */
    public function store(StoreEventPlanRequest $request): JsonResponse
    {
        $user = null;
        try {
            $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
            $user = $this->getAuthenticatedUser($request);

            // A system user who selected no partition works in her home partition, as core stores
            // her records (PluginBase::storedPartition(): targetPartition()'s home). The plan was
            // created with no partition, a NOT NULL column: a 500 (2026-12-12, EVP-17).
            if (!$partitionId && $user->isSystemUser()) {
                $partitionId = $user->getPartitionId();
            }
            if (!$partitionId) {
                return $this->errorResponse('Partition ID is required', 400);
            }
            $data = $request->validated();

            $eventPlan = EventPlan::create([
                'record_id' => Str::uuid()->toString(),
                'partition_id' => $partitionId,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'event_type' => $data['event_type'] ?? null,
                'status' => $data['status'] ?? 'planning',
                'start_date' => $data['start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
                'start_time' => $data['start_time'] ?? null,
                'end_time' => $data['end_time'] ?? null,
                'timezone' => $data['timezone'] ?? 'UTC',
                'venue_place_id' => $data['venue_place_id'] ?? null,
                'venue' => $data['venue'] ?? null,
                'organizer_entity_id' => $data['organizer_entity_id'] ?? null,
                'expected_guests' => $data['expected_guests'] ?? 0,
                'budget_id' => $data['budget_id'] ?? null,
                'default_view' => $data['default_view'] ?? 'calendar',
                'is_public' => $data['is_public'] ?? false,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user->getRecordId(),
            ]);

            $eventPlan->load(['budget', 'creator']);

            return $this->successResponse(['event_plan' => $eventPlan], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to create event plan', [
                'error' => $e->getMessage(),
                'user_id' => $user->record_id ?? null,
            ]);
            return $this->errorResponse('Failed to create event plan', 500);
        }
    }

    /**
     * Get a single event plan with all details
     */
    public function show(Request $request, string $id): JsonResponse
    {
        try {
            $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
            $user = $this->getAuthenticatedUser($request);

            if (!$partitionId && !$user->isSystemUser()) {
                return $this->errorResponse('Partition ID is required', 400);
            }

            // Build query - system admins can access any event plan
            $query = EventPlan::with(['budget', 'creator', 'nodes', 'connections', 'drawings'])
                ->where('record_id', $id);

            // System admins see all; others are filtered by partition
            if (!$user->isSystemUser()) {
                $query->where('partition_id', $partitionId);
            }

            $eventPlan = $query->first();

            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            // Check user-level access control - system admins bypass this
            if (!$user->isSystemUser() && !$this->canAccessEventPlan($eventPlan, $user, $partitionId ?? $eventPlan->partition_id)) {
                return $this->errorResponse('Event plan not found', 404);
            }

            return $this->successResponse(['event_plan' => $eventPlan]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get event plan', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Event plan not found', 404);
        }
    }

    /**
     * Update an event plan
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $user = null;
        try {
            $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
            $user = $this->getAuthenticatedUser($request);

            if (!$partitionId && !$user->isSystemUser()) {
                return $this->errorResponse('Partition ID is required', 400);
            }

            // Build query - system admins can access any event plan
            $query = EventPlan::where('record_id', $id);
            // System admins see all; others are filtered by partition
            if (!$user->isSystemUser()) {
                $query->where('partition_id', $partitionId);
            }

            $eventPlan = $query->first();

            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            // Check write access (must be creator or admin) - system admins bypass this
            if (!$user->isSystemUser() && !$this->canWriteEventPlan($eventPlan, $user, $partitionId ?? $eventPlan->partition_id)) {
                return $this->errorResponse('Event plan not found', 404);
            }

            // the end is checked against the start the plan will have, not only one sent with it
            // (the SPA sends only changed dates): DateOrder. A JSON list body has no fields: 422.
            $input = ArrayShape::asObject($request->all(), DataOrigin::Input);
            $validated = validator($input, [
                'title' => 'sometimes|string|max:255',
                'description' => 'nullable|string',
                'event_type' => 'nullable|string|max:50',
                // the same lists as store (StoreEventPlanRequest) and the SPA
                'status' => 'sometimes|in:'.implode(',', array_keys(EventPlan::STATUSES)),
                // calendar dates, 'YYYY-MM-DD' only: `date` alone takes 20261210 (strtotime), which
                // the model's date cast stores as a UNIX timestamp, 1970-08-23 (2026-11-29)
                'start_date' => 'nullable|date|date_format:Y-m-d',
                'end_date' => 'nullable|date|date_format:Y-m-d',
                'start_time' => 'nullable|date_format:H:i',
                'end_time' => 'nullable|date_format:H:i',
                // a zone name PHP knows, as store takes (any text was taken until 2026-11-30)
                'timezone' => 'nullable|string|'.WallClock::ZONE_RULE,
                'venue_place_id' => 'nullable|string|max:36',
                'venue' => 'nullable|string|max:255',
                'organizer_entity_id' => 'nullable|string|max:36',
                'expected_guests' => 'nullable|integer|min:0',
                // a budget the caller can read, in the plan's partition (see LinkedRecordRules)
                'budget_id' => ['nullable', 'string', 'max:36', ...LinkedRecordRules::unlessUnchanged(
                    $request->input('budget_id'), $eventPlan->budget_id,
                    LinkedRecordRules::budget($user, $eventPlan->partition_id))],
                'default_view' => 'sometimes|in:'.implode(',', EventPlan::DEFAULT_VIEWS),
                'is_public' => 'sometimes|boolean',
                'notes' => 'nullable|string',
                'canvas_state' => 'nullable|array',
            ])->after(fn ($validator) => DateOrder::check($validator, $input, $eventPlan->only(['start_date', 'end_date', 'start_time', 'end_time'])))
                ->validate();

            // validated() is keyed by the rules' attribute names (Validator::validate() is typed `array`)
            $validated = ArrayShape::asObject($validated, DataOrigin::Input);
            $validated['updated_by'] = $user->getRecordId();
            // under the plan's row lock, written into the locked row: a plan deleted since the read above is
            // refused and nothing is written (the change went into the deleted row, a 200) (D8C-R,
            // DECISIONS-8C); the answer carries the row as saved
            $eventPlan = DB::transaction(function () use ($eventPlan, $validated): EventPlan {
                $locked = $eventPlan->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Event plan not found', 404));
                $locked->update($validated);

                return $locked;
            });
            $eventPlan->load(['budget', 'creator']);

            return $this->successResponse(['event_plan' => $eventPlan]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update event plan', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
                'user_id' => $user->record_id ?? null,
            ]);
            return $this->errorResponse('Failed to update event plan', 500);
        }
    }

    /**
     * Delete an event plan (soft delete), with its patterns' generated events that have not
     * started yet.
     *
     * The rule of destroyRecurringPattern(): the plan's delete cascades to its patterns
     * ($cascadeOnDelete), but that cascade is a soft delete of the pattern rows only, so every
     * event the patterns had generated stayed on the calendar for good. Each pattern's events
     * that have not started, in the plan's timezone, go with the plan now; the ones that have
     * started (attendance, history) stay. One transaction: the plan does not go without them,
     * nor they without it.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
            $user = $this->getAuthenticatedUser($request);

            if (!$partitionId && !$user->isSystemUser()) {
                return $this->errorResponse('Partition ID is required', 400);
            }

            // Build query - system admins can access any event plan
            $query = EventPlan::where('record_id', $id);
            // System admins see all; others are filtered by partition
            if (!$user->isSystemUser()) {
                $query->where('partition_id', $partitionId);
            }

            $eventPlan = $query->first();

            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            // Check write access (must be creator or admin) - system admins bypass this
            if (!$user->isSystemUser() && !$this->canWriteEventPlan($eventPlan, $user, $partitionId ?? $eventPlan->partition_id)) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $deletedBy = $user->getRecordId();
            $deletedEvents = \NewSolari\Core\Database\WriteLock::transaction($eventPlan, function () use ($eventPlan, $deletedBy): int {
                // its seating goes with it ($cascadeOnDelete: seat plans, their tables, their
                // guests): its tables are locked first (Seating), so a guest seated meanwhile is
                // either taken with them or refused, never left at a deleted table. Locking reads
                // only until then: InnoDB takes a transaction's snapshot at its first plain read
                foreach ($this->seatPlansOf($eventPlan)->lockForUpdate()->get() as $seatPlan) {
                    Seating::lockTablesOf($seatPlan->record_id);
                }
                $generator = new EventInstanceGeneratorService();
                $deleted = 0;
                foreach ($eventPlan->recurringPatterns()->get() as $pattern) {
                    // this plan's timezone (EventPlan::timezoneName()), not a reload per pattern
                    $pattern->setRelation('eventPlan', $eventPlan);
                    $deleted += $generator->deleteGeneratedEvents($pattern, Carbon::now(), $deletedBy);
                }
                $eventPlan->delete(); // and, by its cascade, the patterns and the seating

                return $deleted;
            });

            return $this->successResponse([
                'message' => 'Event plan deleted successfully',
                'deleted_events_count' => $deletedEvents,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to delete event plan', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
                'user_id' => Auth::id(),
            ]);
            return $this->errorResponse('Failed to delete event plan', 500);
        }
    }

    /**
     * Search event plans
     */
    public function search(Request $request): JsonResponse
    {
        try {
            $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
            $user = $this->getAuthenticatedUser($request);

            if (!$partitionId && !$user->isSystemUser()) {
                return $this->errorResponse('Partition ID is required', 400);
            }

            // core's rule for every search route (the owner's answer 9): not a string or too long
            // 422, blank 400 "Search term is required", any other term searches. This route had a
            // rule of its own (A-62, wave 6): under 2 characters, blank included, answered 200 [].
            // ?q[]=x was a TypeError (500).
            $search = $this->requiredSearchTermFrom($request);
            if ($search instanceof JsonResponse) {
                return $search;
            }

            $escapedSearch = $this->escapeLikePattern($search);
            $query = EventPlan::where(function ($q) use ($escapedSearch) {
                    $q->where('title', 'like', "%{$escapedSearch}%")
                      ->orWhere('description', 'like', "%{$escapedSearch}%");
                });

            // System admins see all; others are filtered by partition and access control
            if (!$user->isSystemUser()) {
                $query->where('partition_id', $partitionId);
                $this->applyAccessControl($query, $user, $partitionId);
            }

            $eventPlans = $query->limit(20)->get();

            return $this->successResponse(['event_plans' => $eventPlans]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to search event plans', [
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to search event plans', 500);
        }
    }

    /**
     * Get event plan statistics
     */
    public function statistics(Request $request): JsonResponse
    {
        try {
            $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
            $user = $this->getAuthenticatedUser($request);

            if (!$partitionId && !$user->isSystemUser()) {
                return $this->errorResponse('Partition ID is required', 400);
            }

            // Base query with access control
            $baseQuery = function () use ($partitionId, $user) {
                $query = EventPlan::query();

                // System admins see all; others are filtered by partition and access control
                if (!$user->isSystemUser()) {
                    $query->where('partition_id', $partitionId);
                    $this->applyAccessControl($query, $user, $partitionId);
                }

                return $query;
            };

            // Status counts
            $statusQuery = $baseQuery();
            $statusCounts = $statusQuery
                ->selectRaw('status, COUNT(*) as count')
                ->groupBy('status')
                ->pluck('count', 'status');

            // Upcoming events
            $upcomingQuery = $baseQuery();
            $upcomingCount = $upcomingQuery
                ->whereDate('start_date', '>=', now())
                ->count();

            // Event type counts
            $typeQuery = $baseQuery();
            $typeCounts = $typeQuery
                ->whereNotNull('event_type')
                ->selectRaw('event_type, COUNT(*) as count')
                ->groupBy('event_type')
                ->pluck('count', 'event_type');

            // Total nodes across accessible event plans only
            $accessibleEventPlanIds = $baseQuery()->pluck('record_id');
            $totalNodes = EventPlanNode::whereIn('event_plan_id', $accessibleEventPlanIds)->count();

            // Response matches frontend EventPlanStats interface
            $totalQuery = $baseQuery();
            $stats = [
                'total' => $totalQuery->count(),
                'by_status' => $statusCounts,
                'by_type' => $typeCounts,
                'total_nodes' => $totalNodes,
                'upcoming' => $upcomingCount,
            ];

            return $this->successResponse($stats);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get event plan statistics', [
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get statistics', 500);
        }
    }

    // =====================================
    // Calendar Methods
    // =====================================

    /**
     * Get calendar events for a date range
     */
    public function calendar(Request $request, string $id): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $validated = $request->validate([
                'start_date' => 'required|date',
                'end_date' => 'required|date|after_or_equal:start_date',
                'entity_types' => 'nullable|list',
                'entity_types.*' => 'string',
            ]);

            // the plan's dates: a plain date is that date in the plan's timezone, an instant
            // ('...T03:00:00Z') the date the plan's zone shows then; getEventsForDateRange() takes
            // them as whole days (a time of day dropped that day's occurrences, 2026-11-30)
            $zone = $eventPlan->timezoneName();
            $calendarService = $this->calendarFor($request); // leaves out linked records the caller cannot read
            $events = $calendarService->getEventsForDateRange(
                $eventPlan,
                Carbon::parse($request->string('start_date')->toString(), $zone)->setTimezone($zone),
                Carbon::parse($request->string('end_date')->toString(), $zone)->setTimezone($zone),
                isset($validated['entity_types']) ? ArrayShape::stringList($validated, 'entity_types', DataOrigin::Input) : []
            );

            return $this->successResponse([
                'events' => $events,
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get calendar events', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get calendar events', 500);
        }
    }

    /**
     * The path's {date} as a calendar date (Y-m-d, no rollover: 2026-02-30 is none), or null. The
     * day and week views parsed it with Carbon::parse() inside their catch-all, so a segment that
     * is no date answered 500.
     */
    private static function calendarDate(string $date): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        try {
            $day = Carbon::createFromFormat('!Y-m-d', $date);
        } catch (\Throwable) {
            return null;
        }

        return $day instanceof Carbon && $day->format('Y-m-d') === $date ? $day : null;
    }

    /**
     * Get calendar day view
     */
    public function calendarDay(Request $request, string $id, string $date): JsonResponse
    {
        if (self::calendarDate($date) === null) {
            return $this->errorResponse('Invalid date: expected YYYY-MM-DD', 422);
        }

        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $calendarService = $this->calendarFor($request); // leaves out linked records the caller cannot read
            $events = $calendarService->getDayEvents($eventPlan, Carbon::parse($date));

            return $this->successResponse([
                'date' => $date,
                'events' => $events,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get calendar day', [
                'event_plan_id' => $id,
                'date' => $date,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get calendar day', 500);
        }
    }

    /**
     * Get calendar week view
     */
    public function calendarWeek(Request $request, string $id, string $date): JsonResponse
    {
        if (self::calendarDate($date) === null) {
            return $this->errorResponse('Invalid date: expected YYYY-MM-DD', 422);
        }

        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $calendarService = $this->calendarFor($request); // leaves out linked records the caller cannot read
            $events = $calendarService->getWeekEvents($eventPlan, Carbon::parse($date));

            $weekStart = Carbon::parse($date)->startOfWeek();
            $weekEnd = Carbon::parse($date)->endOfWeek();

            return $this->successResponse([
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekEnd->toDateString(),
                'events' => $events,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get calendar week', [
                'event_plan_id' => $id,
                'date' => $date,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get calendar week', 500);
        }
    }

    /**
     * Get calendar month view
     */
    public function calendarMonth(Request $request, string $id, int $year, int $month): JsonResponse
    {
        // Carbon rolls month 13 over into the next year instead of failing
        if ($month < 1 || $month > 12 || $year < 1900 || $year > 2200) {
            return $this->errorResponse('Invalid year or month', 422);
        }

        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $calendarService = $this->calendarFor($request); // leaves out linked records the caller cannot read
            $calendarData = $calendarService->getMonthCalendarData($eventPlan, $year, $month);

            return $this->successResponse($calendarData);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get calendar month', [
                'event_plan_id' => $id,
                'year' => $year,
                'month' => $month,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get calendar month', 500);
        }
    }

    // =====================================
    // Recurring Pattern Methods
    // =====================================

    /**
     * List recurring patterns for an event plan
     */
    public function listRecurringPatterns(Request $request, string $id): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $patterns = RecurringEventPattern::where('event_plan_id', $id)
                ->orderBy('created_at', 'desc')
                ->get();

            return $this->successResponse([
                'patterns' => $patterns,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to list recurring patterns', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to list recurring patterns', 500);
        }
    }

    /**
     * Create a recurring pattern
     */
    public function storeRecurringPattern(StoreRecurringPatternRequest $request, string $id): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $data = $request->validated();

            $pattern = RecurringEventPattern::create([
                'record_id' => Str::uuid()->toString(),
                'partition_id' => $eventPlan->partition_id,
                'event_plan_id' => $id,
                'name' => $data['name'],
                'recurrence_type' => $data['recurrence_type'],
                'interval_value' => $data['interval_value'] ?? 1,
                'days_of_week' => $data['days_of_week'] ?? null,
                'day_of_month' => $data['day_of_month'] ?? null,
                'week_of_month' => $data['week_of_month'] ?? null,
                'month_of_year' => $data['month_of_year'] ?? null,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'] ?? null,
                'max_occurrences' => $data['max_occurrences'] ?? null,
                'event_template' => $data['event_template'] ?? null,
            ]);

            return $this->successResponse([
                'pattern' => $pattern,
                'message' => 'Recurring pattern created successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to create recurring pattern', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to create recurring pattern', 500);
        }
    }

    /**
     * Update a recurring pattern
     */
    public function updateRecurringPattern(Request $request, string $id, string $patternId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $pattern = RecurringEventPattern::where('event_plan_id', $id)
                ->where('record_id', $patternId)
                ->first();

            if (!$pattern) {
                return $this->errorResponse('Recurring pattern not found', 404);
            }

            // end_date against the start_date the pattern will have (DateOrder), not only one sent with it
            $input = ArrayShape::asObject($request->all(), DataOrigin::Input);
            $validated = validator($input, [
                'name' => 'sometimes|string|max:255',
                'recurrence_type' => 'sometimes|string|in:none,daily,weekly,monthly,yearly,custom',
                'interval_value' => 'sometimes|integer|min:1|max:365',
                'days_of_week' => 'nullable|array',
                'days_of_week.*' => 'integer|min:0|max:6',
                'day_of_month' => RecurringEventPattern::DAY_OF_MONTH_RULE, // never with a week_of_month
                'week_of_month' => RecurringEventPattern::WEEK_OF_MONTH_RULE, // 1-5, -1: the last
                'month_of_year' => 'nullable|integer|min:1|max:12',
                // 'YYYY-MM-DD' only, as update(): a number passes `date` and is stored as 1970
                'start_date' => 'sometimes|date|date_format:Y-m-d',
                'end_date' => 'nullable|date|date_format:Y-m-d',
                'max_occurrences' => 'nullable|integer|min:1|max:365',
                // the template's keys and types, as on create (it took any array: unknown keys
                // and a non-text title or unparsable time were stored and broke the expansion)
                ...StoreRecurringPatternRequest::EVENT_TEMPLATE_RULES,
            ], [...StoreRecurringPatternRequest::EVENT_TEMPLATE_MESSAGES, 'day_of_month.prohibits' => RecurringEventPattern::DAY_AND_WEEK_OF_MONTH_MESSAGE])
                ->after(fn ($validator) => DateOrder::check($validator, $input, $pattern->only(['start_date', 'end_date']), withTimes: false))
                // day_of_month and week_of_month as the pattern will have them (a field sent, else
                // the stored one), by the same rule: a week_of_month sent to a day_of_month
                // pattern is refused unless day_of_month is cleared with it
                ->after(function (\Illuminate\Validation\Validator $validator) use ($input, $pattern): void {
                    $will = [
                        'day_of_month' => array_key_exists('day_of_month', $input) ? $input['day_of_month'] : $pattern->day_of_month,
                        'week_of_month' => array_key_exists('week_of_month', $input) ? $input['week_of_month'] : $pattern->week_of_month,
                    ];
                    if (! $validator->errors()->has('day_of_month')
                        && validator($will, ['day_of_month' => RecurringEventPattern::DAY_OF_MONTH_RULE])->fails()) {
                        $validator->errors()->add('day_of_month', RecurringEventPattern::DAY_AND_WEEK_OF_MONTH_MESSAGE);
                    }
                })
                ->validate();

            // validated() is keyed by the rules' attribute names (Validator::validate() is typed `array`);
            // under the pattern's row lock, written into the locked row: a pattern deleted since the read above
            // (on its own or with its plan) is refused and nothing is written (the change went into the deleted
            // row, a 200) (D8C-R, DECISIONS-8C); the answer carries the row as saved
            $validated = ArrayShape::asObject($validated, DataOrigin::Input);
            $pattern = DB::transaction(function () use ($pattern, $validated): RecurringEventPattern {
                $locked = $pattern->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Recurring pattern not found', 404));
                $locked->update($validated);

                return $locked;
            });

            return $this->successResponse([
                'pattern' => $pattern,
                'message' => 'Recurring pattern updated successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update recurring pattern', [
                'event_plan_id' => $id,
                'pattern_id' => $patternId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update recurring pattern', 500);
        }
    }

    /**
     * Delete a recurring pattern, with its generated events that have not started yet.
     *
     * The events that have started stay: they may carry attendance or history (decided
     * 2026-11-29). Until then only the pattern was deleted and nothing ever deleted its generated
     * events, so they stayed on the calendar for good. Who may delete the pattern (the route's
     * event-planning.update permission and RequireEventPlanWriteAccess, then the plan lookup
     * here) is who removes its events: a refused request reaches none of this.
     */
    public function destroyRecurringPattern(Request $request, string $id, string $patternId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $pattern = RecurringEventPattern::where('event_plan_id', $id)
                ->where('record_id', $patternId)
                ->first();

            if (!$pattern) {
                return $this->errorResponse('Recurring pattern not found', 404);
            }

            $deletedBy = $this->getAuthenticatedUser($request)->getRecordId();
            // one transaction: the pattern does not go without its future events, nor they without it
            $deletedEvents = \NewSolari\Core\Database\WriteLock::transaction($pattern, function () use ($pattern, $deletedBy): int {
                $deleted = (new EventInstanceGeneratorService())->deleteGeneratedEvents($pattern, Carbon::now(), $deletedBy);
                $pattern->delete();

                return $deleted;
            });

            return $this->successResponse([
                'message' => 'Recurring pattern deleted successfully',
                'deleted_events_count' => $deletedEvents,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to delete recurring pattern', [
                'event_plan_id' => $id,
                'pattern_id' => $patternId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to delete recurring pattern', 500);
        }
    }

    /**
     * Preview instances from a recurring pattern
     */
    public function previewPattern(Request $request, string $id, string $patternId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $pattern = RecurringEventPattern::where('event_plan_id', $id)
                ->where('record_id', $patternId)
                ->first();

            if (!$pattern) {
                return $this->errorResponse('Recurring pattern not found', 404);
            }

            $request->validate([
                'start_from' => 'nullable|date',
            ]);
            // core's rule: 10 when absent, at most 50 (`integer|min:1|max:50` took a JSON true as 1)
            $limit = \NewSolari\Core\Support\Pagination::perPage($request, 10, 50, 'limit');

            $generatorService = new EventInstanceGeneratorService();
            $instances = $generatorService->previewInstances(
                $pattern,
                $limit,
                $request->date('start_from')
            );

            return $this->successResponse([
                'pattern' => $pattern,
                'instances' => $instances,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to preview pattern instances', [
                'event_plan_id' => $id,
                'pattern_id' => $patternId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to preview pattern instances', 500);
        }
    }

    /**
     * Generate events from a recurring pattern
     */
    public function generateFromPattern(Request $request, string $id, string $patternId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $pattern = RecurringEventPattern::where('event_plan_id', $id)
                ->where('record_id', $patternId)
                ->first();

            if (!$pattern) {
                return $this->errorResponse('Recurring pattern not found', 404);
            }

            $request->validate([
                'start_from' => 'nullable|date',
                'add_to_canvas' => 'sometimes|boolean',
            ]);
            // core's rule: 10 when absent, at most 50 (`integer|min:1|max:50` took a JSON true as 1)
            $limit = \NewSolari\Core\Support\Pagination::perPage($request, 10, 50, 'limit');

            $generatorService = new EventInstanceGeneratorService();
            // the plan read above, not a reload: a plan deleted since (with its patterns) is the pattern's 404
            // under the generate's lock, not a 500 for a pattern without a plan (D8C-R, DECISIONS-8C)
            $pattern->setRelation('eventPlan', $eventPlan);
            $events = $generatorService->generateFromPattern(
                $pattern,
                $limit,
                $request->date('start_from'),
                $request->boolean('add_to_canvas', true)
            );

            return $this->successResponse([
                'pattern' => $pattern,
                'generated_count' => count($events),
                'events' => $events,
                'message' => count($events) . ' events generated successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (\NewSolari\Core\Entity\RecordGoneException) {
            // deleted since the read above, found under the generate's lock: nothing generated (D8C-R, DECISIONS-8C)
            return $this->errorResponse('Recurring pattern not found', 404);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to generate events from pattern', [
                'event_plan_id' => $id,
                'pattern_id' => $patternId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to generate events from pattern', 500);
        }
    }

    // =====================================
    // Graph/Canvas Methods
    // =====================================

    /**
     * Get graph data (nodes, connections, drawings)
     */
    public function getGraph(Request $request, string $id): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $data = [
                'nodes' => $eventPlan->nodes()->get(),
                'connections' => $eventPlan->connections()->get(),
                'drawings' => $eventPlan->drawings()->orderBy('z_index')->get(),
                'canvas_state' => $eventPlan->canvas_state,
            ];

            return $this->successResponse($data);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get graph data', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get graph data', 500);
        }
    }

    // =====================================
    // Node Methods
    // =====================================

    /**
     * Add a node to the canvas
     */
    public function storeNode(StoreNodeRequest $request, string $eventPlanId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $data = $request->validated();
            $entityType = $request->safe()->string('entity_type')->toString(); // required strings (StoreNodeRequest)
            $entityId = $request->safe()->string('entity_id')->toString();

            // The linked record must exist in the plan's partition and be readable by the caller;
            // a node for a random id or another tenant's record was accepted (201).
            if (! $this->canLinkEntity($entityType, $entityId, $eventPlan->partition_id, $this->getAuthenticatedUser($request))) {
                return $this->errorResponse('Entity not found', 404);
            }

            // Check if entity already exists
            $existing = EventPlanNode::where('event_plan_id', $eventPlanId)
                ->where('entity_type', $entityType)
                ->where('entity_id', $entityId)
                ->first();

            if ($existing) {
                return $this->errorResponse('Entity already exists on canvas', 422);
            }

            $node = EventPlanNode::create([
                'record_id' => Str::uuid()->toString(),
                'partition_id' => $eventPlan->partition_id,
                'event_plan_id' => $eventPlanId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'x' => $data['x'] ?? 100,
                'y' => $data['y'] ?? 100,
                'width' => $data['width'] ?? 200,
                'height' => $data['height'] ?? 100,
                'z_index' => $data['z_index'] ?? 0,
                'style' => $data['style'] ?? null,
                'label_override' => $data['label_override'] ?? null,
                'notes' => $data['notes'] ?? null,
                'is_pinned' => $data['is_pinned'] ?? false,
                'is_collapsed' => $data['is_collapsed'] ?? false,
            ]);

            return $this->successResponse(['node' => $node], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to add node', [
                'event_plan_id' => $eventPlanId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to add node', 500);
        }
    }

    /**
     * Update a node
     */
    public function updateNode(Request $request, string $eventPlanId, string $nodeId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $node = EventPlanNode::where('event_plan_id', $eventPlanId)
                ->where('record_id', $nodeId)
                ->first();

            if (!$node) {
                return $this->errorResponse('Node not found', 404);
            }

            $validated = $request->validate([
                'x' => 'sometimes|numeric',
                'y' => 'sometimes|numeric',
                'width' => 'sometimes|numeric|min:50',
                'height' => 'sometimes|numeric|min:30',
                'z_index' => 'sometimes|integer',
                'style' => 'nullable|array',
                'label_override' => 'nullable|string|max:255',
                'notes' => 'nullable|string',
                'is_pinned' => 'sometimes|boolean',
                'is_collapsed' => 'sometimes|boolean',
            ]);

            // under the node's row lock, written into the locked row: a node deleted since the read above (on its
            // own or with its plan) is refused and nothing is written (the change went into the deleted row, a
            // 200) (D8C-R, DECISIONS-8C); the answer carries the row as saved
            $node = DB::transaction(function () use ($node, $validated): EventPlanNode {
                $locked = $node->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Node not found', 404));
                $locked->update($validated);

                return $locked;
            });

            return $this->successResponse(['node' => $node]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update node', [
                'event_plan_id' => $eventPlanId,
                'node_id' => $nodeId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update node', 500);
        }
    }

    /**
     * Delete a node
     */
    public function destroyNode(Request $request, string $eventPlanId, string $nodeId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $node = EventPlanNode::where('event_plan_id', $eventPlanId)
                ->where('record_id', $nodeId)
                ->first();

            if (!$node) {
                return $this->errorResponse('Node not found', 404);
            }

            // Delete associated connections
            EventPlanConnection::where('event_plan_id', $eventPlanId)
                ->where(function ($q) use ($nodeId) {
                    $q->where('from_node_id', $nodeId)
                      ->orWhere('to_node_id', $nodeId);
                })
                ->delete();

            $node->delete();

            return $this->successResponse(['message' => 'Node deleted successfully']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to delete node', [
                'event_plan_id' => $eventPlanId,
                'node_id' => $nodeId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to delete node', 500);
        }
    }

    /**
     * Bulk add nodes
     */
    public function bulkAddNodes(Request $request, string $eventPlanId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $validated = $request->validate([
                'nodes' => 'required|list|min:1|max:100',
                'nodes.*.entity_type' => 'required|string|in:person,place,event,note,task,file,entity,inventory_object,budget,invoice,tag,hypothesis,motive',
                'nodes.*.entity_id' => 'required|string|max:36',
                'nodes.*.x' => 'sometimes|numeric',
                'nodes.*.y' => 'sometimes|numeric',
            ]);
            $nodes = [];
            foreach (ArrayShape::objectList($validated, 'nodes', DataOrigin::Input) as $i => $nodeData) {
                $nodes[] = [
                    'entity_type' => ArrayShape::string($nodeData, 'entity_type', DataOrigin::Input),
                    'entity_id' => ArrayShape::string($nodeData, 'entity_id', DataOrigin::Input),
                    'x' => $nodeData['x'] ?? null,
                    'y' => $nodeData['y'] ?? null,
                ];
            }

            // Same rule as storeNode: every record must exist in the plan's partition and be
            // readable by the caller (nodes resolve and display the record). All or nothing.
            $user = $this->getAuthenticatedUser($request);
            foreach ($nodes as $i => $nodeData) {
                if (! $this->canLinkEntity($nodeData['entity_type'], $nodeData['entity_id'], $eventPlan->partition_id, $user)) {
                    return $this->errorResponse("Entity not found (nodes.{$i})", 404);
                }
            }

            $createdNodes = [];
            $startX = 100;
            $startY = 100;
            $offsetX = 250;
            $offsetY = 150;
            $index = 0;

            foreach ($nodes as $nodeData) {
                // Skip if already exists
                $existing = EventPlanNode::where('event_plan_id', $eventPlanId)
                    ->where('entity_type', $nodeData['entity_type'])
                    ->where('entity_id', $nodeData['entity_id'])
                    ->exists();

                if ($existing) {
                    continue;
                }

                $row = floor($index / 4);
                $col = $index % 4;

                $node = EventPlanNode::create([
                    'record_id' => Str::uuid()->toString(),
                    'partition_id' => $eventPlan->partition_id,
                    'event_plan_id' => $eventPlanId,
                    'entity_type' => $nodeData['entity_type'],
                    'entity_id' => $nodeData['entity_id'],
                    'x' => $nodeData['x'] ?? ($startX + ($col * $offsetX)),
                    'y' => $nodeData['y'] ?? ($startY + ($row * $offsetY)),
                    'width' => 200,
                    'height' => 100,
                ]);

                $createdNodes[] = $node;
                $index++;
            }

            return $this->successResponse([
                'created' => count($createdNodes),
                'nodes' => $createdNodes,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to bulk add nodes', [
                'event_plan_id' => $eventPlanId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to bulk add nodes', 500);
        }
    }

    /**
     * Batch update node positions
     */
    public function batchUpdatePositions(Request $request, string $eventPlanId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $validated = $request->validate([
                'positions' => 'required|list|min:1|max:500',
                'positions.*.node_id' => 'required|string|max:36',
                'positions.*.x' => 'required|numeric',
                'positions.*.y' => 'required|numeric',
            ]);
            $positions = ArrayShape::objectList($validated, 'positions', DataOrigin::Input);

            // DB::transaction() rolls back on any Throwable: the catch (\Exception) + rollBack() it
            // replaces left the transaction open on an \Error
            \NewSolari\Core\Database\WriteLock::transaction(EventPlanNode::class, function () use ($positions, $eventPlanId): void {
                foreach ($positions as $position) {
                    EventPlanNode::where('event_plan_id', $eventPlanId)
                        ->where('record_id', ArrayShape::string($position, 'node_id', DataOrigin::Input))
                        ->update([
                            'x' => $position['x'],
                            'y' => $position['y'],
                        ]);
                }
            });

            return $this->successResponse(['message' => 'Positions updated successfully']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to batch update positions', [
                'event_plan_id' => $eventPlanId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update positions', 500);
        }
    }

    // =====================================
    // Connection Methods
    // =====================================

    /**
     * Create a connection
     */
    public function storeConnection(StoreConnectionRequest $request, string $eventPlanId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $data = $request->validated();

            // StoreConnectionRequest only checks the node ids exist somewhere
            $onPlan = EventPlanNode::where('event_plan_id', $eventPlanId)
                ->whereIn('record_id', [$data['from_node_id'], $data['to_node_id']])
                ->count();
            if ($onPlan !== 2) {
                return $this->errorResponse('Both nodes must belong to this event plan', 422);
            }

            $connection = EventPlanConnection::create([
                'record_id' => Str::uuid()->toString(),
                'partition_id' => $eventPlan->partition_id,
                'event_plan_id' => $eventPlanId,
                'from_node_id' => $data['from_node_id'],
                'to_node_id' => $data['to_node_id'],
                'from_side' => $data['from_side'] ?? 'right',
                'to_side' => $data['to_side'] ?? 'left',
                'style' => $data['style'] ?? 'solid',
                'path_type' => $data['path_type'] ?? 'curved',
                'color' => $data['color'] ?? '#6b7280',
                'thickness' => $data['thickness'] ?? 2,
                'arrow_type' => $data['arrow_type'] ?? 'none',
                'relationship_type' => $data['relationship_type'] ?? null,
                'relationship_label' => $data['relationship_label'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            return $this->successResponse(['connection' => $connection], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to create connection', [
                'event_plan_id' => $eventPlanId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to create connection', 500);
        }
    }

    /**
     * Update a connection
     */
    public function updateConnection(Request $request, string $eventPlanId, string $connectionId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $connection = EventPlanConnection::where('event_plan_id', $eventPlanId)
                ->where('record_id', $connectionId)
                ->first();

            if (!$connection) {
                return $this->errorResponse('Connection not found', 404);
            }

            $validated = $request->validate([
                'from_side' => 'sometimes|in:top,right,bottom,left',
                'to_side' => 'sometimes|in:top,right,bottom,left',
                'style' => 'sometimes|in:solid,dashed,dotted',
                'path_type' => 'sometimes|in:curved,straight,orthogonal',
                'color' => 'sometimes|string|max:7',
                'thickness' => 'sometimes|numeric|min:0.5|max:10',
                'arrow_type' => 'sometimes|in:none,forward,backward,both',
                'relationship_type' => 'nullable|string|max:64',
                'relationship_label' => 'nullable|string|max:255',
                'notes' => 'nullable|string',
            ]);

            // under the connection's row lock, written into the locked row: a connection deleted since the read
            // above (on its own or with its plan) is refused and nothing is written (the change went into the
            // deleted row, a 200) (D8C-R, DECISIONS-8C); the answer carries the row as saved
            $connection = DB::transaction(function () use ($connection, $validated): EventPlanConnection {
                $locked = $connection->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Connection not found', 404));
                $locked->update($validated);

                return $locked;
            });

            return $this->successResponse(['connection' => $connection]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update connection', [
                'event_plan_id' => $eventPlanId,
                'connection_id' => $connectionId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update connection', 500);
        }
    }

    /**
     * Delete a connection
     */
    public function destroyConnection(Request $request, string $eventPlanId, string $connectionId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $connection = EventPlanConnection::where('event_plan_id', $eventPlanId)
                ->where('record_id', $connectionId)
                ->first();

            if (!$connection) {
                return $this->errorResponse('Connection not found', 404);
            }

            $connection->delete();

            return $this->successResponse(['message' => 'Connection deleted successfully']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to delete connection', [
                'event_plan_id' => $eventPlanId,
                'connection_id' => $connectionId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to delete connection', 500);
        }
    }

    // =====================================
    // Drawing Methods
    // =====================================

    /**
     * Create a drawing
     */
    public function storeDrawing(Request $request, string $eventPlanId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $validated = $request->validate([
                'tool' => 'required|string|in:pencil,line,rectangle,circle,arrow,text,highlighter',
                'points' => 'required|array',
                'color' => 'sometimes|string|max:7',
                'size' => 'sometimes|integer|min:1|max:50',
                'line_style' => 'nullable|string|in:solid,dashed,dotted',
                'thickness' => 'nullable|integer|min:1|max:20',
                'arrow_type' => 'nullable|string|max:10',
                'text' => 'nullable|string|max:500',
                'z_index' => 'sometimes|integer',
            ]);

            $drawing = EventPlanDrawing::create([
                'record_id' => Str::uuid()->toString(),
                'partition_id' => $eventPlan->partition_id,
                'event_plan_id' => $eventPlanId,
                'tool' => $validated['tool'],
                'points' => $validated['points'],
                'color' => $validated['color'] ?? '#000000',
                'size' => $validated['size'] ?? 2,
                'line_style' => $validated['line_style'] ?? null,
                'thickness' => $validated['thickness'] ?? null,
                'arrow_type' => $validated['arrow_type'] ?? null,
                'text' => $validated['text'] ?? null,
                'z_index' => $validated['z_index'] ?? 0,
            ]);

            return $this->successResponse(['drawing' => $drawing], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to create drawing', [
                'event_plan_id' => $eventPlanId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to create drawing', 500);
        }
    }

    /**
     * Delete a drawing
     */
    public function destroyDrawing(Request $request, string $eventPlanId, string $drawingId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $eventPlanId);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $drawing = EventPlanDrawing::where('event_plan_id', $eventPlanId)
                ->where('record_id', $drawingId)
                ->first();

            if (!$drawing) {
                return $this->errorResponse('Drawing not found', 404);
            }

            $drawing->delete();

            return $this->successResponse(['message' => 'Drawing deleted successfully']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to delete drawing', [
                'event_plan_id' => $eventPlanId,
                'drawing_id' => $drawingId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to delete drawing', 500);
        }
    }

    // =====================================
    // Seat Plan Methods
    // =====================================

    /**
     * List seat plans for an event plan
     */
    public function listSeatPlans(Request $request, string $id): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlans = $this->seatPlansOf($eventPlan)
                ->with(['tables.assignments'])
                ->orderBy('created_at', 'desc')
                ->get();

            return $this->successResponse([
                'seat_plans' => $seatPlans,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to list seat plans', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to list seat plans', 500);
        }
    }

    /**
     * Create a seat plan
     */
    public function storeSeatPlan(StoreSeatPlanRequest $request, string $id): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $data = $request->validated();

            $seatPlan = SeatPlan::create([
                'record_id' => Str::uuid()->toString(),
                'partition_id' => $eventPlan->partition_id,
                'event_plan_id' => $id,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'layout_type' => $data['layout_type'] ?? 'banquet',
                'canvas_state' => $data['canvas_state'] ?? null,
                'floor_plan_image_id' => $data['floor_plan_image_id'] ?? null,
            ]);

            return $this->successResponse([
                'seat_plan' => $seatPlan,
                'message' => 'Seat plan created successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to create seat plan', [
                'event_plan_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to create seat plan', 500);
        }
    }

    /**
     * Get a seat plan with tables and assignments
     */
    public function showSeatPlan(Request $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->with(['tables.assignments.person', 'floorPlanImage'])
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            return $this->successResponse([
                'seat_plan' => $seatPlan,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get seat plan', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Seat plan not found', 404);
        }
    }

    /**
     * Update a seat plan
     */
    public function updateSeatPlan(UpdateSeatPlanRequest $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            // under the seat plan's row lock, written into the locked row: a seat plan deleted since the read above
            // (on its own or with its plan) is refused and nothing is written (the change went into the deleted
            // row, a 200) (D8C-R, DECISIONS-8C); the answer carries the row as saved
            $validated = $request->validated();
            $seatPlan = DB::transaction(function () use ($seatPlan, $validated): SeatPlan {
                $locked = $seatPlan->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Seat plan not found', 404));
                $locked->update($validated);

                return $locked;
            });

            return $this->successResponse([
                'seat_plan' => $seatPlan,
                'message' => 'Seat plan updated successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update seat plan', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update seat plan', 500);
        }
    }

    /**
     * Delete a seat plan
     */
    public function destroySeatPlan(Request $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            // with its tables and their guests ($cascadeOnDelete), its tables locked first (Seating)
            \NewSolari\Core\Database\WriteLock::transaction($seatPlan, function () use ($seatPlan): void {
                Seating::lockTablesOf($seatPlan->record_id);
                $seatPlan->delete();
            });

            return $this->successResponse([
                'message' => 'Seat plan deleted successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to delete seat plan', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to delete seat plan', 500);
        }
    }

    // =====================================
    // Seat Table Methods
    // =====================================

    /**
     * Add a table to a seat plan
     */
    public function storeSeatTable(StoreSeatTableRequest $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            $data = $request->validated();
            // one of StoreSeatTableRequest's table types; none is a round table
            $tableType = match ($request->safe()->string('table_type')->toString()) {
                'rectangular' => 'rectangular',
                'square' => 'square',
                'custom' => 'custom',
                default => 'round',
            };

            // Get next table number if not provided
            if (empty($data['table_number'])) {
                $maxNumber = $seatPlan->tables()->max('table_number'); // an int column: int, or the driver's digits
                $data['table_number'] = (is_numeric($maxNumber) ? (int) $maxNumber : 0) + 1;
            }

            $table = SeatTable::create([
                'record_id' => Str::uuid()->toString(),
                'partition_id' => $seatPlan->partition_id,
                'seat_plan_id' => $planId,
                'name' => $data['name'],
                'table_number' => $data['table_number'],
                'table_type' => $tableType,
                'capacity' => $data['capacity'] ?? SeatTable::DEFAULT_CAPACITIES[$tableType],
                'x' => $data['x'] ?? 100,
                'y' => $data['y'] ?? 100,
                'rotation' => $data['rotation'] ?? 0,
                'width' => $data['width'] ?? SeatTable::DEFAULT_DIMENSIONS[$tableType]['width'],
                'height' => $data['height'] ?? SeatTable::DEFAULT_DIMENSIONS[$tableType]['height'],
                'color' => $data['color'] ?? '#e5e7eb',
                'notes' => $data['notes'] ?? null,
            ]);

            return $this->successResponse([
                'table' => $table,
                'message' => 'Table added successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to add table', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to add table', 500);
        }
    }

    /**
     * Update a table
     */
    public function updateSeatTable(UpdateSeatTableRequest $request, string $id, string $planId, string $tableId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $table = $this->seatTablesOf($eventPlan, $planId)
                ->where('record_id', $tableId)
                ->first();

            if (!$table) {
                return $this->errorResponse('Table not found', 404);
            }

            // A cleared field is what store gives a table sent without it (the columns are NOT
            // NULL: a null was a 500), and the capacity never drops below a guest's seat (it did:
            // a guest at seat 6 of a table cut to 5 seats). The table is locked (Seating) so no
            // guest is seated past the new capacity meanwhile.
            $data = SeatTable::withDefaults($request->validated(), $table->table_type);
            $updated = \NewSolari\Core\Database\WriteLock::transaction($table, function () use ($table, $planId, $data): SeatTable|string|null {
                $locked = Seating::lockTables($planId, [$table->record_id])[$table->record_id] ?? null;
                if ($locked === null) {
                    return null;
                }
                if (array_key_exists('capacity', $data) && is_int($data['capacity']) && $data['capacity'] < Seating::highestSeat($locked)) {
                    return Seating::BELOW_A_SEAT;
                }
                $locked->update($data);

                return $locked;
            });
            if ($updated === null) {
                return $this->errorResponse('Table not found', 404);
            }
            if (is_string($updated)) {
                return $this->errorResponse($updated, 422);
            }

            return $this->successResponse([
                'table' => $updated,
                'message' => 'Table updated successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update table', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update table', 500);
        }
    }

    /**
     * Delete a table
     */
    public function destroySeatTable(Request $request, string $id, string $planId, string $tableId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $table = $this->seatTablesOf($eventPlan, $planId)
                ->where('record_id', $tableId)
                ->first();

            if (!$table) {
                return $this->errorResponse('Table not found', 404);
            }

            // with its guests ($cascadeOnDelete), the table locked first (Seating): a guest seated
            // meanwhile is taken with it, or refused once it is gone
            $deleted = \NewSolari\Core\Database\WriteLock::transaction($table, function () use ($table, $planId): bool {
                $locked = Seating::lockTables($planId, [$table->record_id])[$table->record_id] ?? null;

                return $locked !== null && $locked->delete();
            });
            if (! $deleted) {
                return $this->errorResponse('Table not found', 404);
            }

            return $this->successResponse([
                'message' => 'Table deleted successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to delete table', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to delete table', 500);
        }
    }

    /**
     * Batch update table positions
     */
    public function batchUpdateTablePositions(Request $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            if (! $this->seatPlansOf($eventPlan)->where('record_id', $planId)->exists()) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            $validated = $request->validate([
                'positions' => 'required|list|min:1|max:500',
                // tables of this seat plan: another id was skipped silently, with a 200
                'positions.*.table_id' => ['required', 'string', 'max:36', LinkedRecordRules::tableOfSeatPlan($request)],
                'positions.*.x' => 'required|numeric',
                'positions.*.y' => 'required|numeric',
                'positions.*.rotation' => 'sometimes|numeric',
            ]);
            $positions = ArrayShape::objectList($validated, 'positions', DataOrigin::Input);

            // DB::transaction() rolls back on any Throwable (an \Error left the manual one open)
            \NewSolari\Core\Database\WriteLock::transaction(SeatTable::class, function () use ($positions, $eventPlan, $planId): void {
                foreach ($positions as $position) {
                    $updateData = [
                        'x' => $position['x'],
                        'y' => $position['y'],
                    ];

                    if (isset($position['rotation'])) {
                        $updateData['rotation'] = $position['rotation'];
                    }

                    $this->seatTablesOf($eventPlan, $planId)
                        ->where('record_id', ArrayShape::string($position, 'table_id', DataOrigin::Input))
                        ->update($updateData);
                }
            });

            return $this->successResponse(['message' => 'Table positions updated successfully']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to batch update table positions', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update table positions', 500);
        }
    }

    // =====================================
    // Seat Assignment Methods
    // =====================================

    /**
     * Assign a guest to a seat
     */
    public function storeSeatAssignment(StoreSeatAssignmentRequest $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            $data = $request->validated();
            $tableId = ArrayShape::string($data, 'seat_table_id', DataOrigin::Input);
            $seatNumber = $this->validatedInteger($data, 'seat_number', 'seat_number');

            // Verify table exists and belongs to this seat plan
            if (! $this->seatTablesOf($eventPlan, $planId)->where('record_id', $tableId)->exists()) {
                return $this->errorResponse('Table not found', 404); // was firstOrFail(): a 500
            }

            // the seat's checks and the insert under the table's lock (Seating): a free seat inside
            // the capacity, a removed guest's row moved out of its way
            $assignment = \NewSolari\Core\Database\WriteLock::transaction(SeatAssignment::class, function () use ($planId, $tableId, $seatNumber, $seatPlan, $data): SeatAssignment|string {
                $table = Seating::lockTables($planId, [$tableId])[$tableId] ?? null;
                if ($table === null) {
                    return 'Table not found';
                }
                $refusal = Seating::refusal($table, $seatNumber);
                if ($refusal !== null) {
                    return $refusal;
                }
                Seating::releaseRemoved($tableId, $seatNumber);

                return SeatAssignment::create([
                    'record_id' => Str::uuid()->toString(),
                    'partition_id' => $seatPlan->partition_id,
                    'seat_table_id' => $tableId,
                    'person_id' => $data['person_id'] ?? null,
                    'guest_name' => $data['guest_name'] ?? null,
                    'guest_email' => $data['guest_email'] ?? null,
                    'seat_number' => $seatNumber,
                    'dietary_requirements' => $data['dietary_requirements'] ?? null,
                    'accessibility_needs' => $data['accessibility_needs'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'rsvp_status' => $data['rsvp_status'] ?? 'pending',
                ]);
            });
            if (is_string($assignment)) {
                return $this->errorResponse($assignment, $assignment === 'Table not found' ? 404 : 422);
            }

            $assignment->load('person');

            return $this->successResponse([
                'assignment' => $assignment,
                'message' => 'Guest assigned successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to assign guest', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to assign guest', 500);
        }
    }

    /**
     * Update a seat assignment
     */
    public function updateSeatAssignment(UpdateSeatAssignmentRequest $request, string $id, string $planId, string $assignmentId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $assignment = $this->seatAssignmentsOf($eventPlan, $planId)
                ->where('record_id', $assignmentId)
                ->first();

            if (!$assignment) {
                return $this->errorResponse('Assignment not found', 404);
            }

            $data = $request->validated();
            // the table and the seat sent (null: the ones the guest has)
            $tableSent = array_key_exists('seat_table_id', $data) ? ArrayShape::string($data, 'seat_table_id', DataOrigin::Input) : null;
            $seatSent = array_key_exists('seat_number', $data) ? $this->validatedInteger($data, 'seat_number', 'seat_number') : null;
            if ($seatSent !== null) {
                $data['seat_number'] = $seatSent;
            }

            // A move is checked like a new seat (it was checked only when the seat number changed,
            // and never against the capacity: a seat past it, or another table's taken seat, a
            // 500), under the locks of both tables (Seating); the guest is read again under them,
            // so a guest removed or moved meanwhile is judged as it is now.
            $updated = \NewSolari\Core\Database\WriteLock::transaction($assignment, function () use ($eventPlan, $planId, $assignment, $assignmentId, $tableSent, $seatSent, $data): SeatAssignment|string {
                $locked = Seating::lockTables($planId, array_filter([$assignment->seat_table_id, $tableSent]));
                $current = $this->seatAssignmentsOf($eventPlan, $planId)->where('record_id', $assignmentId)->lockForUpdate()->first();
                if ($current === null) {
                    return 'Assignment not found';
                }
                $tableId = $tableSent ?? $current->seat_table_id;
                $seatNumber = $seatSent ?? $current->seat_number;
                if ($tableId !== $current->seat_table_id || $seatNumber !== $current->seat_number) {
                    // moved meanwhile to a table not locked above: lock it now
                    $table = $locked[$tableId] ?? (Seating::lockTables($planId, [$tableId])[$tableId] ?? null);
                    if ($table === null) {
                        return 'Table not found';
                    }
                    $refusal = Seating::refusal($table, $seatNumber, $assignmentId);
                    if ($refusal !== null) {
                        return $refusal;
                    }
                    Seating::releaseRemoved($tableId, $seatNumber);
                }
                $current->update($data);

                return $current;
            });
            if (is_string($updated)) {
                return $this->errorResponse($updated, in_array($updated, ['Assignment not found', 'Table not found'], true) ? 404 : 422);
            }
            $assignment = $updated;
            $assignment->load('person');

            return $this->successResponse([
                'assignment' => $assignment,
                'message' => 'Assignment updated successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update assignment', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'assignment_id' => $assignmentId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update assignment', 500);
        }
    }

    /**
     * Remove a seat assignment
     */
    public function destroySeatAssignment(Request $request, string $id, string $planId, string $assignmentId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $assignment = $this->seatAssignmentsOf($eventPlan, $planId)
                ->where('record_id', $assignmentId)
                ->first();

            if (!$assignment) {
                return $this->errorResponse('Assignment not found', 404);
            }

            $assignment->delete();

            return $this->successResponse([
                'message' => 'Assignment removed successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to remove assignment', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'assignment_id' => $assignmentId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to remove assignment', 500);
        }
    }

    /**
     * Update seat position (for drag and drop)
     */
    public function updateSeatPosition(Request $request, string $id, string $planId, string $assignmentId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $assignment = $this->seatAssignmentsOf($eventPlan, $planId)
                ->where('record_id', $assignmentId)
                ->first();

            if (!$assignment) {
                return $this->errorResponse('Assignment not found', 404);
            }

            $validated = $request->validate([
                'seat_x' => 'required|numeric',
                'seat_y' => 'required|numeric',
            ]);

            // under the guest's row lock, written into the locked row: a guest removed since the read above (on
            // its own, with its table, seat plan or plan) is refused and nothing is written (the position went
            // into the deleted row, a 200) (D8C-R, DECISIONS-8C); the answer carries the row as saved
            $assignment = DB::transaction(function () use ($assignment, $validated): SeatAssignment {
                $locked = $assignment->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Assignment not found', 404));
                $locked->update([
                    'seat_x' => $validated['seat_x'],
                    'seat_y' => $validated['seat_y'],
                    'custom_position' => true,
                ]);

                return $locked;
            });

            return $this->successResponse([
                'assignment' => $assignment,
                'message' => 'Seat position updated',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e; // Let Laravel handle validation errors (returns 422)
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update seat position', [
                'event_plan_id' => $id,
                'assignment_id' => $assignmentId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update seat position', 500);
        }
    }

    /**
     * Reset seat position to preset
     */
    public function resetSeatPosition(Request $request, string $id, string $planId, string $assignmentId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $assignment = $this->seatAssignmentsOf($eventPlan, $planId)
                ->where('record_id', $assignmentId)
                ->first();

            if (!$assignment) {
                return $this->errorResponse('Assignment not found', 404);
            }

            // under the guest's row lock, as updateSeatPosition() (D8C-R, DECISIONS-8C)
            $assignment = DB::transaction(function () use ($assignment): SeatAssignment {
                $locked = $assignment->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Assignment not found', 404));
                $locked->update([
                    'seat_x' => null,
                    'seat_y' => null,
                    'custom_position' => false,
                ]);

                return $locked;
            });

            return $this->successResponse([
                'assignment' => $assignment,
                'message' => 'Seat position reset to preset',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to reset seat position', [
                'event_plan_id' => $id,
                'assignment_id' => $assignmentId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to reset seat position', 500);
        }
    }

    /**
     * Update seat position on table (for any seat, assigned or not)
     */
    public function updateTableSeatPosition(Request $request, string $id, string $planId, string $tableId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $table = $this->seatTablesOf($eventPlan, $planId)
                ->where('record_id', $tableId)
                ->first();

            if (!$table) {
                return $this->errorResponse('Table not found', 404);
            }

            $request->validate([
                'seat_number' => 'required|integer|min:1|max:' . $table->capacity,
                'x' => 'required|numeric',
                'y' => 'required|numeric',
            ]);

            // under the table's row lock, merged into the locked row's positions: a table deleted since the read
            // above (on its own, with its seat plan or plan) is refused and nothing is written (the positions went
            // into the deleted row, a 200), and a seat's position stored meanwhile is kept, not overwritten by
            // the earlier read's (D8C-R, DECISIONS-8C)
            $seatNumber = $request->integer('seat_number');
            $x = $request->float('x');
            $y = $request->float('y');
            $table = DB::transaction(function () use ($table, $seatNumber, $x, $y): SeatTable {
                $locked = $table->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Table not found', 404));
                $locked->setSeatPosition($seatNumber, $x, $y);

                return $locked;
            });

            // Reload table with assignments
            $table->load('assignments.person');

            return $this->successResponse([
                'table' => $table,
                'message' => 'Seat position updated',
            ]);
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to update table seat position', [
                'event_plan_id' => $id,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to update seat position', 500);
        }
    }

    /**
     * Reset all seat positions for a table
     */
    public function resetTableSeatPositions(Request $request, string $id, string $planId, string $tableId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $table = $this->seatTablesOf($eventPlan, $planId)
                ->where('record_id', $tableId)
                ->first();

            if (!$table) {
                return $this->errorResponse('Table not found', 404);
            }

            // under the table's row lock, as updateTableSeatPosition() (D8C-R, DECISIONS-8C)
            $table = DB::transaction(function () use ($table): SeatTable {
                $locked = $table->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Table not found', 404));
                $locked->resetAllSeatPositions();

                return $locked;
            });

            // Reload table with assignments
            $table->load('assignments.person');

            return $this->successResponse([
                'table' => $table,
                'message' => 'All seat positions reset to default',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to reset table seat positions', [
                'event_plan_id' => $id,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to reset seat positions', 500);
        }
    }

    /**
     * Get table with resolved seat positions
     */
    public function getTableWithSeats(Request $request, string $id, string $planId, string $tableId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $table = $this->seatTablesOf($eventPlan, $planId)
                ->where('record_id', $tableId)
                ->with('assignments.person')
                ->first();

            if (!$table) {
                return $this->errorResponse('Table not found', 404);
            }

            $layoutService = new SeatPlanLayoutService();
            $seatPositions = $layoutService->getResolvedSeatPositions($table);

            return $this->successResponse([
                'table' => $table,
                'seat_positions' => $seatPositions,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get table with seats', [
                'event_plan_id' => $id,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get table seats', 500);
        }
    }

    /**
     * Apply preset layout to all seats on a table
     */
    public function applyPresetPositions(Request $request, string $id, string $planId, string $tableId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $table = $this->seatTablesOf($eventPlan, $planId)
                ->where('record_id', $tableId)
                ->with('assignments')
                ->first();

            if (!$table) {
                return $this->errorResponse('Table not found', 404);
            }

            $layoutService = new SeatPlanLayoutService();
            // under the table's row lock, its guests read after it by the service (each written under its own lock):
            // a table deleted since the read above (on its own, with its seat plan or plan) is refused and nothing is
            // written (the guests' positions went into the deleted rows, a 200) (D8C-R, DECISIONS-8C)
            DB::transaction(function () use ($table, $layoutService): void {
                $locked = $table->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Table not found', 404));
                $layoutService->applyPresetPositions($locked);
            });

            // the table as stored, with its guests: one deleted since the commit is its 404, as one deleted before
            // (DECISIONS-8C case 2; refresh() answered the deleted row)
            $table = $table->freshIfLive(['assignments.person']);
            if ($table === null) {
                return $this->errorResponse('Table not found', 404);
            }
            $seatPositions = $layoutService->getResolvedSeatPositions($table);

            return $this->successResponse([
                'table' => $table,
                'seat_positions' => $seatPositions,
                'message' => 'Preset positions applied',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to apply preset positions', [
                'event_plan_id' => $id,
                'table_id' => $tableId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to apply preset positions', 500);
        }
    }

    /**
     * Bulk assign guests to seats
     */
    public function bulkAssignSeats(Request $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            $user = $this->getAuthenticatedUser($request);
            $validated = $request->validate([
                'assignments' => 'required|list|min:1|max:500',
                // tables of this seat plan, people the caller can read (see LinkedRecordRules)
                'assignments.*.seat_table_id' => ['required', 'string', 'max:36', LinkedRecordRules::tableOfSeatPlan($request)],
                'assignments.*.seat_number' => 'required|integer|min:1',
                'assignments.*.person_id' => ['nullable', 'string', 'max:36', LinkedRecordRules::person($user, $eventPlan->partition_id)],
                'assignments.*.guest_name' => 'nullable|string|max:255',
                'assignments.*.rsvp_status' => 'nullable|string|in:pending,confirmed,declined,tentative',
            ]);

            $assignments = ArrayShape::objectList($validated, 'assignments', DataOrigin::Input);

            // DB::transaction() rolls back on any Throwable (an \Error left the manual one open)
            [$created, $errors] = \NewSolari\Core\Database\WriteLock::transaction(SeatAssignment::class, function () use ($assignments, $seatPlan): array {
                $created = [];
                $errors = [];
                // every table the request names, locked first, in one go (Seating)
                $locked = Seating::lockTables($seatPlan->record_id, array_map(
                    fn (array $item): string => ArrayShape::string($item, 'seat_table_id', DataOrigin::Input),
                    $assignments
                ));

                foreach ($assignments as $i => $assignmentData) {
                    $tableId = ArrayShape::string($assignmentData, 'seat_table_id', DataOrigin::Input);
                    $seatNumber = $this->validatedInteger($assignmentData, 'seat_number', "assignments.{$i}.seat_number");

                    // the seat's rules, as for one guest: a free seat inside the table's capacity
                    // (the capacity was never checked here: seat 5 of a 4-seat table was taken)
                    $table = $locked[$tableId] ?? null;
                    $refusal = $table === null ? 'Table not found' : Seating::refusal($table, $seatNumber);
                    if ($refusal !== null) {
                        $errors[] = match ($refusal) {
                            Seating::SEAT_TAKEN => "Seat {$seatNumber} at table is already assigned",
                            Seating::OVER_CAPACITY => "Seat {$seatNumber} exceeds the table's capacity",
                            default => "Seat {$seatNumber}: table not found",
                        };
                        continue;
                    }
                    Seating::releaseRemoved($tableId, $seatNumber);

                    $assignment = SeatAssignment::create([
                        'record_id' => Str::uuid()->toString(),
                        'partition_id' => $seatPlan->partition_id,
                        'seat_table_id' => $tableId,
                        'person_id' => $assignmentData['person_id'] ?? null,
                        'guest_name' => $assignmentData['guest_name'] ?? null,
                        'seat_number' => $seatNumber,
                        'rsvp_status' => $assignmentData['rsvp_status'] ?? 'pending',
                    ]);

                    $created[] = $assignment;
                }

                return [$created, $errors];
            });

            return $this->successResponse([
                'created_count' => count($created),
                'assignments' => $created,
                'errors' => $errors,
                'message' => count($created) . ' guests assigned successfully',
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to bulk assign guests', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to bulk assign guests', 500);
        }
    }

    /**
     * Auto-assign guests to seats
     */
    public function autoAssignSeats(Request $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            // by_person (the default): guest_ids are person ids, which the seats link to and the
            // responses load — people the caller can read, as for every other assignment route
            // (see LinkedRecordRules); this one only checked that they were strings.
            $byPerson = ! $request->has('by_person') || filter_var($request->input('by_person'), FILTER_VALIDATE_BOOLEAN);
            $validated = $request->validate([
                'guest_ids' => 'required|list|min:1',
                'guest_ids.*' => $byPerson
                    ? ['string', 'max:36', LinkedRecordRules::person($this->getAuthenticatedUser($request), $eventPlan->partition_id)]
                    : 'string|max:36',
                'by_person' => 'sometimes|boolean',
            ]);

            $layoutService = new SeatPlanLayoutService();
            $result = $layoutService->autoAssignGuests(
                $seatPlan,
                ArrayShape::stringList($validated, 'guest_ids', DataOrigin::Input),
                $seatPlan->partition_id,
                $byPerson // what the rules above were chosen by; by_person passed `boolean`
            );

            return $this->successResponse([
                'assigned' => $result['assigned'],
                'remaining' => $result['remaining'],
                'assignments' => $result['assignments'],
                'message' => "{$result['assigned']} guests assigned, {$result['remaining']} remaining",
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException|MalformedDataException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to auto-assign guests', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to auto-assign guests', 500);
        }
    }

    /**
     * Check in a guest
     */
    public function checkInGuest(Request $request, string $id, string $planId, string $assignmentId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $assignment = $this->seatAssignmentsOf($eventPlan, $planId)
                ->where('record_id', $assignmentId)
                ->first();

            if (!$assignment) {
                return $this->errorResponse('Assignment not found', 404);
            }

            // under the guest's row lock, as updateSeatPosition() (D8C-R, DECISIONS-8C)
            $assignment = DB::transaction(function () use ($assignment): SeatAssignment {
                $locked = $assignment->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Assignment not found', 404));
                $locked->checkIn();

                return $locked;
            });

            return $this->successResponse([
                'assignment' => $assignment,
                'message' => 'Guest checked in successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to check in guest', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'assignment_id' => $assignmentId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to check in guest', 500);
        }
    }

    /**
     * Undo check-in for a guest
     */
    public function undoCheckIn(Request $request, string $id, string $planId, string $assignmentId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $assignment = $this->seatAssignmentsOf($eventPlan, $planId)
                ->where('record_id', $assignmentId)
                ->first();

            if (!$assignment) {
                return $this->errorResponse('Assignment not found', 404);
            }

            // under the guest's row lock, as updateSeatPosition() (D8C-R, DECISIONS-8C)
            $assignment = DB::transaction(function () use ($assignment): SeatAssignment {
                $locked = $assignment->lockIfLive() ?? throw new HttpResponseException($this->errorResponse('Assignment not found', 404));
                $locked->undoCheckIn();

                return $locked;
            });

            return $this->successResponse([
                'assignment' => $assignment,
                'message' => 'Check-in undone successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to undo check-in', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'assignment_id' => $assignmentId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to undo check-in', 500);
        }
    }

    /**
     * Get seating statistics
     */
    public function seatPlanStats(Request $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            $layoutService = new SeatPlanLayoutService();
            $stats = $layoutService->calculateStats($seatPlan);

            return $this->successResponse($stats);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to get seat plan stats', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to get statistics', 500);
        }
    }

    /**
     * Auto-arrange tables based on layout type
     */
    public function autoArrangeTables(Request $request, string $id, string $planId): JsonResponse
    {
        try {
            $eventPlan = $this->getEventPlanWithPartition($request, $id);
            if (!$eventPlan) {
                return $this->errorResponse('Event plan not found', 404);
            }

            $seatPlan = $this->seatPlansOf($eventPlan)
                ->where('record_id', $planId)
                ->first();

            if (!$seatPlan) {
                return $this->errorResponse('Seat plan not found', 404);
            }

            $layoutService = new SeatPlanLayoutService();
            // the tables' rows locked first, as the seat plan's delete takes them (Seating), then the seat plan read
            // after them: a seat plan deleted since the read above (on its own or with its plan) is refused and
            // nothing is written (its tables' positions went into the deleted rows, or nothing at all, and a 200),
            // and the layout is the one it has now (D8C-R, DECISIONS-8C). No row lock on the seat plan itself: the
            // plan's delete locks seat plans then tables, the seat plan's delete tables then the seat plan, so one
            // would wait on the other in a cycle. SQLite: the database's write lock first, ahead of those reads.
            $seatPlan = DB::transaction(function () use ($seatPlan, $layoutService): SeatPlan {
                \NewSolari\Core\Database\WriteLock::takeFirst($seatPlan);
                Seating::lockTablesOf($seatPlan->record_id);
                $live = $seatPlan->freshIfLive() ?? throw new HttpResponseException($this->errorResponse('Seat plan not found', 404));
                $layoutService->autoArrangeTables($live);

                return $live;
            });

            $seatPlan->load('tables');

            return $this->successResponse([
                'seat_plan' => $seatPlan,
                'message' => 'Tables arranged successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->handleValidationException($e); // was swallowed by catch (\Exception) as a 500
        } catch (HttpExceptionInterface|HttpResponseException|AuthenticationException|AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to auto-arrange tables', [
                'event_plan_id' => $id,
                'seat_plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Failed to arrange tables', 500);
        }
    }

    // =====================================
    // Seat plan sub-resources of a plan
    // =====================================
    //
    // /api/event-plans/{id}/seat-plans/{planId}/… checks access to plan {id} (and, for writes,
    // RequireEventPlanWriteAccess), so every seat plan, table and assignment must be looked up
    // through THAT plan. The table and assignment routes looked them up by {planId} alone, and
    // nothing checked that seat plan {planId} belonged to plan {id}: with write access to her own
    // plan, a member read a colleague's private seating (…/tables/{tableId}/seats) and renamed,
    // moved, deleted, re-seated and checked in its tables and guests by putting her plan's id in
    // the URL with the other plan's ids (reproduced 2026-11-29). A sub-resource of another plan
    // is "not found" (404), like a missing one.

    /**
     * The seat plans of $eventPlan (in its partition).
     *
     * @return \Illuminate\Database\Eloquent\Builder<SeatPlan>
     */
    private function seatPlansOf(EventPlan $eventPlan): \Illuminate\Database\Eloquent\Builder
    {
        return SeatPlan::where('event_plan_id', $eventPlan->record_id)
            ->where('partition_id', $eventPlan->partition_id);
    }

    /**
     * The tables of seat plan $planId, when it is one of $eventPlan's (otherwise none).
     *
     * @return \Illuminate\Database\Eloquent\Builder<SeatTable>
     */
    private function seatTablesOf(EventPlan $eventPlan, string $planId): \Illuminate\Database\Eloquent\Builder
    {
        return SeatTable::where('seat_plan_id', $planId)
            ->where('partition_id', $eventPlan->partition_id)
            ->whereIn('seat_plan_id', $this->seatPlansOf($eventPlan)->where('record_id', $planId)->select('record_id'));
    }

    /**
     * The assignments at the tables of seat plan $planId, when it is one of $eventPlan's.
     *
     * @return \Illuminate\Database\Eloquent\Builder<SeatAssignment>
     */
    private function seatAssignmentsOf(EventPlan $eventPlan, string $planId): \Illuminate\Database\Eloquent\Builder
    {
        return SeatAssignment::where('partition_id', $eventPlan->partition_id)
            ->whereIn('seat_table_id', $this->seatTablesOf($eventPlan, $planId)->select('record_id'));
    }

    /**
     * Find entity by ID for relationship management.
     * SECURITY: Validates partition access to prevent IDOR attacks.
     */
    protected function findEntity(string $id): ?EventPlan
    {
        $entity = EventPlan::find($id);

        if (! $entity) {
            return null;
        }

        // SECURITY: Validate entity belongs to user's accessible partitions
        try {
            $user = $this->getAuthenticatedUser(request());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return null; // Unauthenticated - prevent information disclosure
        }
        if (! $this->canAccessEntityPartition($entity, $user)) {
            return null; // Return null to prevent information disclosure
        }

        return $entity;
    }

    /**
     * Get an event plan with partition verification and access control
     * Returns null if not found, partition mismatch, or no access
     */
    protected function getEventPlanWithPartition(Request $request, string $id): ?EventPlan
    {
        $partitionId = $this->getPartitionId($request); // the validated partition, never a raw header
        $user = $this->getAuthenticatedUser($request);

        // Require partition ID for non-system users
        if (!$partitionId && !$user->isSystemUser()) {
            return null;
        }

        // Build query - system admins can access any event plan
        $query = EventPlan::where('record_id', $id);
        // System admins see all; others are filtered by partition
        if (!$user->isSystemUser()) {
            $query->where('partition_id', $partitionId);
        }

        $eventPlan = $query->first();

        if (!$eventPlan) {
            return null;
        }

        // Check access control - system admins bypass this
        if (!$user->isSystemUser() && !$this->canAccessEventPlan($eventPlan, $user, $partitionId ?? $eventPlan->partition_id)) {
            return null;
        }

        return $eventPlan;
    }

    /**
     * An item field its rules checked with `integer`, as an int: the rule takes 5 and "5" (it is
     * FILTER_VALIDATE_INT), ArrayShape::int() only 5.
     *
     * @param array<string, mixed> $item
     *
     * @throws MalformedDataException (422) when the rules did not check it
     */
    private function validatedInteger(array $item, string $key, string $path): int
    {
        $value = filter_var($item[$key] ?? null, FILTER_VALIDATE_INT);
        if ($value === false) {
            throw new MalformedDataException(DataOrigin::Input, $path, 'an integer', get_debug_type($item[$key] ?? null));
        }

        return $value;
    }

    /**
     * Escape special characters for LIKE patterns to prevent pattern injection.
     * This prevents users from using % or _ as wildcards in search terms.
     */
    protected function escapeLikePattern(string $value): string
    {
        return str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            $value
        );
    }

    /**
     * Apply user-level access control to an event plan query.
     * Filters to show only: user's own plans, public plans, and shared plans.
     * System admins and partition admins can see all plans. $partitionId is the request's
     * (getPartitionId()): null only for a system user who chose none, who is let through.
     *
     * @param \Illuminate\Database\Eloquent\Builder<EventPlan> $query
     */
    protected function applyAccessControl($query, IdentityUserContract $user, ?string $partitionId): void
    {
        // System admins and partition admins can see all event plans in the partition
        if ($user->isSystemUser() || $user->isPartitionAdmin($partitionId)) {
            return;
        }

        // Regular users: filter to own + public + shared event plans
        $query->where(function ($q) use ($user) {
            // Own event plans
            $q->where('created_by', $user->getRecordId());

            // Public event plans
            $q->orWhere('is_public', true);

            // Shared event plans (via record_shares table), under the morph class only — what
            // Shareable stores and EventPlan::canAccess (activeShares) compares. That is the class
            // name today (no morph map maps EventPlan); this compared EventPlan::class, which
            // would silently diverge once one does.
            $q->orWhereExists(function ($subQuery) use ($user) {
                $subQuery->select(DB::raw(1))
                    ->from('record_shares')
                    ->whereColumn('record_shares.shareable_id', 'event_plans.record_id')
                    ->where('record_shares.shareable_type', (new EventPlan)->getMorphClass())
                    ->where('record_shares.shared_with_user_id', $user->getRecordId())
                    ->where('record_shares.deleted', false)
                    ->where(function ($expQ) {
                        $expQ->whereNull('record_shares.expires_at')
                            ->orWhere('record_shares.expires_at', '>', now());
                    });
            });
        });
    }

    /**
     * Check if user can access (read) an event plan.
     */
    protected function canAccessEventPlan(EventPlan $eventPlan, IdentityUserContract $user, string $partitionId): bool
    {
        // System admins and partition admins can access all
        if ($user->isSystemUser() || $user->isPartitionAdmin($partitionId)) {
            return true;
        }

        // Use the model's canAccess method
        return $eventPlan->canAccess($user->getRecordId());
    }

    /**
     * Check if user can write (update/delete) an event plan.
     * Only creators and admins can write.
     */
    protected function canWriteEventPlan(EventPlan $eventPlan, IdentityUserContract $user, string $partitionId): bool
    {
        // System admins and partition admins can write all
        if ($user->isSystemUser() || $user->isPartitionAdmin($partitionId)) {
            return true;
        }

        // Only creator can write
        return $eventPlan->created_by === $user->getRecordId();
    }

    // =====================================
    // Linked records on read
    // =====================================

    /**
     * Every success response of this controller (and its RelationshipControllerTrait routes)
     * passes here, so the linked records the caller may not read are left out before anything is
     * serialised, whichever endpoint returns them (see hideUnreadableLinks).
     *
     * @param array<string, mixed> $additional
     */
    protected function successResponse(mixed $result = null, int $code = 200, array $additional = []): JsonResponse
    {
        $user = request()->attributes->get('authenticated_user') ?? Auth::user();
        if ($user instanceof IdentityUserContract && ! $user->isSystemUser()) {
            $this->hideUnreadableLinks($result, $user);
        }

        return parent::successResponse($result, $code, $additional);
    }

    /**
     * Take out of a response the records a plan links to that $user may not read (core
     * RecordAccess: owner, partition admin, system user, public, live share): a plan's budget, a
     * seat's person, a seat plan's floor-plan file and a canvas node's linked record (all of them
     * reported 2026-11-29). The links themselves (budget_id, person_id, floor_plan_image_id,
     * entity_id) stay. The write-time checks (LinkedRecordRules, canLinkEntity) stop new links to
     * unreadable records; this covers links made before them, and records made private since —
     * as InvoicesController::hideUnreadableBudget() does for an invoice's budget.
     *
     * Walks arrays, collections and paginators, so every endpoint is covered. Relations the
     * models' appended attributes would load anyway (SeatPlan -> tables -> assignments, and an
     * assignment's person through display_name) are loaded here first, then checked: display_name
     * lazy-loaded the person and serialised it in full, even where no endpoint asked for it.
     */
    private function hideUnreadableLinks(mixed $value, IdentityUserContract $user): void
    {
        if ($value instanceof \Illuminate\Contracts\Pagination\Paginator) {
            $value = $value->items();
        }
        if (is_iterable($value)) {
            foreach ($value as $item) {
                $this->hideUnreadableLinks($item, $user);
            }

            return;
        }

        if ($value instanceof EventPlan) {
            $budget = $value->relationLoaded('budget') ? $value->getRelation('budget') : null;
            if ($budget instanceof Model && ! $this->canReadLinked($budget, $user, 'budget')) {
                $value->setRelation('budget', null);
            }
            if ($value->relationLoaded('nodes')) {
                $this->hideUnreadableLinks($value->getRelation('nodes'), $user);
            }
        } elseif ($value instanceof SeatPlan) {
            $file = $value->relationLoaded('floorPlanImage') ? $value->getRelation('floorPlanImage') : null;
            if ($file instanceof Model && ! $this->canReadLinked($file, $user, 'file')) {
                $value->setRelation('floorPlanImage', null);
            }
            $value->loadMissing(class_exists(\NewSolari\People\Models\Person::class) ? 'tables.assignments.person' : 'tables.assignments');
            $this->hideUnreadableLinks($value->getRelation('tables'), $user);
        } elseif ($value instanceof SeatTable) {
            $value->loadMissing(class_exists(\NewSolari\People\Models\Person::class) ? 'assignments.person' : 'assignments');
            $this->hideUnreadableLinks($value->getRelation('assignments'), $user);
        } elseif ($value instanceof SeatAssignment) {
            if ($value->person_id) {
                if (! class_exists(\NewSolari\People\Models\Person::class)) {
                    $value->setRelation('person', null); // nothing to load (and display_name would throw)
                } else {
                    $value->loadMissing('person');
                    $person = $value->getRelation('person');
                    if ($person instanceof Model && ! $this->canReadLinked($person, $user, 'person')) {
                        $value->setRelation('person', null); // display_name falls back to guest_name
                    }
                }
            }
        } elseif ($value instanceof EventPlanNode) {
            $entity = $value->resolveEntity();
            if ($entity !== null && ! $this->canReadLinked($entity, $user, (string) $value->entity_type)) {
                $value->hideLinkedEntity();
            }
        }
    }

    /** Whether $user may read a record a plan links to; files also name their owner in uploaded_by. */
    private function canReadLinked(Model $record, IdentityUserContract $user, string $type): bool
    {
        return RecordAccess::canRead($record, $user, $type === 'file' ? ['uploaded_by', 'created_by'] : ['created_by']);
    }

    /** The calendar for this request's user: linked records they cannot read stay off it. */
    private function calendarFor(Request $request): CalendarService
    {
        $user = $this->getAuthenticatedUser($request);
        if ($user->isSystemUser()) {
            return new CalendarService();
        }

        return new CalendarService(fn (object $entity, EventPlanNode $node): bool => $entity instanceof Model
            && $this->canReadLinked($entity, $user, (string) $node->entity_type));
    }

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

    /**
     * Whether $user may put the record on a plan in $partitionId: it exists there, is not
     * deleted, and the user is a system user, the partition's admin, its creator, it is
     * public, or it is shared with them (the owning modules' read rule).
     */
    private function canLinkEntity(string $type, string $id, string $partitionId, IdentityUserContract $user): bool
    {
        $table = self::LINKABLE_TABLES[$type] ?? null;
        if (! $table || ! \Illuminate\Support\Facades\Schema::hasTable($table)) {
            return false;
        }
        $columns = \Illuminate\Support\Facades\Schema::getColumnListing($table);
        $query = \Illuminate\Support\Facades\DB::table($table)->where('record_id', $id);
        if (in_array('partition_id', $columns, true)) {
            $query->where('partition_id', $partitionId);
        }
        if (in_array('deleted', $columns, true)) {
            $query->where('deleted', 0);
        }
        if (! $user->isSystemUser() && ! $user->isPartitionAdmin($partitionId)) {
            $shares = \Illuminate\Support\Facades\Schema::hasTable('record_shares');
            $query->where(function ($q) use ($columns, $user, $type, $table, $shares) {
                $q->whereRaw('1 = 0');
                if (in_array('created_by', $columns, true)) {
                    $q->orWhere('created_by', $user->getRecordId());
                }
                if (in_array('is_public', $columns, true)) {
                    $q->orWhere('is_public', 1);
                }
                // shared with the user (Shareable::userHasShareAccess: shareable_type is the
                // morph alias, which is this entity_type key; any live share allows 'view')
                if ($shares) {
                    $q->orWhereExists(function ($s) use ($user, $type, $table) {
                        $s->from('record_shares')
                            ->whereColumn('record_shares.shareable_id', "{$table}.record_id")
                            ->where('record_shares.shareable_type', $type)
                            ->where('record_shares.shared_with_user_id', $user->getRecordId())
                            ->where('record_shares.deleted', 0)
                            ->where(fn ($e) => $e->whereNull('record_shares.expires_at')->orWhere('record_shares.expires_at', '>', now()));
                    });
                }
            });
        }

        return $query->exists();
    }
}
