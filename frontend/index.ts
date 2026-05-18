import type { ModuleFrontend } from '@/shared/types/module';
import { useEventPlanningStore } from './store';

const module: ModuleFrontend = {
  id: 'event-planning',
  pluginId: 'event-planning-meta-app',
  routes: () => import('./routes'),
  navigation: {
    label: 'Event Planning',
    icon: 'CalendarDays',
    section: 'apps',
    path: '/apps/event-planning',
    order: 4,
  },
  dashboardCards: [
    { path: '/apps/event-planning', label: 'Event Planning', icon: 'CalendarDays', color: 'from-violet-600 to-indigo-600', order: 20 },
  ],
  homepageKey: 'event-planning',
  onLogout: () => {
    useEventPlanningStore.setState({
      eventPlans: [], currentEventPlan: null,
      nodes: [], connections: [], drawings: [],
      stats: null, calendarEvents: [], calendarMonthData: null,
      recurringPatterns: [],
    });
  },
};

export default module;
