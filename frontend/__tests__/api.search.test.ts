import { describe, it, expect, vi, beforeEach } from 'vitest';
import apiClient from '@/api/client';
import { searchEventPlans } from '../api';
import type { EventPlan } from '../types';

vi.mock('@/api/client', () => ({
  default: { get: vi.fn() },
}));

const plan = { record_id: 'event-plan-zq-01', title: 'Zq gala' } as EventPlan;

// GET /event-plans/search follows core's rule for every search route (the owner's answer 9): a
// blank term is a 400 "Search term is required", any other term searches, one character included.
// Until wave 6 (A-62) it answered [] for anything under 2 characters, blank included.
describe('searchEventPlans', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it.each(['', ' ', ' \t\n\r\u0000\v\f'])('finds nothing for a blank term (%j) without asking', async (term) => {
    await expect(searchEventPlans(term)).resolves.toEqual([]);
    expect(apiClient.get).not.toHaveBeenCalled();
  });

  it.each(['z', 'zQ', ' Z ', '0', ' '])('sends a term that is not blank (%j), one character included', async (term) => {
    vi.mocked(apiClient.get).mockResolvedValue({ data: { value: true, result: { event_plans: [plan] } } });

    await expect(searchEventPlans(term)).resolves.toEqual([plan]);
    expect(apiClient.get).toHaveBeenCalledWith('/event-plans/search', { params: { q: term } });
  });
});
