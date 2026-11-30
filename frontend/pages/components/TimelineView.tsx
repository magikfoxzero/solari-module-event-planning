import { useEffect, useMemo, useState } from 'react';
import { LoadingRocket } from '@/components/common/LoadingRocket';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import type { CalendarEvent } from '@/modules/event-planning/types';
import { parseDateInput, parseLocalDateTime } from '@/utils/datetimeLocal';
import {
  ChevronLeft,
  ChevronRight,
  Calendar,
  Clock,
  MapPin,
  Repeat,
} from 'lucide-react';

interface TimelineViewProps {
  eventPlanId: string;
}

export function TimelineView({ eventPlanId }: TimelineViewProps) {
  const {
    calendarMonthData,
    calendarLoading,
    calendarDate,
    fetchCalendarMonth,
    navigateCalendar,
  } = useEventPlanningStore();

  const [viewMode, setViewMode] = useState<'month' | 'quarter' | 'year'>('month');

  // Fetch calendar data when date changes
  useEffect(() => {
    const year = calendarDate.getFullYear();
    const month = calendarDate.getMonth() + 1;
    void fetchCalendarMonth(eventPlanId, year, month); // catches its own errors
  }, [eventPlanId, calendarDate, fetchCalendarMonth]);

  // Get current month label
  const currentMonthYear = useMemo(() => {
    return calendarDate.toLocaleDateString('en-US', {
      month: 'long',
      year: 'numeric',
    });
  }, [calendarDate]);

  // Group events by date for timeline display
  const timelineEvents = useMemo(() => {
    if (!calendarMonthData) return [];

    const eventsByDate: Map<string, CalendarEvent[]> = new Map();

    calendarMonthData.weeks.forEach((week) => {
      week.forEach((day) => {
        if (day.is_current_month && day.events.length > 0) {
          eventsByDate.set(day.date, day.events);
        }
      });
    });

    // Sort by date and return as array
    return Array.from(eventsByDate.entries())
      .sort((a, b) => a[0].localeCompare(b[0]))
      .map(([date, events]) => ({
        date,
        events,
      }));
  }, [calendarMonthData]);

  const goToToday = () => {
    useEventPlanningStore.getState().setCalendarDate(new Date());
  };

  // Format date for display. day.date is a calendar date ('YYYY-MM-DD'): new Date() of it is
  // UTC midnight, the previous evening in the Americas (wrong day number, weekday and "today").
  const formatDate = (dateStr: string) => {
    const date = parseDateInput(dateStr) ?? new Date(dateStr);
    return {
      day: date.getDate(),
      weekday: date.toLocaleDateString('en-US', { weekday: 'short' }),
      monthDay: date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }),
    };
  };

  // Check if date is today
  const isToday = (dateStr: string) => {
    const today = new Date();
    const date = parseDateInput(dateStr) ?? new Date(dateStr);
    return (
      today.getFullYear() === date.getFullYear() &&
      today.getMonth() === date.getMonth() &&
      today.getDate() === date.getDate()
    );
  };

  if (calendarLoading && !calendarMonthData) {
    return (
      <div className="h-full flex items-center justify-center">
        <LoadingRocket text="Loading timeline..." />
      </div>
    );
  }

  return (
    <div className="h-full flex flex-col bg-space-900">
      {/* Timeline Header */}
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
          </div>

          {/* View Mode Toggle */}
          <div className="flex items-center bg-space-700 rounded-lg p-1">
            {(['month', 'quarter', 'year'] as const).map((mode) => (
              <button
                key={mode}
                onClick={() => setViewMode(mode)}
                className={`px-3 py-1.5 rounded-md text-sm capitalize transition-colors ${
                  viewMode === mode
                    ? 'bg-accent text-white'
                    : 'text-space-300 hover:text-white hover:bg-space-600'
                }`}
              >
                {mode}
              </button>
            ))}
          </div>
        </div>
      </div>

      {/* Timeline Content */}
      <div className="flex-1 overflow-auto p-4">
        {timelineEvents.length === 0 ? (
          <div className="h-full flex flex-col items-center justify-center text-space-400">
            <Clock size={64} className="mb-4 opacity-30" />
            <p className="text-lg mb-2">No events this month</p>
            <p className="text-sm">Events from the calendar will appear here</p>
          </div>
        ) : (
          <div className="relative">
            {/* Timeline spine */}
            <div className="absolute left-[60px] top-0 bottom-0 w-0.5 bg-space-700" />

            {/* Timeline events */}
            <div className="space-y-6">
              {timelineEvents.map(({ date, events }) => {
                const dateInfo = formatDate(date);
                const todayFlag = isToday(date);

                return (
                  <div key={date} className="relative flex items-start">
                    {/* Date marker */}
                    <div
                      className={`flex-shrink-0 w-[120px] flex items-center ${
                        todayFlag ? 'text-accent' : 'text-space-400'
                      }`}
                    >
                      <div className="text-right pr-4 w-[60px]">
                        <div className="text-2xl font-bold">{dateInfo.day}</div>
                        <div className="text-xs uppercase">{dateInfo.weekday}</div>
                      </div>

                      {/* Timeline node */}
                      <div
                        className={`w-4 h-4 rounded-full border-2 z-10 ${
                          todayFlag
                            ? 'border-accent bg-accent'
                            : 'border-space-500 bg-space-800'
                        }`}
                      />
                    </div>

                    {/* Events for this date */}
                    <div className="flex-1 pl-4 space-y-2">
                      {events.map((event) => (
                        <TimelineEventCard key={event.id} event={event} />
                      ))}
                    </div>
                  </div>
                );
              })}
            </div>
          </div>
        )}
      </div>

      {/* Summary footer */}
      {calendarMonthData && (
        <div className="flex-shrink-0 p-4 border-t border-space-700 bg-space-850">
          <div className="flex items-center justify-between text-sm">
            <div className="flex items-center gap-4">
              <span className="text-space-400">
                <span className="text-space-200 font-medium">{calendarMonthData.total_events}</span>{' '}
                events this month
              </span>
              <span className="text-space-400">
                <span className="text-space-200 font-medium">{timelineEvents.length}</span>{' '}
                days with events
              </span>
            </div>
            <div className="flex items-center gap-2 text-space-400">
              <Calendar size={16} />
              <span>Synced with Calendar View</span>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

// Timeline Event Card
function TimelineEventCard({ event }: { event: CalendarEvent }) {
  // start_date is the event's wall-clock "YYYY-MM-DD HH:MM:SS" (19:00 at the event): read from
  // its numbers, not new Date(), which is Invalid Date for it in older Safari / iOS WebViews
  const start = !event.all_day ? parseLocalDateTime(event.start_date) : null;
  // the plan's venue column (CalendarService puts it in metadata.venue)
  const venue = event.metadata?.venue;

  return (
    <div
      className="p-3 rounded-lg border cursor-pointer hover:border-space-500 transition-colors"
      style={{
        borderColor: event.color + '44',
        backgroundColor: event.color + '11',
      }}
    >
      <div className="flex items-start gap-3">
        {/* Color indicator */}
        <div
          className="w-1 h-full min-h-[40px] rounded-full flex-shrink-0"
          style={{ backgroundColor: event.color }}
        />

        <div className="flex-1 min-w-0">
          {/* Title and recurring badge */}
          <div className="flex items-center gap-2 mb-1">
            <h4 className="font-medium text-space-100 truncate">{event.title}</h4>
            {event.is_recurring && (
              <Repeat size={14} className="text-purple-400 flex-shrink-0" />
            )}
          </div>

          {/* Description */}
          {event.description && (
            <p className="text-sm text-space-400 mb-2 line-clamp-2">{event.description}</p>
          )}

          {/* Metadata row */}
          <div className="flex flex-wrap items-center gap-3 text-xs">
            {/* Event type */}
            <span
              className="px-2 py-0.5 rounded capitalize"
              style={{
                backgroundColor: event.color + '22',
                color: event.color,
              }}
            >
              {event.entity_type.replace('_', ' ')}
            </span>

            {/* Venue */}
            {venue && (
              <span className="flex items-center gap-1 text-space-400">
                <MapPin size={12} />
                {venue}
              </span>
            )}

            {/* Status */}
            {event.metadata?.status && (
              <span className="text-space-400 capitalize">
                {event.metadata.status.replace('_', ' ')}
              </span>
            )}

            {/* Time if not all day */}
            {start && (
              <span className="flex items-center gap-1 text-space-400">
                <Clock size={12} />
                {start.toLocaleTimeString('en-US', {
                  hour: 'numeric',
                  minute: '2-digit',
                })}
              </span>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
