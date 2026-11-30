import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Wallet, TrendingUp, TrendingDown, ExternalLink, RefreshCw } from 'lucide-react';
import { getBudget } from '@/modules/budgets/api';
import type { Budget } from '@/modules/budgets/types';

interface BudgetSummaryPanelProps {
  budgetId: string;
}

export function BudgetSummaryPanel({ budgetId }: BudgetSummaryPanelProps) {
  const [budget, setBudget] = useState<Budget | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const fetchBudget = useCallback(async (signal?: AbortSignal) => {
    try {
      setLoading(true);
      setError(null);
      const data = await getBudget(budgetId);
      // Only update state if not aborted
      if (!signal?.aborted) {
        setBudget(data);
      }
    } catch (err) {
      // Ignore abort errors
      if (err instanceof Error && err.name === 'AbortError') return;
      if (!signal?.aborted) {
        setError('Failed to load budget');
        console.error('Failed to fetch budget:', err);
      }
    } finally {
      if (!signal?.aborted) {
        setLoading(false);
      }
    }
  }, [budgetId]);

  useEffect(() => {
    if (!budgetId) return;

    const abortController = new AbortController();
    void fetchBudget(abortController.signal); // catches its own errors

    return () => {
      abortController.abort();
    };
  }, [budgetId, fetchBudget]);

  if (loading) {
    return (
      <div className="glass-card p-4 animate-pulse">
        <div className="flex items-center gap-2 mb-3">
          <div className="w-5 h-5 bg-space-600 rounded" />
          <div className="h-4 bg-space-600 rounded w-24" />
        </div>
        <div className="space-y-2">
          <div className="h-3 bg-space-600 rounded w-full" />
          <div className="h-3 bg-space-600 rounded w-3/4" />
        </div>
      </div>
    );
  }

  if (error || !budget) {
    return (
      <div className="glass-card p-4">
        <div className="flex items-center gap-2 text-space-400">
          <Wallet size={18} />
          <span className="text-sm">{error || 'Budget not found'}</span>
          <button
            onClick={() => void fetchBudget()}
            className="ml-auto p-1 hover:bg-space-700 rounded transition-colors"
            title="Retry"
          >
            <RefreshCw size={14} />
          </button>
        </div>
      </div>
    );
  }

  const variance = (budget.total_actual || 0) - (budget.total_estimated || 0);
  const variancePercent = budget.total_estimated
    ? ((variance / budget.total_estimated) * 100).toFixed(1)
    : 0;
  const isOverBudget = variance > 0;
  const progressPercent = budget.total_estimated
    ? Math.min(((budget.total_actual || 0) / budget.total_estimated) * 100, 100)
    : 0;

  return (
    <div className="glass-card p-4">
      {/* Header */}
      <div className="flex items-center justify-between mb-3">
        <div className="flex items-center gap-2">
          <Wallet size={18} className="text-teal-400" />
          <span className="font-medium text-sm">Budget</span>
        </div>
        <Link
          to={`/apps/budgets/${budgetId}`}
          className="p-1 hover:bg-space-700 rounded transition-colors text-space-400 hover:text-space-200"
          title="View Budget Details"
        >
          <ExternalLink size={14} />
        </Link>
      </div>

      {/* Budget Name */}
      <h4 className="font-medium mb-3 truncate" title={budget.name}>
        {budget.name}
      </h4>

      {/* Progress Bar */}
      <div className="mb-3">
        <div className="flex justify-between text-xs text-space-400 mb-1">
          <span>Spent</span>
          <span>{progressPercent.toFixed(0)}%</span>
        </div>
        <div className="h-2 bg-space-700 rounded-full overflow-hidden">
          <div
            className={`h-full rounded-full transition-all ${
              isOverBudget ? 'bg-red-500' : 'bg-teal-500'
            }`}
            style={{ width: `${Math.min(progressPercent, 100)}%` }}
          />
        </div>
      </div>

      {/* Amounts */}
      <div className="space-y-2 text-sm">
        <div className="flex justify-between">
          <span className="text-space-400">Estimated</span>
          <span className="font-medium">
            {budget.currency} {(budget.total_estimated || 0).toLocaleString()}
          </span>
        </div>
        <div className="flex justify-between">
          <span className="text-space-400">Actual</span>
          <span className="font-medium">
            {budget.currency} {(budget.total_actual || 0).toLocaleString()}
          </span>
        </div>
        <div className="flex justify-between pt-2 border-t border-space-700">
          <span className="text-space-400">Variance</span>
          <span
            className={`font-medium flex items-center gap-1 ${
              isOverBudget ? 'text-red-400' : 'text-green-400'
            }`}
          >
            {isOverBudget ? (
              <TrendingUp size={14} />
            ) : (
              <TrendingDown size={14} />
            )}
            {budget.currency} {Math.abs(variance).toLocaleString()}
            <span className="text-xs">({variancePercent}%)</span>
          </span>
        </div>
      </div>

      {/* Status Badge */}
      <div className="mt-3 pt-3 border-t border-space-700">
        <span
          className={`inline-flex items-center px-2 py-0.5 rounded text-xs font-medium ${
            budget.status === 'active'
              ? 'bg-green-500/20 text-green-400'
              : budget.status === 'draft'
                ? 'bg-gray-500/20 text-gray-400'
                : budget.status === 'closed'
                  ? 'bg-purple-500/20 text-purple-400'
                  : 'bg-yellow-500/20 text-yellow-400'
          }`}
        >
          {budget.status ? budget.status.charAt(0).toUpperCase() + budget.status.slice(1) : 'Unknown'}
        </span>
      </div>
    </div>
  );
}
