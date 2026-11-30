<?php

namespace NewSolari\EventPlanning\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Core\Http\PartitionContext;
use NewSolari\EventPlanning\Models\EventPlan;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes to a plan's contents (/api/event-plans/{id}/… nodes, connections, drawings, recurring
 * patterns, seat plans, tables, assignments, check-in) need WRITE access to the plan: system
 * user, partition admin, the owner, or a live write share.
 *
 * Until 2026-11-29 these endpoints checked only that the caller could read the plan, so anyone
 * could change a public plan, or one shared with them read-only. A reader is now refused with
 * 403; someone who cannot read the plan gets the controller's 404.
 *
 * A route middleware rather than a check in each action: it runs before the actions' form
 * requests, so a reader gets 403 rather than a validation error, and no write route can be
 * added to the group without it (EventPlanWriteAccessTest sweeps every write route).
 */
class RequireEventPlanWriteAccess
{
    /**
     * @param  Closure(Request): Response  $next  the rest of the pipeline (Laravel's middleware
     *         contract: the router turns every action's result into a Response)
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->attributes->get('authenticated_user');
        if (! $user instanceof IdentityUserContract) {
            return $this->refuse('Authentication required', 401);
        }
        if ($user->isSystemUser()) {
            return $next($request);
        }

        $partitionId = PartitionContext::current($request);
        if (! $partitionId) {
            return $this->refuse('Partition ID is required', 400);
        }

        $plan = EventPlan::where('record_id', (string) $request->route('id'))
            ->where('partition_id', $partitionId)
            ->first();
        if (! $plan) {
            return $this->refuse('Event plan not found', 404);
        }

        if ($user->isPartitionAdmin($partitionId) || $plan->canEditContent($user)) {
            return $next($request);
        }

        return $plan->canAccess($user->getRecordId())
            ? $this->refuse('Permission denied: you can view this event plan but not change it', 403)
            : $this->refuse('Event plan not found', 404);
    }

    private function refuse(string $message, int $code): JsonResponse
    {
        return response()->json(['value' => false, 'result' => $message, 'code' => $code], $code);
    }
}
