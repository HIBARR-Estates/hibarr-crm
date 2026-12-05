<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the automation settings changes: categories with a category filter, a page
 * selector and a URL per screen, step-by-step save errors, and many more lead fields (picked from
 * dropdowns) in the "Set field value" step. Gated by the automation feature flag. Publishes when this
 * migration runs, i.e. at the release.
 * Copy: whats_new.entries.automation-categories-pages-errors.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'automation-categories-pages-errors',
            'category' => 'settings',
            'kind' => 'improved',
            'feature_flag' => 'crm.automation-v2',
            'target_url' => '/account/settings/automation/automations',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('automation-categories-pages-errors');
    }
};
