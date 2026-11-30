import { describe, it, expect, vi, beforeEach } from 'vitest';
import type { Mock } from 'vitest';
import type { ComponentProps } from 'react';
import { render, screen, fireEvent } from '@testing-library/react';
import { SeatVisualizer, SeatLegend } from '../SeatVisualizer';
import type { SeatTable, SeatAssignment } from '@/modules/event-planning/types';

// Helper to create a mock table
function createMockTable(overrides: Partial<SeatTable> = {}): SeatTable {
  const capacity = overrides.capacity ?? 4;
  const assignedCount = overrides.assigned_count ?? overrides.assignments?.length ?? 0;
  return {
    record_id: 'table-test-001',
    partition_id: 'partition-test-001',
    seat_plan_id: 'plan-test-001',
    name: 'Test Table',
    table_number: 1,
    table_type: 'round',
    capacity,
    width: 100,
    height: 100,
    x: 0,
    y: 0,
    rotation: 0,
    color: '#8B4513',
    custom_seat_positions: null,
    notes: null,
    assigned_count: assignedCount,
    available_seats: capacity - assignedCount,
    created_at: '2024-01-01T00:00:00Z',
    updated_at: '2024-01-01T00:00:00Z',
    ...overrides,
  };
}

// Helper to create a mock assignment
function createMockAssignment(overrides: Partial<SeatAssignment> = {}): SeatAssignment {
  return {
    record_id: 'assignment-test-001',
    partition_id: 'partition-test-001',
    seat_table_id: 'table-test-001',
    person_id: null,
    guest_name: 'Test Guest',
    guest_email: null,
    seat_number: 1,
    seat_x: null,
    seat_y: null,
    custom_position: false,
    dietary_requirements: null,
    accessibility_needs: null,
    notes: null,
    rsvp_status: 'pending',
    checked_in: false,
    checked_in_at: null,
    display_name: 'Test Guest',
    created_at: '2024-01-01T00:00:00Z',
    updated_at: '2024-01-01T00:00:00Z',
    ...overrides,
  };
}

type SeatVisualizerProps = ComponentProps<typeof SeatVisualizer>;

describe('SeatVisualizer', () => {
  let mockOnSeatDragEnd: Mock<SeatVisualizerProps['onSeatDragEnd']>;
  let mockOnSeatClick: Mock<SeatVisualizerProps['onSeatClick']>;

  beforeEach(() => {
    mockOnSeatDragEnd = vi.fn<SeatVisualizerProps['onSeatDragEnd']>();
    mockOnSeatClick = vi.fn<SeatVisualizerProps['onSeatClick']>();
  });

  it('should render correct number of seats based on table capacity', () => {
    const table = createMockTable({ capacity: 4 });

    render(
      <SeatVisualizer
        table={table}
        onSeatDragEnd={mockOnSeatDragEnd}
        onSeatClick={mockOnSeatClick}
        selectedSeatNumber={null}
      />
    );

    // Should have 4 seat elements (looking for seat numbers)
    expect(screen.getByText('1')).toBeInTheDocument();
    expect(screen.getByText('2')).toBeInTheDocument();
    expect(screen.getByText('3')).toBeInTheDocument();
    expect(screen.getByText('4')).toBeInTheDocument();
  });

  it('should call onSeatClick when a seat is clicked', () => {
    const assignment = createMockAssignment({ seat_number: 1 });
    const table = createMockTable({
      capacity: 4,
      assignments: [assignment],
    });

    render(
      <SeatVisualizer
        table={table}
        onSeatDragEnd={mockOnSeatDragEnd}
        onSeatClick={mockOnSeatClick}
        selectedSeatNumber={null}
      />
    );

    // Click on seat 1
    fireEvent.click(screen.getByText('1'));

    expect(mockOnSeatClick).toHaveBeenCalledTimes(1);
    expect(mockOnSeatClick).toHaveBeenCalledWith(assignment, 1);
  });

  it('should call onSeatClick with null assignment for empty seat', () => {
    const table = createMockTable({
      capacity: 4,
      assignments: [], // No assignments
    });

    render(
      <SeatVisualizer
        table={table}
        onSeatDragEnd={mockOnSeatDragEnd}
        onSeatClick={mockOnSeatClick}
        selectedSeatNumber={null}
      />
    );

    // Click on seat 1 (empty)
    fireEvent.click(screen.getByText('1'));

    expect(mockOnSeatClick).toHaveBeenCalledWith(null, 1);
  });

  it('should render seats for different table types', () => {
    const tableTypes: Array<'round' | 'rectangular' | 'square'> = [
      'round',
      'rectangular',
      'square',
    ];

    tableTypes.forEach((tableType) => {
      const table = createMockTable({ table_type: tableType, capacity: 4 });

      const { unmount } = render(
        <SeatVisualizer
          table={table}
          onSeatDragEnd={mockOnSeatDragEnd}
          onSeatClick={mockOnSeatClick}
          selectedSeatNumber={null}
        />
      );

      expect(screen.getByText('1')).toBeInTheDocument();
      expect(screen.getByText('4')).toBeInTheDocument();

      unmount();
    });
  });

  it('should handle disabled state', () => {
    const table = createMockTable({ capacity: 2 });

    render(
      <SeatVisualizer
        table={table}
        onSeatDragEnd={mockOnSeatDragEnd}
        onSeatClick={mockOnSeatClick}
        selectedSeatNumber={null}
        disabled={true}
      />
    );

    // Seats should still be rendered
    expect(screen.getByText('1')).toBeInTheDocument();
    expect(screen.getByText('2')).toBeInTheDocument();
  });

  it('should render seats with assignments', () => {
    const assignments = [
      createMockAssignment({
        record_id: 'a1',
        seat_number: 1,
        guest_name: 'John Doe',
        display_name: 'John Doe',
        rsvp_status: 'confirmed',
      }),
      createMockAssignment({
        record_id: 'a2',
        seat_number: 2,
        guest_name: 'Jane Doe',
        display_name: 'Jane Doe',
        rsvp_status: 'pending',
      }),
    ];

    const table = createMockTable({
      capacity: 4,
      assignments,
    });

    render(
      <SeatVisualizer
        table={table}
        onSeatDragEnd={mockOnSeatDragEnd}
        onSeatClick={mockOnSeatClick}
        selectedSeatNumber={null}
      />
    );

    // All seats should be rendered
    expect(screen.getByText('1')).toBeInTheDocument();
    expect(screen.getByText('2')).toBeInTheDocument();
    expect(screen.getByText('3')).toBeInTheDocument();
    expect(screen.getByText('4')).toBeInTheDocument();
  });
});

describe('SeatLegend', () => {
  it('should render all RSVP status colors', () => {
    render(<SeatLegend />);

    expect(screen.getByText('Confirmed')).toBeInTheDocument();
    expect(screen.getByText('Pending')).toBeInTheDocument();
    expect(screen.getByText('Tentative')).toBeInTheDocument();
    expect(screen.getByText('Declined')).toBeInTheDocument();
    expect(screen.getByText('Empty')).toBeInTheDocument();
  });

  it('should render color indicators', () => {
    const { container } = render(<SeatLegend />);

    // Should have 5 color indicator elements
    const colorIndicators = container.querySelectorAll('.rounded-full');
    expect(colorIndicators).toHaveLength(5);
  });
});
