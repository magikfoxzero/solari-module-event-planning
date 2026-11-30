import { useEffect, useMemo, useState } from 'react';
import { LoadingRocket } from '@/components/common/LoadingRocket';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import type { CalendarEvent, CalendarDay, RecurrenceType, RecurringPattern, RecurringPatternCreateInput } from '@/modules/event-planning/types';
import { DAY_LABELS, RECURRENCE_TYPE_LABELS } from '@/modules/event-planning/types';
// Calendar days are local dates: Date.toISOString().split('T')[0] gave the UTC date, the next
// day for any time after 18:00/19:00 in Chicago (week columns, day keys, "today" defaults).
import { localDateString, parseDateInput, toDateInput } from '@/utils/datetimeLocal';
import { DATE_INPUT_MAX } from '@/utils/dateInputLimits';
import {
  ChevronLeft,
  ChevronRight,
  Calendar,
  LayoutList,
  LayoutGrid,
  Plus,
  X,
  Repeat,
  Trash2,
  Pencil,
} from 'lucide-react';

interface CalendarViewProps {
  eventPlanId: string;
}

export function CalendarView({ eventPlanId }: CalendarViewProps) {
  const {
    calendarViewType,
    calendarMonthData,
    calendarLoading,
    calendarDate,
    setCalendarViewType,
    navigateCalendar,
    fetchCalendarMonth,
    recurringPatterns,
    fetchRecurringPatterns,
    createRecurringPattern,
    deleteRecurringPattern,
    updateRecurringPattern,
  } = useEventPlanningStore();

  const [showAddEventModal, setShowAddEventModal] = useState(false);
  const [selectedDate, setSelectedDate] = useState<string | null>(null);
  const [selectedEvent, setSelectedEvent] = useState<CalendarEvent | null>(null);

  // Fetch calendar data when date changes
  useEffect(() => {
    const year = calendarDate.getFullYear();
    const month = calendarDate.getMonth() + 1;
    void fetchCalendarMonth(eventPlanId, year, month); // catches its own errors
  }, [eventPlanId, calendarDate, fetchCalendarMonth]);

  // The stored patterns: an event is edited as its series (see AddEventModal)
  useEffect(() => {
    void fetchRecurringPatterns(eventPlanId); // catches its own errors
  }, [eventPlanId, fetchRecurringPatterns]);

  const selectedPattern = selectedEvent?.pattern_id
    ? recurringPatterns.find((p) => p.record_id === selectedEvent.pattern_id) ?? null
    : null;

  const currentMonthYear = useMemo(() => {
    return calendarDate.toLocaleDateString('en-US', {
      month: 'long',
      year: 'numeric',
    });
  }, [calendarDate]);

  const goToToday = () => {
    useEventPlanningStore.getState().setCalendarDate(new Date());
  };

  const handleAddEvent = (date?: string) => {
    setSelectedDate(date || localDateString());
    setSelectedEvent(null);
    setShowAddEventModal(true);
  };

  const handleEventClick = (event: CalendarEvent) => {
    setSelectedEvent(event);
    setShowAddEventModal(true);
  };

  // The store shows a failure itself and returns null / false: the dialog then stays open with
  // the input (it closed as if the change had been made, with no word).
  const handleCreateEvent = async (data: RecurringPatternCreateInput) => {
    if (!(await createRecurringPattern(eventPlanId, data))) return;
    setShowAddEventModal(false);
    refreshCalendar();
  };

  const handleDeleteEvent = async (event: CalendarEvent) => {
    // Only recurring events can be deleted (they have pattern_id)
    if (event.type !== 'recurring' || !event.pattern_id) {
      return;
    }
    if (!(await deleteRecurringPattern(eventPlanId, event.pattern_id))) return;
    setShowAddEventModal(false);
    setSelectedEvent(null);
    refreshCalendar();
  };

  const handleUpdateEvent = async (event: CalendarEvent, data: Partial<RecurringPatternCreateInput>) => {
    // Only recurring events can be updated
    if (event.type !== 'recurring' || !event.pattern_id) {
      return;
    }
    if (!(await updateRecurringPattern(eventPlanId, event.pattern_id, data))) return;
    setShowAddEventModal(false);
    setSelectedEvent(null);
    refreshCalendar();
  };

  const handleMoveEvent = async (event: CalendarEvent, newDate: string) => {
    // Only recurring events can be moved
    if (event.type !== 'recurring' || !event.pattern_id) {
      return;
    }
    // on failure the event stays on its day and the store says why
    if (await updateRecurringPattern(eventPlanId, event.pattern_id, { start_date: newDate })) {
      refreshCalendar();
    }
  };

  const refreshCalendar = () => {
    const year = calendarDate.getFullYear();
    const month = calendarDate.getMonth() + 1;
    void fetchCalendarMonth(eventPlanId, year, month); // catches its own errors
  };

  if (calendarLoading && !calendarMonthData) {
    return (
      <div className="h-full flex items-center justify-center">
        <LoadingRocket text="Loading calendar..." />
      </div>
    );
  }

  return (
    <div className="h-full flex flex-col bg-space-900">
      {/* Calendar Header */}
      <div className="flex-shrink-0 p-4 border-b border-space-700">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-4">
            <button
              onClick={() => navigateCalendar('prev')}
              className="p-2 hover:bg-space-700 rounded-lg transition-colors"
            >
              <ChevronLeft size={20} />
            </button>
            <h2 className="text-xl font-semibold min-w-[200px] text-center">
              {currentMonthYear}
            </h2>
            <button
              onClick={() => navigateCalendar('next')}
              className="p-2 hover:bg-space-700 rounded-lg transition-colors"
            >
              <ChevronRight size={20} />
            </button>
            <button
              onClick={goToToday}
              className="px-3 py-1.5 bg-space-700 hover:bg-space-600 rounded-lg text-sm transition-colors"
            >
              Today
            </button>
            <button
              onClick={() => handleAddEvent()}
              className="px-3 py-1.5 bg-accent hover:bg-accent-dark text-white rounded-lg text-sm flex items-center gap-2 transition-colors"
            >
              <Plus size={16} />
              Add Event
            </button>
          </div>

          {/* View Type Toggle */}
          <div className="flex items-center bg-space-700 rounded-lg p-1">
            <button
              onClick={() => setCalendarViewType('month')}
              className={`px-3 py-1.5 rounded-md text-sm flex items-center gap-2 transition-colors ${
                calendarViewType === 'month'
                  ? 'bg-accent text-white'
                  : 'text-space-300 hover:text-white hover:bg-space-600'
              }`}
            >
              <LayoutGrid size={16} />
              Month
            </button>
            <button
              onClick={() => setCalendarViewType('week')}
              className={`px-3 py-1.5 rounded-md text-sm flex items-center gap-2 transition-colors ${
                calendarViewType === 'week'
                  ? 'bg-accent text-white'
                  : 'text-space-300 hover:text-white hover:bg-space-600'
              }`}
            >
              <LayoutList size={16} />
              Week
            </button>
            <button
              onClick={() => setCalendarViewType('day')}
              className={`px-3 py-1.5 rounded-md text-sm flex items-center gap-2 transition-colors ${
                calendarViewType === 'day'
                  ? 'bg-accent text-white'
                  : 'text-space-300 hover:text-white hover:bg-space-600'
              }`}
            >
              <Calendar size={16} />
              Day
            </button>
          </div>
        </div>
      </div>

      {/* Calendar Grid */}
      <div className="flex-1 overflow-auto p-4">
        {calendarViewType === 'month' && calendarMonthData && (
          <MonthView
            weeks={calendarMonthData.weeks}
            onAddEvent={handleAddEvent}
            onEventClick={handleEventClick}
            onMoveEvent={(event, newDate) => void handleMoveEvent(event, newDate)}
          />
        )}
        {calendarViewType === 'week' && (
          <WeekView
            date={calendarDate}
            eventPlanId={eventPlanId}
            onAddEvent={handleAddEvent}
            onEventClick={handleEventClick}
          />
        )}
        {calendarViewType === 'day' && (
          <DayView
            date={calendarDate}
            eventPlanId={eventPlanId}
            onAddEvent={handleAddEvent}
            onEventClick={handleEventClick}
          />
        )}
      </div>

      {/* Add/Edit Event Modal */}
      {showAddEventModal && (
        <AddEventModal
          selectedDate={selectedDate}
          selectedEvent={selectedEvent}
          pattern={selectedPattern}
          onClose={() => setShowAddEventModal(false)}
          onCreate={handleCreateEvent}
          onUpdate={handleUpdateEvent}
          onDelete={handleDeleteEvent}
        />
      )}
    </div>
  );
}

// Month View Component
function MonthView({
  weeks,
  onAddEvent,
  onEventClick,
  onMoveEvent,
}: {
  weeks: CalendarDay[][];
  onAddEvent: (date: string) => void;
  onEventClick: (event: CalendarEvent) => void;
  onMoveEvent: (event: CalendarEvent, newDate: string) => void;
}) {
  return (
    <div className="h-full flex flex-col">
      {/* Day headers */}
      <div className="grid grid-cols-7 gap-1 mb-2">
        {DAY_LABELS.map((day) => (
          <div
            key={day}
            className="text-center text-sm font-medium text-space-400 py-2"
          >
            {day}
          </div>
        ))}
      </div>

      {/* Calendar grid */}
      <div className="flex-1 grid grid-rows-6 gap-1">
        {weeks.map((week, weekIndex) => (
          <div key={weekIndex} className="grid grid-cols-7 gap-1 min-h-[100px]">
            {week.map((day) => (
              <CalendarDayCell
                key={day.date}
                day={day}
                onAddEvent={onAddEvent}
                onEventClick={onEventClick}
                onMoveEvent={onMoveEvent}
              />
            ))}
          </div>
        ))}
      </div>
    </div>
  );
}

// Calendar Day Cell
function CalendarDayCell({
  day,
  onAddEvent,
  onEventClick,
  onMoveEvent,
}: {
  day: CalendarDay;
  onAddEvent: (date: string) => void;
  onEventClick: (event: CalendarEvent) => void;
  onMoveEvent: (event: CalendarEvent, newDate: string) => void;
}) {
  const [isDragOver, setIsDragOver] = useState(false);
  // the service's is_today is today in UTC (tomorrow every evening in the Americas)
  const isToday = day.date === localDateString();

  const handleDragOver = (e: React.DragEvent) => {
    e.preventDefault();
    setIsDragOver(true);
  };

  const handleDragLeave = () => {
    setIsDragOver(false);
  };

  const handleDrop = (e: React.DragEvent) => {
    e.preventDefault();
    setIsDragOver(false);

    const eventData = e.dataTransfer.getData('application/json');
    if (eventData) {
      try {
        const event = JSON.parse(eventData) as CalendarEvent;
        // Only move recurring events
        if (event.type === 'recurring' && event.pattern_id) {
          onMoveEvent(event, day.date);
        }
      } catch {
        // Ignore parse errors
      }
    }
  };

  return (
    <div
      className={`
        p-2 rounded-lg border transition-colors cursor-pointer group relative
        ${day.is_current_month ? 'bg-space-800 border-space-700' : 'bg-space-900/50 border-space-800'}
        ${isToday ? 'ring-2 ring-accent border-accent' : ''}
        ${day.is_weekend && day.is_current_month ? 'bg-space-800/50' : ''}
        ${isDragOver ? 'border-accent bg-accent/10' : 'hover:border-space-500'}
      `}
      onClick={() => onAddEvent(day.date)}
      onDragOver={handleDragOver}
      onDragLeave={handleDragLeave}
      onDrop={handleDrop}
    >
      <div className="flex items-center justify-between mb-1">
        <span
          className={`
            text-sm font-medium
            ${isToday ? 'text-accent' : day.is_current_month ? 'text-space-200' : 'text-space-500'}
          `}
        >
          {day.day}
        </span>
        <button
          onClick={(e) => {
            e.stopPropagation();
            onAddEvent(day.date);
          }}
          className="opacity-0 group-hover:opacity-100 p-0.5 hover:bg-space-600 rounded transition-opacity"
          title="Add event"
        >
          <Plus size={14} className="text-space-400" />
        </button>
      </div>

      {/* Events */}
      <div className="space-y-1">
        {day.events.slice(0, 3).map((event) => (
          <CalendarEventItem
            key={event.id}
            event={event}
            compact
            onClick={() => onEventClick(event)}
            draggable={event.type === 'recurring'}
          />
        ))}
        {day.events.length > 3 && (
          <div className="text-xs text-space-400 text-center">
            +{day.events.length - 3} more
          </div>
        )}
      </div>
    </div>
  );
}

// Week View Component
function WeekView({
  date,
  eventPlanId,
  onAddEvent,
  onEventClick,
}: {
  date: Date;
  eventPlanId: string;
  onAddEvent: (date: string) => void;
  onEventClick: (event: CalendarEvent) => void;
}) {
  const { calendarEvents, fetchCalendarEvents, calendarLoading } = useEventPlanningStore();

  useEffect(() => {
    const startOfWeek = new Date(date);
    startOfWeek.setDate(date.getDate() - date.getDay());
    const endOfWeek = new Date(startOfWeek);
    endOfWeek.setDate(endOfWeek.getDate() + 6);

    void fetchCalendarEvents( // catches its own errors
      eventPlanId,
      localDateString(startOfWeek),
      localDateString(endOfWeek)
    );
  }, [date, eventPlanId, fetchCalendarEvents]);

  // Group events by date
  const eventsByDate = useMemo(() => {
    const grouped: Record<string, CalendarEvent[]> = {};
    calendarEvents.forEach((event) => {
      // Handle both "2026-01-08T00:00:00" (ISO) and "2026-01-08 00:00:00" (backend) formats
      const dateKey = event.start_date.substring(0, 10);
      if (!grouped[dateKey]) {
        grouped[dateKey] = [];
      }
      grouped[dateKey].push(event);
    });
    return grouped;
  }, [calendarEvents]);

  // Get week days
  const weekDays = useMemo(() => {
    const days: Date[] = [];
    const startOfWeek = new Date(date);
    startOfWeek.setDate(date.getDate() - date.getDay());

    for (let i = 0; i < 7; i++) {
      const day = new Date(startOfWeek);
      day.setDate(day.getDate() + i);
      days.push(day);
    }
    return days;
  }, [date]);

  if (calendarLoading) {
    return (
      <div className="h-full flex items-center justify-center">
        <LoadingRocket text="Loading week..." />
      </div>
    );
  }

  return (
    <div className="h-full">
      <div className="grid grid-cols-7 gap-2 h-full">
        {weekDays.map((day) => {
          const dateKey = localDateString(day);
          const dayEvents = eventsByDate[dateKey] || [];
          const isToday = new Date().toDateString() === day.toDateString();

          return (
            <div
              key={dateKey}
              className={`
                flex flex-col rounded-lg border p-3 cursor-pointer group
                ${isToday ? 'ring-2 ring-accent border-accent bg-space-800' : 'border-space-700 bg-space-800/50'}
                hover:border-space-500
              `}
              onClick={() => onAddEvent(dateKey)}
            >
              <div className="text-center mb-2 flex items-center justify-between">
                <div className="flex-1">
                  <div className="text-xs text-space-400">{DAY_LABELS[day.getDay()]}</div>
                  <div className={`text-lg font-semibold ${isToday ? 'text-accent' : 'text-space-200'}`}>
                    {day.getDate()}
                  </div>
                </div>
                <button
                  onClick={(e) => {
                    e.stopPropagation();
                    onAddEvent(dateKey);
                  }}
                  className="opacity-0 group-hover:opacity-100 p-1 hover:bg-space-600 rounded transition-opacity"
                  title="Add event"
                >
                  <Plus size={14} className="text-space-400" />
                </button>
              </div>
              <div className="flex-1 space-y-1 overflow-auto">
                {dayEvents.map((event) => (
                  <CalendarEventItem
                    key={event.id}
                    event={event}
                    onClick={() => onEventClick(event)}
                  />
                ))}
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}

// Day View Component
function DayView({
  date,
  eventPlanId,
  onAddEvent,
  onEventClick,
}: {
  date: Date;
  eventPlanId: string;
  onAddEvent: (date: string) => void;
  onEventClick: (event: CalendarEvent) => void;
}) {
  const { calendarEvents, fetchCalendarEvents, calendarLoading } = useEventPlanningStore();

  useEffect(() => {
    const dateStr = localDateString(date);
    void fetchCalendarEvents(eventPlanId, dateStr, dateStr); // catches its own errors
  }, [date, eventPlanId, fetchCalendarEvents]);

  if (calendarLoading) {
    return (
      <div className="h-full flex items-center justify-center">
        <LoadingRocket text="Loading day..." />
      </div>
    );
  }

  const formattedDate = date.toLocaleDateString('en-US', {
    weekday: 'long',
    month: 'long',
    day: 'numeric',
    year: 'numeric',
  });

  const dateKey = localDateString(date);

  return (
    <div className="max-w-3xl mx-auto">
      <div className="text-center mb-6">
        <h3 className="text-2xl font-semibold text-space-100">{formattedDate}</h3>
        <p className="text-space-400">
          {calendarEvents.length} event{calendarEvents.length !== 1 ? 's' : ''}
        </p>
      </div>

      {calendarEvents.length === 0 ? (
        <div
          className="text-center py-12 text-space-400 cursor-pointer hover:bg-space-800/50 rounded-xl transition-colors"
          onClick={() => onAddEvent(dateKey)}
        >
          <Calendar size={48} className="mx-auto mb-4 opacity-30" />
          <p>No events scheduled for this day</p>
          <button className="mt-4 px-4 py-2 bg-accent hover:bg-accent-dark text-white rounded-lg text-sm flex items-center gap-2 mx-auto transition-colors">
            <Plus size={16} />
            Add Event
          </button>
        </div>
      ) : (
        <div className="space-y-3">
          {calendarEvents.map((event) => (
            <CalendarEventItem
              key={event.id}
              event={event}
              detailed
              onClick={() => onEventClick(event)}
            />
          ))}
          <button
            onClick={() => onAddEvent(dateKey)}
            className="w-full py-3 border-2 border-dashed border-space-600 hover:border-space-500 rounded-lg text-space-400 hover:text-space-300 flex items-center justify-center gap-2 transition-colors"
          >
            <Plus size={16} />
            Add Event
          </button>
        </div>
      )}
    </div>
  );
}

// Calendar Event Item
function CalendarEventItem({
  event,
  compact = false,
  detailed = false,
  onClick,
  draggable = false,
}: {
  event: CalendarEvent;
  compact?: boolean;
  detailed?: boolean;
  onClick?: () => void;
  draggable?: boolean;
}) {
  const handleClick = (e: React.MouseEvent) => {
    e.stopPropagation();
    onClick?.();
  };

  const handleDragStart = (e: React.DragEvent) => {
    e.stopPropagation();
    e.dataTransfer.setData('application/json', JSON.stringify(event));
    e.dataTransfer.effectAllowed = 'move';
  };

  if (compact) {
    return (
      <div
        className={`text-xs px-2 py-1 rounded truncate hover:opacity-80 transition-opacity ${
          draggable ? 'cursor-grab active:cursor-grabbing' : 'cursor-pointer'
        }`}
        style={{ backgroundColor: event.color + '33', color: event.color }}
        title={draggable ? `${event.title} (drag to move)` : event.title}
        onClick={handleClick}
        draggable={draggable}
        onDragStart={handleDragStart}
      >
        {event.title}
      </div>
    );
  }

  if (detailed) {
    return (
      <div
        className="p-4 rounded-lg border cursor-pointer hover:border-space-500 transition-colors"
        style={{
          borderColor: event.color + '66',
          backgroundColor: event.color + '11',
        }}
        onClick={handleClick}
      >
        <div className="flex items-start gap-3">
          <div
            className="w-1 h-full min-h-[60px] rounded-full"
            style={{ backgroundColor: event.color }}
          />
          <div className="flex-1">
            <h4 className="font-medium text-space-100 mb-1">{event.title}</h4>
            {event.description && (
              <p className="text-sm text-space-400 mb-2">{event.description}</p>
            )}
            <div className="flex flex-wrap gap-2 text-xs text-space-400">
              {event.metadata.venue && <span>{event.metadata.venue}</span>}
              {event.is_recurring && (
                <span className="px-2 py-0.5 bg-purple-500/20 text-purple-400 rounded">
                  Recurring
                </span>
              )}
              <span className="px-2 py-0.5 bg-space-700 rounded capitalize">
                {event.entity_type.replace('_', ' ')}
              </span>
            </div>
          </div>
        </div>
      </div>
    );
  }

  return (
    <div
      className="text-xs px-2 py-1.5 rounded cursor-pointer hover:opacity-80 transition-opacity"
      style={{ backgroundColor: event.color + '33', color: event.color }}
      title={event.title}
      onClick={handleClick}
    >
      <div className="font-medium truncate">{event.title}</div>
      {event.metadata.venue && (
        <div className="text-[10px] opacity-70 truncate">{event.metadata.venue}</div>
      )}
    </div>
  );
}

// Add Event Modal
function AddEventModal({
  selectedDate,
  selectedEvent,
  pattern,
  onClose,
  onCreate,
  onUpdate,
  onDelete,
}: {
  selectedDate: string | null;
  selectedEvent: CalendarEvent | null;
  /** selectedEvent's stored series (null until the patterns have loaded) */
  pattern: RecurringPattern | null;
  onClose: () => void;
  onCreate: (data: RecurringPatternCreateInput) => Promise<void>;
  onUpdate: (event: CalendarEvent, data: Partial<RecurringPatternCreateInput>) => Promise<void>;
  onDelete: (event: CalendarEvent) => Promise<void>;
}) {
  // A new event starts on the clicked day (an existing one: startEditing)
  const initialDate = selectedDate || localDateString();

  const [title, setTitle] = useState('');
  const [description, setDescription] = useState('');
  const [startDate, setStartDate] = useState(initialDate);
  const [endDate, setEndDate] = useState(initialDate);
  const [startTime, setStartTime] = useState('09:00');
  const [endTime, setEndTime] = useState('10:00');
  const [allDay, setAllDay] = useState(false);
  const [isRecurring, setIsRecurring] = useState(false);
  const [recurrenceType, setRecurrenceType] = useState<Exclude<RecurrenceType, 'none'>>('weekly');
  const [recurrenceInterval, setRecurrenceInterval] = useState(1);
  const [recurrenceEndDate, setRecurrenceEndDate] = useState('');
  const [saving, setSaving] = useState(false);
  const [deleting, setDeleting] = useState(false);
  const [showDeleteConfirm, setShowDeleteConfirm] = useState(false);
  const [isEditMode, setIsEditMode] = useState(false);

  const isViewingEvent = !!selectedEvent && !isEditMode;
  // Saving rewrites the whole series, so the form starts from the stored pattern. It started
  // from the clicked occurrence, which carries only its own date (all_day, no end, no interval,
  // no times): saving moved the series start to that occurrence, reset "every 2 weeks" to 1 and
  // the times to 09:00-10:00, and "Until" always read empty (so a stored end date could be
  // neither seen nor cleared).
  const canEdit = selectedEvent?.type === 'recurring' && !!pattern;
  const canDelete = selectedEvent?.type === 'recurring' && !!selectedEvent.pattern_id;

  const startEditing = () => {
    if (!pattern) return;
    const template = pattern.event_template ?? {};
    const type = pattern.recurrence_type;
    // the API's date casts come back as midnight UTC ('2026-12-01T00:00:00.000000Z')
    const start = toDateInput(pattern.start_date) || toDateInput(selectedEvent?.start_date) || initialDate;
    const end = toDateInput(pattern.end_date);
    setTitle(template.title || pattern.name);
    setDescription(template.description || '');
    setStartDate(start);
    setEndDate((type === 'none' && end) || start);
    setStartTime(template.start_time?.slice(0, 5) || '09:00');
    setEndTime(template.end_time?.slice(0, 5) || '10:00');
    setAllDay(!template.start_time);
    setIsRecurring(type !== 'none');
    if (type !== 'none') setRecurrenceType(type);
    setRecurrenceInterval(pattern.interval_value || 1);
    setRecurrenceEndDate(type !== 'none' ? end : '');
    setIsEditMode(true);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!title.trim()) return;

    setSaving(true);
    try {
      const data: RecurringPatternCreateInput = {
        name: title.trim(),
        recurrence_type: isRecurring ? recurrenceType : 'none',
        interval_value: isRecurring ? recurrenceInterval : 1,
        start_date: startDate,
        // Recurring: "Until" if set, else no end. On edit an empty "Until" is null: the form
        // shows the stored date, and the API keeps a missing field (`|| undefined` left a
        // cleared date in place). One-time: the end date (the start for a one-day event).
        end_date: isRecurring ? (recurrenceEndDate || (isEditMode ? null : undefined)) : endDate,
        event_template: {
          // the template is stored whole: on edit keep its fields the form does not show
          // (duration, location, tags...)
          ...(isEditMode ? (pattern?.event_template ?? {}) : {}),
          title: title.trim(),
          description: description.trim() || undefined,
          start_time: allDay ? undefined : startTime,
          end_time: allDay ? undefined : endTime,
          color: selectedEvent?.color || '#3b82f6',
        },
      };

      if (isEditMode && selectedEvent) {
        await onUpdate(selectedEvent, data);
      } else {
        await onCreate(data);
      }
    } finally {
      setSaving(false);
    }
  };

  const handleDelete = async () => {
    if (!selectedEvent || !canDelete) return;
    setDeleting(true);
    try {
      await onDelete(selectedEvent);
    } finally {
      setDeleting(false);
      setShowDeleteConfirm(false);
    }
  };

  return (
    <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50" onClick={onClose}>
      <div
        className="bg-space-800 rounded-xl shadow-xl w-full max-w-md mx-4 max-h-[90vh] overflow-auto"
        onClick={(e) => e.stopPropagation()}
      >
        {/* Header */}
        <div className="flex items-center justify-between p-4 border-b border-space-700">
          <h3 className="text-lg font-semibold">
            {isEditMode ? 'Edit Event' : isViewingEvent ? 'Event Details' : 'Add Event'}
          </h3>
          <div className="flex items-center gap-2">
            {canEdit && isViewingEvent && (
              <button
                onClick={startEditing}
                className="p-2 text-accent hover:bg-accent/20 rounded transition-colors"
                title="Edit event"
              >
                <Pencil size={18} />
              </button>
            )}
            {canDelete && (
              <button
                onClick={() => setShowDeleteConfirm(true)}
                className="p-2 text-red-400 hover:bg-red-500/20 rounded transition-colors"
                title="Delete event"
              >
                <Trash2 size={18} />
              </button>
            )}
            <button onClick={onClose} className="p-1 hover:bg-space-700 rounded transition-colors">
              <X size={20} />
            </button>
          </div>
        </div>

        {/* Delete Confirmation */}
        {showDeleteConfirm && (
          <div className="p-4 bg-red-500/10 border-b border-red-500/30">
            <p className="text-sm text-red-300 mb-3">
              Are you sure you want to delete this event? This will delete all occurrences.
            </p>
            <div className="flex gap-2">
              <button
                onClick={() => void handleDelete()}
                disabled={deleting}
                className="px-3 py-1.5 bg-red-500 hover:bg-red-600 text-white rounded text-sm disabled:opacity-50"
              >
                {deleting ? 'Deleting...' : 'Delete'}
              </button>
              <button
                onClick={() => setShowDeleteConfirm(false)}
                className="px-3 py-1.5 bg-space-700 hover:bg-space-600 rounded text-sm"
              >
                Cancel
              </button>
            </div>
          </div>
        )}

        {/* View Mode for Existing Events */}
        {isViewingEvent && selectedEvent && (
          <div className="p-4 space-y-4">
            <div>
              <h4 className="text-xl font-semibold text-space-100">{selectedEvent.title}</h4>
              {selectedEvent.description && (
                <p className="text-sm text-space-400 mt-2">{selectedEvent.description}</p>
              )}
            </div>

            <div className="space-y-2 text-sm">
              <div className="flex items-center gap-2 text-space-300">
                <Calendar size={16} className="text-space-500" />
                {/* a plan without a start time sends a bare 'YYYY-MM-DD', which new Date() reads as UTC midnight (the day before here) */}
                <span>{(parseDateInput(toDateInput(selectedEvent.start_date)) ?? new Date(selectedEvent.start_date)).toLocaleDateString('en-US', {
                  weekday: 'long',
                  year: 'numeric',
                  month: 'long',
                  day: 'numeric',
                })}</span>
              </div>
              {selectedEvent.is_recurring && (
                <div className="flex items-center gap-2 text-space-300">
                  <Repeat size={16} className="text-purple-400" />
                  <span className="text-purple-400">
                    Recurring ({selectedEvent.metadata?.recurrence_type || 'pattern'})
                  </span>
                </div>
              )}
              {selectedEvent.metadata?.venue && (
                <div className="text-space-400">
                  📍 {selectedEvent.metadata.venue}
                </div>
              )}
            </div>

            <div className="pt-4 border-t border-space-700 flex gap-2">
              {canEdit && (
                <button
                  onClick={startEditing}
                  className="flex-1 px-4 py-2 bg-accent hover:bg-accent-dark text-white rounded-lg transition-colors flex items-center justify-center gap-2"
                >
                  <Pencil size={16} />
                  Edit
                </button>
              )}
              <button
                onClick={onClose}
                className={`${canEdit ? 'flex-1' : 'w-full'} px-4 py-2 bg-space-700 hover:bg-space-600 rounded-lg transition-colors`}
              >
                Close
              </button>
            </div>
          </div>
        )}

        {/* Form for New/Edit Events */}
        {(!selectedEvent || isEditMode) && (
        <form onSubmit={(e) => void handleSubmit(e)} className="p-4 space-y-4">
          {/* Title */}
          <div>
            <label className="block text-sm font-medium text-space-300 mb-1">Title *</label>
            <input
              type="text"
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              className="w-full px-3 py-2 bg-space-900 border border-space-600 rounded-lg focus:outline-none focus:border-accent"
              placeholder="Event title"
              required
            />
          </div>

          {/* Description */}
          <div>
            <label className="block text-sm font-medium text-space-300 mb-1">Description</label>
            <textarea
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              className="w-full px-3 py-2 bg-space-900 border border-space-600 rounded-lg focus:outline-none focus:border-accent resize-none"
              placeholder="Event description"
              rows={2}
            />
          </div>

          {/* All Day Toggle */}
          <div className="flex items-center gap-2">
            <input
              type="checkbox"
              id="allDay"
              checked={allDay}
              onChange={(e) => setAllDay(e.target.checked)}
              className="rounded border-space-600 bg-space-900"
            />
            <label htmlFor="allDay" className="text-sm text-space-300">All day event</label>
          </div>

          {/* Start Date/Time */}
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-sm font-medium text-space-300 mb-1">Start Date</label>
              <input
                type="date"
                max={DATE_INPUT_MAX}
                value={startDate}
                onChange={(e) => setStartDate(e.target.value)}
                className="w-full px-3 py-2 bg-space-900 border border-space-600 rounded-lg focus:outline-none focus:border-accent"
              />
            </div>
            {!allDay && (
              <div>
                <label className="block text-sm font-medium text-space-300 mb-1">Start Time</label>
                <input
                  type="time"
                  value={startTime}
                  onChange={(e) => setStartTime(e.target.value)}
                  className="w-full px-3 py-2 bg-space-900 border border-space-600 rounded-lg focus:outline-none focus:border-accent"
                />
              </div>
            )}
          </div>

          {/* End Date/Time */}
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-sm font-medium text-space-300 mb-1">End Date</label>
              <input
                type="date"
                max={DATE_INPUT_MAX}
                value={endDate}
                onChange={(e) => setEndDate(e.target.value)}
                className="w-full px-3 py-2 bg-space-900 border border-space-600 rounded-lg focus:outline-none focus:border-accent"
              />
            </div>
            {!allDay && (
              <div>
                <label className="block text-sm font-medium text-space-300 mb-1">End Time</label>
                <input
                  type="time"
                  value={endTime}
                  onChange={(e) => setEndTime(e.target.value)}
                  className="w-full px-3 py-2 bg-space-900 border border-space-600 rounded-lg focus:outline-none focus:border-accent"
                />
              </div>
            )}
          </div>

          {/* Recurring Toggle */}
          <div className="border-t border-space-700 pt-4">
            <div className="flex items-center gap-2 mb-3">
              <input
                type="checkbox"
                id="recurring"
                checked={isRecurring}
                onChange={(e) => setIsRecurring(e.target.checked)}
                className="rounded border-space-600 bg-space-900"
              />
              <label htmlFor="recurring" className="text-sm text-space-300 flex items-center gap-2">
                <Repeat size={16} />
                Recurring event
              </label>
            </div>

            {isRecurring && (
              <div className="space-y-3 pl-6">
                {/* Recurrence Type */}
                <div className="flex items-center gap-2">
                  <span className="text-sm text-space-400">Every</span>
                  <input
                    type="number"
                    min="1"
                    max="99"
                    value={recurrenceInterval}
                    onChange={(e) => setRecurrenceInterval(parseInt(e.target.value) || 1)}
                    className="w-16 px-2 py-1 bg-space-900 border border-space-600 rounded focus:outline-none focus:border-accent text-sm"
                  />
                  <select
                    value={recurrenceType}
                    onChange={(e) => setRecurrenceType(e.target.value as typeof recurrenceType)}
                    className="px-2 py-1 bg-space-900 border border-space-600 rounded focus:outline-none focus:border-accent text-sm"
                  >
                    {Object.entries(RECURRENCE_TYPE_LABELS)
                      .filter(([key]) => key !== 'none')
                      .map(([key, label]) => (
                        <option key={key} value={key}>{label}</option>
                      ))}
                  </select>
                </div>

                {/* Recurrence End Date */}
                <div>
                  <label className="block text-sm text-space-400 mb-1">Until (optional)</label>
                  <input
                    type="date"
                    max={DATE_INPUT_MAX}
                    value={recurrenceEndDate}
                    onChange={(e) => setRecurrenceEndDate(e.target.value)}
                    className="w-full px-3 py-2 bg-space-900 border border-space-600 rounded-lg focus:outline-none focus:border-accent"
                  />
                </div>
              </div>
            )}
          </div>

          {/* Actions */}
          <div className="flex justify-end gap-3 pt-4 border-t border-space-700">
            <button
              type="button"
              onClick={isEditMode ? () => setIsEditMode(false) : onClose}
              className="px-4 py-2 text-space-300 hover:text-white transition-colors"
            >
              {isEditMode ? 'Back' : 'Cancel'}
            </button>
            <button
              type="submit"
              disabled={saving || !title.trim()}
              className="px-4 py-2 bg-accent hover:bg-accent-dark text-white rounded-lg disabled:opacity-50 disabled:cursor-not-allowed transition-colors"
            >
              {saving ? 'Saving...' : isEditMode ? 'Save Changes' : 'Create Event'}
            </button>
          </div>
        </form>
        )}
      </div>
    </div>
  );
}
