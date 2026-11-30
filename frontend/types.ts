// Event plan status types
export type EventPlanStatus = 'draft' | 'planning' | 'active' | 'on_hold' | 'completed' | 'cancelled';

// Event types
export type EventType = 'conference' | 'meeting' | 'wedding' | 'party' | 'corporate' | 'social' | 'fundraiser' | 'other';

// View types
export type ViewType = 'canvas' | 'calendar' | 'seats' | 'timeline';

// Status info for display
export const EVENT_STATUS_INFO: Record<EventPlanStatus, { label: string; color: string; bgColor: string }> = {
  draft: { label: 'Draft', color: '#6b7280', bgColor: 'bg-gray-500/20' },
  planning: { label: 'Planning', color: '#3b82f6', bgColor: 'bg-blue-500/20' },
  active: { label: 'Active', color: '#22c55e', bgColor: 'bg-green-500/20' },
  on_hold: { label: 'On Hold', color: '#f59e0b', bgColor: 'bg-yellow-500/20' },
  completed: { label: 'Completed', color: '#8b5cf6', bgColor: 'bg-purple-500/20' },
  cancelled: { label: 'Cancelled', color: '#ef4444', bgColor: 'bg-red-500/20' },
};

// Event type labels
export const EVENT_TYPE_LABELS: Record<EventType, string> = {
  conference: 'Conference',
  meeting: 'Meeting',
  wedding: 'Wedding',
  party: 'Party',
  corporate: 'Corporate Event',
  social: 'Social Gathering',
  fundraiser: 'Fundraiser',
  other: 'Other',
};

// Entity types that can be added to canvas
export type EntityType = 'person' | 'place' | 'event' | 'note' | 'task' | 'file' | 'entity' | 'inventory_object' | 'budget' | 'invoice' | 'tag' | 'hypothesis' | 'motive';

// Entity visual config
export const ENTITY_VISUAL_CONFIG: Record<EntityType, { icon: string; color: string }> = {
  person: { icon: 'user', color: '#3b82f6' },
  place: { icon: 'map-pin', color: '#22c55e' },
  event: { icon: 'calendar', color: '#f59e0b' },
  note: { icon: 'file-text', color: '#8b5cf6' },
  task: { icon: 'check-square', color: '#ef4444' },
  file: { icon: 'file', color: '#6b7280' },
  entity: { icon: 'building', color: '#06b6d4' },
  inventory_object: { icon: 'package', color: '#ec4899' },
  budget: { icon: 'wallet', color: '#14b8a6' },
  invoice: { icon: 'receipt', color: '#a855f7' },
  tag: { icon: 'tag', color: '#84cc16' },
  hypothesis: { icon: 'lightbulb', color: '#fbbf24' },
  motive: { icon: 'target', color: '#f97316' },
};

// Canvas node interface
export interface EventPlanNode {
  record_id: string;
  partition_id: string;
  event_plan_id: string;
  entity_type: EntityType;
  entity_id: string;
  x: number;
  y: number;
  width: number | null;
  height: number | null;
  z_index: number;
  style: Record<string, unknown> | null;
  label_override: string | null;
  notes: string | null;
  is_pinned: boolean;
  is_collapsed: boolean;
  // Computed properties from backend
  label: string;
  display_label: string;
  resolved_entity: { record_id: string; name: string; type: string } | null;
  created_at: string;
  updated_at: string;
}

// Canvas connection interface
export interface EventPlanConnection {
  record_id: string;
  partition_id: string;
  event_plan_id: string;
  from_node_id: string;
  to_node_id: string;
  from_side: 'top' | 'right' | 'bottom' | 'left';
  to_side: 'top' | 'right' | 'bottom' | 'left';
  style: 'solid' | 'dashed' | 'dotted';
  path_type: 'curved' | 'straight' | 'orthogonal';
  color: string;
  thickness: number;
  arrow_type: 'none' | 'forward' | 'backward' | 'both';
  relationship_type: string | null;
  relationship_label: string | null;
  notes: string | null;
  visual_properties: {
    style: string;
    path_type: string;
    color: string;
    thickness: number;
    arrow_type: string;
    from_side: string;
    to_side: string;
  };
  created_at: string;
  updated_at: string;
}

// Canvas drawing interface
export interface EventPlanDrawing {
  record_id: string;
  partition_id: string;
  event_plan_id: string;
  tool: 'pencil' | 'line' | 'rectangle' | 'circle' | 'arrow' | 'text' | 'highlighter';
  points: { x: number; y: number }[];
  color: string;
  size: number;
  line_style: 'solid' | 'dashed' | 'dotted' | null;
  thickness: number | null;
  arrow_type: string | null;
  text: string | null;
  z_index: number;
  created_at: string;
  updated_at: string;
}

// Main event plan interface
export interface EventPlan {
  record_id: string;
  partition_id: string;
  title: string;
  description: string | null;
  event_type: EventType;
  status: EventPlanStatus;
  // Wall-clock date + time in the plan's own timezone, as the API stores them (there is no
  // event_date: the form used to send and read one, and the API dropped it). start_date /
  // end_date come back as 'YYYY-MM-DD' (calendar dates); start_time / end_time as 'HH:mm:ss'.
  start_date: string | null;
  start_time: string | null;
  end_date: string | null;
  end_time: string | null;
  timezone: string | null;
  venue: string | null;
  venue_place_id: string | null;
  expected_guests: number | null; // (the API has never had expected_attendees)
  budget_id: string | null;
  canvas_state: Record<string, unknown> | null;
  default_view: ViewType;
  is_recurring: boolean;
  recurring_pattern_id: string | null;
  notes: string | null;
  created_by: string;
  updated_by: string | null;
  created_at: string;
  updated_at: string;
  deleted_at: string | null;
  // Computed properties from backend
  node_count?: number;
  // Relations
  budget?: { record_id: string; name: string } | null;
  nodes?: EventPlanNode[];
  connections?: EventPlanConnection[];
  drawings?: EventPlanDrawing[];
}

// Graph data interface
export interface GraphData {
  nodes: EventPlanNode[];
  connections: EventPlanConnection[];
  drawings: EventPlanDrawing[];
  canvas_state: Record<string, unknown> | null;
}

// Input types for creating/updating (null clears a field on update: the API keeps a missing one)
export interface EventPlanCreateInput {
  title: string;
  description?: string | null;
  event_type?: EventType;
  status?: EventPlanStatus;
  start_date?: string | null; // 'YYYY-MM-DD'
  start_time?: string | null; // 'HH:mm'
  end_date?: string | null;
  end_time?: string | null;
  timezone?: string; // IANA zone the times are in
  venue?: string | null;
  venue_place_id?: string;
  expected_guests?: number | null;
  budget_id?: string | null;
  default_view?: ViewType;
  is_recurring?: boolean;
  notes?: string;
}

export interface NodeCreateInput {
  entity_type: EntityType;
  entity_id: string;
  x?: number;
  y?: number;
  width?: number;
  height?: number;
  z_index?: number;
  style?: Record<string, unknown>;
  label_override?: string;
  notes?: string;
  is_pinned?: boolean;
  is_collapsed?: boolean;
}

export interface ConnectionCreateInput {
  from_node_id: string;
  to_node_id: string;
  from_side?: 'top' | 'right' | 'bottom' | 'left';
  to_side?: 'top' | 'right' | 'bottom' | 'left';
  style?: 'solid' | 'dashed' | 'dotted';
  path_type?: 'curved' | 'straight' | 'orthogonal';
  color?: string;
  thickness?: number;
  arrow_type?: 'none' | 'forward' | 'backward' | 'both';
  relationship_type?: string;
  relationship_label?: string;
  notes?: string;
}

export interface DrawingCreateInput {
  tool: 'pencil' | 'line' | 'rectangle' | 'circle' | 'arrow' | 'text' | 'highlighter';
  points: { x: number; y: number }[];
  color?: string;
  size?: number;
  line_style?: 'solid' | 'dashed' | 'dotted';
  thickness?: number;
  arrow_type?: string;
  text?: string;
  z_index?: number;
}

// Event plan statistics
export interface EventPlanStats {
  total: number;
  by_status: Record<string, number>;
  by_type: Record<string, number>;
  total_nodes: number;
  upcoming: number;
}

// Helper functions
export function getStatusInfo(status: EventPlanStatus) {
  return EVENT_STATUS_INFO[status] || EVENT_STATUS_INFO.draft;
}

export function getEntityConfig(entityType: EntityType) {
  return ENTITY_VISUAL_CONFIG[entityType] || ENTITY_VISUAL_CONFIG.entity;
}

// ============================================
// Calendar Types
// ============================================

// Recurrence types
export type RecurrenceType = 'none' | 'daily' | 'weekly' | 'monthly' | 'yearly' | 'custom';

// Calendar view types
export type CalendarViewType = 'day' | 'week' | 'month';

// Calendar event from the API
export interface CalendarEvent {
  id: string;
  type: 'event_plan' | 'linked_entity' | 'recurring';
  title: string;
  description: string | null;
  start_date: string;
  end_date: string | null;
  all_day: boolean;
  color: string;
  entity_type: string;
  entity_id: string;
  node_id?: string;
  pattern_id?: string;
  is_recurring: boolean;
  metadata: {
    event_type?: string;
    venue?: string;
    status?: string;
    recurrence_type?: string;
    pattern_name?: string;
  };
}

// Calendar day data
export interface CalendarDay {
  date: string;
  day: number;
  is_current_month: boolean;
  is_today: boolean;
  is_weekend: boolean;
  events: CalendarEvent[];
}

// Calendar month data from API
export interface CalendarMonthData {
  year: number;
  month: number;
  month_name: string;
  weeks: CalendarDay[][];
  total_events: number;
}

// Recurring event pattern
export interface RecurringPattern {
  record_id: string;
  partition_id: string;
  event_plan_id: string;
  name: string;
  recurrence_type: RecurrenceType;
  interval_value: number;
  days_of_week: number[] | null;
  day_of_month: number | null;
  week_of_month: number | null;
  month_of_year: number | null;
  start_date: string;
  end_date: string | null;
  max_occurrences: number | null;
  event_template: {
    title?: string;
    description?: string;
    start_time?: string;
    end_time?: string;
    duration_hours?: number;
    event_type?: string;
    location?: string;
    color?: string;
    tags?: string;
  } | null;
  last_generated_date: string | null;
  created_at: string;
  updated_at: string;
}

// Input for creating recurring patterns
export interface RecurringPatternCreateInput {
  name: string;
  recurrence_type: RecurrenceType;
  interval_value?: number;
  days_of_week?: number[];
  day_of_month?: number;
  week_of_month?: number;
  month_of_year?: number;
  start_date: string;
  end_date?: string | null; // null on update: no end (the API keeps a missing one)
  max_occurrences?: number;
  event_template?: {
    title?: string;
    description?: string;
    start_time?: string;
    end_time?: string;
    duration_hours?: number;
    event_type?: string;
    location?: string;
    color?: string;
    tags?: string;
  };
}

// Preview instance from pattern
export interface PatternPreviewInstance {
  preview: boolean;
  date: string;
  title: string;
  description: string | null;
  start_time: string | null;
  end_time: string | null;
  pattern_id: string;
  pattern_name: string;
}

// Day of week labels
export const DAY_LABELS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
export const DAY_LABELS_FULL = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

// Recurrence type labels
export const RECURRENCE_TYPE_LABELS: Record<RecurrenceType, string> = {
  none: 'None',
  daily: 'Daily',
  weekly: 'Weekly',
  monthly: 'Monthly',
  yearly: 'Yearly',
  custom: 'Custom',
};

// ============================================
// Seat Planner Types
// ============================================

// Layout types for seat plans
export type LayoutType = 'banquet' | 'theater' | 'classroom' | 'conference' | 'custom';

// Table types
export type TableType = 'round' | 'rectangular' | 'square' | 'custom';

// RSVP status
export type RsvpStatus = 'pending' | 'confirmed' | 'declined' | 'tentative';

// Layout type labels
export const LAYOUT_TYPE_LABELS: Record<LayoutType, string> = {
  banquet: 'Banquet',
  theater: 'Theater',
  classroom: 'Classroom',
  conference: 'Conference',
  custom: 'Custom',
};

// Table type labels
export const TABLE_TYPE_LABELS: Record<TableType, string> = {
  round: 'Round',
  rectangular: 'Rectangular',
  square: 'Square',
  custom: 'Custom',
};

// RSVP status info
export const RSVP_STATUS_INFO: Record<RsvpStatus, { label: string; color: string; bgColor: string }> = {
  pending: { label: 'Pending', color: '#f59e0b', bgColor: 'bg-yellow-500/20' },
  confirmed: { label: 'Confirmed', color: '#22c55e', bgColor: 'bg-green-500/20' },
  declined: { label: 'Declined', color: '#ef4444', bgColor: 'bg-red-500/20' },
  tentative: { label: 'Tentative', color: '#6b7280', bgColor: 'bg-gray-500/20' },
};

// Seat Plan interface
export interface SeatPlan {
  record_id: string;
  partition_id: string;
  event_plan_id: string;
  name: string;
  description: string | null;
  layout_type: LayoutType;
  canvas_state: Record<string, unknown> | null;
  floor_plan_image_id: string | null;
  created_at: string;
  updated_at: string;
  // Computed properties
  total_capacity: number;
  assigned_count: number;
  table_count: number;
  // Relations
  tables?: SeatTable[];
}

// Seat Table interface
export interface SeatTable {
  record_id: string;
  partition_id: string;
  seat_plan_id: string;
  name: string;
  table_number: number | null;
  table_type: TableType;
  capacity: number;
  x: number;
  y: number;
  rotation: number;
  width: number;
  height: number;
  color: string;
  custom_seat_positions: Record<string, { x: number; y: number }> | null;
  notes: string | null;
  created_at: string;
  updated_at: string;
  // Computed properties
  assigned_count: number;
  available_seats: number;
  // Relations
  assignments?: SeatAssignment[];
}

// Seat Assignment interface
export interface SeatAssignment {
  record_id: string;
  partition_id: string;
  seat_table_id: string;
  person_id: string | null;
  guest_name: string | null;
  guest_email: string | null;
  seat_number: number;
  seat_x: number | null;
  seat_y: number | null;
  custom_position: boolean;
  dietary_requirements: string | null;
  accessibility_needs: string | null;
  notes: string | null;
  rsvp_status: RsvpStatus;
  checked_in: boolean;
  checked_in_at: string | null;
  created_at: string;
  updated_at: string;
  // Computed properties
  display_name: string;
  // Relations
  person?: { record_id: string; first_name: string; last_name: string; display_name?: string } | null;
}

// Seat position for visualization
export interface SeatPosition {
  seat_number: number;
  x: number;
  y: number;
  is_custom: boolean;
  assignment: SeatAssignment | null;
}

// Input type for updating seat position
export interface SeatPositionUpdateInput {
  seat_x: number;
  seat_y: number;
}

// Input types
export interface SeatPlanCreateInput {
  name: string;
  description?: string;
  layout_type?: LayoutType;
  canvas_state?: Record<string, unknown>;
  floor_plan_image_id?: string;
}

export interface SeatTableCreateInput {
  name: string;
  table_number?: number;
  table_type?: TableType;
  capacity?: number;
  x?: number;
  y?: number;
  rotation?: number;
  width?: number;
  height?: number;
  color?: string;
  notes?: string;
}

export interface SeatAssignmentCreateInput {
  seat_table_id: string;
  person_id?: string;
  guest_name?: string;
  guest_email?: string;
  seat_number: number;
  dietary_requirements?: string;
  accessibility_needs?: string;
  notes?: string;
  rsvp_status?: RsvpStatus;
}

// Seat plan statistics
export interface SeatPlanStats {
  total_tables: number;
  total_capacity: number;
  total_assigned: number;
  total_available: number;
  total_checked_in: number;
  occupancy_rate: number;
  check_in_rate: number;
  rsvp_counts: Record<RsvpStatus, number>;
  tables: {
    record_id: string;
    name: string;
    capacity: number;
    assigned: number;
    available: number;
    checked_in: number;
  }[];
}
