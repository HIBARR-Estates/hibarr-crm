<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the What's New banner (crm.whats-new-banner).
 * No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.whats-new-banner.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'whats-new-banner',
            'category' => 'general',
            'kind' => 'new',
            'feature_flag' => 'crm.whats-new-banner',
            'audience' => 'all',
            'target_url' => '/account/whats-new',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('whats-new-banner');
    }
};
