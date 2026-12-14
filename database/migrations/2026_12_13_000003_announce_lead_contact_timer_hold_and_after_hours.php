<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for holding a lead's contact timer by hand and for the out-of-hours response time.
 * No published_at: it publishes when the migration runs, i.e. at the release.
 * Copy: whats_new.entries.lead-contact-timer-hold-after-hours.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'lead-contact-timer-hold-after-hours',
            'category' => 'leads',
            'kind' => 'improved',
            'feature_flag' => 'crm.lead-contact-sla',
            'audience' => 'staff',
            'target_url' => '/account/lead-contact',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('lead-contact-timer-hold-after-hours');
    }
};
