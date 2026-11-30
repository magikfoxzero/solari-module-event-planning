<?php

return [
    // keyed by the module's id, EventPlanningModule::getId(), and read from its flag,
    // MODULE_<ID>_ENABLED (core config/modules.php env_toggles): this said 'event-plans' and
    // MODULE_EVENT_PLANS_ENABLED, which no other part of the stack knew (2026-11-30)
    'event-planning' => [
        'enabled' => env('MODULE_EVENT_PLANNING_ENABLED', true),
    ],
];
