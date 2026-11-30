<?php

namespace NewSolari\EventPlanning;

use NewSolari\Core\Module\Contracts\ModuleInterface;

class EventPlanningModule implements ModuleInterface
{
    public function getId(): string { return 'event-planning'; }
    public function getName(): string { return 'Event Planning'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getType(): string { return 'meta-app'; }

    public function install(): void {}
    public function uninstall(): void {}
    public function enable(): void {}
    public function disable(): void {}

    /** @return array<string, string> module id => version constraint */
    public function getDependencies(): array { return ['core' => '>=1.0.0']; }

    /** @return array<string, string> module id => version constraint */
    public function getOptionalDependencies(): array { return []; }

    public function getServiceContract(): ?string { return null; }

    /** @return array<mixed>|null the "frontend" section of module.json (decoded JSON) */
    public function getFrontendManifest(): ?array
    {
        $json = file_get_contents(__DIR__ . '/../module.json');
        $manifest = $json === false ? null : json_decode($json, true);
        $frontend = is_array($manifest) ? ($manifest['frontend'] ?? null) : null;

        return is_array($frontend) ? $frontend : null;
    }
}
