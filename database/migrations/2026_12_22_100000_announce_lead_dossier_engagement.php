<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the lead dossier's one-at-a-time sections and the Marketing
 * engagement checklist. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.lead-dossier-engagement.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'lead-dossier-engagement',
            'category' => 'leads',
            'kind' => 'improved',
            'feature_flag' => 'crm.lead-view-redesign',
            'audience' => 'staff',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('lead-dossier-engagement');
    }
};
