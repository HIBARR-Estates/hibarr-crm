<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for referrers seeing the leads they referred in the Leads list
 * (crm.lead-referrer-access). No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.lead-referrer-access.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'lead-referrer-access',
            'category' => 'leads',
            'kind' => 'improved',
            'feature_flag' => 'crm.lead-referrer-access',
            'audience' => 'staff',
            'permission' => 'view_lead',
            'target_url' => '/account/lead-contact',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('lead-referrer-access');
    }
};
