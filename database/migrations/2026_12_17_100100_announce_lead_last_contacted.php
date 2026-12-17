<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for "Last contacted": the 30-day contact rhythm on the lead page (crm.lead-last-contacted).
 * No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.lead-last-contacted.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'lead-last-contacted',
            'category' => 'leads',
            'kind' => 'new',
            'feature_flag' => 'crm.lead-last-contacted',
            'audience' => 'staff',
            'target_url' => '/account/lead-contact',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('lead-last-contacted');
    }
};
