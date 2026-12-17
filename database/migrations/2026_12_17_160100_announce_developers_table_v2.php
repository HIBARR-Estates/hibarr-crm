<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned Developers area tables (construction projects, a developer's projects and offers): columns that fit the screen without sideways scrolling.
 * Gated on crm.developers-table-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.developers-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'developers-table-v2',
            'category' => 'projects',
            'kind' => 'improved',
            'feature_flag' => 'crm.developers-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/developers',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('developers-table-v2');
    }
};
