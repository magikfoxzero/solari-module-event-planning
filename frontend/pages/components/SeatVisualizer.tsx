import { useMemo } from 'react';
import type { SeatTable, SeatAssignment } from '@/modules/event-planning/types';
import { calculateSeatPositions } from '../utils/seatPositionCalculator';
import { DraggableSeat } from './DraggableSeat';

interface SeatVisualizerProps {
  table: SeatTable;
  onSeatDragEnd: (seatNumber: number, x: number, y: number) => void;
  onSeatClick: (assignment: SeatAssignment | null, seatNumber: number) => void;
  selectedSeatNumber: number | null;
  disabled?: boolean;
}

export function SeatVisualizer({
  table,
  onSeatDragEnd,
  onSeatClick,
  selectedSeatNumber,
  disabled = false,
}: SeatVisualizerProps) {
  // Calculate seat positions based on table shape
  const seatPositions = useMemo(() => {
    return calculateSeatPositions(table);
  }, [table]);

  return (
    <>
      {seatPositions.map((pos) => (
        <DraggableSeat
          key={pos.seat_number}
          position={pos}
          isSelected={selectedSeatNumber === pos.seat_number}
          onDragEnd={(x, y) => {
            onSeatDragEnd(pos.seat_number, x, y);
          }}
          onClick={() => onSeatClick(pos.assignment, pos.seat_number)}
          disabled={disabled}
        />
      ))}
    </>
  );
}

// Preset layout selector component
interface PresetSelectorProps {
  onApplyPreset: () => void;
  hasCustomPositions: boolean;
}

export function PresetSelector({ onApplyPreset, hasCustomPositions }: PresetSelectorProps) {
  return (
    <div className="flex items-center gap-2">
      {hasCustomPositions && (
        <button
          onClick={onApplyPreset}
          className="px-3 py-1 text-xs bg-space-700 hover:bg-space-600 rounded transition-colors flex items-center gap-1"
          title="Reset all seats to default positions"
        >
          <svg xmlns="http://www.w3.org/2000/svg" className="w-3 h-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
            <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
            <path d="M3 3v5h5" />
          </svg>
          Reset Positions
        </button>
      )}
    </div>
  );
}

// Legend component for seat colors
export function SeatLegend() {
  const items = [
    { color: '#22c55e', label: 'Confirmed' },
    { color: '#3b82f6', label: 'Pending' },
    { color: '#f59e0b', label: 'Tentative' },
    { color: '#ef4444', label: 'Declined' },
    { color: '#6b7280', label: 'Empty' },
  ];

  return (
    <div className="flex flex-wrap gap-3 text-xs text-space-400">
      {items.map(item => (
        <div key={item.label} className="flex items-center gap-1">
          <div
            className="w-3 h-3 rounded-full"
            style={{ backgroundColor: item.color }}
          />
          <span>{item.label}</span>
        </div>
      ))}
    </div>
  );
}
