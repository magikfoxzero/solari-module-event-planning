import { useState, useEffect } from 'react';
import { X, Wallet } from 'lucide-react';
import { useEventPlanningStore } from '@/modules/event-planning/store';
import { toast } from '@/store/toastStore';
import { listBudgets } from '@/modules/budgets/api';
import type { Budget } from '@/modules/budgets/types';
import type { EventPlan, EventPlanCreateInput, EventPlanStatus, ViewType, EventType } from '@/modules/event-planning/types';

interface EventPlanFormModalProps {
  eventPlan: EventPlan | null;
  onClose: () => void;
  onSave: () => Promise<void>;
}

interface FormErrors {
  title?: string;
  general?: string;
}

const STATUS_OPTIONS: { value: EventPlanStatus; label: string }[] = [
  { value: 'draft', label: 'Draft' },
  { value: 'planning', label: 'Planning' },
  { value: 'active', label: 'Active' },
  { value: 'on_hold', label: 'On Hold' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
];

const EVENT_TYPE_OPTIONS: { value: EventType; label: string }[] = [
  { value: 'conference', label: 'Conference' },
  { value: 'meeting', label: 'Meeting' },
  { value: 'wedding', label: 'Wedding' },
  { value: 'party', label: 'Party' },
  { value: 'corporate', label: 'Corporate Event' },
  { value: 'social', label: 'Social Gathering' },
  { value: 'fundraiser', label: 'Fundraiser' },
  { value: 'other', label: 'Other' },
];

const VIEW_OPTIONS: { value: ViewType; label: string }[] = [
  { value: 'canvas', label: 'Canvas' },
  { value: 'calendar', label: 'Calendar' },
  { value: 'seats', label: 'Seat Planner' },
  { value: 'timeline', label: 'Timeline' },
];

// Convert datetime string to YYYY-MM-DDTHH:MM format for HTML datetime-local input
const formatDateTimeForInput = (dateString: string | null | undefined): string => {
  if (!dateString) return '';
  try {
    const date = new Date(dateString);
    if (isNaN(date.getTime())) return '';
    return date.toISOString().slice(0, 16);
  } catch {
    return '';
  }
};

export function EventPlanFormModal({
  eventPlan,
  onClose,
  onSave,
}: EventPlanFormModalProps) {
  const { createEventPlan, updateEventPlan } = useEventPlanningStore();
  const [isSaving, setIsSaving] = useState(false);
  const [budgets, setBudgets] = useState<Budget[]>([]);
  const [budgetsLoading, setBudgetsLoading] = useState(true);

  const [formData, setFormData] = useState({
    title: '',
    description: '',
    event_type: 'other' as EventType,
    status: 'draft' as EventPlanStatus,
    event_date: '',
    event_end_date: '',
    venue: '',
    expected_attendees: '',
    default_view: 'canvas' as ViewType,
    budget_id: '',
  });

  const [errors, setErrors] = useState<FormErrors>({});

  // Fetch available budgets
  useEffect(() => {
    let isMounted = true;
    const fetchBudgets = async () => {
      try {
        setBudgetsLoading(true);
        const result = await listBudgets({ per_page: 100, status: 'active' });
        if (isMounted) {
          setBudgets(result.budgets);
        }
      } catch (error) {
        if (isMounted) {
          console.error('Failed to fetch budgets:', error);
        }
      } finally {
        if (isMounted) {
          setBudgetsLoading(false);
        }
      }
    };
    fetchBudgets();
    return () => {
      isMounted = false;
    };
  }, []);

  useEffect(() => {
    if (eventPlan) {
      setFormData({
        title: eventPlan.title || '',
        description: eventPlan.description || '',
        event_type: eventPlan.event_type ?? 'other',
        status: eventPlan.status ?? 'draft',
        event_date: formatDateTimeForInput(eventPlan.event_date),
        event_end_date: formatDateTimeForInput(eventPlan.event_end_date),
        venue: eventPlan.venue || '',
        expected_attendees: eventPlan.expected_attendees?.toString() || '',
        default_view: eventPlan.default_view ?? 'canvas',
        budget_id: eventPlan.budget_id || '',
      });
    }
  }, [eventPlan]);

  const validateForm = (): boolean => {
    const newErrors: FormErrors = {};

    if (!formData.title.trim()) {
      newErrors.title = 'Title is required';
    }

    setErrors(newErrors);
    return Object.keys(newErrors).length === 0;
  };

  const handleChange = (
    e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>
  ) => {
    const { name, value } = e.target;
    setFormData((prev) => ({ ...prev, [name]: value }));
    // Clear error when user types
    if (errors[name as keyof FormErrors]) {
      setErrors((prev) => ({ ...prev, [name]: undefined }));
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();

    if (!validateForm()) {
      return;
    }

    setIsSaving(true);
    try {
      // Build the submit data
      const submitData: EventPlanCreateInput = {
        title: formData.title,
        description: formData.description || undefined,
        event_type: formData.event_type,
        status: formData.status,
        event_date: formData.event_date || undefined,
        event_end_date: formData.event_end_date || undefined,
        venue: formData.venue || undefined,
        expected_attendees: formData.expected_attendees ? parseInt(formData.expected_attendees) : undefined,
        default_view: formData.default_view,
        budget_id: formData.budget_id || undefined,
      };

      let result;
      if (eventPlan) {
        result = await updateEventPlan(eventPlan.record_id, submitData);
      } else {
        result = await createEventPlan(submitData);
      }

      if (result) {
        toast.success(
          eventPlan
            ? 'Event plan updated successfully'
            : 'Event plan created successfully'
        );
        await onSave();
      } else {
        throw new Error('Operation failed');
      }
    } catch {
      console.error('Failed to save event plan');
      toast.error('Failed to save event plan. Please try again.');
    } finally {
      setIsSaving(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center">
      {/* Backdrop */}
      <div
        className="absolute inset-0 bg-black/60 backdrop-blur-sm"
        onClick={onClose}
      />

      {/* Modal */}
      <div className="relative bg-space-800 rounded-xl border border-space-600 shadow-2xl w-full max-w-2xl max-h-[90vh] overflow-y-auto mx-4">
        {/* Header */}
        <div className="flex items-center justify-between p-6 border-b border-space-600">
          <h2 className="text-xl font-bold">
            {eventPlan ? 'Edit Event Plan' : 'New Event Plan'}
          </h2>
          <button
            onClick={onClose}
            className="p-2 hover:bg-space-700 rounded-lg transition-colors"
          >
            <X size={20} />
          </button>
        </div>

        {/* Form */}
        <form onSubmit={handleSubmit} className="p-6 space-y-6">
          {/* Title */}
          <div>
            <label className="block text-sm font-medium text-space-200 mb-2">
              Title <span className="text-red-400">*</span>
            </label>
            <input
              type="text"
              name="title"
              value={formData.title}
              onChange={handleChange}
              className={`input-space w-full ${errors.title ? 'border-red-500' : ''}`}
              placeholder="Enter event plan title"
            />
            {errors.title && (
              <p className="text-red-400 text-sm mt-1">{errors.title}</p>
            )}
          </div>

          {/* Description */}
          <div>
            <label className="block text-sm font-medium text-space-200 mb-2">
              Description
            </label>
            <textarea
              name="description"
              value={formData.description}
              onChange={handleChange}
              rows={3}
              className="input-space w-full resize-none"
              placeholder="Enter event plan description"
            />
          </div>

          {/* Event Type and Status Row */}
          <div className="grid grid-cols-2 gap-4">
            <div>
              <label className="block text-sm font-medium text-space-200 mb-2">
                Event Type
              </label>
              <select
                name="event_type"
                value={formData.event_type}
                onChange={handleChange}
                className="input-space w-full"
              >
                {EVENT_TYPE_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-sm font-medium text-space-200 mb-2">
                Status
              </label>
              <select
                name="status"
                value={formData.status}
                onChange={handleChange}
                className="input-space w-full"
              >
                {STATUS_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </div>
          </div>

          {/* Event Date Range Row */}
          <div className="grid grid-cols-2 gap-4">
            <div>
              <label className="block text-sm font-medium text-space-200 mb-2">
                Event Start Date/Time
              </label>
              <input
                type="datetime-local"
                name="event_date"
                value={formData.event_date}
                onChange={handleChange}
                className="input-space w-full"
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-space-200 mb-2">
                Event End Date/Time
              </label>
              <input
                type="datetime-local"
                name="event_end_date"
                value={formData.event_end_date}
                onChange={handleChange}
                className="input-space w-full"
              />
            </div>
          </div>

          {/* Venue */}
          <div>
            <label className="block text-sm font-medium text-space-200 mb-2">
              Venue
            </label>
            <input
              type="text"
              name="venue"
              value={formData.venue}
              onChange={handleChange}
              className="input-space w-full"
              placeholder="Enter event venue"
            />
          </div>

          {/* Budget Selector */}
          <div>
            <label className="block text-sm font-medium text-space-200 mb-2">
              <span className="flex items-center gap-2">
                <Wallet size={16} className="text-teal-400" />
                Associated Budget
              </span>
            </label>
            <select
              name="budget_id"
              value={formData.budget_id}
              onChange={handleChange}
              className="input-space w-full"
              disabled={budgetsLoading}
            >
              <option value="">
                {budgetsLoading ? 'Loading budgets...' : 'No budget selected'}
              </option>
              {budgets.map((budget) => (
                <option key={budget.record_id} value={budget.record_id}>
                  {budget.name} ({budget.currency} {budget.total_estimated?.toLocaleString() || '0'})
                </option>
              ))}
            </select>
            <p className="text-xs text-space-400 mt-1">
              Link this event to a budget to track expenses
            </p>
          </div>

          {/* Expected Attendees and Default View Row */}
          <div className="grid grid-cols-2 gap-4">
            <div>
              <label className="block text-sm font-medium text-space-200 mb-2">
                Expected Attendees
              </label>
              <input
                type="number"
                name="expected_attendees"
                value={formData.expected_attendees}
                onChange={handleChange}
                min="0"
                className="input-space w-full"
                placeholder="0"
              />
            </div>
            <div>
              <label className="block text-sm font-medium text-space-200 mb-2">
                Default View
              </label>
              <select
                name="default_view"
                value={formData.default_view}
                onChange={handleChange}
                className="input-space w-full"
              >
                {VIEW_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </div>
          </div>

          {/* Form Actions */}
          <div className="flex justify-end gap-3 pt-4 border-t border-space-600">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 bg-space-700 hover:bg-space-600 rounded-lg transition-colors"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={isSaving}
              className="btn-gradient px-6 py-2 disabled:opacity-50"
            >
              {isSaving
                ? 'Saving...'
                : eventPlan
                  ? 'Update Event Plan'
                  : 'Create Event Plan'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
