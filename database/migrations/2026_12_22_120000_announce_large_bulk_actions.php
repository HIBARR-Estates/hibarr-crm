<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for bulk actions that run in batches with a progress count (HIB-2188).
 * No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.large-bulk-actions.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'large-bulk-actions',
            'category' => 'general',
            'kind' => 'improved',
            'audience' => 'staff',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('large-bulk-actions');
    }
};
