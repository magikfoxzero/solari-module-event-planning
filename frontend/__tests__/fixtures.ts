/**
 * Typed fixtures for the event-planning tests: complete records as the API returns them
 * (modules/event-planning/backend), with per-test overrides.
 */
import { AxiosError, AxiosHeaders, type AxiosResponse, type InternalAxiosRequestConfig } from 'axios';
import type {
  CalendarDay,
  CalendarEvent,
  CalendarMonthData,
  EventPlan,
  EventPlanConnection,
  EventPlanDrawing,
  EventPlanNode,
  RecurringPattern,
  SeatAssignment,
  SeatPlan,
  SeatPlanStats,
  SeatTable,
} from '../types';

const STAMP = '2024-01-01T00:00:00Z';

/** A rejected request as axios gives it, with the API's response body. */
export const apiError = (status: number, data: unknown): AxiosError => {
  const config: InternalAxiosRequestConfig = { headers: new AxiosHeaders() };
  const response: AxiosResponse = { status, statusText: '', headers: {}, config, data };
  return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, {}, response);
};

export const makeEventPlan = (over: Partial<EventPlan> = {}): EventPlan => ({
  record_id: 'ep-1',
  partition_id: 'partition-1',
  title: 'Test Event',
  description: null,
  event_type: 'wedding',
  status: 'planning',
  start_date: null,
  start_time: null,
  end_date: null,
  end_time: null,
  timezone: null,
  venue: null,
  venue_place_id: null,
  expected_guests: null,
  budget_id: null,
  canvas_state: null,
  default_view: 'canvas',
  is_recurring: false,
  recurring_pattern_id: null,
  notes: null,
  created_by: 'user-1',
  updated_by: null,
  created_at: STAMP,
  updated_at: STAMP,
  deleted_at: null,
  ...over,
});

export const makeNode = (over: Partial<EventPlanNode> = {}): EventPlanNode => ({
  record_id: 'node-1',
  partition_id: 'partition-1',
  event_plan_id: 'ep-1',
  entity_type: 'person',
  entity_id: 'person-1',
  x: 100,
  y: 100,
  width: 200,
  height: 100,
  z_index: 0,
  style: null,
  label_override: null,
  notes: null,
  is_pinned: false,
  is_collapsed: false,
  label: 'Person 1',
  display_label: 'Person 1',
  resolved_entity: null,
  created_at: STAMP,
  updated_at: STAMP,
  ...over,
});

export const makeConnection = (over: Partial<EventPlanConnection> = {}): EventPlanConnection => ({
  record_id: 'conn-1',
  partition_id: 'partition-1',
  event_plan_id: 'ep-1',
  from_node_id: 'node-1',
  to_node_id: 'node-2',
  from_side: 'right',
  to_side: 'left',
  style: 'solid',
  path_type: 'curved',
  color: '#000000',
  thickness: 2,
  arrow_type: 'none',
  relationship_type: null,
  relationship_label: null,
  notes: null,
  visual_properties: {
    style: 'solid',
    path_type: 'curved',
    color: '#000000',
    thickness: 2,
    arrow_type: 'none',
    from_side: 'right',
    to_side: 'left',
  },
  created_at: STAMP,
  updated_at: STAMP,
  ...over,
});

export const makeDrawing = (over: Partial<EventPlanDrawing> = {}): EventPlanDrawing => ({
  record_id: 'drawing-1',
  partition_id: 'partition-1',
  event_plan_id: 'ep-1',
  tool: 'pencil',
  points: [{ x: 0, y: 0 }, { x: 10, y: 10 }],
  color: '#ffffff',
  size: 2,
  line_style: null,
  thickness: null,
  arrow_type: null,
  text: null,
  z_index: 0,
  created_at: STAMP,
  updated_at: STAMP,
  ...over,
});

/** A pattern as the API sends it (date casts serialise as midnight UTC). */
export const makePattern = (over: Partial<RecurringPattern> = {}): RecurringPattern => ({
  record_id: 'pattern-1',
  partition_id: 'partition-1',
  event_plan_id: 'ep-1',
  name: 'Weekly standup',
  recurrence_type: 'weekly',
  interval_value: 1,
  days_of_week: null,
  day_of_month: null,
  week_of_month: null,
  month_of_year: null,
  start_date: '2026-12-01T00:00:00.000000Z',
  end_date: null,
  max_occurrences: null,
  event_template: { title: 'Weekly standup', color: '#3b82f6' },
  last_generated_date: null,
  created_at: STAMP,
  updated_at: STAMP,
  ...over,
});

/** An occurrence of a recurring pattern, as CalendarService::formatRecurringEvent sends it. */
export const makeCalendarEvent = (over: Partial<CalendarEvent> = {}): CalendarEvent => ({
  id: 'pattern-1_2026-12-15',
  type: 'recurring',
  title: 'Weekly standup',
  description: null,
  start_date: '2026-12-15 00:00:00',
  end_date: null,
  all_day: true,
  color: '#3b82f6',
  entity_type: 'recurring_event',
  entity_id: 'pattern-1',
  pattern_id: 'pattern-1',
  is_recurring: true,
  metadata: { recurrence_type: 'weekly', pattern_name: 'Weekly standup' },
  ...over,
});

export const makeCalendarDay = (date: string, events: CalendarEvent[] = []): CalendarDay => ({
  date,
  day: Number(date.slice(8, 10)),
  is_current_month: true,
  is_today: false,
  is_weekend: false,
  events,
});

export const makeCalendarMonth = (weeks: CalendarDay[][], over: Partial<CalendarMonthData> = {}): CalendarMonthData => ({
  year: 2026,
  month: 12,
  month_name: 'December',
  weeks,
  total_events: weeks.flat().reduce((n, day) => n + day.events.length, 0),
  ...over,
});

export const makeAssignment = (over: Partial<SeatAssignment> = {}): SeatAssignment => ({
  record_id: 'assign-1',
  partition_id: 'partition-1',
  seat_table_id: 'table-1',
  person_id: null,
  guest_name: 'Ada Lovelace',
  guest_email: null,
  seat_number: 1,
  seat_x: null,
  seat_y: null,
  custom_position: false,
  dietary_requirements: null,
  accessibility_needs: null,
  notes: null,
  rsvp_status: 'confirmed',
  checked_in: false,
  checked_in_at: null,
  created_at: STAMP,
  updated_at: STAMP,
  display_name: 'Ada Lovelace',
  ...over,
});

export const makeTable = (over: Partial<SeatTable> = {}): SeatTable => ({
  record_id: 'table-1',
  partition_id: 'partition-1',
  seat_plan_id: 'seat-plan-1',
  name: 'Head Table',
  table_number: 1,
  table_type: 'round',
  capacity: 4,
  x: 100,
  y: 100,
  rotation: 0,
  width: 100,
  height: 100,
  color: '#8B4513',
  custom_seat_positions: null,
  notes: null,
  created_at: STAMP,
  updated_at: STAMP,
  assigned_count: 0,
  available_seats: 4,
  assignments: [],
  ...over,
});

export const makeSeatPlan = (over: Partial<SeatPlan> = {}): SeatPlan => ({
  record_id: 'seat-plan-1',
  partition_id: 'partition-1',
  event_plan_id: 'ep-1',
  name: 'Main Floor',
  description: null,
  layout_type: 'banquet',
  canvas_state: null,
  floor_plan_image_id: null,
  created_at: STAMP,
  updated_at: STAMP,
  total_capacity: 0,
  assigned_count: 0,
  table_count: 0,
  tables: [],
  ...over,
});

export const makeSeatPlanStats = (over: Partial<SeatPlanStats> = {}): SeatPlanStats => ({
  total_tables: 0,
  total_capacity: 0,
  total_assigned: 0,
  total_available: 0,
  total_checked_in: 0,
  occupancy_rate: 0,
  check_in_rate: 0,
  rsvp_counts: { pending: 0, confirmed: 0, declined: 0, tentative: 0 },
  tables: [],
  ...over,
});
