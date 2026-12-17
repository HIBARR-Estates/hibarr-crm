<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned saved summaries and project locations tables: columns that fit the screen without sideways scrolling.
 * Gated on crm.reports-table-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.reports-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'reports-table-v2',
            'category' => 'reports',
            'kind' => 'improved',
            'feature_flag' => 'crm.reports-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/agent-reports/saved-summaries',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('reports-table-v2');
    }
};
