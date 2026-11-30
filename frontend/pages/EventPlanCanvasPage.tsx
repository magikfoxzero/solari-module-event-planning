import { useEffect, useRef, useState } from 'react';
import { useParams, useNavigate, Link } from 'react-router-dom';
import { LoadingRocket } from '@/components/common/LoadingRocket';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import { confirmAction } from '@/store/uiStore';
import { toast } from '@/store/toastStore';
import { getErrorMessage } from '@/utils/errorUtils';
import { EventPlanFormModal } from './components/EventPlanFormModal';
import { CalendarView } from './components/CalendarView';
import { SeatPlannerView } from './components/SeatPlannerView';
import { TimelineView } from './components/TimelineView';
import { BudgetSummaryPanel } from './components/BudgetSummaryPanel';
import {
  ArrowLeft,
  Settings,
  AlertCircle,
  Trash2,
  CalendarDays,
  LayoutGrid,
  Calendar,
  Users,
  Clock,
  Plus,
  Move,
  Pencil,
  Link as LinkIcon,
} from 'lucide-react';

type CanvasTool = 'select' | 'pan' | 'draw' | 'connect';

export function EventPlanCanvasPage() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const containerRef = useRef<HTMLDivElement>(null);

  // Panel states
  const [showSettingsModal, setShowSettingsModal] = useState(false);
  const [currentTool, setCurrentTool] = useState<CanvasTool>('select');

  const {
    currentEventPlan,
    currentEventPlanLoading,
    nodes,
    // These will be used when canvas features are fully implemented
    // connections,
    // drawings,
    canvasLoading,
    fetchEventPlan,
    deleteEventPlan,
    clearCurrentEventPlan,
    currentView,
    setCurrentView,
  } = useEventPlanningStore();

  const [isDeleting, setIsDeleting] = useState(false);

  const handleDeleteEventPlan = async () => {
    if (!currentEventPlan) return;

    const confirmed = await confirmAction({
      title: 'Delete Event Plan',
      message: `Are you sure you want to delete "${currentEventPlan.title}"? This will permanently remove the event plan and all its canvas data (nodes, connections, and drawings). This action cannot be undone.`,
      confirmLabel: 'Delete',
      variant: 'danger',
    });
    if (!confirmed) return;

    setIsDeleting(true);
    try {
      await deleteEventPlan(currentEventPlan.record_id);
      navigate('/apps/event-planning');
    } catch (err) {
      // the store has already rolled the plan back
      toast.error('Delete failed', getErrorMessage(err, 'Failed to delete event plan'));
    } finally {
      setIsDeleting(false);
    }
  };

  // Load event plan on mount
  useEffect(() => {
    if (id) {
      void fetchEventPlan(id); // catches its own errors
    }

    return () => {
      clearCurrentEventPlan();
    };
  }, [id, fetchEventPlan, clearCurrentEventPlan]);

  // Handle loading state
  if (currentEventPlanLoading && !currentEventPlan) {
    return (
      <div className="h-screen flex items-center justify-center bg-space-900">
        <LoadingRocket text="Loading event plan..." />
      </div>
    );
  }

  // Handle not found
  if (!currentEventPlan && !currentEventPlanLoading) {
    return (
      <div className="h-screen flex flex-col items-center justify-center bg-space-900 gap-4">
        <AlertCircle size={48} className="text-yellow-400" />
        <p className="text-space-300 text-lg">Event plan not found</p>
        <button
          onClick={() => navigate('/apps/event-planning')}
          className="btn-gradient px-4 py-2"
        >
          Back to Event Planning
        </button>
      </div>
    );
  }

  const getStatusColor = (status: string) => {
    const colors: Record<string, string> = {
      draft: 'bg-gray-500/20 text-gray-400 border-gray-500/30',
      planning: 'bg-blue-500/20 text-blue-400 border-blue-500/30',
      active: 'bg-green-500/20 text-green-400 border-green-500/30',
      completed: 'bg-purple-500/20 text-purple-400 border-purple-500/30',
      cancelled: 'bg-red-500/20 text-red-400 border-red-500/30',
      on_hold: 'bg-yellow-500/20 text-yellow-400 border-yellow-500/30',
    };
    return colors[status] || colors.draft;
  };

  const getViewIcon = (view: string) => {
    switch (view) {
      case 'canvas':
        return <LayoutGrid size={16} />;
      case 'calendar':
        return <Calendar size={16} />;
      case 'seats':
        return <Users size={16} />;
      case 'timeline':
        return <Clock size={16} />;
      default:
        return <LayoutGrid size={16} />;
    }
  };

  return (
    <div
      ref={containerRef}
      className="h-screen flex flex-col bg-space-900 overflow-hidden"
    >
      {/* Header Bar */}
      <header className="flex-shrink-0 h-14 bg-space-800 border-b border-space-700 flex items-center justify-between px-2 md:px-4 z-50">
        {/* Left: Back + Title */}
        <div className="flex items-center gap-2 md:gap-3 min-w-0 flex-1">
          <Link
            to="/apps/event-planning"
            className="p-1.5 md:p-2 hover:bg-space-700 rounded-lg transition-colors flex-shrink-0"
            title="Back to Event Planning"
          >
            <ArrowLeft size={18} className="md:w-5 md:h-5" />
          </Link>
          <div className="h-6 w-px bg-space-600 hidden md:block" />
          <div className="min-w-0 flex-1">
            <h1 className="font-semibold text-space-100 truncate max-w-[120px] sm:max-w-[200px] md:max-w-[300px] text-sm md:text-base">
              {currentEventPlan?.title || 'Event Plan'}
            </h1>
            {currentEventPlan?.venue && (
              <p className="text-xs text-space-400 hidden sm:block">
                {currentEventPlan.venue}
              </p>
            )}
          </div>
        </div>

        {/* Center: Status Badge */}
        <div className="absolute left-1/2 -translate-x-1/2 hidden md:block">
          <span className={`inline-flex items-center px-3 py-1 rounded-full text-sm font-medium border ${getStatusColor(currentEventPlan?.status || 'draft')}`}>
            {currentEventPlan?.status?.charAt(0).toUpperCase()}{currentEventPlan?.status?.slice(1).replace('_', ' ')}
          </span>
        </div>

        {/* Right: View Tabs + Settings */}
        <div className="flex items-center gap-1 md:gap-3 flex-shrink-0">
          {/* View Tabs */}
          <div className="hidden sm:flex items-center bg-space-700 rounded-lg p-1">
            {(['canvas', 'calendar', 'seats', 'timeline'] as const).map((view) => (
              <button
                key={view}
                onClick={() => setCurrentView(view)}
                className={`px-3 py-1.5 rounded-md text-sm flex items-center gap-2 transition-colors ${
                  currentView === view
                    ? 'bg-accent text-white'
                    : 'text-space-300 hover:text-white hover:bg-space-600'
                }`}
                title={view.charAt(0).toUpperCase() + view.slice(1)}
              >
                {getViewIcon(view)}
                <span className="hidden lg:inline">{view.charAt(0).toUpperCase() + view.slice(1)}</span>
              </button>
            ))}
          </div>
          <div className="h-6 w-px bg-space-600 hidden sm:block" />
          <button
            onClick={() => setShowSettingsModal(true)}
            className="p-1.5 md:p-2 hover:bg-space-700 rounded-lg transition-colors"
            title="Edit Event Plan Settings"
          >
            <Settings size={18} className="md:w-5 md:h-5" />
          </button>
          <button
            onClick={() => void handleDeleteEventPlan()}
            disabled={isDeleting}
            className="p-1.5 md:p-2 hover:bg-red-500/20 rounded-lg transition-colors disabled:opacity-50"
            title="Delete Event Plan"
          >
            <Trash2 size={18} className={`md:w-5 md:h-5 ${isDeleting ? 'text-space-400 animate-pulse' : 'text-red-400'}`} />
          </button>
        </div>
      </header>

      {/* Canvas Area */}
      <div className="flex-1 relative">
        {/* Floating Budget Summary Panel (top-right) */}
        {currentView === 'canvas' && currentEventPlan?.budget_id && (
          <div className="absolute top-4 right-4 z-40 w-64">
            <BudgetSummaryPanel budgetId={currentEventPlan.budget_id} />
          </div>
        )}

        {/* Floating Toolbar - Only show for canvas view */}
        {currentView === 'canvas' && (
          <div className="absolute top-4 left-4 z-40">
            <div className="glass-card p-2 flex flex-col gap-1">
              <button
                onClick={() => setCurrentTool('select')}
                className={`p-2 rounded-lg transition-colors ${
                  currentTool === 'select' ? 'bg-accent text-white' : 'hover:bg-space-700 text-space-300'
                }`}
                title="Select"
              >
                <Move size={20} />
              </button>
              <button
                onClick={() => setCurrentTool('draw')}
                className={`p-2 rounded-lg transition-colors ${
                  currentTool === 'draw' ? 'bg-accent text-white' : 'hover:bg-space-700 text-space-300'
                }`}
                title="Draw"
              >
                <Pencil size={20} />
              </button>
              <button
                onClick={() => setCurrentTool('connect')}
                className={`p-2 rounded-lg transition-colors ${
                  currentTool === 'connect' ? 'bg-accent text-white' : 'hover:bg-space-700 text-space-300'
                }`}
                title="Connect"
              >
                <LinkIcon size={20} />
              </button>
              <div className="h-px bg-space-600 my-1" />
              <button
                className="p-2 rounded-lg hover:bg-space-700 text-space-300 transition-colors"
                title="Add Entity"
              >
                <Plus size={20} />
              </button>
            </div>
          </div>
        )}

        {/* Main Canvas */}
        <div className="absolute inset-0 overflow-hidden">
          {currentView === 'canvas' && (
            <div className="w-full h-full bg-space-900 bg-[radial-gradient(circle,_rgba(255,255,255,0.05)_1px,_transparent_1px)] bg-[size:20px_20px]">
              {/* Canvas content will be rendered here */}
              {nodes.length === 0 && !canvasLoading && (
                <div className="absolute inset-0 flex items-center justify-center">
                  <div className="text-center text-space-400">
                    <CalendarDays size={64} className="mx-auto mb-4 opacity-30" />
                    <p className="text-lg mb-2">Start building your event plan</p>
                    <p className="text-sm">Click the + button to add entities to your canvas</p>
                  </div>
                </div>
              )}

              {/* Render nodes */}
              {nodes.map((node) => (
                <div
                  key={node.record_id}
                  className="absolute glass-card p-3 cursor-move hover:border-accent/50 transition-colors"
                  style={{
                    left: node.x,
                    top: node.y,
                    width: node.width || 180,
                    minHeight: node.height || 80,
                  }}
                >
                  <div className="text-xs text-space-400 mb-1">{node.entity_type}</div>
                  <div className="font-medium text-sm">{node.label || 'Untitled'}</div>
                  {node.notes && (
                    <div className="text-xs text-space-400 mt-1 truncate">{node.notes}</div>
                  )}
                </div>
              ))}
            </div>
          )}

          {currentView === 'calendar' && id && (
            <CalendarView eventPlanId={id} />
          )}

          {currentView === 'seats' && id && (
            <SeatPlannerView eventPlanId={id} />
          )}

          {currentView === 'timeline' && id && (
            <TimelineView eventPlanId={id} />
          )}
        </div>

        {/* Loading Overlay */}
        {canvasLoading && currentEventPlan && (
          <div className="absolute inset-0 bg-space-900/50 flex items-center justify-center z-30">
            <LoadingRocket text="Updating..." />
          </div>
        )}
      </div>

      {/* Settings Modal */}
      {showSettingsModal && currentEventPlan && (
        <EventPlanFormModal
          eventPlan={currentEventPlan}
          onClose={() => setShowSettingsModal(false)}
          onSave={async () => {
            setShowSettingsModal(false);
            // Reload to get updated data
            if (id) {
              await fetchEventPlan(id); // catches its own errors
            }
          }}
        />
      )}
    </div>
  );
}
