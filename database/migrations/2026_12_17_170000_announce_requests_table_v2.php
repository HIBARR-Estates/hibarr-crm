<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned request queues (availability, edit access, publish): columns that fit the screen without sideways scrolling.
 * Gated on crm.requests-table-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.requests-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'requests-table-v2',
            'category' => 'properties',
            'kind' => 'improved',
            'feature_flag' => 'crm.requests-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/availability-requests',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('requests-table-v2');
    }
};
