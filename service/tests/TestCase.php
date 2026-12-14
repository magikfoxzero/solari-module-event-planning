<?php

namespace Tests;

use NewSolari\Core\Testing\DispatchesActionsLikeWebos;
use NewSolari\Core\Testing\ForgetsGuards;
use NewSolari\Identity\Models\IdentityUser;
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
}
