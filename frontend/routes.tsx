import { EventPlanningPage } from './pages/EventPlanningPage';
import { EventPlanCanvasPage } from './pages/EventPlanCanvasPage';
import type { RouteObject } from 'react-router-dom';

const routes: RouteObject[] = [
  { path: '/apps/event-planning', element: <EventPlanningPage /> },
  { path: '/apps/event-planning/:id', element: <EventPlanCanvasPage /> },
  { path: '/apps/event-planning/:id/canvas', element: <EventPlanCanvasPage /> },
];

export default routes;
