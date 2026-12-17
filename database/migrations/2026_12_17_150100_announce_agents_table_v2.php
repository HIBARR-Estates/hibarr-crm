<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned Agents list: columns that fit the screen without sideways scrolling.
 * Gated on crm.agents-table-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.agents-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'agents-table-v2',
            'category' => 'general',
            'kind' => 'improved',
            'feature_flag' => 'crm.agents-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/agents',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('agents-table-v2');
    }
};
