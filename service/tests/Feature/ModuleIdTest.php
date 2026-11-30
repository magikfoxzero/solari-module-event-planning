<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\Core\Module\ModuleRegistry;
use NewSolari\EventPlanning\EventPlanningModule;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use Tests\TestCase;

/**
 * The module has one id, its class's: 'event-planning' (EventPlanningModule::getId(), the id
 * ModuleRegistry registers it by; decided 2026-11-30). module.json said "event-plans", and so did
 * the routes' module.enabled check and this service's config/modules.php toggle
 * (MODULE_EVENT_PLANS_ENABLED). So:
 *  - MODULE_EVENT_PLANNING_ENABLED=false, the module's flag by core's rule (MODULE_<SLUG>_ENABLED
 *    of the module id, core config/modules.php env_toggles), turned the registry's module off but
 *    left every route up: they asked about "event-plans";
 *  - the frontend manifest (module.json ids) named the module "event-plans", an id the SPA's
 *    module registry does not have (it loads 'event-planning'), so its pages were not loaded;
 *  - partition-app lookups by plugin id found no module ('event-plans-meta-app').
 * The flag is MODULE_EVENT_PLANNING_ENABLED now; verification/bin/check_app_ids.py checks that
 * every module.json id, module.enabled check and config toggle names a module class's id.
 */
class ModuleIdTest extends TestCase
{
    use RefreshDatabase;

    private const FLAG = 'MODULE_EVENT_PLANNING_ENABLED';

    /** The flag as the environment sets it: before the app boots and reads its config. */
    protected function setUp(): void
    {
        self::environment(self::FLAG, 'false');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::environment(self::FLAG, null);
    }

    private static function environment(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    public function test_the_modules_flag_turns_its_routes_off(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-flag', 'name' => 'Flag', 'is_active' => true]);
        $user = IdentityUser::create([
            'record_id' => 'user-ep-flag', 'partition_id' => $partition->record_id, 'username' => 'epflag',
            'email' => 'epflag@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->setSystemUser(true);

        $this->assertFalse(app(ModuleRegistry::class)->isEnabled((new EventPlanningModule())->getId()), 'the registry');
        foreach (['/api/event-plans', '/api/event-plans/stats'] as $url) {
            $response = $this->authenticateAs($user, $partition->record_id)->getJson($url);
            $this->assertSame(503, $response->status(), "{$url}: ".$response->getContent());
            $this->assertStringContainsString("The 'event-planning' module is disabled", $response->getContent());
        }
    }

    public function test_module_json_names_the_module_by_its_class_id(): void
    {
        $file = dirname((string) (new \ReflectionClass(EventPlanningModule::class))->getFileName(), 2).'/module.json';
        $manifest = json_decode((string) file_get_contents($file), true);

        $this->assertIsArray($manifest);
        $this->assertSame((new EventPlanningModule())->getId(), $manifest['id']);
        $this->assertSame('event-planning-meta-app', $manifest['id'].'-'.$manifest['type'], 'the plugin id, as the routes and the SPA name it');
    }
}
