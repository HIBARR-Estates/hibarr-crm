<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for lead financial assessments (the Financials tab on a lead). Gated by its feature
 * flag and by the permission needed to open the tab, so only people who can use it read about it.
 * Publishes when this migration runs, i.e. at the release.
 * Copy: whats_new.entries.lead-financial-assessments.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'lead-financial-assessments',
            'category' => 'leads',
            'kind' => 'new',
            'feature_flag' => 'crm.lead-financial-assessments',
            'permission' => 'view_lead_financials',
            'guide_steps' => 6,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('lead-financial-assessments');
    }
};
