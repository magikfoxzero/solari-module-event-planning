import { useState, useEffect, useCallback, useRef } from 'react';
import { Link } from 'react-router-dom';
import { LoadingRocket } from '@/components/common/LoadingRocket';
import { formatDate } from '@/utils/formatters';
import { parseDateInput, toDateInput } from '@/utils/datetimeLocal';
import { EventPlanFormModal } from './components/EventPlanFormModal';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import { confirmAction } from '@/store/uiStore';
import { toast } from '@/store/toastStore';
import { getErrorMessage } from '@/utils/errorUtils';
import { lookupTable } from '@/utils/lookupTable';
import { useDebounce } from '@/hooks';
import { DEBOUNCE } from '@/constants/ui';
import type { EventPlan, EventPlanStatus } from '@/modules/event-planning/types';
import {
  Search,
  Plus,
  ChevronLeft,
  ChevronRight,
  Pencil,
  LayoutGrid,
  Clock,
  CheckCircle,
  XCircle,
  Pause,
  Filter,
  Trash2,
  CalendarDays,
} from 'lucide-react';

// Status configuration for display
const STATUS_CONFIG: Record<EventPlanStatus, { label: string; color: string; icon: React.ReactNode }> = {
  draft: { label: 'Draft', color: 'bg-gray-500/20 text-gray-400 border-gray-500/30', icon: <Clock size={14} /> },
  planning: { label: 'Planning', color: 'bg-blue-500/20 text-blue-400 border-blue-500/30', icon: <Clock size={14} /> },
  active: { label: 'Active', color: 'bg-green-500/20 text-green-400 border-green-500/30', icon: <CheckCircle size={14} /> },
  completed: { label: 'Completed', color: 'bg-purple-500/20 text-purple-400 border-purple-500/30', icon: <CheckCircle size={14} /> },
  cancelled: { label: 'Cancelled', color: 'bg-red-500/20 text-red-400 border-red-500/30', icon: <XCircle size={14} /> },
  on_hold: { label: 'On Hold', color: 'bg-yellow-500/20 text-yellow-400 border-yellow-500/30', icon: <Pause size={14} /> },
};

// Event type configuration for display
const EVENT_TYPE_CONFIG = lookupTable<{ label: string; color: string }>()({
  conference: { label: 'Conference', color: 'bg-indigo-500/20 text-indigo-400' },
  meeting: { label: 'Meeting', color: 'bg-cyan-500/20 text-cyan-400' },
  wedding: { label: 'Wedding', color: 'bg-pink-500/20 text-pink-400' },
  party: { label: 'Party', color: 'bg-orange-500/20 text-orange-400' },
  corporate: { label: 'Corporate', color: 'bg-slate-500/20 text-slate-400' },
  social: { label: 'Social', color: 'bg-emerald-500/20 text-emerald-400' },
  fundraiser: { label: 'Fundraiser', color: 'bg-amber-500/20 text-amber-400' },
  other: { label: 'Other', color: 'bg-gray-500/20 text-gray-400' },
});

// start_date is a calendar date ('YYYY-MM-DD'; older responses sent midnight UTC): show that
// day, not the viewer's date of an instant (the day before west of UTC). The list read
// event_date, which the API has never had, so it always showed '-'.
function formatPlanDate(value: string | null | undefined): string {
  const date = parseDateInput(toDateInput(value));
  return date
    ? date.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' })
    : '-';
}

export function EventPlanningPage() {
  const {
    eventPlans,
    loading,
    pagination,
    stats,
    fetchEventPlans,
    fetchStats,
    deleteEventPlan,
  } = useEventPlanningStore();

  const [deletingId, setDeletingId] = useState<string | null>(null);

  const [searchTerm, setSearchTerm] = useState('');
  const [currentPage, setCurrentPage] = useState(1);
  const [statusFilter, setStatusFilter] = useState<EventPlanStatus | ''>('');
  const [showFormModal, setShowFormModal] = useState(false);
  const [editingEventPlan, setEditingEventPlan] = useState<EventPlan | null>(null);
  const [showFilters, setShowFilters] = useState(false);

  // Use debounce hook for search
  const debouncedSearch = useDebounce(searchTerm, DEBOUNCE.FORM_INPUT);
  const prevDebouncedSearch = useRef(debouncedSearch);

  // Reset page when search changes
  useEffect(() => {
    if (prevDebouncedSearch.current !== debouncedSearch) {
      setCurrentPage(1);
      prevDebouncedSearch.current = debouncedSearch;
    }
  }, [debouncedSearch]);

  // Reset page when filters change
  useEffect(() => {
    setCurrentPage(1);
  }, [statusFilter]);

  // Load stats on mount
  useEffect(() => {
    void fetchStats(); // catches its own errors
  }, [fetchStats]);

  // Fetch event plans
  const loadData = useCallback(async () => {
    await fetchEventPlans({
      page: currentPage,
      status: statusFilter || undefined,
      search: debouncedSearch || undefined,
    });
  }, [currentPage, debouncedSearch, statusFilter, fetchEventPlans]);

  useEffect(() => {
    void loadData(); // fetchEventPlans catches its own errors
  }, [loadData]);

  const handleAddEventPlan = () => {
    setEditingEventPlan(null);
    setShowFormModal(true);
  };

  const handleEditEventPlan = (eventPlan: EventPlan) => {
    setEditingEventPlan(eventPlan);
    setShowFormModal(true);
  };

  const handleCloseModal = () => {
    setShowFormModal(false);
    setEditingEventPlan(null);
  };

  const handleSaveEventPlan = async () => {
    handleCloseModal();
    await loadData();
    await fetchStats();
  };

  const handleDeleteEventPlan = async (eventPlan: EventPlan) => {
    const confirmed = await confirmAction({
      title: 'Delete Event Plan',
      message: `Are you sure you want to delete "${eventPlan.title}"? This will permanently remove the event plan and all its canvas data (nodes, connections, and drawings). This action cannot be undone.`,
      confirmLabel: 'Delete',
      variant: 'danger',
    });
    if (!confirmed) return;

    setDeletingId(eventPlan.record_id);
    try {
      await deleteEventPlan(eventPlan.record_id);
      await loadData();
      await fetchStats();
    } catch (err) {
      // the store has already rolled the row back
      toast.error('Delete failed', getErrorMessage(err, 'Failed to delete event plan'));
    } finally {
      setDeletingId(null);
    }
  };

  const getStatusBadge = (status: EventPlanStatus) => {
    const config = STATUS_CONFIG[status] || STATUS_CONFIG.draft;
    return (
      <span className={`inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium border ${config.color}`}>
        {config.icon}
        {config.label}
      </span>
    );
  };

  const getEventTypeBadge = (eventType: string) => {
    const config = EVENT_TYPE_CONFIG[eventType] || EVENT_TYPE_CONFIG.other;
    return (
      <span className={`inline-flex items-center px-2 py-1 rounded-full text-xs font-medium ${config.color}`}>
        {config.label}
      </span>
    );
  };

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="glass-card p-6">
        <div className="flex items-center justify-between flex-wrap gap-4">
          <div className="flex items-center gap-3">
            <div className="w-12 h-12 rounded-lg bg-gradient-to-br from-violet-600 to-purple-600 flex items-center justify-center">
              <CalendarDays size={24} />
            </div>
            <div>
              <h1 className="text-2xl font-bold">Event Planning</h1>
              <p className="text-space-300 text-sm">
                Plan and visualize your events with canvas, calendar, and seat planning
              </p>
            </div>
          </div>
          <div className="flex gap-3">
            <button onClick={handleAddEventPlan} className="btn-gradient flex items-center gap-2">
              <Plus size={18} />
              New Event Plan
            </button>
          </div>
        </div>
      </div>

      {/* Stats Summary */}
      {stats && (
        <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
          <div className="glass-card p-4">
            <div className="text-space-400 text-sm mb-1">Total</div>
            <div className="text-2xl font-bold">{stats.total}</div>
          </div>
          <div className="glass-card p-4">
            <div className="text-space-400 text-sm mb-1 flex items-center gap-1">
              <span className="w-2 h-2 rounded-full bg-green-500" />
              Active
            </div>
            <div className="text-2xl font-bold text-green-400">{stats.by_status?.active || 0}</div>
          </div>
          <div className="glass-card p-4">
            <div className="text-space-400 text-sm mb-1 flex items-center gap-1">
              <span className="w-2 h-2 rounded-full bg-blue-500" />
              Planning
            </div>
            <div className="text-2xl font-bold text-blue-400">{stats.by_status?.planning || 0}</div>
          </div>
          <div className="glass-card p-4">
            <div className="text-space-400 text-sm mb-1 flex items-center gap-1">
              <span className="w-2 h-2 rounded-full bg-purple-500" />
              Completed
            </div>
            <div className="text-2xl font-bold text-purple-400">{stats.by_status?.completed || 0}</div>
          </div>
          <div className="glass-card p-4">
            <div className="text-space-400 text-sm mb-1 flex items-center gap-1">
              <span className="w-2 h-2 rounded-full bg-gray-500" />
              Drafts
            </div>
            <div className="text-2xl font-bold text-gray-400">{stats.by_status?.draft || 0}</div>
          </div>
        </div>
      )}

      {/* Search and Filters */}
      <div className="glass-card p-4 space-y-4">
        <div className="flex gap-4 flex-wrap">
          <div className="relative flex-1 min-w-[250px]">
            <Search
              className="absolute left-3 top-1/2 -translate-y-1/2 text-space-400"
              size={20}
            />
            <input
              type="text"
              placeholder="Search by title or description..."
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
              className="input-space pl-12 w-full"
            />
          </div>
          <button
            onClick={() => setShowFilters(prev => !prev)}
            className={`flex items-center gap-2 px-4 py-2 rounded-lg transition-colors ${
              showFilters || statusFilter
                ? 'bg-accent text-white'
                : 'bg-space-700 hover:bg-space-600'
            }`}
          >
            <Filter size={18} />
            Filters
            {statusFilter && (
              <span className="w-5 h-5 rounded-full bg-white/20 text-xs flex items-center justify-center">
                1
              </span>
            )}
          </button>
        </div>

        {/* Filter Dropdowns */}
        {showFilters && (
          <div className="flex gap-4 flex-wrap pt-2 border-t border-space-700">
            <div className="flex items-center gap-2">
              <label className="text-space-400 text-sm">Status:</label>
              <select
                value={statusFilter}
                onChange={(e) => setStatusFilter(e.target.value as EventPlanStatus | '')}
                className="input-space py-2 px-3 min-w-[140px]"
              >
                <option value="">All</option>
                {Object.entries(STATUS_CONFIG).map(([key, config]) => (
                  <option key={key} value={key}>{config.label}</option>
                ))}
              </select>
            </div>
            {statusFilter && (
              <button
                onClick={() => setStatusFilter('')}
                className="text-space-400 hover:text-space-200 text-sm underline"
              >
                Clear filters
              </button>
            )}
          </div>
        )}
      </div>

      {/* Data Table */}
      <div className="glass-card overflow-hidden">
        {loading ? (
          <div className="p-12">
            <LoadingRocket text="Loading event plans..." />
          </div>
        ) : eventPlans.length === 0 ? (
          <div className="text-center py-12 text-space-400">
            <CalendarDays size={48} className="mx-auto mb-3 opacity-50" />
            <p className="text-lg mb-2">No event plans found</p>
            {debouncedSearch || statusFilter ? (
              <p className="text-sm">
                Try adjusting your search or filter criteria
              </p>
            ) : (
              <p className="text-sm">
                Click "New Event Plan" to create your first event plan
              </p>
            )}
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full">
              <thead className="bg-space-800 border-b border-space-600">
                <tr>
                  <th className="text-left p-4 text-space-200 font-semibold">
                    Title
                  </th>
                  <th className="text-left p-4 text-space-200 font-semibold">
                    Type
                  </th>
                  <th className="text-left p-4 text-space-200 font-semibold">
                    Status
                  </th>
                  <th className="text-left p-4 text-space-200 font-semibold">
                    Event Date
                  </th>
                  <th className="text-left p-4 text-space-200 font-semibold">
                    Created
                  </th>
                  <th className="text-center p-4 text-space-200 font-semibold">
                    Actions
                  </th>
                </tr>
              </thead>
              <tbody>
                {eventPlans.map((eventPlan, index) => (
                  <tr
                    key={eventPlan.record_id}
                    className={`border-b border-space-700 hover:bg-space-800/50 transition-colors ${
                      index % 2 === 0 ? 'bg-space-900/20' : ''
                    }`}
                  >
                    <td className="p-4">
                      <div>
                        <div className="font-medium text-space-100">
                          {eventPlan.title}
                        </div>
                        {eventPlan.description && (
                          <div className="text-space-400 text-sm truncate max-w-[300px]">
                            {eventPlan.description}
                          </div>
                        )}
                      </div>
                    </td>
                    <td className="p-4">
                      {getEventTypeBadge(eventPlan.event_type)}
                    </td>
                    <td className="p-4">
                      {getStatusBadge(eventPlan.status)}
                    </td>
                    <td className="p-4 text-space-300 text-sm">
                      {formatPlanDate(eventPlan.start_date)}
                    </td>
                    <td className="p-4 text-space-300 text-sm">
                      {formatDate(eventPlan.created_at)}
                    </td>
                    <td className="p-4">
                      <div className="flex items-center justify-center gap-2">
                        <button
                          onClick={() => handleEditEventPlan(eventPlan)}
                          className="p-2 hover:bg-space-600 rounded-lg transition-colors"
                          title="Edit Event Plan"
                        >
                          <Pencil size={18} className="text-space-300" />
                        </button>
                        <Link
                          to={`/apps/event-planning/${eventPlan.record_id}/canvas`}
                          className="p-2 hover:bg-space-600 rounded-lg transition-colors"
                          title="Open Canvas"
                        >
                          <LayoutGrid size={18} className="text-accent" />
                        </Link>
                        <button
                          onClick={() => void handleDeleteEventPlan(eventPlan)}
                          disabled={deletingId === eventPlan.record_id}
                          className="p-2 hover:bg-red-500/20 rounded-lg transition-colors disabled:opacity-50"
                          title="Delete Event Plan"
                        >
                          <Trash2 size={18} className={deletingId === eventPlan.record_id ? 'text-space-400 animate-pulse' : 'text-red-400'} />
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {/* Pagination Controls */}
      {!loading && eventPlans.length > 0 && (
        <div className="glass-card p-4">
          <div className="flex items-center justify-between flex-wrap gap-4">
            <div className="text-space-300 text-sm">
              Showing {pagination.currentPage === 1 ? 1 : (pagination.currentPage - 1) * pagination.perPage + 1} to{' '}
              {Math.min(pagination.currentPage * pagination.perPage, pagination.total)} of{' '}
              {pagination.total} results
            </div>
            <div className="flex gap-2">
              <button
                onClick={() => setCurrentPage((p) => Math.max(1, p - 1))}
                disabled={currentPage === 1}
                className="px-4 py-2 bg-space-700 hover:bg-space-600 disabled:opacity-50 disabled:cursor-not-allowed rounded-lg transition-colors flex items-center gap-2"
              >
                <ChevronLeft size={18} />
                Previous
              </button>
              <button
                onClick={() =>
                  setCurrentPage((p) => Math.min(pagination.lastPage, p + 1))
                }
                disabled={currentPage === pagination.lastPage || pagination.lastPage === 0}
                className="px-4 py-2 bg-space-700 hover:bg-space-600 disabled:opacity-50 disabled:cursor-not-allowed rounded-lg transition-colors flex items-center gap-2"
              >
                Next
                <ChevronRight size={18} />
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Form Modal */}
      {showFormModal && (
        <EventPlanFormModal
          eventPlan={editingEventPlan}
          onClose={handleCloseModal}
          onSave={handleSaveEventPlan}
        />
      )}
    </div>
  );
}
