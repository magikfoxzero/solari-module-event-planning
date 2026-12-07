import apiClient from '@/api/client';
import type { ApiResponse } from '@/types/api.types';
import type {
  EventPlan,
  EventPlanCreateInput,
  EventPlanNode,
  NodeCreateInput,
  EventPlanConnection,
  ConnectionCreateInput,
  EventPlanDrawing,
  DrawingCreateInput,
  GraphData,
  EventPlanStats,
  CalendarEvent,
  CalendarMonthData,
  RecurringPattern,
  RecurringPatternCreateInput,
  PatternPreviewInstance,
  SeatPlan,
  SeatPlanCreateInput,
  SeatTable,
  SeatTableCreateInput,
  SeatAssignment,
  SeatAssignmentCreateInput,
  SeatPlanStats,
  SeatPosition,
  SeatPositionUpdateInput,
} from './types';

// List event plans with pagination and filtering
export async function listEventPlans(params?: {
  page?: number;
  per_page?: number;
  status?: string;
  event_type?: string;
  from_date?: string;
  to_date?: string;
  search?: string;
  sort_by?: string;
  sort_dir?: 'asc' | 'desc';
}): Promise<{
  data: EventPlan[];
  total: number;
  per_page: number;
  current_page: number;
  last_page: number;
}> {
  const response = await apiClient.get<ApiResponse<{
    event_plans: EventPlan[];
    pagination: {
      total: number;
      per_page: number;
      current_page: number;
      last_page: number;
    };
  }>>('/event-plans', { params });
  const result = response.data.result;
  return {
    data: result.event_plans,
    total: result.pagination.total,
    per_page: result.pagination.per_page,
    current_page: result.pagination.current_page,
    last_page: result.pagination.last_page,
  };
}

// Get a single event plan
export async function getEventPlan(id: string): Promise<EventPlan> {
  const response = await apiClient.get<ApiResponse<{ event_plan: EventPlan }>>(`/event-plans/${id}`);
  return response.data.result.event_plan;
}

// Create a new event plan
export async function createEventPlan(data: EventPlanCreateInput): Promise<EventPlan> {
  const response = await apiClient.post<ApiResponse<{ event_plan: EventPlan }>>('/event-plans', data);
  return response.data.result.event_plan;
}

// Update an event plan
export async function updateEventPlan(id: string, data: Partial<EventPlanCreateInput>): Promise<EventPlan> {
  const response = await apiClient.put<ApiResponse<{ event_plan: EventPlan }>>(`/event-plans/${id}`, data);
  return response.data.result.event_plan;
}

// Delete an event plan
export async function deleteEventPlan(id: string): Promise<void> {
  await apiClient.delete(`/event-plans/${id}`);
}

// Search event plans. The route follows core's rule for every search (the owner's answer 9): a
// blank term (only the whitespace PHP's trim() takes, and a form feed) is a 400 "Search term is
// required", any other term searches, one character included. Until wave 6 (A-62) it answered []
// for anything under 2 characters, blank included; a blank type-ahead now finds nothing here
// without asking.
export async function searchEventPlans(query: string): Promise<EventPlan[]> {
  if ([...query].every((c) => ' \t\n\r\u0000\v\f'.includes(c))) {
    return [];
  }
  const response = await apiClient.get<ApiResponse<{ event_plans: EventPlan[] }>>('/event-plans/search', {
    params: { q: query },
  });
  return response.data.result.event_plans;
}

// Get event plan statistics
export async function getEventPlanStats(): Promise<EventPlanStats> {
  const response = await apiClient.get<ApiResponse<EventPlanStats>>('/event-plans/stats');
  return response.data.result;
}

// =====================================
// Graph/Canvas Operations
// =====================================

// Get graph data (nodes, connections, drawings)
export async function getGraphData(eventPlanId: string): Promise<GraphData> {
  const response = await apiClient.get<ApiResponse<GraphData>>(`/event-plans/${eventPlanId}/graph`);
  return response.data.result;
}

// =====================================
// Node Operations
// =====================================

// Add a node
export async function createNode(eventPlanId: string, data: NodeCreateInput): Promise<EventPlanNode> {
  const response = await apiClient.post<ApiResponse<{ node: EventPlanNode }>>(`/event-plans/${eventPlanId}/nodes`, data);
  return response.data.result.node;
}

// Update a node
export async function updateNode(eventPlanId: string, nodeId: string, data: Partial<NodeCreateInput>): Promise<EventPlanNode> {
  const response = await apiClient.put<ApiResponse<{ node: EventPlanNode }>>(`/event-plans/${eventPlanId}/nodes/${nodeId}`, data);
  return response.data.result.node;
}

// Delete a node
export async function deleteNode(eventPlanId: string, nodeId: string): Promise<void> {
  await apiClient.delete(`/event-plans/${eventPlanId}/nodes/${nodeId}`);
}

// Bulk add nodes
export async function bulkAddNodes(
  eventPlanId: string,
  nodes: { entity_type: string; entity_id: string; x?: number; y?: number }[]
): Promise<{ created: number; nodes: EventPlanNode[] }> {
  const response = await apiClient.post<ApiResponse<{ created: number; nodes: EventPlanNode[] }>>(
    `/event-plans/${eventPlanId}/nodes/bulk`,
    { nodes }
  );
  return response.data.result;
}

// Batch update node positions
export async function batchUpdatePositions(
  eventPlanId: string,
  positions: { node_id: string; x: number; y: number }[]
): Promise<void> {
  await apiClient.put(`/event-plans/${eventPlanId}/nodes/positions`, { positions });
}

// =====================================
// Connection Operations
// =====================================

// Create a connection
export async function createConnection(eventPlanId: string, data: ConnectionCreateInput): Promise<EventPlanConnection> {
  const response = await apiClient.post<ApiResponse<{ connection: EventPlanConnection }>>(`/event-plans/${eventPlanId}/connections`, data);
  return response.data.result.connection;
}

// Update a connection
export async function updateConnection(
  eventPlanId: string,
  connectionId: string,
  data: Partial<ConnectionCreateInput>
): Promise<EventPlanConnection> {
  const response = await apiClient.put<ApiResponse<{ connection: EventPlanConnection }>>(
    `/event-plans/${eventPlanId}/connections/${connectionId}`,
    data
  );
  return response.data.result.connection;
}

// Delete a connection
export async function deleteConnection(eventPlanId: string, connectionId: string): Promise<void> {
  await apiClient.delete(`/event-plans/${eventPlanId}/connections/${connectionId}`);
}

// =====================================
// Drawing Operations
// =====================================

// Create a drawing
export async function createDrawing(eventPlanId: string, data: DrawingCreateInput): Promise<EventPlanDrawing> {
  const response = await apiClient.post<ApiResponse<{ drawing: EventPlanDrawing }>>(`/event-plans/${eventPlanId}/drawings`, data);
  return response.data.result.drawing;
}

// Delete a drawing
export async function deleteDrawing(eventPlanId: string, drawingId: string): Promise<void> {
  await apiClient.delete(`/event-plans/${eventPlanId}/drawings/${drawingId}`);
}

// =====================================
// Calendar Operations
// =====================================

// Get calendar events for a date range
export async function getCalendarEvents(
  eventPlanId: string,
  startDate: string,
  endDate: string,
  entityTypes?: string[]
): Promise<{ events: CalendarEvent[]; start_date: string; end_date: string }> {
  const response = await apiClient.get<ApiResponse<{ events: CalendarEvent[]; start_date: string; end_date: string }>>(
    `/event-plans/${eventPlanId}/calendar`,
    { params: { start_date: startDate, end_date: endDate, entity_types: entityTypes } }
  );
  return response.data.result;
}

// Get calendar day view
export async function getCalendarDay(eventPlanId: string, date: string): Promise<{ date: string; events: CalendarEvent[] }> {
  const response = await apiClient.get<ApiResponse<{ date: string; events: CalendarEvent[] }>>(
    `/event-plans/${eventPlanId}/calendar/day/${date}`
  );
  return response.data.result;
}

// Get calendar week view
export async function getCalendarWeek(
  eventPlanId: string,
  date: string
): Promise<{ week_start: string; week_end: string; events: CalendarEvent[] }> {
  const response = await apiClient.get<ApiResponse<{ week_start: string; week_end: string; events: CalendarEvent[] }>>(
    `/event-plans/${eventPlanId}/calendar/week/${date}`
  );
  return response.data.result;
}

// Get calendar month view
export async function getCalendarMonth(eventPlanId: string, year: number, month: number): Promise<CalendarMonthData> {
  const response = await apiClient.get<ApiResponse<CalendarMonthData>>(
    `/event-plans/${eventPlanId}/calendar/month/${year}/${month}`
  );
  return response.data.result;
}

// =====================================
// Recurring Pattern Operations
// =====================================

// List recurring patterns for an event plan
export async function listRecurringPatterns(eventPlanId: string): Promise<RecurringPattern[]> {
  const response = await apiClient.get<ApiResponse<{ patterns: RecurringPattern[] }>>(
    `/event-plans/${eventPlanId}/recurring-patterns`
  );
  return response.data.result.patterns;
}

// Create a recurring pattern
export async function createRecurringPattern(
  eventPlanId: string,
  data: RecurringPatternCreateInput
): Promise<RecurringPattern> {
  const response = await apiClient.post<ApiResponse<{ pattern: RecurringPattern }>>(
    `/event-plans/${eventPlanId}/recurring-patterns`,
    data
  );
  return response.data.result.pattern;
}

// Update a recurring pattern
export async function updateRecurringPattern(
  eventPlanId: string,
  patternId: string,
  data: Partial<RecurringPatternCreateInput>
): Promise<RecurringPattern> {
  const response = await apiClient.put<ApiResponse<{ pattern: RecurringPattern }>>(
    `/event-plans/${eventPlanId}/recurring-patterns/${patternId}`,
    data
  );
  return response.data.result.pattern;
}

// Delete a recurring pattern
export async function deleteRecurringPattern(eventPlanId: string, patternId: string): Promise<void> {
  await apiClient.delete(`/event-plans/${eventPlanId}/recurring-patterns/${patternId}`);
}

// Preview pattern instances
export async function previewPatternInstances(
  eventPlanId: string,
  patternId: string,
  limit?: number,
  startFrom?: string
): Promise<{ pattern: RecurringPattern; instances: PatternPreviewInstance[] }> {
  const response = await apiClient.get<ApiResponse<{ pattern: RecurringPattern; instances: PatternPreviewInstance[] }>>(
    `/event-plans/${eventPlanId}/recurring-patterns/${patternId}/preview`,
    { params: { limit, start_from: startFrom } }
  );
  return response.data.result;
}

// Generate events from a recurring pattern
export async function generateFromPattern(
  eventPlanId: string,
  patternId: string,
  options?: { limit?: number; start_from?: string; add_to_canvas?: boolean }
): Promise<{ pattern: RecurringPattern; generated_count: number; events: unknown[] }> {
  const response = await apiClient.post<ApiResponse<{ pattern: RecurringPattern; generated_count: number; events: unknown[] }>>(
    `/event-plans/${eventPlanId}/recurring-patterns/${patternId}/generate`,
    options || {}
  );
  return response.data.result;
}

// =====================================
// Seat Plan Operations
// =====================================

// List seat plans for an event plan
export async function listSeatPlans(eventPlanId: string): Promise<SeatPlan[]> {
  const response = await apiClient.get<ApiResponse<{ seat_plans: SeatPlan[] }>>(
    `/event-plans/${eventPlanId}/seat-plans`
  );
  return response.data.result.seat_plans;
}

// Get a single seat plan with tables and assignments
export async function getSeatPlan(eventPlanId: string, planId: string): Promise<SeatPlan> {
  const response = await apiClient.get<ApiResponse<{ seat_plan: SeatPlan }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}`
  );
  return response.data.result.seat_plan;
}

// Create a seat plan
export async function createSeatPlan(eventPlanId: string, data: SeatPlanCreateInput): Promise<SeatPlan> {
  const response = await apiClient.post<ApiResponse<{ seat_plan: SeatPlan }>>(
    `/event-plans/${eventPlanId}/seat-plans`,
    data
  );
  return response.data.result.seat_plan;
}

// Update a seat plan
export async function updateSeatPlan(
  eventPlanId: string,
  planId: string,
  data: Partial<SeatPlanCreateInput>
): Promise<SeatPlan> {
  const response = await apiClient.put<ApiResponse<{ seat_plan: SeatPlan }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}`,
    data
  );
  return response.data.result.seat_plan;
}

// Delete a seat plan
export async function deleteSeatPlan(eventPlanId: string, planId: string): Promise<void> {
  await apiClient.delete(`/event-plans/${eventPlanId}/seat-plans/${planId}`);
}

// Get seat plan statistics
export async function getSeatPlanStats(eventPlanId: string, planId: string): Promise<SeatPlanStats> {
  const response = await apiClient.get<ApiResponse<SeatPlanStats>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/stats`
  );
  return response.data.result;
}

// Auto-arrange tables
export async function autoArrangeTables(eventPlanId: string, planId: string): Promise<SeatPlan> {
  const response = await apiClient.post<ApiResponse<{ seat_plan: SeatPlan }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/auto-arrange`
  );
  return response.data.result.seat_plan;
}

// =====================================
// Table Operations
// =====================================

// Add a table
export async function createTable(
  eventPlanId: string,
  planId: string,
  data: SeatTableCreateInput
): Promise<SeatTable> {
  const response = await apiClient.post<ApiResponse<{ table: SeatTable }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/tables`,
    data
  );
  return response.data.result.table;
}

// Update a table
export async function updateTable(
  eventPlanId: string,
  planId: string,
  tableId: string,
  data: Partial<SeatTableCreateInput>
): Promise<SeatTable> {
  const response = await apiClient.put<ApiResponse<{ table: SeatTable }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/tables/${tableId}`,
    data
  );
  return response.data.result.table;
}

// Delete a table
export async function deleteTable(eventPlanId: string, planId: string, tableId: string): Promise<void> {
  await apiClient.delete(`/event-plans/${eventPlanId}/seat-plans/${planId}/tables/${tableId}`);
}

// Batch update table positions
export async function batchUpdateTablePositions(
  eventPlanId: string,
  planId: string,
  positions: { table_id: string; x: number; y: number; rotation?: number }[]
): Promise<void> {
  await apiClient.put(`/event-plans/${eventPlanId}/seat-plans/${planId}/tables/positions`, { positions });
}

// =====================================
// Assignment Operations
// =====================================

// Assign a guest to a seat
export async function createAssignment(
  eventPlanId: string,
  planId: string,
  data: SeatAssignmentCreateInput
): Promise<SeatAssignment> {
  const response = await apiClient.post<ApiResponse<{ assignment: SeatAssignment }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/assignments`,
    data
  );
  return response.data.result.assignment;
}

// Update an assignment
export async function updateAssignment(
  eventPlanId: string,
  planId: string,
  assignmentId: string,
  data: Partial<SeatAssignmentCreateInput>
): Promise<SeatAssignment> {
  const response = await apiClient.put<ApiResponse<{ assignment: SeatAssignment }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/assignments/${assignmentId}`,
    data
  );
  return response.data.result.assignment;
}

// Remove an assignment
export async function deleteAssignment(
  eventPlanId: string,
  planId: string,
  assignmentId: string
): Promise<void> {
  await apiClient.delete(`/event-plans/${eventPlanId}/seat-plans/${planId}/assignments/${assignmentId}`);
}

// Bulk assign guests
export async function bulkAssignSeats(
  eventPlanId: string,
  planId: string,
  assignments: {
    seat_table_id: string;
    seat_number: number;
    person_id?: string;
    guest_name?: string;
    rsvp_status?: string;
  }[]
): Promise<{ created_count: number; assignments: SeatAssignment[]; errors: string[] }> {
  const response = await apiClient.post<
    ApiResponse<{ created_count: number; assignments: SeatAssignment[]; errors: string[] }>
  >(`/event-plans/${eventPlanId}/seat-plans/${planId}/assignments/bulk`, { assignments });
  return response.data.result;
}

// Auto-assign guests
export async function autoAssignSeats(
  eventPlanId: string,
  planId: string,
  guestIds: string[],
  byPerson?: boolean
): Promise<{ assigned: number; remaining: number; assignments: SeatAssignment[] }> {
  const response = await apiClient.post<
    ApiResponse<{ assigned: number; remaining: number; assignments: SeatAssignment[] }>
  >(`/event-plans/${eventPlanId}/seat-plans/${planId}/auto-assign`, {
    guest_ids: guestIds,
    by_person: byPerson ?? true,
  });
  return response.data.result;
}

// Check in a guest
export async function checkInGuest(
  eventPlanId: string,
  planId: string,
  assignmentId: string
): Promise<SeatAssignment> {
  const response = await apiClient.post<ApiResponse<{ assignment: SeatAssignment }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/check-in/${assignmentId}`
  );
  return response.data.result.assignment;
}

// Undo check-in
export async function undoCheckIn(
  eventPlanId: string,
  planId: string,
  assignmentId: string
): Promise<SeatAssignment> {
  const response = await apiClient.post<ApiResponse<{ assignment: SeatAssignment }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/undo-check-in/${assignmentId}`
  );
  return response.data.result.assignment;
}

// Update seat position (for drag and drop)
export async function updateSeatPosition(
  eventPlanId: string,
  planId: string,
  assignmentId: string,
  position: SeatPositionUpdateInput
): Promise<SeatAssignment> {
  const response = await apiClient.put<ApiResponse<{ assignment: SeatAssignment }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/assignments/${assignmentId}/position`,
    position
  );
  return response.data.result.assignment;
}

// Reset seat position to preset
export async function resetSeatPosition(
  eventPlanId: string,
  planId: string,
  assignmentId: string
): Promise<SeatAssignment> {
  const response = await apiClient.post<ApiResponse<{ assignment: SeatAssignment }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/assignments/${assignmentId}/reset-position`
  );
  return response.data.result.assignment;
}

// Get table with resolved seat positions
export async function getTableWithSeats(
  eventPlanId: string,
  planId: string,
  tableId: string
): Promise<{ table: SeatTable; seat_positions: SeatPosition[] }> {
  const response = await apiClient.get<ApiResponse<{ table: SeatTable; seat_positions: SeatPosition[] }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/tables/${tableId}/seats`
  );
  return response.data.result;
}

// Apply preset positions to all seats on a table
export async function applyPresetPositions(
  eventPlanId: string,
  planId: string,
  tableId: string
): Promise<{ table: SeatTable; seat_positions: SeatPosition[] }> {
  const response = await apiClient.post<ApiResponse<{ table: SeatTable; seat_positions: SeatPosition[] }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/tables/${tableId}/apply-preset`
  );
  return response.data.result;
}

// Update seat position on a table (for any seat - assigned or not)
export async function updateTableSeatPosition(
  eventPlanId: string,
  planId: string,
  tableId: string,
  seatNumber: number,
  x: number,
  y: number
): Promise<SeatTable> {
  const response = await apiClient.put<ApiResponse<{ table: SeatTable }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/tables/${tableId}/seat-position`,
    { seat_number: seatNumber, x, y }
  );
  return response.data.result.table;
}

// Reset all seat positions on a table to defaults
export async function resetTableSeatPositions(
  eventPlanId: string,
  planId: string,
  tableId: string
): Promise<SeatTable> {
  const response = await apiClient.post<ApiResponse<{ table: SeatTable }>>(
    `/event-plans/${eventPlanId}/seat-plans/${planId}/tables/${tableId}/reset-seat-positions`
  );
  return response.data.result.table;
}
