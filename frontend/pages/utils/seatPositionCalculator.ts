import type { SeatTable, SeatPosition } from '@/modules/event-planning/types';

/**
 * Get custom seat position from table's custom_seat_positions field.
 */
function getTableCustomPosition(table: SeatTable, seatNumber: number): { x: number; y: number } | null {
  const customPositions = table.custom_seat_positions;
  if (!customPositions) return null;
  const pos = customPositions[String(seatNumber)];
  return pos ? { x: pos.x, y: pos.y } : null;
}

/**
 * Calculate seat positions for a table based on its shape and capacity.
 * Uses custom positions from table.custom_seat_positions if available,
 * otherwise calculates preset positions based on table shape.
 */
export function calculateSeatPositions(table: SeatTable): SeatPosition[] {
  switch (table.table_type) {
    case 'round':
      return calculateRoundTableSeats(table);
    case 'rectangular':
      return calculateRectangularTableSeats(table);
    case 'square':
      return calculateSquareTableSeats(table);
    default:
      return calculateRoundTableSeats(table);
  }
}

/**
 * Round table: seats evenly distributed around the circumference.
 */
function calculateRoundTableSeats(table: SeatTable): SeatPosition[] {
  const positions: SeatPosition[] = [];
  const radius = Math.min(table.width, table.height) / 2 + 20; // 20px outside table edge
  const centerX = table.width / 2;
  const centerY = table.height / 2;

  for (let i = 0; i < table.capacity; i++) {
    const seatNumber = i + 1;
    const angle = (360 / table.capacity) * i - 90; // Start from top
    const radians = (angle * Math.PI) / 180;

    // Check for custom position in table's custom_seat_positions
    const customPos = getTableCustomPosition(table, seatNumber);
    const assignment = table.assignments?.find(a => a.seat_number === seatNumber);
    const isCustom = customPos !== null;

    const presetX = Math.round((centerX + radius * Math.cos(radians)) * 100) / 100;
    const presetY = Math.round((centerY + radius * Math.sin(radians)) * 100) / 100;

    positions.push({
      seat_number: seatNumber,
      x: customPos?.x ?? presetX,
      y: customPos?.y ?? presetY,
      is_custom: isCustom,
      assignment: assignment || null,
    });
  }

  return positions;
}

/**
 * Rectangular table: seats along the top and bottom edges.
 */
function calculateRectangularTableSeats(table: SeatTable): SeatPosition[] {
  const positions: SeatPosition[] = [];
  const seatsPerSide = Math.ceil(table.capacity / 2);
  const spacing = table.width / (seatsPerSide + 1);
  let seatNumber = 1;
  const offset = 20; // Distance from table edge

  // Top side
  for (let i = 0; i < seatsPerSide && seatNumber <= table.capacity; i++) {
    const customPos = getTableCustomPosition(table, seatNumber);
    const assignment = table.assignments?.find(a => a.seat_number === seatNumber);
    const isCustom = customPos !== null;

    const presetX = Math.round(spacing * (i + 1) * 100) / 100;
    const presetY = -offset;

    positions.push({
      seat_number: seatNumber,
      x: customPos?.x ?? presetX,
      y: customPos?.y ?? presetY,
      is_custom: isCustom,
      assignment: assignment || null,
    });
    seatNumber++;
  }

  // Bottom side
  for (let i = 0; i < seatsPerSide && seatNumber <= table.capacity; i++) {
    const customPos = getTableCustomPosition(table, seatNumber);
    const assignment = table.assignments?.find(a => a.seat_number === seatNumber);
    const isCustom = customPos !== null;

    const presetX = Math.round(spacing * (i + 1) * 100) / 100;
    const presetY = table.height + offset;

    positions.push({
      seat_number: seatNumber,
      x: customPos?.x ?? presetX,
      y: customPos?.y ?? presetY,
      is_custom: isCustom,
      assignment: assignment || null,
    });
    seatNumber++;
  }

  return positions;
}

/**
 * Square table: seats distributed across all four sides.
 */
function calculateSquareTableSeats(table: SeatTable): SeatPosition[] {
  const positions: SeatPosition[] = [];
  const seatsPerSide = Math.ceil(table.capacity / 4);
  let seatNumber = 1;
  const offset = 20;

  const sides = [
    { axis: 'x' as const, size: table.width, fixedAxis: 'y' as const, fixedValue: -offset },
    { axis: 'y' as const, size: table.height, fixedAxis: 'x' as const, fixedValue: table.width + offset },
    { axis: 'x' as const, size: table.width, fixedAxis: 'y' as const, fixedValue: table.height + offset },
    { axis: 'y' as const, size: table.height, fixedAxis: 'x' as const, fixedValue: -offset },
  ];

  for (const config of sides) {
    const seatsOnThisSide = Math.min(seatsPerSide, table.capacity - positions.length);
    if (seatsOnThisSide <= 0) break;

    const spacing = config.size / (seatsOnThisSide + 1);

    for (let i = 0; i < seatsOnThisSide && seatNumber <= table.capacity; i++) {
      const variableValue = Math.round(spacing * (i + 1) * 100) / 100;
      const customPos = getTableCustomPosition(table, seatNumber);
      const assignment = table.assignments?.find(a => a.seat_number === seatNumber);
      const isCustom = customPos !== null;

      const presetX = config.fixedAxis === 'x' ? config.fixedValue : variableValue;
      const presetY = config.fixedAxis === 'y' ? config.fixedValue : variableValue;

      positions.push({
        seat_number: seatNumber,
        x: customPos?.x ?? presetX,
        y: customPos?.y ?? presetY,
        is_custom: isCustom,
        assignment: assignment || null,
      });
      seatNumber++;
    }
  }

  return positions;
}

/**
 * Get the default preset position for a seat (ignoring custom positions).
 */
export function getPresetPosition(
  table: SeatTable,
  seatNumber: number
): { x: number; y: number } | null {
  // Create a temporary table without custom positions to get preset
  const tempTable = { ...table, custom_seat_positions: null };
  const positions = calculateSeatPositions(tempTable);
  const pos = positions.find(p => p.seat_number === seatNumber);
  return pos ? { x: pos.x, y: pos.y } : null;
}

/**
 * Check if a table has any custom seat positions.
 */
export function hasCustomPositions(table: SeatTable): boolean {
  // Handle both null and undefined
  if (!table.custom_seat_positions) return false;
  return Object.keys(table.custom_seat_positions).length > 0;
}
