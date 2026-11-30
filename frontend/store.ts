import { create } from 'zustand';
import type {
  EventPlan,
  EventPlanCreateInput,
  EventPlanNode,
  NodeCreateInput,
  EventPlanConnection,
  ConnectionCreateInput,
  EventPlanDrawing,
  DrawingCreateInput,
  EventPlanStats,
  EventPlanStatus,
  ViewType,
  CalendarEvent,
  CalendarMonthData,
  CalendarViewType,
  RecurringPattern,
  RecurringPatternCreateInput,
  SeatPlan,
  SeatPlanCreateInput,
  SeatTable,
  SeatTableCreateInput,
  SeatAssignment,
  SeatAssignmentCreateInput,
  SeatPlanStats,
} from './types';
import * as eventPlanningApi from './api';
import { toast } from '@/store/toastStore';
import { getErrorMessage } from '@/utils/errorUtils';

/**
 * Nothing in the module renders `error`, so an action that swallowed its failure (set `error`,
 * returned null / nothing) left the user with no word, and its callers had nothing to check: the
 * Calendar's Add Event dialog closed as if the event had been created, a table or guest silently
 * was not added, a dragged table snapped back. Such an action now shows the failure here, once
 * (its callers check the returned record / boolean and do not toast), and returns it for `error`.
 * The actions that rethrow (createEventPlan, updateEventPlan, deleteEventPlan, bulkAddNodes,
 * autoArrangeTables, updateTableSeatPosition, resetTableSeatPositions, checkInGuest, undoCheckIn)
 * leave the message to their callers, which catch them.
 */
function showFailure(title: string, err: unknown, fallback: string): string {
  const message = getErrorMessage(err, fallback);
  toast.error(title, message);
  return message;
}

interface EventPlanningState {
  // List state
  eventPlans: EventPlan[];
  loading: boolean;
  error: string | null;
  pagination: {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
  };

  // Filters
  statusFilter: EventPlanStatus | 'all';
  searchQuery: string;

  // Current event plan
  currentEventPlan: EventPlan | null;
  currentEventPlanLoading: boolean;

  // Canvas state
  nodes: EventPlanNode[];
  connections: EventPlanConnection[];
  drawings: EventPlanDrawing[];
  canvasLoading: boolean;

  // Selection state
  selectedNodeIds: string[];
  selectedConnectionId: string | null;

  // View state
  currentView: ViewType;

  // Stats
  stats: EventPlanStats | null;
  statsLoading: boolean;

  // Calendar state
  calendarViewType: CalendarViewType;
  calendarEvents: CalendarEvent[];
  calendarMonthData: CalendarMonthData | null;
  calendarLoading: boolean;
  calendarDate: Date;

  // Recurring patterns
  recurringPatterns: RecurringPattern[];
  patternsLoading: boolean;

  // Seat planner state
  seatPlans: SeatPlan[];
  currentSeatPlan: SeatPlan | null;
  seatPlanLoading: boolean;
  seatPlanStats: SeatPlanStats | null;
  selectedTableId: string | null;

  // Actions (the mutations that swallow their failure show it and return the record / null or
  // true / false: see showFailure)
  fetchEventPlans: (params?: { page?: number; status?: string; search?: string }) => Promise<void>;
  fetchEventPlan: (id: string) => Promise<EventPlan | null>;
  createEventPlan: (data: EventPlanCreateInput) => Promise<EventPlan>;
  updateEventPlan: (id: string, data: Partial<EventPlanCreateInput>) => Promise<EventPlan>;
  deleteEventPlan: (id: string) => Promise<void>;
  fetchStats: () => Promise<void>;

  // Canvas actions
  fetchGraphData: (eventPlanId: string) => Promise<void>;
  addNode: (eventPlanId: string, data: NodeCreateInput) => Promise<EventPlanNode | null>;
  updateNode: (eventPlanId: string, nodeId: string, data: Partial<NodeCreateInput>) => Promise<boolean>;
  deleteNode: (eventPlanId: string, nodeId: string) => Promise<boolean>;
  bulkAddNodes: (eventPlanId: string, nodes: { entity_type: string; entity_id: string }[]) => Promise<void>;
  updateNodePositions: (eventPlanId: string, positions: { node_id: string; x: number; y: number }[]) => Promise<boolean>;

  // Connection actions
  addConnection: (eventPlanId: string, data: ConnectionCreateInput) => Promise<EventPlanConnection | null>;
  updateConnection: (eventPlanId: string, connectionId: string, data: Partial<ConnectionCreateInput>) => Promise<boolean>;
  deleteConnection: (eventPlanId: string, connectionId: string) => Promise<boolean>;

  // Drawing actions
  addDrawing: (eventPlanId: string, data: DrawingCreateInput) => Promise<EventPlanDrawing | null>;
  deleteDrawing: (eventPlanId: string, drawingId: string) => Promise<boolean>;

  // Calendar actions
  fetchCalendarMonth: (eventPlanId: string, year: number, month: number) => Promise<void>;
  fetchCalendarEvents: (eventPlanId: string, startDate: string, endDate: string) => Promise<void>;
  setCalendarViewType: (viewType: CalendarViewType) => void;
  setCalendarDate: (date: Date) => void;
  navigateCalendar: (direction: 'prev' | 'next') => void;

  // Recurring pattern actions
  fetchRecurringPatterns: (eventPlanId: string) => Promise<void>;
  createRecurringPattern: (eventPlanId: string, data: RecurringPatternCreateInput) => Promise<RecurringPattern | null>;
  updateRecurringPattern: (eventPlanId: string, patternId: string, data: Partial<RecurringPatternCreateInput>) => Promise<boolean>;
  deleteRecurringPattern: (eventPlanId: string, patternId: string) => Promise<boolean>;

  // Seat plan actions
  fetchSeatPlans: (eventPlanId: string) => Promise<void>;
  fetchSeatPlan: (eventPlanId: string, planId: string) => Promise<SeatPlan | null>;
  createSeatPlan: (eventPlanId: string, data: SeatPlanCreateInput) => Promise<SeatPlan | null>;
  updateSeatPlan: (eventPlanId: string, planId: string, data: Partial<SeatPlanCreateInput>) => Promise<boolean>;
  deleteSeatPlan: (eventPlanId: string, planId: string) => Promise<boolean>;
  fetchSeatPlanStats: (eventPlanId: string, planId: string) => Promise<void>;
  autoArrangeTables: (eventPlanId: string, planId: string) => Promise<void>;

  // Table actions
  addTable: (eventPlanId: string, planId: string, data: SeatTableCreateInput) => Promise<SeatTable | null>;
  updateTable: (eventPlanId: string, planId: string, tableId: string, data: Partial<SeatTableCreateInput>) => Promise<boolean>;
  deleteTable: (eventPlanId: string, planId: string, tableId: string) => Promise<boolean>;
  updateTablePositions: (eventPlanId: string, planId: string, positions: { table_id: string; x: number; y: number; rotation?: number }[]) => Promise<boolean>;
  updateTableSeatPosition: (eventPlanId: string, planId: string, tableId: string, seatNumber: number, x: number, y: number) => Promise<void>;
  resetTableSeatPositions: (eventPlanId: string, planId: string, tableId: string) => Promise<void>;

  // Assignment actions
  addAssignment: (eventPlanId: string, planId: string, data: SeatAssignmentCreateInput) => Promise<SeatAssignment | null>;
  updateAssignment: (eventPlanId: string, planId: string, assignmentId: string, data: Partial<SeatAssignmentCreateInput>) => Promise<boolean>;
  deleteAssignment: (eventPlanId: string, planId: string, assignmentId: string) => Promise<boolean>;
  checkInGuest: (eventPlanId: string, planId: string, assignmentId: string) => Promise<void>;
  undoCheckIn: (eventPlanId: string, planId: string, assignmentId: string) => Promise<void>;

  // Seat planner UI actions
  selectTable: (tableId: string | null) => void;
  clearSeatPlan: () => void;

  // UI actions
  setStatusFilter: (status: EventPlanStatus | 'all') => void;
  setSearchQuery: (query: string) => void;
  setCurrentView: (view: ViewType) => void;
  selectNode: (nodeId: string) => void;
  selectNodes: (nodeIds: string[]) => void;
  clearSelection: () => void;
  clearCurrentEventPlan: () => void;
  clearError: () => void;
}

export const useEventPlanningStore = create<EventPlanningState>((set, get) => ({
  // Initial state
  eventPlans: [],
  loading: false,
  error: null,
  pagination: {
    currentPage: 1,
    lastPage: 1,
    perPage: 20,
    total: 0,
  },
  statusFilter: 'all',
  searchQuery: '',
  currentEventPlan: null,
  currentEventPlanLoading: false,
  nodes: [],
  connections: [],
  drawings: [],
  canvasLoading: false,
  selectedNodeIds: [],
  selectedConnectionId: null,
  currentView: 'canvas',
  stats: null,
  statsLoading: false,
  calendarViewType: 'month',
  calendarEvents: [],
  calendarMonthData: null,
  calendarLoading: false,
  calendarDate: new Date(),
  recurringPatterns: [],
  patternsLoading: false,
  seatPlans: [],
  currentSeatPlan: null,
  seatPlanLoading: false,
  seatPlanStats: null,
  selectedTableId: null,

  // Fetch event plans list
  fetchEventPlans: async (params) => {
    set({ loading: true, error: null });
    try {
      const { statusFilter, searchQuery, pagination } = get();
      const response = await eventPlanningApi.listEventPlans({
        page: params?.page ?? pagination.currentPage,
        per_page: pagination.perPage,
        status: params?.status ?? (statusFilter !== 'all' ? statusFilter : undefined),
        search: params?.search ?? (searchQuery || undefined),
      });
      set({
        eventPlans: response.data,
        pagination: {
          currentPage: response.current_page,
          lastPage: response.last_page,
          perPage: response.per_page,
          total: response.total,
        },
        loading: false,
      });
    } catch (err) {
      // the list would read "No event plans found"
      set({ error: showFailure('Load event plans failed', err, 'Failed to fetch event plans'), loading: false });
    }
  },

  // Fetch single event plan
  fetchEventPlan: async (id) => {
    set({ currentEventPlanLoading: true, error: null });
    try {
      const eventPlan = await eventPlanningApi.getEventPlan(id);
      set({
        currentEventPlan: eventPlan,
        currentEventPlanLoading: false,
        nodes: eventPlan.nodes || [],
        connections: eventPlan.connections || [],
        drawings: eventPlan.drawings || [],
        currentView: eventPlan.default_view || 'canvas',
      });
      return eventPlan;
    } catch (err) {
      set({ error: showFailure('Load event plan failed', err, 'Failed to fetch event plan'), currentEventPlanLoading: false });
      return null;
    }
  },

  // Create event plan
  createEventPlan: async (data) => {
    try {
      const eventPlan = await eventPlanningApi.createEventPlan(data);
      const { eventPlans } = get();
      set({ eventPlans: [eventPlan, ...eventPlans] });
      return eventPlan;
    } catch (err) {
      set({ error: getErrorMessage(err, 'Failed to create event plan') });
      throw err;
    }
  },

  // Update event plan
  updateEventPlan: async (id, data) => {
    const { eventPlans, currentEventPlan } = get();

    // Store originals for rollback
    const originalEventPlan = eventPlans.find((ep) => ep.record_id === id);
    const originalCurrentEventPlan = currentEventPlan;

    // Optimistic update
    if (originalEventPlan) {
      const optimistic = { ...originalEventPlan, ...data } as EventPlan;
      set({
        eventPlans: eventPlans.map((ep) => (ep.record_id === id ? optimistic : ep)),
        currentEventPlan: currentEventPlan?.record_id === id ? optimistic : currentEventPlan,
      });
    }

    try {
      const eventPlan = await eventPlanningApi.updateEventPlan(id, data);
      set({
        eventPlans: get().eventPlans.map((ep) => (ep.record_id === id ? eventPlan : ep)),
        currentEventPlan: get().currentEventPlan?.record_id === id ? eventPlan : get().currentEventPlan,
      });
      return eventPlan;
    } catch (err) {
      // Rollback on error
      set({
        eventPlans: eventPlans.map((ep) => (ep.record_id === id && originalEventPlan ? originalEventPlan : ep)),
        currentEventPlan: originalCurrentEventPlan,
        error: getErrorMessage(err, 'Failed to update event plan'),
      });
      throw err;
    }
  },

  // Delete event plan
  deleteEventPlan: async (id) => {
    const { eventPlans, currentEventPlan } = get();

    // Store originals for rollback
    const originalEventPlans = eventPlans;
    const originalCurrentEventPlan = currentEventPlan;

    // Optimistic update
    set({
      eventPlans: eventPlans.filter((ep) => ep.record_id !== id),
      currentEventPlan: currentEventPlan?.record_id === id ? null : currentEventPlan,
    });

    try {
      await eventPlanningApi.deleteEventPlan(id);
    } catch (err) {
      // Rollback on error
      set({
        eventPlans: originalEventPlans,
        currentEventPlan: originalCurrentEventPlan,
        error: getErrorMessage(err, 'Failed to delete event plan'),
      });
      throw err;
    }
  },

  // Fetch stats
  fetchStats: async () => {
    set({ statsLoading: true, error: null });
    try {
      const stats = await eventPlanningApi.getEventPlanStats();
      set({ stats, statsLoading: false });
    } catch (err) {
      // quiet: the summary cards above the list (also refreshed after every save / delete); the
      // list's own load reports its failure
      set({ error: getErrorMessage(err, 'Failed to fetch stats'), statsLoading: false });
    }
  },

  // Fetch graph data
  fetchGraphData: async (eventPlanId) => {
    set({ canvasLoading: true, error: null });
    try {
      const data = await eventPlanningApi.getGraphData(eventPlanId);
      set({
        nodes: data.nodes,
        connections: data.connections,
        drawings: data.drawings,
        canvasLoading: false,
      });
    } catch (err) {
      set({ error: showFailure('Load canvas failed', err, 'Failed to fetch graph data'), canvasLoading: false });
    }
  },

  // Node actions
  addNode: async (eventPlanId, data) => {
    try {
      const node = await eventPlanningApi.createNode(eventPlanId, data);
      set({ nodes: [...get().nodes, node] });
      return node;
    } catch (err) {
      set({ error: showFailure('Add node failed', err, 'Failed to add node') });
      return null;
    }
  },

  updateNode: async (eventPlanId, nodeId, data) => {
    const { nodes } = get();

    // Store original node for rollback
    const originalNode = nodes.find((n) => n.record_id === nodeId);

    // Optimistic update
    set({
      nodes: nodes.map((n) => (n.record_id === nodeId ? { ...n, ...data } : n)),
    });

    try {
      const node = await eventPlanningApi.updateNode(eventPlanId, nodeId, data);
      set({ nodes: get().nodes.map((n) => (n.record_id === nodeId ? node : n)) });
      return true;
    } catch (err) {
      // Rollback on error
      set({
        nodes: get().nodes.map((n) => (n.record_id === nodeId && originalNode ? originalNode : n)),
        error: showFailure('Update node failed', err, 'Failed to update node. Changes reverted.'),
      });
      return false;
    }
  },

  deleteNode: async (eventPlanId, nodeId) => {
    const { nodes, connections, selectedNodeIds } = get();

    // Store originals for rollback
    const originalNode = nodes.find((n) => n.record_id === nodeId);
    const originalConnections = connections.filter(
      (c) => c.from_node_id === nodeId || c.to_node_id === nodeId
    );
    const originalSelectedNodeIds = selectedNodeIds;

    // Optimistic update
    set({
      nodes: nodes.filter((n) => n.record_id !== nodeId),
      connections: connections.filter(
        (c) => c.from_node_id !== nodeId && c.to_node_id !== nodeId
      ),
      selectedNodeIds: selectedNodeIds.filter((id) => id !== nodeId),
    });

    try {
      await eventPlanningApi.deleteNode(eventPlanId, nodeId);
      return true;
    } catch (err) {
      // Rollback on error
      const error = showFailure('Delete node failed', err, 'Failed to delete node. Changes reverted.');
      if (originalNode) {
        set({
          nodes: [...get().nodes, originalNode],
          connections: [...get().connections, ...originalConnections],
          selectedNodeIds: originalSelectedNodeIds,
          error,
        });
      } else {
        set({ error });
      }
      return false;
    }
  },

  bulkAddNodes: async (eventPlanId, nodesToAdd) => {
    try {
      const result = await eventPlanningApi.bulkAddNodes(eventPlanId, nodesToAdd);
      set({ nodes: [...get().nodes, ...result.nodes] });
    } catch (err) {
      set({ error: getErrorMessage(err, 'Failed to add nodes') });
      throw err;
    }
  },

  updateNodePositions: async (eventPlanId, positions) => {
    const { nodes } = get();

    // Store original positions for rollback
    const originalNodes = nodes;
    const positionMap = new Map(positions.map((p) => [p.node_id, p]));

    // Optimistic update
    set({
      nodes: nodes.map((n) => {
        const pos = positionMap.get(n.record_id);
        return pos ? { ...n, x: pos.x, y: pos.y } : n;
      }),
    });

    try {
      await eventPlanningApi.batchUpdatePositions(eventPlanId, positions);
      return true;
    } catch (err) {
      // Rollback on error
      set({
        nodes: originalNodes,
        error: showFailure('Move nodes failed', err, 'Failed to update node positions. Changes reverted.'),
      });
      return false;
    }
  },

  // Connection actions
  addConnection: async (eventPlanId, data) => {
    try {
      const connection = await eventPlanningApi.createConnection(eventPlanId, data);
      set({ connections: [...get().connections, connection] });
      return connection;
    } catch (err) {
      set({ error: showFailure('Add connection failed', err, 'Failed to add connection') });
      return null;
    }
  },

  updateConnection: async (eventPlanId, connectionId, data) => {
    const { connections } = get();

    // Store original connection for rollback
    const originalConnection = connections.find((c) => c.record_id === connectionId);

    // Optimistic update
    set({
      connections: connections.map((c) => (c.record_id === connectionId ? { ...c, ...data } : c)),
    });

    try {
      const connection = await eventPlanningApi.updateConnection(eventPlanId, connectionId, data);
      set({ connections: get().connections.map((c) => (c.record_id === connectionId ? connection : c)) });
      return true;
    } catch (err) {
      // Rollback on error
      set({
        connections: get().connections.map((c) => (c.record_id === connectionId && originalConnection ? originalConnection : c)),
        error: showFailure('Update connection failed', err, 'Failed to update connection. Changes reverted.'),
      });
      return false;
    }
  },

  deleteConnection: async (eventPlanId, connectionId) => {
    const { connections, selectedConnectionId } = get();

    // Store original for rollback
    const originalConnection = connections.find((c) => c.record_id === connectionId);
    const wasSelected = selectedConnectionId === connectionId;

    // Optimistic update
    set({
      connections: connections.filter((c) => c.record_id !== connectionId),
      selectedConnectionId: selectedConnectionId === connectionId ? null : selectedConnectionId,
    });

    try {
      await eventPlanningApi.deleteConnection(eventPlanId, connectionId);
      return true;
    } catch (err) {
      // Rollback on error
      const error = showFailure('Delete connection failed', err, 'Failed to delete connection. Changes reverted.');
      if (originalConnection) {
        set({
          connections: [...get().connections, originalConnection],
          selectedConnectionId: wasSelected ? connectionId : get().selectedConnectionId,
          error,
        });
      } else {
        set({ error });
      }
      return false;
    }
  },

  // Drawing actions
  addDrawing: async (eventPlanId, data) => {
    try {
      const drawing = await eventPlanningApi.createDrawing(eventPlanId, data);
      set({ drawings: [...get().drawings, drawing] });
      return drawing;
    } catch (err) {
      set({ error: showFailure('Add drawing failed', err, 'Failed to add drawing') });
      return null;
    }
  },

  deleteDrawing: async (eventPlanId, drawingId) => {
    const { drawings } = get();

    // Store original for rollback
    const originalDrawing = drawings.find((d) => d.record_id === drawingId);

    // Optimistic update
    set({ drawings: drawings.filter((d) => d.record_id !== drawingId) });

    try {
      await eventPlanningApi.deleteDrawing(eventPlanId, drawingId);
      return true;
    } catch (err) {
      // Rollback on error
      const error = showFailure('Delete drawing failed', err, 'Failed to delete drawing. Changes reverted.');
      if (originalDrawing) {
        set({
          drawings: [...get().drawings, originalDrawing],
          error,
        });
      } else {
        set({ error });
      }
      return false;
    }
  },

  // Calendar actions
  fetchCalendarMonth: async (eventPlanId, year, month) => {
    set({ calendarLoading: true, error: null });
    try {
      const data = await eventPlanningApi.getCalendarMonth(eventPlanId, year, month);
      set({ calendarMonthData: data, calendarLoading: false });
    } catch (err) {
      set({ error: showFailure('Load calendar failed', err, 'Failed to fetch calendar month'), calendarLoading: false });
    }
  },

  fetchCalendarEvents: async (eventPlanId, startDate, endDate) => {
    set({ calendarLoading: true, error: null });
    try {
      const { events } = await eventPlanningApi.getCalendarEvents(eventPlanId, startDate, endDate);
      set({ calendarEvents: events, calendarLoading: false });
    } catch (err) {
      set({ error: showFailure('Load calendar failed', err, 'Failed to fetch calendar events'), calendarLoading: false });
    }
  },

  setCalendarViewType: (viewType) => {
    set({ calendarViewType: viewType });
  },

  setCalendarDate: (date) => {
    set({ calendarDate: date });
  },

  navigateCalendar: (direction) => {
    const { calendarDate, calendarViewType } = get();
    const newDate = new Date(calendarDate);

    if (calendarViewType === 'day') {
      newDate.setDate(newDate.getDate() + (direction === 'next' ? 1 : -1));
    } else if (calendarViewType === 'week') {
      newDate.setDate(newDate.getDate() + (direction === 'next' ? 7 : -7));
    } else {
      newDate.setMonth(newDate.getMonth() + (direction === 'next' ? 1 : -1));
    }

    set({ calendarDate: newDate });
  },

  // Recurring pattern actions
  fetchRecurringPatterns: async (eventPlanId) => {
    set({ patternsLoading: true, error: null });
    try {
      const patterns = await eventPlanningApi.listRecurringPatterns(eventPlanId);
      set({ recurringPatterns: patterns, patternsLoading: false });
    } catch (err) {
      // the calendar cannot edit its events without them
      set({ error: showFailure('Load recurring events failed', err, 'Failed to fetch recurring patterns'), patternsLoading: false });
    }
  },

  createRecurringPattern: async (eventPlanId, data) => {
    try {
      const pattern = await eventPlanningApi.createRecurringPattern(eventPlanId, data);
      set({ recurringPatterns: [...get().recurringPatterns, pattern] });
      return pattern;
    } catch (err) {
      set({ error: showFailure('Create event failed', err, 'Failed to create recurring pattern') });
      return null;
    }
  },

  updateRecurringPattern: async (eventPlanId, patternId, data) => {
    const { recurringPatterns } = get();

    // Store original for rollback
    const originalPattern = recurringPatterns.find((p) => p.record_id === patternId);

    // Optimistic update
    set({
      recurringPatterns: recurringPatterns.map((p) => (p.record_id === patternId ? { ...p, ...data } : p)),
    });

    try {
      const pattern = await eventPlanningApi.updateRecurringPattern(eventPlanId, patternId, data);
      set({ recurringPatterns: get().recurringPatterns.map((p) => (p.record_id === patternId ? pattern : p)) });
      return true;
    } catch (err) {
      // Rollback on error
      set({
        recurringPatterns: get().recurringPatterns.map((p) => (p.record_id === patternId && originalPattern ? originalPattern : p)),
        error: showFailure('Update event failed', err, 'Failed to update recurring pattern. Changes reverted.'),
      });
      return false;
    }
  },

  deleteRecurringPattern: async (eventPlanId, patternId) => {
    const { recurringPatterns } = get();

    // Store original for rollback
    const originalPattern = recurringPatterns.find((p) => p.record_id === patternId);

    // Optimistic update
    set({ recurringPatterns: recurringPatterns.filter((p) => p.record_id !== patternId) });

    try {
      await eventPlanningApi.deleteRecurringPattern(eventPlanId, patternId);
      return true;
    } catch (err) {
      // Rollback on error
      const error = showFailure('Delete event failed', err, 'Failed to delete recurring pattern. Changes reverted.');
      if (originalPattern) {
        set({
          recurringPatterns: [...get().recurringPatterns, originalPattern],
          error,
        });
      } else {
        set({ error });
      }
      return false;
    }
  },

  // Seat plan actions
  fetchSeatPlans: async (eventPlanId) => {
    set({ seatPlanLoading: true, error: null });
    try {
      const seatPlans = await eventPlanningApi.listSeatPlans(eventPlanId);
      set({ seatPlans, seatPlanLoading: false });
    } catch (err) {
      // the planner would read "No seat plans yet"
      set({ error: showFailure('Load seat plans failed', err, 'Failed to fetch seat plans'), seatPlanLoading: false });
    }
  },

  fetchSeatPlan: async (eventPlanId, planId) => {
    set({ seatPlanLoading: true, error: null });
    try {
      const seatPlan = await eventPlanningApi.getSeatPlan(eventPlanId, planId);
      set({ currentSeatPlan: seatPlan, seatPlanLoading: false });
      return seatPlan;
    } catch (err) {
      set({ error: showFailure('Load seat plan failed', err, 'Failed to fetch seat plan'), seatPlanLoading: false });
      return null;
    }
  },

  createSeatPlan: async (eventPlanId, data) => {
    try {
      const seatPlan = await eventPlanningApi.createSeatPlan(eventPlanId, data);
      set({ seatPlans: [...get().seatPlans, seatPlan] });
      return seatPlan;
    } catch (err) {
      set({ error: showFailure('Create seat plan failed', err, 'Failed to create seat plan') });
      return null;
    }
  },

  updateSeatPlan: async (eventPlanId, planId, data) => {
    const { seatPlans, currentSeatPlan } = get();

    // Store originals for rollback
    const originalSeatPlan = seatPlans.find((sp) => sp.record_id === planId);
    const originalCurrentSeatPlan = currentSeatPlan;

    // Optimistic update
    if (originalSeatPlan) {
      const optimistic = { ...originalSeatPlan, ...data } as SeatPlan;
      set({
        seatPlans: seatPlans.map((sp) => (sp.record_id === planId ? optimistic : sp)),
        currentSeatPlan: currentSeatPlan?.record_id === planId ? optimistic : currentSeatPlan,
      });
    }

    try {
      const seatPlan = await eventPlanningApi.updateSeatPlan(eventPlanId, planId, data);
      set({
        seatPlans: get().seatPlans.map((sp) => (sp.record_id === planId ? seatPlan : sp)),
        currentSeatPlan: get().currentSeatPlan?.record_id === planId ? seatPlan : get().currentSeatPlan,
      });
      return true;
    } catch (err) {
      // Rollback on error
      set({
        seatPlans: seatPlans.map((sp) => (sp.record_id === planId && originalSeatPlan ? originalSeatPlan : sp)),
        currentSeatPlan: originalCurrentSeatPlan,
        error: showFailure('Update seat plan failed', err, 'Failed to update seat plan. Changes reverted.'),
      });
      return false;
    }
  },

  deleteSeatPlan: async (eventPlanId, planId) => {
    const { seatPlans, currentSeatPlan } = get();

    // Store originals for rollback
    const originalSeatPlans = seatPlans;
    const originalCurrentSeatPlan = currentSeatPlan;

    // Optimistic update
    set({
      seatPlans: seatPlans.filter((sp) => sp.record_id !== planId),
      currentSeatPlan: currentSeatPlan?.record_id === planId ? null : currentSeatPlan,
    });

    try {
      await eventPlanningApi.deleteSeatPlan(eventPlanId, planId);
      return true;
    } catch (err) {
      // Rollback on error
      set({
        seatPlans: originalSeatPlans,
        currentSeatPlan: originalCurrentSeatPlan,
        error: showFailure('Delete seat plan failed', err, 'Failed to delete seat plan. Changes reverted.'),
      });
      return false;
    }
  },

  fetchSeatPlanStats: async (eventPlanId, planId) => {
    try {
      const stats = await eventPlanningApi.getSeatPlanStats(eventPlanId, planId);
      set({ seatPlanStats: stats });
    } catch (err) {
      // quiet: the header's counts, fetched beside the plan itself (fetchSeatPlan reports that)
      set({ error: getErrorMessage(err, 'Failed to fetch seat plan stats') });
    }
  },

  autoArrangeTables: async (eventPlanId, planId) => {
    try {
      const seatPlan = await eventPlanningApi.autoArrangeTables(eventPlanId, planId);
      set({ currentSeatPlan: seatPlan });
    } catch (err) {
      set({ error: getErrorMessage(err, 'Failed to auto-arrange tables') });
      throw err;
    }
  },

  // Table actions
  addTable: async (eventPlanId, planId, data) => {
    try {
      const table = await eventPlanningApi.createTable(eventPlanId, planId, data);
      const { currentSeatPlan } = get();
      if (currentSeatPlan && currentSeatPlan.record_id === planId) {
        set({
          currentSeatPlan: {
            ...currentSeatPlan,
            tables: [...(currentSeatPlan.tables || []), table],
          },
        });
      }
      return table;
    } catch (err) {
      set({ error: showFailure('Add table failed', err, 'Failed to add table') });
      return null;
    }
  },

  updateTable: async (eventPlanId, planId, tableId, data) => {
    const { currentSeatPlan } = get();

    // Store original for rollback
    const originalTable = currentSeatPlan?.tables?.find((t) => t.record_id === tableId);

    // Optimistic update
    if (currentSeatPlan && currentSeatPlan.tables) {
      set({
        currentSeatPlan: {
          ...currentSeatPlan,
          tables: currentSeatPlan.tables.map((t) => (t.record_id === tableId ? { ...t, ...data } : t)),
        },
      });
    }

    try {
      const table = await eventPlanningApi.updateTable(eventPlanId, planId, tableId, data);
      const latestSeatPlan = get().currentSeatPlan;
      if (latestSeatPlan && latestSeatPlan.tables) {
        set({
          currentSeatPlan: {
            ...latestSeatPlan,
            tables: latestSeatPlan.tables.map((t) => (t.record_id === tableId ? table : t)),
          },
        });
      }
      return true;
    } catch (err) {
      // Rollback on error
      const errorMsg = showFailure('Update table failed', err, 'Failed to update table. Changes reverted.');
      const latestSeatPlan = get().currentSeatPlan;
      if (latestSeatPlan && latestSeatPlan.tables && originalTable) {
        set({
          currentSeatPlan: {
            ...latestSeatPlan,
            tables: latestSeatPlan.tables.map((t) => (t.record_id === tableId ? originalTable : t)),
          },
          error: errorMsg,
        });
      } else {
        set({ error: errorMsg });
      }
      return false;
    }
  },

  deleteTable: async (eventPlanId, planId, tableId) => {
    const { currentSeatPlan, selectedTableId } = get();

    // Store originals for rollback
    const originalTable = currentSeatPlan?.tables?.find((t) => t.record_id === tableId);
    const originalSelectedTableId = selectedTableId;

    // Optimistic update
    if (currentSeatPlan && currentSeatPlan.tables) {
      set({
        currentSeatPlan: {
          ...currentSeatPlan,
          tables: currentSeatPlan.tables.filter((t) => t.record_id !== tableId),
        },
        selectedTableId: selectedTableId === tableId ? null : selectedTableId,
      });
    }

    try {
      await eventPlanningApi.deleteTable(eventPlanId, planId, tableId);
      return true;
    } catch (err) {
      // Rollback on error
      const errorMsg = showFailure('Delete table failed', err, 'Failed to delete table. Changes reverted.');
      if (originalTable) {
        const latestSeatPlan = get().currentSeatPlan;
        if (latestSeatPlan) {
          set({
            currentSeatPlan: {
              ...latestSeatPlan,
              tables: [...(latestSeatPlan.tables || []), originalTable],
            },
            selectedTableId: originalSelectedTableId,
            error: errorMsg,
          });
        } else {
          set({ error: errorMsg });
        }
      } else {
        set({ error: errorMsg });
      }
      return false;
    }
  },

  updateTablePositions: async (eventPlanId, planId, positions) => {
    const { currentSeatPlan } = get();

    // Store original for rollback
    const originalSeatPlan = currentSeatPlan;

    // Optimistic update
    if (currentSeatPlan && currentSeatPlan.tables) {
      const positionMap = new Map(positions.map((p) => [p.table_id, p]));
      set({
        currentSeatPlan: {
          ...currentSeatPlan,
          tables: currentSeatPlan.tables.map((t) => {
            const pos = positionMap.get(t.record_id);
            return pos ? { ...t, x: pos.x, y: pos.y, rotation: pos.rotation ?? t.rotation } : t;
          }),
        },
      });
    }

    try {
      await eventPlanningApi.batchUpdateTablePositions(eventPlanId, planId, positions);
      return true;
    } catch (err) {
      // Rollback on error
      set({
        currentSeatPlan: originalSeatPlan,
        error: showFailure('Move table failed', err, 'Failed to update table positions. Changes reverted.'),
      });
      return false;
    }
  },

  updateTableSeatPosition: async (eventPlanId, planId, tableId, seatNumber, x, y) => {
    try {
      const table = await eventPlanningApi.updateTableSeatPosition(eventPlanId, planId, tableId, seatNumber, x, y);
      const { currentSeatPlan } = get();
      if (currentSeatPlan && currentSeatPlan.tables) {
        set({
          currentSeatPlan: {
            ...currentSeatPlan,
            tables: currentSeatPlan.tables.map((t) => (t.record_id === tableId ? table : t)),
          },
        });
      }
    } catch (err) {
      set({ error: getErrorMessage(err, 'Failed to update seat position') });
      throw err;
    }
  },

  resetTableSeatPositions: async (eventPlanId, planId, tableId) => {
    try {
      const table = await eventPlanningApi.resetTableSeatPositions(eventPlanId, planId, tableId);
      const { currentSeatPlan } = get();
      if (currentSeatPlan && currentSeatPlan.tables) {
        set({
          currentSeatPlan: {
            ...currentSeatPlan,
            tables: currentSeatPlan.tables.map((t) => (t.record_id === tableId ? table : t)),
          },
        });
      }
    } catch (err) {
      set({ error: getErrorMessage(err, 'Failed to reset seat positions') });
      throw err;
    }
  },

  // Assignment actions
  addAssignment: async (eventPlanId, planId, data) => {
    try {
      const assignment = await eventPlanningApi.createAssignment(eventPlanId, planId, data);
      const { currentSeatPlan } = get();
      if (currentSeatPlan && currentSeatPlan.tables) {
        set({
          currentSeatPlan: {
            ...currentSeatPlan,
            tables: currentSeatPlan.tables.map((t) =>
              t.record_id === data.seat_table_id
                ? { ...t, assignments: [...(t.assignments || []), assignment] }
                : t
            ),
          },
        });
      }
      return assignment;
    } catch (err) {
      set({ error: showFailure('Assign guest failed', err, 'Failed to add assignment') });
      return null;
    }
  },

  updateAssignment: async (eventPlanId, planId, assignmentId, data) => {
    const { currentSeatPlan } = get();

    // Store original for rollback
    const originalSeatPlan = currentSeatPlan;

    // Optimistic update
    if (currentSeatPlan && currentSeatPlan.tables) {
      set({
        currentSeatPlan: {
          ...currentSeatPlan,
          tables: currentSeatPlan.tables.map((t) => ({
            ...t,
            assignments: t.assignments?.map((a) =>
              a.record_id === assignmentId ? { ...a, ...data } : a
            ),
          })),
        },
      });
    }

    try {
      const assignment = await eventPlanningApi.updateAssignment(eventPlanId, planId, assignmentId, data);
      const latestSeatPlan = get().currentSeatPlan;
      if (latestSeatPlan && latestSeatPlan.tables) {
        set({
          currentSeatPlan: {
            ...latestSeatPlan,
            tables: latestSeatPlan.tables.map((t) => ({
              ...t,
              assignments: t.assignments?.map((a) =>
                a.record_id === assignmentId ? assignment : a
              ),
            })),
          },
        });
      }
      return true;
    } catch (err) {
      // Rollback on error
      set({
        currentSeatPlan: originalSeatPlan,
        error: showFailure('Update assignment failed', err, 'Failed to update assignment. Changes reverted.'),
      });
      return false;
    }
  },

  deleteAssignment: async (eventPlanId, planId, assignmentId) => {
    const { currentSeatPlan } = get();

    // Store original for rollback
    const originalSeatPlan = currentSeatPlan;

    // Optimistic update
    if (currentSeatPlan && currentSeatPlan.tables) {
      set({
        currentSeatPlan: {
          ...currentSeatPlan,
          tables: currentSeatPlan.tables.map((t) => ({
            ...t,
            assignments: t.assignments?.filter((a) => a.record_id !== assignmentId),
          })),
        },
      });
    }

    try {
      await eventPlanningApi.deleteAssignment(eventPlanId, planId, assignmentId);
      return true;
    } catch (err) {
      // Rollback on error
      set({
        currentSeatPlan: originalSeatPlan,
        error: showFailure('Remove guest failed', err, 'Failed to delete assignment. Changes reverted.'),
      });
      return false;
    }
  },

  checkInGuest: async (eventPlanId, planId, assignmentId) => {
    try {
      const assignment = await eventPlanningApi.checkInGuest(eventPlanId, planId, assignmentId);
      const { currentSeatPlan } = get();
      if (currentSeatPlan && currentSeatPlan.tables) {
        set({
          currentSeatPlan: {
            ...currentSeatPlan,
            tables: currentSeatPlan.tables.map((t) => ({
              ...t,
              assignments: t.assignments?.map((a) =>
                a.record_id === assignmentId ? assignment : a
              ),
            })),
          },
        });
      }
    } catch (err) {
      set({ error: getErrorMessage(err, 'Failed to check in guest') });
      throw err;
    }
  },

  undoCheckIn: async (eventPlanId, planId, assignmentId) => {
    try {
      const assignment = await eventPlanningApi.undoCheckIn(eventPlanId, planId, assignmentId);
      const { currentSeatPlan } = get();
      if (currentSeatPlan && currentSeatPlan.tables) {
        set({
          currentSeatPlan: {
            ...currentSeatPlan,
            tables: currentSeatPlan.tables.map((t) => ({
              ...t,
              assignments: t.assignments?.map((a) =>
                a.record_id === assignmentId ? assignment : a
              ),
            })),
          },
        });
      }
    } catch (err) {
      set({ error: getErrorMessage(err, 'Failed to undo check-in') });
      throw err;
    }
  },

  // Seat planner UI actions
  selectTable: (tableId) => {
    set({ selectedTableId: tableId });
  },

  clearSeatPlan: () => {
    set({
      currentSeatPlan: null,
      seatPlanStats: null,
      selectedTableId: null,
    });
  },

  // UI actions
  setStatusFilter: (status) => {
    set({ statusFilter: status });
  },

  setSearchQuery: (query) => {
    set({ searchQuery: query });
  },

  setCurrentView: (view) => {
    set({ currentView: view });
  },

  selectNode: (nodeId) => {
    set({ selectedNodeIds: [nodeId], selectedConnectionId: null });
  },

  selectNodes: (nodeIds) => {
    set({ selectedNodeIds: nodeIds, selectedConnectionId: null });
  },

  clearSelection: () => {
    set({ selectedNodeIds: [], selectedConnectionId: null });
  },

  clearCurrentEventPlan: () => {
    set({
      currentEventPlan: null,
      nodes: [],
      connections: [],
      drawings: [],
      selectedNodeIds: [],
      selectedConnectionId: null,
    });
  },

  clearError: () => {
    set({ error: null });
  },
}));
