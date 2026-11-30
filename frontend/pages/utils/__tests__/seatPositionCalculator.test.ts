import { describe, it, expect } from 'vitest';
import { calculateSeatPositions, getPresetPosition } from '../seatPositionCalculator';
import type { SeatTable, SeatAssignment } from '@/modules/event-planning/types';
import { defined } from '@/test/defined';

/**
 * Tests for seat position calculator utility.
 *
 * These tests verify that seat positions are calculated correctly
 * for different table shapes (round, rectangular, square) and that
 * custom positions are properly handled.
 */

/** `items[index]`, or a test failure naming the missing index. */
function at<T>(items: readonly T[], index: number): T {
  return defined(items[index], `position ${index}`);
}

// Helper to create a mock table
function createMockTable(overrides: Partial<SeatTable> = {}): SeatTable {
  return {
    record_id: 'table-test-001',
    partition_id: 'partition-test-001',
    seat_plan_id: 'plan-test-001',
    name: 'Test Table',
    table_number: 1,
    table_type: 'round',
    capacity: 8,
    width: 100,
    height: 100,
    x: 0,
    y: 0,
    rotation: 0,
    color: '#8B4513',
    custom_seat_positions: null,
    notes: null,
    assigned_count: 0,
    available_seats: 8,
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

describe('calculateSeatPositions', () => {
  describe('round table', () => {
    it('should calculate correct number of positions', () => {
      const table = createMockTable({ table_type: 'round', capacity: 8 });
      const positions = calculateSeatPositions(table);

      expect(positions).toHaveLength(8);
    });

    it('should start seat 1 at the top (negative y relative to center)', () => {
      const table = createMockTable({
        table_type: 'round',
        capacity: 4,
        width: 100,
        height: 100,
      });
      const positions = calculateSeatPositions(table);

      // Seat 1 should be at top (x = center, y = negative relative to center)
      expect(at(positions, 0).seat_number).toBe(1);
      expect(at(positions, 0).x).toBeCloseTo(50, 0); // Center x
      expect(at(positions, 0).y).toBeLessThan(50); // Above center
    });

    it('should distribute seats evenly around circumference', () => {
      const table = createMockTable({
        table_type: 'round',
        capacity: 4,
        width: 100,
        height: 100,
      });
      const positions = calculateSeatPositions(table);

      // For 4 seats at 90-degree intervals
      // Seat 1: top (0, -radius from center)
      // Seat 2: right (radius, 0 from center)
      // Seat 3: bottom (0, radius from center)
      // Seat 4: left (-radius, 0 from center)

      const centerX = 50;
      const centerY = 50;

      // Seat 1 (top): x = center, y < center
      expect(at(positions, 0).x).toBeCloseTo(centerX, 0);
      expect(at(positions, 0).y).toBeLessThan(centerY);

      // Seat 2 (right): x > center, y = center
      expect(at(positions, 1).x).toBeGreaterThan(centerX);
      expect(at(positions, 1).y).toBeCloseTo(centerY, 0);

      // Seat 3 (bottom): x = center, y > center
      expect(at(positions, 2).x).toBeCloseTo(centerX, 0);
      expect(at(positions, 2).y).toBeGreaterThan(centerY);

      // Seat 4 (left): x < center, y = center
      expect(at(positions, 3).x).toBeLessThan(centerX);
      expect(at(positions, 3).y).toBeCloseTo(centerY, 0);
    });

    it('should have unique positions for all seats', () => {
      const table = createMockTable({ table_type: 'round', capacity: 8 });
      const positions = calculateSeatPositions(table);

      const uniquePositions = new Set(
        positions.map((p) => `${Math.round(p.x)},${Math.round(p.y)}`)
      );

      expect(uniquePositions.size).toBe(8);
    });
  });

  describe('rectangular table', () => {
    it('should calculate correct number of positions', () => {
      const table = createMockTable({
        table_type: 'rectangular',
        capacity: 8,
        width: 200,
        height: 80,
      });
      const positions = calculateSeatPositions(table);

      expect(positions).toHaveLength(8);
    });

    it('should place seats on top and bottom sides', () => {
      const table = createMockTable({
        table_type: 'rectangular',
        capacity: 6,
        width: 200,
        height: 80,
      });
      const positions = calculateSeatPositions(table);

      // First 3 seats on top (y = -offset)
      expect(at(positions, 0).y).toBeLessThan(0);
      expect(at(positions, 1).y).toBeLessThan(0);
      expect(at(positions, 2).y).toBeLessThan(0);

      // Last 3 seats on bottom (y = height + offset)
      expect(at(positions, 3).y).toBeGreaterThan(80);
      expect(at(positions, 4).y).toBeGreaterThan(80);
      expect(at(positions, 5).y).toBeGreaterThan(80);
    });

    it('should space seats evenly along each side', () => {
      const table = createMockTable({
        table_type: 'rectangular',
        capacity: 6,
        width: 200,
        height: 80,
      });
      const positions = calculateSeatPositions(table);

      // 3 seats per side, spacing = 200 / 4 = 50
      // Positions: 50, 100, 150
      expect(at(positions, 0).x).toBeCloseTo(50, 0);
      expect(at(positions, 1).x).toBeCloseTo(100, 0);
      expect(at(positions, 2).x).toBeCloseTo(150, 0);
    });
  });

  describe('square table', () => {
    it('should calculate correct number of positions', () => {
      const table = createMockTable({
        table_type: 'square',
        capacity: 8,
        width: 100,
        height: 100,
      });
      const positions = calculateSeatPositions(table);

      expect(positions).toHaveLength(8);
    });

    it('should place seats on all four sides', () => {
      const table = createMockTable({
        table_type: 'square',
        capacity: 8,
        width: 100,
        height: 100,
      });
      const positions = calculateSeatPositions(table);

      // With 8 seats, 2 per side
      // Top side: y = -20 (offset)
      // Right side: x = 120 (width + offset)
      // Bottom side: y = 120 (height + offset)
      // Left side: x = -20 (-offset)

      // First 2 on top (y = -20)
      expect(at(positions, 0).y).toBe(-20);
      expect(at(positions, 1).y).toBe(-20);

      // Next 2 on right (x = 120)
      expect(at(positions, 2).x).toBe(120);
      expect(at(positions, 3).x).toBe(120);

      // Next 2 on bottom (y = 120)
      expect(at(positions, 4).y).toBe(120);
      expect(at(positions, 5).y).toBe(120);

      // Last 2 on left (x = -20)
      expect(at(positions, 6).x).toBe(-20);
      expect(at(positions, 7).x).toBe(-20);
    });
  });

  describe('with assignments', () => {
    it('should include assignment data in positions', () => {
      const assignment = createMockAssignment({
        seat_number: 1,
        guest_name: 'John Doe',
        rsvp_status: 'confirmed',
      });

      const table = createMockTable({
        table_type: 'round',
        capacity: 4,
        assignments: [assignment],
      });

      const positions = calculateSeatPositions(table);

      expect(at(positions, 0).assignment).not.toBeNull();
      expect(at(positions, 0).assignment?.guest_name).toBe('John Doe');
      expect(at(positions, 0).assignment?.rsvp_status).toBe('confirmed');
    });

    it('should use preset position when not custom', () => {
      const assignment = createMockAssignment({
        seat_number: 1,
        custom_position: false,
        seat_x: null,
        seat_y: null,
      });

      const table = createMockTable({
        table_type: 'round',
        capacity: 4,
        width: 100,
        height: 100,
        assignments: [assignment],
      });

      const positions = calculateSeatPositions(table);

      // Should use calculated preset position
      expect(at(positions, 0).is_custom).toBe(false);
      expect(at(positions, 0).x).toBeCloseTo(50, 0); // Center for top position
    });

    it('should use custom position when set', () => {
      const assignment = createMockAssignment({
        seat_number: 1,
      });

      const table = createMockTable({
        table_type: 'round',
        capacity: 4,
        assignments: [assignment],
        custom_seat_positions: {
          '1': { x: 75.5, y: 25.5 },
        },
      });

      const positions = calculateSeatPositions(table);

      expect(at(positions, 0).is_custom).toBe(true);
      expect(at(positions, 0).x).toBe(75.5);
      expect(at(positions, 0).y).toBe(25.5);
    });

    it('should mark empty seats as not custom', () => {
      const table = createMockTable({
        table_type: 'round',
        capacity: 4,
        assignments: [], // No assignments
      });

      const positions = calculateSeatPositions(table);

      positions.forEach((pos) => {
        expect(pos.is_custom).toBe(false);
        expect(pos.assignment).toBeNull();
      });
    });
  });

  describe('edge cases', () => {
    it('should handle single seat table', () => {
      const table = createMockTable({
        table_type: 'round',
        capacity: 1,
      });

      const positions = calculateSeatPositions(table);

      expect(positions).toHaveLength(1);
      expect(at(positions, 0).seat_number).toBe(1);
    });

    it('should default to round table for unknown type', () => {
      const table = createMockTable({
        table_type: 'unknown' as SeatTable['table_type'],
        capacity: 4,
        width: 100,
        height: 100,
      });

      const positions = calculateSeatPositions(table);

      // Should behave like round table
      expect(positions).toHaveLength(4);
      expect(at(positions, 0).x).toBeCloseTo(50, 0); // Top position
    });

    it('should handle large capacity', () => {
      const table = createMockTable({
        table_type: 'round',
        capacity: 20,
      });

      const positions = calculateSeatPositions(table);

      expect(positions).toHaveLength(20);

      // All seat numbers should be sequential
      positions.forEach((pos, index) => {
        expect(pos.seat_number).toBe(index + 1);
      });
    });
  });
});

describe('getPresetPosition', () => {
  it('should return preset position for valid seat number', () => {
    const table = createMockTable({
      table_type: 'round',
      capacity: 4,
      width: 100,
      height: 100,
    });

    const position = getPresetPosition(table, 1);

    expect(position).not.toBeNull();
    expect(position?.x).toBeCloseTo(50, 0);
    expect(position?.y).toBeLessThan(50);
  });

  it('should return null for invalid seat number', () => {
    const table = createMockTable({
      table_type: 'round',
      capacity: 4,
    });

    const position = getPresetPosition(table, 10); // Beyond capacity

    expect(position).toBeNull();
  });

  it('should ignore custom positions when calculating preset', () => {
    const assignment = createMockAssignment({
      seat_number: 1,
    });

    const table = createMockTable({
      table_type: 'round',
      capacity: 4,
      width: 100,
      height: 100,
      assignments: [assignment],
      custom_seat_positions: {
        '1': { x: 999, y: 999 },
      },
    });

    const position = getPresetPosition(table, 1);

    // Should return preset position, not custom
    expect(position).not.toBeNull();
    expect(position?.x).not.toBe(999);
    expect(position?.y).not.toBe(999);
    expect(position?.x).toBeCloseTo(50, 0);
  });
});

describe('position calculation accuracy', () => {
  it('should match backend calculations for round table', () => {
    // These values are based on the backend SeatPlanLayoutService calculations
    const table = createMockTable({
      table_type: 'round',
      capacity: 4,
      width: 100,
      height: 100,
    });

    const positions = calculateSeatPositions(table);

    // Radius = min(100, 100) / 2 + 20 = 70
    // Center = (50, 50)
    // Seat 1 at -90 degrees (top): (50, 50 - 70) = (50, -20)
    expect(at(positions, 0).x).toBeCloseTo(50, 1);
    expect(at(positions, 0).y).toBeCloseTo(-20, 1);

    // Seat 2 at 0 degrees (right): (50 + 70, 50) = (120, 50)
    expect(at(positions, 1).x).toBeCloseTo(120, 1);
    expect(at(positions, 1).y).toBeCloseTo(50, 1);

    // Seat 3 at 90 degrees (bottom): (50, 50 + 70) = (50, 120)
    expect(at(positions, 2).x).toBeCloseTo(50, 1);
    expect(at(positions, 2).y).toBeCloseTo(120, 1);

    // Seat 4 at 180 degrees (left): (50 - 70, 50) = (-20, 50)
    expect(at(positions, 3).x).toBeCloseTo(-20, 1);
    expect(at(positions, 3).y).toBeCloseTo(50, 1);
  });

  it('should match backend calculations for rectangular table', () => {
    const table = createMockTable({
      table_type: 'rectangular',
      capacity: 4,
      width: 200,
      height: 80,
    });

    const positions = calculateSeatPositions(table);

    // 2 seats per side, spacing = 200 / 3 = 66.67
    // Top row: y = -20, x = 66.67, 133.33
    // Bottom row: y = 100, x = 66.67, 133.33

    expect(at(positions, 0).y).toBe(-20);
    expect(at(positions, 1).y).toBe(-20);
    expect(at(positions, 2).y).toBe(100);
    expect(at(positions, 3).y).toBe(100);
  });
});
