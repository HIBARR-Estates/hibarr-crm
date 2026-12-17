<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned Leads list: six columns that fit the screen without sideways
 * scrolling. Gated on crm.leads-table-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.leads-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'leads-table-v2',
            'category' => 'leads',
            'kind' => 'improved',
            'feature_flag' => 'crm.leads-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/lead-contact',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('leads-table-v2');
    }
};
