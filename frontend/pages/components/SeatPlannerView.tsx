import { useEffect, useState, useMemo, useRef } from 'react';
import { LoadingRocket } from '@/components/common/LoadingRocket';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import { confirmAction } from '@/store/uiStore';
import { toast } from '@/store/toastStore';
import { getErrorMessage } from '@/utils/errorUtils';
import type { SeatTable, SeatAssignment, LayoutType, TableType } from '@/modules/event-planning/types';
import { LAYOUT_TYPE_LABELS, TABLE_TYPE_LABELS, RSVP_STATUS_INFO } from '@/modules/event-planning/types';
import { SeatVisualizer, SeatLegend } from './SeatVisualizer';
import {
  Plus,
  Users,
  CheckCircle2,
  Grid3X3,
  Trash2,
  Move,
  UserPlus,
  X,
  RotateCcw,
  Hand,
  MousePointer2,
} from 'lucide-react';

interface SeatPlannerViewProps {
  eventPlanId: string;
}

export function SeatPlannerView({ eventPlanId }: SeatPlannerViewProps) {
  const {
    seatPlans,
    currentSeatPlan,
    seatPlanLoading,
    seatPlanStats,
    selectedTableId,
    fetchSeatPlans,
    fetchSeatPlan,
    createSeatPlan,
    fetchSeatPlanStats,
    addTable,
    deleteTable,
    deleteAssignment,
    checkInGuest,
    selectTable,
    autoArrangeTables,
    updateTablePositions,
    updateTableSeatPosition,
    resetTableSeatPositions,
  } = useEventPlanningStore();

  const [showCreateModal, setShowCreateModal] = useState(false);
  const [showAddTableModal, setShowAddTableModal] = useState(false);
  const [showAssignModal, setShowAssignModal] = useState(false);
  const [selectedPlanId, setSelectedPlanId] = useState<string | null>(null);
  const [selectedSeatNumber, setSelectedSeatNumber] = useState<number | null>(null);
  const [showSeats, setShowSeats] = useState(true);
  const [moveMode, setMoveMode] = useState(false);

  // Fetch seat plans on mount
  useEffect(() => {
    void fetchSeatPlans(eventPlanId); // catches its own errors
  }, [eventPlanId, fetchSeatPlans]);

  // Load first seat plan if available
  useEffect(() => {
    const firstPlan = seatPlans[0];
    if (firstPlan && !selectedPlanId) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setSelectedPlanId(firstPlan.record_id);
    }
  }, [seatPlans, selectedPlanId]);

  // Fetch current seat plan when selected
  useEffect(() => {
    if (selectedPlanId) {
      // both catch their own errors
      void fetchSeatPlan(eventPlanId, selectedPlanId);
      void fetchSeatPlanStats(eventPlanId, selectedPlanId);
    }
  }, [eventPlanId, selectedPlanId, fetchSeatPlan, fetchSeatPlanStats]);

  // The store's actions that swallow a failure show it themselves and return null / false: the
  // dialogs close only on success.
  const handleCreateSeatPlan = async (name: string, layoutType: LayoutType) => {
    const seatPlan = await createSeatPlan(eventPlanId, { name, layout_type: layoutType });
    if (seatPlan) {
      setSelectedPlanId(seatPlan.record_id);
      setShowCreateModal(false);
    }
  };

  const handleAddTable = async (name: string, tableType: TableType, capacity: number) => {
    if (!selectedPlanId) return;
    const table = await addTable(eventPlanId, selectedPlanId, {
      name,
      table_type: tableType,
      capacity,
      x: 100 + Math.random() * 200,
      y: 100 + Math.random() * 200,
    });
    if (table) {
      setShowAddTableModal(false);
    }
  };

  const handleAutoArrange = async () => {
    if (!selectedPlanId) return;
    try {
      await autoArrangeTables(eventPlanId, selectedPlanId);
    } catch (err) {
      toast.error('Auto arrange failed', getErrorMessage(err, 'Failed to auto-arrange tables'));
    }
  };

  const handleDeleteTable = async (tableId: string) => {
    if (!selectedPlanId) return;
    const confirmed = await confirmAction({
      title: 'Delete Table',
      message: 'Are you sure you want to delete this table? All assignments will be removed.',
      confirmLabel: 'Delete',
      variant: 'danger',
    });
    if (confirmed) {
      await deleteTable(eventPlanId, selectedPlanId, tableId);
    }
  };

  const handleCheckIn = async (assignmentId: string) => {
    if (!selectedPlanId) return;
    try {
      await checkInGuest(eventPlanId, selectedPlanId, assignmentId);
    } catch (err) {
      toast.error('Check-in failed', getErrorMessage(err, 'Failed to check in guest'));
    }
  };

  const handleDeleteAssignment = async (assignmentId: string) => {
    if (!selectedPlanId) return;
    await deleteAssignment(eventPlanId, selectedPlanId, assignmentId);
  };

  // these two rethrow (the catches only logged: the seat snapped back with no word)
  const handleSeatPositionUpdate = async (tableId: string, seatNumber: number, x: number, y: number) => {
    if (!selectedPlanId) return;
    try {
      await updateTableSeatPosition(eventPlanId, selectedPlanId, tableId, seatNumber, x, y);
    } catch (error) {
      toast.error('Move seat failed', getErrorMessage(error, 'Failed to update seat position'));
    }
  };

  const handleApplyPresetPositions = async (tableId: string) => {
    if (!selectedPlanId) return;
    try {
      await resetTableSeatPositions(eventPlanId, selectedPlanId, tableId);
    } catch (error) {
      toast.error('Reset seat positions failed', getErrorMessage(error, 'Failed to reset seat positions'));
    }
  };

  const handleSeatClick = (assignment: SeatAssignment | null, seatNumber: number) => {
    setSelectedSeatNumber(seatNumber);
    if (!assignment && showAssignModal === false) {
      // Optionally open assignment modal for empty seat
    }
  };

  const handleTableDragEnd = async (tableId: string, x: number, y: number) => {
    if (!selectedPlanId) return;
    // never rejects: on failure the store moves the table back and shows why
    await updateTablePositions(eventPlanId, selectedPlanId, [
      { table_id: tableId, x, y },
    ]);
  };

  if (seatPlanLoading && !currentSeatPlan) {
    return (
      <div className="h-full flex items-center justify-center">
        <LoadingRocket text="Loading seat planner..." />
      </div>
    );
  }

  return (
    <div className="h-full flex flex-col bg-space-900">
      {/* Header */}
      <div className="flex-shrink-0 p-4 border-b border-space-700">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-4">
            <h2 className="text-xl font-semibold">Seat Planner</h2>

            {/* Seat Plan Selector */}
            {seatPlans.length > 0 && (
              <select
                value={selectedPlanId || ''}
                onChange={(e) => setSelectedPlanId(e.target.value)}
                className="px-3 py-1.5 bg-space-700 border border-space-600 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-accent"
              >
                {seatPlans.map((plan) => (
                  <option key={plan.record_id} value={plan.record_id}>
                    {plan.name}
                  </option>
                ))}
              </select>
            )}

            <button
              onClick={() => setShowCreateModal(true)}
              className="px-3 py-1.5 bg-accent hover:bg-accent-dark text-white rounded-lg text-sm flex items-center gap-2 transition-colors"
            >
              <Plus size={16} />
              New Plan
            </button>
          </div>

          {/* Stats */}
          {seatPlanStats && (
            <div className="flex items-center gap-6 text-sm">
              <div className="flex items-center gap-2">
                <Grid3X3 size={16} className="text-space-400" />
                <span className="text-space-300">{seatPlanStats.total_tables} tables</span>
              </div>
              <div className="flex items-center gap-2">
                <Users size={16} className="text-space-400" />
                <span className="text-space-300">
                  {seatPlanStats.total_assigned}/{seatPlanStats.total_capacity} seats
                </span>
              </div>
              <div className="flex items-center gap-2">
                <CheckCircle2 size={16} className="text-green-400" />
                <span className="text-space-300">
                  {seatPlanStats.total_checked_in} checked in
                </span>
              </div>
            </div>
          )}
        </div>
      </div>

      {/* Content */}
      <div className="flex-1 flex overflow-hidden">
        {currentSeatPlan ? (
          <>
            {/* Floor Plan Canvas */}
            <div className="flex-1 relative overflow-hidden">
              {/* Toolbar */}
              <div className="absolute top-4 left-4 z-10 flex gap-2">
                {/* Tool Mode Toggle */}
                <div className="flex bg-space-800 border border-space-600 rounded-lg overflow-hidden">
                  <button
                    onClick={() => setMoveMode(false)}
                    className={`px-3 py-2 text-sm flex items-center gap-2 ${
                      !moveMode
                        ? 'bg-accent text-white'
                        : 'hover:bg-space-700'
                    }`}
                    title="Select mode - click to select tables"
                  >
                    <MousePointer2 size={16} />
                  </button>
                  <button
                    onClick={() => setMoveMode(true)}
                    className={`px-3 py-2 text-sm flex items-center gap-2 ${
                      moveMode
                        ? 'bg-accent text-white'
                        : 'hover:bg-space-700'
                    }`}
                    title="Move mode - drag tables to reposition"
                  >
                    <Hand size={16} />
                  </button>
                </div>

                <button
                  onClick={() => setShowAddTableModal(true)}
                  className="px-3 py-2 bg-space-800 hover:bg-space-700 border border-space-600 rounded-lg text-sm flex items-center gap-2"
                >
                  <Plus size={16} />
                  Add Table
                </button>
                <button
                  onClick={() => void handleAutoArrange()}
                  className="px-3 py-2 bg-space-800 hover:bg-space-700 border border-space-600 rounded-lg text-sm flex items-center gap-2"
                >
                  <Move size={16} />
                  Auto Arrange
                </button>
                <button
                  onClick={() => setShowSeats(!showSeats)}
                  className={`px-3 py-2 border rounded-lg text-sm flex items-center gap-2 ${
                    showSeats
                      ? 'bg-accent/20 border-accent text-accent'
                      : 'bg-space-800 hover:bg-space-700 border-space-600'
                  }`}
                  title={showSeats ? 'Hide seat positions' : 'Show seat positions'}
                >
                  <Users size={16} />
                  Seats
                </button>
              </div>

              {/* Seat Legend */}
              {showSeats && (
                <div className="absolute bottom-4 left-4 z-10 p-3 bg-space-800/90 border border-space-600 rounded-lg">
                  <SeatLegend />
                </div>
              )}

              {/* Tables Canvas */}
              <div className="h-full w-full p-4 overflow-auto">
                <div className="relative min-h-[600px] min-w-[800px] bg-space-800/50 rounded-xl border border-space-700">
                  {currentSeatPlan.tables?.map((table) => (
                    <TableShape
                      key={table.record_id}
                      table={table}
                      isSelected={selectedTableId === table.record_id}
                      onClick={() => !moveMode && selectTable(table.record_id)}
                      onDelete={() => void handleDeleteTable(table.record_id)}
                      onSeatDragEnd={(tableId, seatNumber, x, y) =>
                        void handleSeatPositionUpdate(tableId, seatNumber, x, y)
                      }
                      onSeatClick={handleSeatClick}
                      selectedSeatNumber={selectedTableId === table.record_id ? selectedSeatNumber : null}
                      showSeats={showSeats}
                      moveMode={moveMode}
                      onTableDragEnd={(tableId, x, y) => void handleTableDragEnd(tableId, x, y)}
                    />
                  ))}

                  {(!currentSeatPlan.tables || currentSeatPlan.tables.length === 0) && (
                    <div className="absolute inset-0 flex flex-col items-center justify-center text-space-400">
                      <Grid3X3 size={48} className="mb-4 opacity-30" />
                      <p>No tables yet</p>
                      <button
                        onClick={() => setShowAddTableModal(true)}
                        className="mt-4 px-4 py-2 bg-accent hover:bg-accent-dark text-white rounded-lg text-sm transition-colors"
                      >
                        Add First Table
                      </button>
                    </div>
                  )}
                </div>
              </div>
            </div>

            {/* Side Panel - Table Details */}
            <div className="w-80 border-l border-space-700 bg-space-850 overflow-auto">
              {selectedTableId && currentSeatPlan.tables ? (
                <TableDetailsPanel
                  table={currentSeatPlan.tables.find((t) => t.record_id === selectedTableId)}
                  eventPlanId={eventPlanId}
                  planId={currentSeatPlan.record_id}
                  onCheckIn={(assignmentId) => void handleCheckIn(assignmentId)}
                  onRemoveAssignment={(assignmentId) => void handleDeleteAssignment(assignmentId)}
                  onAddAssignment={() => setShowAssignModal(true)}
                  onResetPositions={() => void handleApplyPresetPositions(selectedTableId)}
                />
              ) : (
                <div className="p-4 text-center text-space-400">
                  <p>Select a table to view details</p>
                </div>
              )}
            </div>
          </>
        ) : (
          <div className="flex-1 flex flex-col items-center justify-center text-space-400">
            <Grid3X3 size={64} className="mb-4 opacity-30" />
            <p className="text-lg mb-2">No seat plans yet</p>
            <p className="text-sm mb-4">Create a seat plan to start arranging tables and guests</p>
            <button
              onClick={() => setShowCreateModal(true)}
              className="px-4 py-2 bg-accent hover:bg-accent-dark text-white rounded-lg transition-colors"
            >
              Create Seat Plan
            </button>
          </div>
        )}
      </div>

      {/* Modals */}
      {showCreateModal && (
        <CreateSeatPlanModal
          onClose={() => setShowCreateModal(false)}
          onCreate={(name, layoutType) => void handleCreateSeatPlan(name, layoutType)}
        />
      )}

      {showAddTableModal && (
        <AddTableModal
          onClose={() => setShowAddTableModal(false)}
          onAdd={(name, tableType, capacity) => void handleAddTable(name, tableType, capacity)}
        />
      )}

      {showAssignModal && selectedTableId && currentSeatPlan && (
        <AssignGuestModal
          eventPlanId={eventPlanId}
          planId={currentSeatPlan.record_id}
          tableId={selectedTableId}
          table={currentSeatPlan.tables?.find((t) => t.record_id === selectedTableId)}
          onClose={() => setShowAssignModal(false)}
        />
      )}
    </div>
  );
}

// Table Shape Component
function TableShape({
  table,
  isSelected,
  onClick,
  onDelete,
  onSeatDragEnd,
  onSeatClick,
  selectedSeatNumber,
  showSeats,
  moveMode,
  onTableDragEnd,
}: {
  table: SeatTable;
  isSelected: boolean;
  onClick: () => void;
  onDelete: () => void;
  onSeatDragEnd: (tableId: string, seatNumber: number, x: number, y: number) => void;
  onSeatClick: (assignment: SeatAssignment | null, seatNumber: number) => void;
  selectedSeatNumber: number | null;
  showSeats: boolean;
  moveMode: boolean;
  onTableDragEnd: (tableId: string, x: number, y: number) => void;
}) {
  const [isDragging, setIsDragging] = useState(false);
  const [dragPos, setDragPos] = useState({ x: table.x, y: table.y });
  const dragStartRef = useRef<{ mouseX: number; mouseY: number; tableX: number; tableY: number } | null>(null);

  // Update drag position when table position changes externally
  useEffect(() => {
    if (!isDragging) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setDragPos({ x: table.x, y: table.y });
    }
  }, [table.x, table.y, isDragging]);

  const handleMouseDown = (e: React.MouseEvent) => {
    if (!moveMode) return;

    e.preventDefault();
    e.stopPropagation();

    dragStartRef.current = {
      mouseX: e.clientX,
      mouseY: e.clientY,
      tableX: table.x,
      tableY: table.y,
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
        x: Math.max(0, dragStartRef.current.tableX + deltaX),
        y: Math.max(0, dragStartRef.current.tableY + deltaY),
      });
    };

    const handleMouseUp = (e: MouseEvent) => {
      if (!dragStartRef.current) return;

      const deltaX = e.clientX - dragStartRef.current.mouseX;
      const deltaY = e.clientY - dragStartRef.current.mouseY;

      const newX = Math.max(0, dragStartRef.current.tableX + deltaX);
      const newY = Math.max(0, dragStartRef.current.tableY + deltaY);

      setIsDragging(false);
      dragStartRef.current = null;

      // Only trigger if moved more than 3 pixels
      if (Math.abs(deltaX) > 3 || Math.abs(deltaY) > 3) {
        onTableDragEnd(table.record_id, newX, newY);
      }
    };

    document.addEventListener('mousemove', handleMouseMove);
    document.addEventListener('mouseup', handleMouseUp);

    return () => {
      document.removeEventListener('mousemove', handleMouseMove);
      document.removeEventListener('mouseup', handleMouseUp);
    };
  }, [isDragging, onTableDragEnd, table.record_id]);

  // Check if any seat has a custom position
  const hasCustomPositions = !!table.custom_seat_positions &&
    Object.keys(table.custom_seat_positions).length > 0;

  // Wrapper to add tableId to seat drag events
  const handleSeatDragEnd = (seatNumber: number, x: number, y: number) => {
    onSeatDragEnd(table.record_id, seatNumber, x, y);
  };

  const displayX = isDragging ? dragPos.x : table.x;
  const displayY = isDragging ? dragPos.y : table.y;

  return (
    <div
      className={`absolute ${
        isDragging ? 'z-50' : isSelected ? 'z-10' : ''
      }`}
      style={{
        left: displayX,
        top: displayY,
        // Add padding for seats that extend outside the table
        width: table.width + 60,
        height: table.height + 60,
        marginLeft: -30,
        marginTop: -30,
      }}
    >
      {/* Actual table shape - centered in the padded container */}
      <div
        className={`absolute ${
          isDragging ? '' : 'transition-shadow transition-transform'
        } ${
          moveMode ? 'cursor-grab' : 'cursor-pointer'
        } ${isDragging ? 'cursor-grabbing shadow-2xl scale-105' : ''} ${
          isSelected ? 'ring-2 ring-accent' : 'hover:ring-2 hover:ring-space-500'
        }`}
        style={{
          left: 30,
          top: 30,
          width: table.width,
          height: table.height,
          transform: `rotate(${table.rotation}deg)`,
        }}
        onClick={onClick}
        onMouseDown={handleMouseDown}
      >
        {/* Table Surface */}
        <div
          className={`w-full h-full flex flex-col items-center justify-center ${
            table.table_type === 'round' ? 'rounded-full' :
            table.table_type === 'square' ? 'rounded-lg' : 'rounded-lg'
          }`}
          style={{ backgroundColor: table.color + 'cc' }}
        >
          <span className="text-sm font-medium text-space-900 select-none">{table.name}</span>
          <span className="text-xs text-space-700 select-none">
            {table.assigned_count}/{table.capacity}
          </span>
        </div>

        {/* Delete button when selected */}
        {isSelected && !moveMode && (
          <button
            onClick={(e) => {
              e.stopPropagation();
              onDelete();
            }}
            className="absolute -top-2 -right-2 p-1 bg-red-500 hover:bg-red-600 text-white rounded-full z-20"
          >
            <Trash2 size={12} />
          </button>
        )}

        {/* Custom position indicator */}
        {hasCustomPositions && (
          <div className="absolute -top-1 -left-1 w-3 h-3 bg-yellow-400 rounded-full" title="Has custom seat positions" />
        )}
      </div>

      {/* Seats visualization - relative to padded container */}
      {showSeats && !isDragging && (
        <div
          style={{
            position: 'absolute',
            left: 30,
            top: 30,
            width: table.width,
            height: table.height,
          }}
        >
          <SeatVisualizer
            table={table}
            onSeatDragEnd={handleSeatDragEnd}
            onSeatClick={onSeatClick}
            selectedSeatNumber={selectedSeatNumber}
            disabled={moveMode}
          />
        </div>
      )}
    </div>
  );
}

// Table Details Panel
function TableDetailsPanel({
  table,
  eventPlanId: _eventPlanId,
  planId: _planId,
  onCheckIn,
  onRemoveAssignment,
  onAddAssignment,
  onResetPositions,
}: {
  table?: SeatTable;
  eventPlanId: string;
  planId: string;
  onCheckIn: (assignmentId: string) => void;
  onRemoveAssignment: (assignmentId: string) => void;
  onAddAssignment: () => void;
  onResetPositions?: () => void;
}) {
  // eventPlanId and planId are available for future API calls within this component
  void _eventPlanId;
  void _planId;
  if (!table) return null;

  const hasCustomPositions = !!table.custom_seat_positions &&
    Object.keys(table.custom_seat_positions).length > 0;

  return (
    <div className="p-4">
      <div className="flex items-center justify-between mb-4">
        <h3 className="text-lg font-semibold">{table.name}</h3>
        <span className="text-sm text-space-400">
          {table.assigned_count}/{table.capacity} seats
        </span>
      </div>

      <div className="flex items-center gap-2 mb-4">
        <span className="text-xs px-2 py-1 bg-space-700 rounded">
          {TABLE_TYPE_LABELS[table.table_type]}
        </span>
        {table.table_number && (
          <span className="text-xs px-2 py-1 bg-space-700 rounded">
            Table #{table.table_number}
          </span>
        )}
      </div>

      <button
        onClick={onAddAssignment}
        disabled={table.assigned_count >= table.capacity}
        className="w-full px-3 py-2 bg-accent hover:bg-accent-dark disabled:bg-space-700 disabled:text-space-500 text-white rounded-lg text-sm flex items-center justify-center gap-2 transition-colors mb-2"
      >
        <UserPlus size={16} />
        Assign Guest
      </button>

      {/* Reset Positions Button */}
      {hasCustomPositions && onResetPositions && (
        <button
          onClick={onResetPositions}
          className="w-full px-3 py-2 bg-space-700 hover:bg-space-600 text-space-300 rounded-lg text-sm flex items-center justify-center gap-2 transition-colors mb-4"
          title="Reset all seats to their default positions"
        >
          <RotateCcw size={16} />
          Reset Seat Positions
        </button>
      )}

      {!hasCustomPositions && <div className="mb-4" />}

      {/* Assigned Guests */}
      <h4 className="text-sm font-medium mb-2">Assigned Guests</h4>
      <div className="space-y-2">
        {table.assignments?.map((assignment) => (
          <div
            key={assignment.record_id}
            className="p-3 bg-space-800 rounded-lg border border-space-700"
          >
            <div className="flex items-center justify-between mb-1">
              <span className="text-sm font-medium">{assignment.display_name}</span>
              <span className="text-xs text-space-400">Seat {assignment.seat_number}</span>
            </div>

            <div className="flex items-center gap-2 mb-2">
              <span
                className={`text-xs px-2 py-0.5 rounded ${
                  RSVP_STATUS_INFO[assignment.rsvp_status].bgColor
                }`}
                style={{ color: RSVP_STATUS_INFO[assignment.rsvp_status].color }}
              >
                {RSVP_STATUS_INFO[assignment.rsvp_status].label}
              </span>
              {assignment.checked_in && (
                <span className="text-xs px-2 py-0.5 bg-green-500/20 text-green-400 rounded">
                  Checked In
                </span>
              )}
            </div>

            <div className="flex items-center gap-2">
              {!assignment.checked_in ? (
                <button
                  onClick={() => onCheckIn(assignment.record_id)}
                  className="px-2 py-1 bg-green-600 hover:bg-green-500 text-white text-xs rounded flex items-center gap-1"
                >
                  <CheckCircle2 size={12} />
                  Check In
                </button>
              ) : (
                <span className="text-xs text-green-400 flex items-center gap-1">
                  <CheckCircle2 size={12} />
                  Checked in
                </span>
              )}
              <button
                onClick={() => onRemoveAssignment(assignment.record_id)}
                className="px-2 py-1 bg-red-600/20 hover:bg-red-600/40 text-red-400 text-xs rounded flex items-center gap-1"
              >
                <X size={12} />
                Remove
              </button>
            </div>
          </div>
        ))}

        {(!table.assignments || table.assignments.length === 0) && (
          <div className="text-center py-4 text-space-400 text-sm">
            No guests assigned to this table
          </div>
        )}
      </div>
    </div>
  );
}

// Create Seat Plan Modal
function CreateSeatPlanModal({
  onClose,
  onCreate,
}: {
  onClose: () => void;
  onCreate: (name: string, layoutType: LayoutType) => void;
}) {
  const [name, setName] = useState('');
  const [layoutType, setLayoutType] = useState<LayoutType>('banquet');

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (name.trim()) {
      onCreate(name.trim(), layoutType);
    }
  };

  return (
    <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
      <div className="bg-space-800 rounded-xl p-6 w-full max-w-md border border-space-700">
        <h3 className="text-xl font-semibold mb-4">Create Seat Plan</h3>

        <form onSubmit={handleSubmit}>
          <div className="mb-4">
            <label className="block text-sm font-medium mb-2">Name</label>
            <input
              type="text"
              value={name}
              onChange={(e) => setName(e.target.value)}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
              placeholder="e.g., Main Floor Plan"
              autoFocus
            />
          </div>

          <div className="mb-6">
            <label className="block text-sm font-medium mb-2">Layout Type</label>
            <select
              value={layoutType}
              onChange={(e) => setLayoutType(e.target.value as LayoutType)}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
            >
              {Object.entries(LAYOUT_TYPE_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>

          <div className="flex justify-end gap-3">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 bg-space-700 hover:bg-space-600 rounded-lg transition-colors"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={!name.trim()}
              className="px-4 py-2 bg-accent hover:bg-accent-dark disabled:bg-space-700 disabled:text-space-500 text-white rounded-lg transition-colors"
            >
              Create
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

// Add Table Modal
function AddTableModal({
  onClose,
  onAdd,
}: {
  onClose: () => void;
  onAdd: (name: string, tableType: TableType, capacity: number) => void;
}) {
  const [name, setName] = useState('');
  const [tableType, setTableType] = useState<TableType>('round');
  const [capacity, setCapacity] = useState(8);

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (name.trim()) {
      onAdd(name.trim(), tableType, capacity);
    }
  };

  return (
    <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
      <div className="bg-space-800 rounded-xl p-6 w-full max-w-md border border-space-700">
        <h3 className="text-xl font-semibold mb-4">Add Table</h3>

        <form onSubmit={handleSubmit}>
          <div className="mb-4">
            <label className="block text-sm font-medium mb-2">Table Name</label>
            <input
              type="text"
              value={name}
              onChange={(e) => setName(e.target.value)}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
              placeholder="e.g., Table 1"
              autoFocus
            />
          </div>

          <div className="mb-4">
            <label className="block text-sm font-medium mb-2">Table Type</label>
            <select
              value={tableType}
              onChange={(e) => setTableType(e.target.value as TableType)}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
            >
              {Object.entries(TABLE_TYPE_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </select>
          </div>

          <div className="mb-6">
            <label className="block text-sm font-medium mb-2">Capacity</label>
            <input
              type="number"
              value={capacity}
              onChange={(e) => setCapacity(parseInt(e.target.value) || 8)}
              min={1}
              max={50}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
            />
          </div>

          <div className="flex justify-end gap-3">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 bg-space-700 hover:bg-space-600 rounded-lg transition-colors"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={!name.trim()}
              className="px-4 py-2 bg-accent hover:bg-accent-dark disabled:bg-space-700 disabled:text-space-500 text-white rounded-lg transition-colors"
            >
              Add Table
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

// Assign Guest Modal
function AssignGuestModal({
  eventPlanId,
  planId,
  tableId,
  table,
  onClose,
}: {
  eventPlanId: string;
  planId: string;
  tableId: string;
  table?: SeatTable;
  onClose: () => void;
}) {
  const { addAssignment } = useEventPlanningStore();
  const [guestName, setGuestName] = useState('');
  const [guestEmail, setGuestEmail] = useState('');
  const [seatNumber, setSeatNumber] = useState(1);
  const [loading, setLoading] = useState(false);

  // Find next available seat
  useEffect(() => {
    if (table && table.assignments) {
      const usedSeats = table.assignments.map((a) => a.seat_number);
      for (let i = 1; i <= table.capacity; i++) {
        if (!usedSeats.includes(i)) {
          // eslint-disable-next-line react-hooks/set-state-in-effect
          setSeatNumber(i);
          break;
        }
      }
    }
  }, [table]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!guestName.trim()) return;

    setLoading(true);
    // never rejects: on failure the store shows why and returns null, and the dialog stays open
    const assignment = await addAssignment(eventPlanId, planId, {
      seat_table_id: tableId,
      guest_name: guestName.trim(),
      guest_email: guestEmail.trim() || undefined, // create only: missing = no email
      seat_number: seatNumber,
    });
    setLoading(false);
    if (assignment) {
      onClose();
    }
  };

  const availableSeats = useMemo(() => {
    if (!table) return [];
    const usedSeats = table.assignments?.map((a) => a.seat_number) || [];
    return Array.from({ length: table.capacity }, (_, i) => i + 1).filter(
      (n) => !usedSeats.includes(n)
    );
  }, [table]);

  return (
    <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
      <div className="bg-space-800 rounded-xl p-6 w-full max-w-md border border-space-700">
        <h3 className="text-xl font-semibold mb-4">Assign Guest to {table?.name}</h3>

        <form onSubmit={(e) => void handleSubmit(e)}>
          <div className="mb-4">
            <label className="block text-sm font-medium mb-2">Guest Name</label>
            <input
              type="text"
              value={guestName}
              onChange={(e) => setGuestName(e.target.value)}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
              placeholder="Enter guest name"
              autoFocus
            />
          </div>

          <div className="mb-4">
            <label className="block text-sm font-medium mb-2">Email (optional)</label>
            <input
              type="email"
              value={guestEmail}
              onChange={(e) => setGuestEmail(e.target.value)}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
              placeholder="guest@example.com"
            />
          </div>

          <div className="mb-6">
            <label className="block text-sm font-medium mb-2">Seat Number</label>
            <select
              value={seatNumber}
              onChange={(e) => setSeatNumber(parseInt(e.target.value))}
              className="w-full px-3 py-2 bg-space-700 border border-space-600 rounded-lg focus:outline-none focus:ring-2 focus:ring-accent"
            >
              {availableSeats.map((num) => (
                <option key={num} value={num}>
                  Seat {num}
                </option>
              ))}
            </select>
          </div>

          <div className="flex justify-end gap-3">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 bg-space-700 hover:bg-space-600 rounded-lg transition-colors"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={!guestName.trim() || loading}
              className="px-4 py-2 bg-accent hover:bg-accent-dark disabled:bg-space-700 disabled:text-space-500 text-white rounded-lg transition-colors"
            >
              {loading ? 'Assigning...' : 'Assign'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
