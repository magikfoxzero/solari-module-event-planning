import { useState, useRef, useEffect } from 'react';
import type { SeatPosition } from '@/modules/event-planning/types';

interface DraggableSeatProps {
  position: SeatPosition;
  isSelected: boolean;
  onDragEnd: (x: number, y: number) => void;
  onClick: () => void;
  disabled?: boolean;
}

export function DraggableSeat({
  position,
  isSelected,
  onDragEnd,
  onClick,
  disabled = false,
}: DraggableSeatProps) {
  const [isDragging, setIsDragging] = useState(false);
  const [dragPos, setDragPos] = useState({ x: position.x, y: position.y });
  const seatRef = useRef<HTMLDivElement>(null);
  const dragStartRef = useRef<{ mouseX: number; mouseY: number; seatX: number; seatY: number } | null>(null);

  // Update drag position when position prop changes
  useEffect(() => {
    if (!isDragging) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setDragPos({ x: position.x, y: position.y });
    }
  }, [position.x, position.y, isDragging]);

  const handleMouseDown = (e: React.MouseEvent) => {
    if (disabled) return; // All seats can now be dragged

    e.preventDefault();
    e.stopPropagation();

    dragStartRef.current = {
      mouseX: e.clientX,
      mouseY: e.clientY,
      seatX: position.x,
      seatY: position.y,
    };
    setIsDragging(true);
  };

  useEffect(() => {
    if (!isDragging) return;

    const handleMouseMove = (e: MouseEvent) => {
      if (!dragStartRef.current) return;

      const deltaX = e.clientX - dragStartRef.current.mouseX;
      const deltaY = e.clientY - dragStartRef.current.mouseY;

      setDragPos({
        x: dragStartRef.current.seatX + deltaX,
        y: dragStartRef.current.seatY + deltaY,
      });
    };

    const handleMouseUp = (e: MouseEvent) => {
      if (!dragStartRef.current) return;

      const deltaX = e.clientX - dragStartRef.current.mouseX;
      const deltaY = e.clientY - dragStartRef.current.mouseY;

      const newX = dragStartRef.current.seatX + deltaX;
      const newY = dragStartRef.current.seatY + deltaY;

      setIsDragging(false);
      dragStartRef.current = null;

      // Only trigger onDragEnd if the seat actually moved
      if (Math.abs(deltaX) > 3 || Math.abs(deltaY) > 3) {
        onDragEnd(newX, newY);
      }
    };

    document.addEventListener('mousemove', handleMouseMove);
    document.addEventListener('mouseup', handleMouseUp);

    return () => {
      document.removeEventListener('mousemove', handleMouseMove);
      document.removeEventListener('mouseup', handleMouseUp);
    };
  }, [isDragging, onDragEnd]);

  const isOccupied = !!position.assignment;

  // Color based on RSVP status
  const getSeatColor = () => {
    if (!position.assignment) return '#6b7280'; // gray for empty

    switch (position.assignment.rsvp_status) {
      case 'confirmed': return '#22c55e'; // green
      case 'declined': return '#ef4444'; // red
      case 'tentative': return '#f59e0b'; // orange
      default: return '#3b82f6'; // blue for pending
    }
  };

  const seatColor = getSeatColor();
  const displayX = isDragging ? dragPos.x : position.x;
  const displayY = isDragging ? dragPos.y : position.y;

  return (
    <div
      ref={seatRef}
      className={`
        absolute w-7 h-7 rounded-full flex items-center justify-center
        ${isDragging ? '' : 'transition-transform transition-shadow duration-100'}
        ${isDragging ? 'z-50 scale-125 shadow-lg cursor-grabbing' : disabled ? 'cursor-not-allowed' : 'cursor-grab'}
        ${isSelected ? 'ring-2 ring-white ring-offset-1 ring-offset-space-900' : ''}
        ${position.is_custom ? 'ring-1 ring-yellow-400' : ''}
        ${!isOccupied ? 'opacity-70 border-2 border-dashed border-space-400' : ''}
      `}
      style={{
        left: displayX,
        top: displayY,
        backgroundColor: seatColor,
        transform: 'translate(-50%, -50%)',
      }}
      onMouseDown={handleMouseDown}
      onClick={(e) => {
        if (!isDragging) {
          e.stopPropagation();
          onClick();
        }
      }}
      title={position.assignment?.display_name || `Seat ${position.seat_number} (Empty)`}
    >
      <span className="text-[10px] font-bold text-white select-none">
        {position.seat_number}
      </span>

      {/* Check-in indicator */}
      {position.assignment?.checked_in && (
        <div className="absolute -top-1 -right-1 w-3 h-3 bg-green-400 rounded-full border border-white flex items-center justify-center">
          <span className="text-[6px] text-white">✓</span>
        </div>
      )}
    </div>
  );
}
