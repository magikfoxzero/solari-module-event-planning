<?php

namespace Tests;

use NewSolari\Core\Testing\DispatchesActionsLikeWebos;
use NewSolari\Core\Testing\ForgetsGuards;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use DispatchesActionsLikeWebos;
    use ForgetsGuards;

    protected function authenticateAs(IdentityUser $user, ?string $partitionId = null)
    {
        $headers = [
            'x-api-key' => $user->username,
            'x-secret-key' => 'password',
            'X-Test-User-Id' => $user->record_id,
        ];

        if ($partitionId) {
            $headers['X-Partition-ID'] = $partitionId;
        }

        return $this->withHeaders($headers)
            ->withoutMiddleware('auth.api')
            ->withMiddleware(\NewSolari\Core\Security\TestAuthenticationMiddleware::class);
    }

    /** What generating a pattern's events asks besides event-planning.update (LEAK-MAP, 2026-12-24). */
    protected function mayCreateEvents(Group|IdentityUser $who): void
    {
        $who->assignPermission(self::eventsPermission('create', $who->partition_id));
    }

    /** What removing them with their pattern or plan asks besides (LEAK-MAP, 2026-12-25). */
    protected function mayDeleteEvents(Group|IdentityUser $who): void
    {
        $who->assignPermission(self::eventsPermission('delete', $who->partition_id));
    }

    private static function eventsPermission(string $action, string $partitionId): string
    {
        return Permission::firstOrCreate(['name' => "events.{$action}"], [
            'permission_type' => ucfirst($action), 'entity_type' => 'Event', 'partition_id' => $partitionId, 'plugin_id' => 'events-mini-app',
        ])->record_id;
    }
}
