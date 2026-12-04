<?php

/*
|--------------------------------------------------------------------------
| What's New
|--------------------------------------------------------------------------
|
| Defaults for the user-facing "What's New" feed (WhatsNewService). Entries
| are written by migrations through App\Support\WhatsNew\FeatureAnnouncements;
| their copy lives in resources/lang/{eng,de,tr,ru}/whats_new.php.
| Rules for agents: AGENTS.md "What's New" and .claude/skills/whats-new-entry.
|
*/

return [
    // How many days an entry counts as "new" after it is published, when the
    // entry does not set its own new_for_days.
    'new_for_days' => (int) env('WHATS_NEW_NEW_FOR_DAYS', 14),

    // How many days a sidebar "New" badge shows when an entry names a nav_key
    // without a nav_badge_until date. Agents ask the developer for the real date.
    'nav_badge_days' => (int) env('WHATS_NEW_NAV_BADGE_DAYS', 14),

    // Per-user summary (sidebar count, nav badges) cache, in seconds.
    'cache_ttl' => (int) env('WHATS_NEW_CACHE_TTL', 300),

    // Shared by both sides: the tour registry the PHP gate and the React page read.
    'tour_registry_path' => resource_path('js/Components/ProductTour/tour-registry.json'),

    // Allowed values, checked when an entry is written.
    'categories' => [
        'general', 'dashboard', 'leads', 'deals', 'tasks', 'meetings', 'calls',
        'properties', 'projects', 'partners', 'reports', 'settings', 'agent-workspace',
    ],
    'kinds' => ['new', 'improved'],
    'audiences' => ['staff', 'partner', 'all'],
];
