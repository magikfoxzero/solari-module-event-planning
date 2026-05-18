import { describe, it, expect, beforeEach, vi } from 'vitest';
import { useEventPlanningStore } from '../store';
import type { EventPlan, EventPlanNode, EventPlanConnection, EventPlanStats, SeatPlan, SeatPlanStats } from '../types';

// Mock the event planning API
vi.mock('@/modules/event-planning/api', () => ({
  listEventPlans: vi.fn(),
  getEventPlan: vi.fn(),
  createEventPlan: vi.fn(),
  updateEventPlan: vi.fn(),
  deleteEventPlan: vi.fn(),
  getEventPlanStats: vi.fn(),
  getGraphData: vi.fn(),
  createNode: vi.fn(),
  updateNode: vi.fn(),
  deleteNode: vi.fn(),
  bulkAddNodes: vi.fn(),
  batchUpdatePositions: vi.fn(),
  createConnection: vi.fn(),
  updateConnection: vi.fn(),
  deleteConnection: vi.fn(),
  createDrawing: vi.fn(),
  deleteDrawing: vi.fn(),
  listSeatPlans: vi.fn(),
  getSeatPlan: vi.fn(),
  createSeatPlan: vi.fn(),
  listRecurringPatterns: vi.fn(),
  getCalendarMonth: vi.fn(),
  getCalendarEvents: vi.fn(),
}));

import * as eventPlanningApi from '@/modules/event-planning/api';

describe('eventPlanningStore', () => {
  beforeEach(() => {
    // Reset store state before each test
    useEventPlanningStore.setState({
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
    });
    vi.clearAllMocks();
  });

  describe('initial state', () => {
    it('should have correct initial state', () => {
      const state = useEventPlanningStore.getState();

      expect(state.eventPlans).toEqual([]);
      expect(state.loading).toBe(false);
      expect(state.error).toBeNull();
      expect(state.currentEventPlan).toBeNull();
      expect(state.nodes).toEqual([]);
      expect(state.connections).toEqual([]);
      expect(state.drawings).toEqual([]);
      expect(state.selectedNodeIds).toEqual([]);
      expect(state.currentView).toBe('canvas');
    });
  });

  describe('fetchEventPlans', () => {
    it('should fetch event plans successfully', async () => {
      const mockEventPlans: EventPlan[] = [
        {
          record_id: 'ep-1',
          partition_id: 'partition-1',
          title: 'Test Event',
          status: 'planning',
          event_type: 'wedding',
          created_at: '2024-01-01T00:00:00Z',
          updated_at: '2024-01-01T00:00:00Z',
        },
      ];

      vi.mocked(eventPlanningApi.listEventPlans).mockResolvedValue({
        data: mockEventPlans,
        total: 1,
        per_page: 20,
        current_page: 1,
        last_page: 1,
      });

      const { fetchEventPlans } = useEventPlanningStore.getState();
      await fetchEventPlans();

      const state = useEventPlanningStore.getState();
      expect(state.eventPlans).toEqual(mockEventPlans);
      expect(state.loading).toBe(false);
      expect(state.error).toBeNull();
    });

    it('should handle fetch error', async () => {
      vi.mocked(eventPlanningApi.listEventPlans).mockRejectedValue(new Error('Network error'));

      const { fetchEventPlans } = useEventPlanningStore.getState();
      await fetchEventPlans();

      const state = useEventPlanningStore.getState();
      expect(state.eventPlans).toEqual([]);
      expect(state.loading).toBe(false);
      expect(state.error).toBe('Network error');
    });

    it('should set loading state during fetch', async () => {
      let resolvePromise: (value: Awaited<ReturnType<typeof eventPlanningApi.listEventPlans>>) => void;
      vi.mocked(eventPlanningApi.listEventPlans).mockImplementation(
        () => new Promise((resolve) => {
          resolvePromise = resolve;
        })
      );

      const { fetchEventPlans } = useEventPlanningStore.getState();
      const fetchPromise = fetchEventPlans();

      expect(useEventPlanningStore.getState().loading).toBe(true);

      resolvePromise!({ data: [], total: 0, per_page: 20, current_page: 1, last_page: 1 });
      await fetchPromise;

      expect(useEventPlanningStore.getState().loading).toBe(false);
    });
  });

  describe('fetchEventPlan', () => {
    it('should fetch single event plan successfully', async () => {
      const mockEventPlan: EventPlan = {
        record_id: 'ep-1',
        partition_id: 'partition-1',
        title: 'Test Event',
        status: 'planning',
        event_type: 'wedding',
        default_view: 'canvas',
        nodes: [],
        connections: [],
        drawings: [],
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      vi.mocked(eventPlanningApi.getEventPlan).mockResolvedValue(mockEventPlan);

      const { fetchEventPlan } = useEventPlanningStore.getState();
      const result = await fetchEventPlan('ep-1');

      const state = useEventPlanningStore.getState();
      expect(result).toEqual(mockEventPlan);
      expect(state.currentEventPlan).toEqual(mockEventPlan);
      expect(state.currentEventPlanLoading).toBe(false);
    });

    it('should return null on error', async () => {
      vi.mocked(eventPlanningApi.getEventPlan).mockRejectedValue(new Error('Not found'));

      const { fetchEventPlan } = useEventPlanningStore.getState();
      const result = await fetchEventPlan('ep-nonexistent');

      expect(result).toBeNull();
      expect(useEventPlanningStore.getState().currentEventPlanLoading).toBe(false);
    });
  });

  describe('createEventPlan', () => {
    it('should create event plan and add to list', async () => {
      const newEventPlan: EventPlan = {
        record_id: 'ep-new',
        partition_id: 'partition-1',
        title: 'New Event',
        status: 'planning',
        event_type: 'conference',
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      vi.mocked(eventPlanningApi.createEventPlan).mockResolvedValue(newEventPlan);

      const { createEventPlan } = useEventPlanningStore.getState();
      const result = await createEventPlan({
        title: 'New Event',
        event_type: 'conference',
      });

      const state = useEventPlanningStore.getState();
      expect(result).toEqual(newEventPlan);
      expect(state.eventPlans).toContainEqual(newEventPlan);
    });
  });

  describe('updateEventPlan', () => {
    it('should update event plan in list', async () => {
      const existingEventPlan: EventPlan = {
        record_id: 'ep-1',
        partition_id: 'partition-1',
        title: 'Original Title',
        status: 'planning',
        event_type: 'wedding',
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      const updatedEventPlan: EventPlan = {
        ...existingEventPlan,
        title: 'Updated Title',
        status: 'active',
      };

      useEventPlanningStore.setState({ eventPlans: [existingEventPlan] });
      vi.mocked(eventPlanningApi.updateEventPlan).mockResolvedValue(updatedEventPlan);

      const { updateEventPlan } = useEventPlanningStore.getState();
      await updateEventPlan('ep-1', { title: 'Updated Title', status: 'active' });

      const state = useEventPlanningStore.getState();
      expect(state.eventPlans[0].title).toBe('Updated Title');
      expect(state.eventPlans[0].status).toBe('active');
    });

    it('should update currentEventPlan if it matches', async () => {
      const currentPlan: EventPlan = {
        record_id: 'ep-1',
        partition_id: 'partition-1',
        title: 'Original Title',
        status: 'planning',
        event_type: 'wedding',
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      const updatedPlan: EventPlan = {
        ...currentPlan,
        title: 'Updated Title',
      };

      useEventPlanningStore.setState({
        eventPlans: [currentPlan],
        currentEventPlan: currentPlan
      });
      vi.mocked(eventPlanningApi.updateEventPlan).mockResolvedValue(updatedPlan);

      const { updateEventPlan } = useEventPlanningStore.getState();
      await updateEventPlan('ep-1', { title: 'Updated Title' });

      const state = useEventPlanningStore.getState();
      expect(state.currentEventPlan?.title).toBe('Updated Title');
    });
  });

  describe('deleteEventPlan', () => {
    it('should remove event plan from list', async () => {
      const eventPlan: EventPlan = {
        record_id: 'ep-to-delete',
        partition_id: 'partition-1',
        title: 'Event to Delete',
        status: 'planning',
        event_type: 'party',
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      useEventPlanningStore.setState({ eventPlans: [eventPlan] });
      vi.mocked(eventPlanningApi.deleteEventPlan).mockResolvedValue(undefined);

      const { deleteEventPlan } = useEventPlanningStore.getState();
      await deleteEventPlan('ep-to-delete');

      const state = useEventPlanningStore.getState();
      expect(state.eventPlans).not.toContainEqual(eventPlan);
      expect(state.eventPlans).toHaveLength(0);
    });

    it('should clear currentEventPlan if it matches deleted id', async () => {
      const eventPlan: EventPlan = {
        record_id: 'ep-current',
        partition_id: 'partition-1',
        title: 'Current Event',
        status: 'planning',
        event_type: 'meeting',
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      useEventPlanningStore.setState({
        eventPlans: [eventPlan],
        currentEventPlan: eventPlan
      });
      vi.mocked(eventPlanningApi.deleteEventPlan).mockResolvedValue(undefined);

      const { deleteEventPlan } = useEventPlanningStore.getState();
      await deleteEventPlan('ep-current');

      const state = useEventPlanningStore.getState();
      expect(state.currentEventPlan).toBeNull();
    });
  });

  describe('fetchStats', () => {
    it('should fetch statistics successfully', async () => {
      const mockStats: EventPlanStats = {
        total: 10,
        by_status: {
          planning: 5,
          confirmed: 3,
          completed: 2,
        },
        by_type: {
          wedding: 3,
          conference: 5,
          party: 2,
        },
        total_nodes: 25,
        upcoming: 4,
      };

      vi.mocked(eventPlanningApi.getEventPlanStats).mockResolvedValue(mockStats);

      const { fetchStats } = useEventPlanningStore.getState();
      await fetchStats();

      const state = useEventPlanningStore.getState();
      expect(state.stats).toEqual(mockStats);
      expect(state.statsLoading).toBe(false);
    });
  });

  describe('node actions', () => {
    it('should add node to list', async () => {
      const mockNode: EventPlanNode = {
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
        is_pinned: false,
        is_collapsed: false,
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      vi.mocked(eventPlanningApi.createNode).mockResolvedValue(mockNode);

      const { addNode } = useEventPlanningStore.getState();
      const result = await addNode('ep-1', {
        entity_type: 'person',
        entity_id: 'person-1',
        x: 100,
        y: 100,
      });

      const state = useEventPlanningStore.getState();
      expect(result).toEqual(mockNode);
      expect(state.nodes).toContainEqual(mockNode);
    });

    it('should return null on addNode error', async () => {
      vi.mocked(eventPlanningApi.createNode).mockRejectedValue(new Error('Already exists'));

      const { addNode } = useEventPlanningStore.getState();
      const result = await addNode('ep-1', {
        entity_type: 'person',
        entity_id: 'person-1',
      });

      expect(result).toBeNull();
    });

    it('should update node in list', async () => {
      const existingNode: EventPlanNode = {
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
        is_pinned: false,
        is_collapsed: false,
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      const updatedNode: EventPlanNode = {
        ...existingNode,
        x: 200,
        y: 300,
        is_pinned: true,
      };

      useEventPlanningStore.setState({ nodes: [existingNode] });
      vi.mocked(eventPlanningApi.updateNode).mockResolvedValue(updatedNode);

      const { updateNode } = useEventPlanningStore.getState();
      await updateNode('ep-1', 'node-1', { x: 200, y: 300, is_pinned: true });

      const state = useEventPlanningStore.getState();
      expect(state.nodes[0].x).toBe(200);
      expect(state.nodes[0].y).toBe(300);
      expect(state.nodes[0].is_pinned).toBe(true);
    });

    it('should delete node and associated connections', async () => {
      const node1: EventPlanNode = {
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
        is_pinned: false,
        is_collapsed: false,
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      const node2: EventPlanNode = {
        ...node1,
        record_id: 'node-2',
        entity_id: 'person-2',
      };

      const connection: EventPlanConnection = {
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
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      useEventPlanningStore.setState({
        nodes: [node1, node2],
        connections: [connection],
        selectedNodeIds: ['node-1'],
      });
      vi.mocked(eventPlanningApi.deleteNode).mockResolvedValue(undefined);

      const { deleteNode } = useEventPlanningStore.getState();
      await deleteNode('ep-1', 'node-1');

      const state = useEventPlanningStore.getState();
      expect(state.nodes).not.toContainEqual(node1);
      expect(state.nodes).toContainEqual(node2);
      expect(state.connections).toHaveLength(0); // Connection should be removed
      expect(state.selectedNodeIds).not.toContain('node-1');
    });
  });

  describe('connection actions', () => {
    it('should add connection to list', async () => {
      const mockConnection: EventPlanConnection = {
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
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      vi.mocked(eventPlanningApi.createConnection).mockResolvedValue(mockConnection);

      const { addConnection } = useEventPlanningStore.getState();
      const result = await addConnection('ep-1', {
        from_node_id: 'node-1',
        to_node_id: 'node-2',
      });

      const state = useEventPlanningStore.getState();
      expect(result).toEqual(mockConnection);
      expect(state.connections).toContainEqual(mockConnection);
    });

    it('should delete connection', async () => {
      const connection: EventPlanConnection = {
        record_id: 'conn-to-delete',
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
        created_at: '2024-01-01T00:00:00Z',
        updated_at: '2024-01-01T00:00:00Z',
      };

      useEventPlanningStore.setState({
        connections: [connection],
        selectedConnectionId: 'conn-to-delete',
      });
      vi.mocked(eventPlanningApi.deleteConnection).mockResolvedValue(undefined);

      const { deleteConnection } = useEventPlanningStore.getState();
      await deleteConnection('ep-1', 'conn-to-delete');

      const state = useEventPlanningStore.getState();
      expect(state.connections).toHaveLength(0);
      expect(state.selectedConnectionId).toBeNull();
    });
  });

  describe('UI actions', () => {
    it('should set status filter', () => {
      const { setStatusFilter } = useEventPlanningStore.getState();
      setStatusFilter('planning');

      expect(useEventPlanningStore.getState().statusFilter).toBe('planning');
    });

    it('should set search query', () => {
      const { setSearchQuery } = useEventPlanningStore.getState();
      setSearchQuery('wedding');

      expect(useEventPlanningStore.getState().searchQuery).toBe('wedding');
    });

    it('should set current view', () => {
      const { setCurrentView } = useEventPlanningStore.getState();
      setCurrentView('calendar');

      expect(useEventPlanningStore.getState().currentView).toBe('calendar');
    });

    it('should select single node', () => {
      const { selectNode } = useEventPlanningStore.getState();
      selectNode('node-1');

      const state = useEventPlanningStore.getState();
      expect(state.selectedNodeIds).toEqual(['node-1']);
      expect(state.selectedConnectionId).toBeNull();
    });

    it('should select multiple nodes', () => {
      const { selectNodes } = useEventPlanningStore.getState();
      selectNodes(['node-1', 'node-2', 'node-3']);

      const state = useEventPlanningStore.getState();
      expect(state.selectedNodeIds).toEqual(['node-1', 'node-2', 'node-3']);
    });

    it('should clear selection', () => {
      useEventPlanningStore.setState({
        selectedNodeIds: ['node-1', 'node-2'],
        selectedConnectionId: 'conn-1',
      });

      const { clearSelection } = useEventPlanningStore.getState();
      clearSelection();

      const state = useEventPlanningStore.getState();
      expect(state.selectedNodeIds).toEqual([]);
      expect(state.selectedConnectionId).toBeNull();
    });

    it('should clear current event plan', () => {
      useEventPlanningStore.setState({
        currentEventPlan: { record_id: 'ep-1' } as EventPlan,
        nodes: [{ record_id: 'node-1' } as EventPlanNode],
        connections: [{ record_id: 'conn-1' } as EventPlanConnection],
        drawings: [],
        selectedNodeIds: ['node-1'],
        selectedConnectionId: 'conn-1',
      });

      const { clearCurrentEventPlan } = useEventPlanningStore.getState();
      clearCurrentEventPlan();

      const state = useEventPlanningStore.getState();
      expect(state.currentEventPlan).toBeNull();
      expect(state.nodes).toEqual([]);
      expect(state.connections).toEqual([]);
      expect(state.selectedNodeIds).toEqual([]);
      expect(state.selectedConnectionId).toBeNull();
    });

    it('should clear error', () => {
      useEventPlanningStore.setState({ error: 'Some error' });

      const { clearError } = useEventPlanningStore.getState();
      clearError();

      expect(useEventPlanningStore.getState().error).toBeNull();
    });
  });

  describe('calendar navigation', () => {
    it('should set calendar view type', () => {
      const { setCalendarViewType } = useEventPlanningStore.getState();
      setCalendarViewType('week');

      expect(useEventPlanningStore.getState().calendarViewType).toBe('week');
    });

    it('should set calendar date', () => {
      const newDate = new Date('2025-06-15');
      const { setCalendarDate } = useEventPlanningStore.getState();
      setCalendarDate(newDate);

      expect(useEventPlanningStore.getState().calendarDate.toDateString()).toBe(newDate.toDateString());
    });

    it('should navigate to next month', () => {
      const initialDate = new Date('2025-01-15');
      useEventPlanningStore.setState({
        calendarDate: initialDate,
        calendarViewType: 'month',
      });

      const { navigateCalendar } = useEventPlanningStore.getState();
      navigateCalendar('next');

      const state = useEventPlanningStore.getState();
      expect(state.calendarDate.getMonth()).toBe(1); // February
    });

    it('should navigate to previous month', () => {
      const initialDate = new Date('2025-03-15');
      useEventPlanningStore.setState({
        calendarDate: initialDate,
        calendarViewType: 'month',
      });

      const { navigateCalendar } = useEventPlanningStore.getState();
      navigateCalendar('prev');

      const state = useEventPlanningStore.getState();
      expect(state.calendarDate.getMonth()).toBe(1); // February
    });

    it('should navigate to next week', () => {
      // Use local date to avoid timezone issues
      const initialDate = new Date(2025, 0, 15, 12, 0, 0); // January 15, 2025 at noon
      useEventPlanningStore.setState({
        calendarDate: initialDate,
        calendarViewType: 'week',
      });

      const { navigateCalendar } = useEventPlanningStore.getState();
      navigateCalendar('next');

      const state = useEventPlanningStore.getState();
      expect(state.calendarDate.getDate()).toBe(22);
    });

    it('should navigate to next day', () => {
      // Use local date to avoid timezone issues
      const initialDate = new Date(2025, 0, 15, 12, 0, 0); // January 15, 2025 at noon
      useEventPlanningStore.setState({
        calendarDate: initialDate,
        calendarViewType: 'day',
      });

      const { navigateCalendar } = useEventPlanningStore.getState();
      navigateCalendar('next');

      const state = useEventPlanningStore.getState();
      expect(state.calendarDate.getDate()).toBe(16);
    });
  });

  describe('seat planner actions', () => {
    it('should select table', () => {
      const { selectTable } = useEventPlanningStore.getState();
      selectTable('table-1');

      expect(useEventPlanningStore.getState().selectedTableId).toBe('table-1');
    });

    it('should clear seat plan', () => {
      useEventPlanningStore.setState({
        currentSeatPlan: { record_id: 'sp-1' } as unknown as SeatPlan,
        seatPlanStats: { total_seats: 100 } as unknown as SeatPlanStats,
        selectedTableId: 'table-1',
      });

      const { clearSeatPlan } = useEventPlanningStore.getState();
      clearSeatPlan();

      const state = useEventPlanningStore.getState();
      expect(state.currentSeatPlan).toBeNull();
      expect(state.seatPlanStats).toBeNull();
      expect(state.selectedTableId).toBeNull();
    });
  });
});
