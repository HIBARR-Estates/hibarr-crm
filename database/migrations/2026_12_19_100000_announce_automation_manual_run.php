<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for running an automation by hand ("Run now") and the Manual trigger. No
 * published_at: it publishes when the migration runs, i.e. at the release.
 * Copy: whats_new.entries.automation-manual-run.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'automation-manual-run',
            'category' => 'settings',
            'kind' => 'new',
            'feature_flag' => 'crm.automation-v2',
            'audience' => 'staff',
            // The destination (AutomationSettingController) needs this permission at level "all";
            // What's New can only check that it is not "none", so partial holders still see the entry.
            'permission' => 'manage_company_setting',
            'target_url' => '/account/settings/automation/automations',
            'guide_steps' => 4,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('automation-manual-run');
    }
};
