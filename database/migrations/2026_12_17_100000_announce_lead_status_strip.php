<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the lead page's status strip and "next best step" bar (crm.lead-status-strip).
 * No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.lead-status-strip.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'lead-status-strip',
            'category' => 'leads',
            'kind' => 'improved',
            'feature_flag' => 'crm.lead-status-strip',
            'audience' => 'staff',
            'target_url' => '/account/lead-contact',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('lead-status-strip');
    }
};
