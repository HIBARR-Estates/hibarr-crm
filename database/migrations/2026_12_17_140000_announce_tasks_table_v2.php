<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned Tasks list: four columns that fit the screen without sideways
 * scrolling, status as a dropdown and assignees changeable from the row. Gated on crm.tasks-table-v2.
 * No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.tasks-table-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'tasks-table-v2',
            'category' => 'tasks',
            'kind' => 'improved',
            'feature_flag' => 'crm.tasks-table-v2',
            'audience' => 'staff',
            'target_url' => '/account/tasks',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('tasks-table-v2');
    }
};
