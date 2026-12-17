<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned Offers list: columns that fit the screen without sideways scrolling.
 * Gated on crm.offers-table-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.offers-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'offers-table-v2',
            'category' => 'properties',
            'kind' => 'improved',
            'feature_flag' => 'crm.offers-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/offers',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('offers-table-v2');
    }
};
