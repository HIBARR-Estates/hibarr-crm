<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned Deals list: five columns that fit the screen without sideways
 * scrolling, and the agent changeable from the row. Gated on crm.deals-table-v2. No published_at: it
 * publishes when the migration runs. Copy: whats_new.entries.deals-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'deals-table-v2',
            'category' => 'deals',
            'kind' => 'improved',
            'feature_flag' => 'crm.deals-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/deals',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('deals-table-v2');
    }
};
