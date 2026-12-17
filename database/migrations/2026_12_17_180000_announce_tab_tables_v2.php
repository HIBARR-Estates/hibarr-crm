<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned deal, lead and agent tab tables (follow-ups, proposals, history, GDPR, recommendations, offers, deals): columns that fit the screen without sideways scrolling.
 * Gated on crm.tab-tables-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.tab-tables-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'tab-tables-v2',
            'category' => 'deals',
            'kind' => 'improved',
            'feature_flag' => 'crm.tab-tables-v2',
            'audience' => 'staff',
            'target_url' => '/account/deals',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('tab-tables-v2');
    }
};
