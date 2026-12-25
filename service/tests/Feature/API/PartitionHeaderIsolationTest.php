<?php

namespace Tests\Feature\API;

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;
use Tests\TestCase;

/**
 * Reproduced 2026-11-29: AuthenticationMiddleware validated X-Partition first while this
 * controller read the raw X-Partition-ID header, so a user who sent their own partition in
 * X-Partition and another tenant's in X-Partition-ID created an event plan in the other tenant.
 *
 * These requests go through the real AuthenticationMiddleware with an RS256 JWT (no
 * X-Test-User-Id, so TestAuthenticationMiddleware stays out of the way).
 */
class PartitionHeaderIsolationTest extends TestCase
{
    use RefreshDatabase;

    private IdentityPartition $partition;

    private IdentityPartition $victim;

    private IdentityUser $user;

    private string $privateKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partition = IdentityPartition::create(['record_id' => 'partition-ep-iso-a', 'name' => 'Iso A', 'is_active' => true]);
        $this->victim = IdentityPartition::create(['record_id' => 'partition-ep-iso-b', 'name' => 'Iso B', 'is_active' => true]);

        $this->user = IdentityUser::create([
            'record_id' => 'user-ep-iso-1',
            'partition_id' => $this->partition->record_id,
            'username' => 'episouser',
            'email' => 'episo@example.com',
            'password_hash' => 'password',
            'is_active' => true,
        ]);
        $this->user->partitions()->attach($this->partition->record_id);

        $group = Group::create(['record_id' => 'group-ep-iso', 'name' => 'Iso Users', 'partition_id' => $this->partition->record_id, 'is_active' => true]);
        foreach (['read', 'create'] as $action) {
            $permission = Permission::create([
                'record_id' => "perm-ep-iso-{$action}",
                'name' => "event-planning.{$action}", // the names the routes check
                'permission_type' => ucfirst($action),
                'entity_type' => 'EventPlan',
                'partition_id' => $this->partition->record_id,
                'plugin_id' => 'event-planning-meta-app',
            ]);
            $group->assignPermission($permission->record_id);
        }
        $group->addUser($this->user->record_id);

        // Validate tokens against a key made for this test (monorepo mode: local public key).
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $this->privateKey = $privateKey;
        $publicKeyPath = tempnam(sys_get_temp_dir(), 'oidc-pub-');
        file_put_contents($publicKeyPath, openssl_pkey_get_details($key)['key']);
        config([
            'services.identity.endpoint' => null,
            'jwt.oidc.public_key_paths' => $publicKeyPath,
            'jwt.oidc.issuer' => 'https://auth.test.local',
        ]);
    }

    private function storePlan(array $headers, string $title)
    {
        $now = time();
        $token = JWT::encode([
            'iss' => 'https://auth.test.local', 'aud' => 'solari', 'iat' => $now, 'nbf' => $now, 'exp' => $now + 3600,
            'jti' => (string) Str::uuid(), 'sid' => bin2hex(random_bytes(16)), // a session token carries its sid
            'sub' => $this->user->record_id, 'partition_id' => $this->user->partition_id,
        ], $this->privateKey, 'RS256', \NewSolari\Core\Crypto\TokenKey::fromPem($this->privateKey)->id);

        return $this->withHeaders(array_merge(['Authorization' => 'Bearer '.$token], $headers))
            ->postJson('/api/event-plans', [
                'title' => $title,
                'start_date' => now()->addDays(30)->format('Y-m-d'),
            ]);
    }

    public function test_store_with_conflicting_partition_headers_cannot_write_into_another_partition(): void
    {
        $response = $this->storePlan([
            'X-Partition' => $this->partition->record_id,   // validated by the middleware
            'X-Partition-ID' => $this->victim->record_id,   // what the controller used to write into
        ], 'Cross-tenant plan');

        $response->assertStatus(400);
        $this->assertSame(0, EventPlan::withoutGlobalScopes()->where('partition_id', $this->victim->record_id)->count());
        $this->assertSame(0, EventPlan::withoutGlobalScopes()->where('title', 'Cross-tenant plan')->count());
    }

    public function test_store_uses_the_validated_partition_when_only_x_partition_is_sent(): void
    {
        $this->storePlan(['X-Partition' => $this->partition->record_id], 'X-Partition plan')->assertStatus(201);

        $this->assertSame($this->partition->record_id, EventPlan::withoutGlobalScopes()->where('title', 'X-Partition plan')->value('partition_id'));
    }

    public function test_store_without_a_partition_header_uses_the_home_partition(): void
    {
        $this->storePlan([], 'Home plan')->assertStatus(201);

        $this->assertSame($this->partition->record_id, EventPlan::withoutGlobalScopes()->where('title', 'Home plan')->value('partition_id'));
    }
}
