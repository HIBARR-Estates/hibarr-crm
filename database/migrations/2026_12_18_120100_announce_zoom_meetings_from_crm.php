<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for Zoom meetings created from the CRM: leave the Zoom link
 * empty and the meeting is created in the organizer's connected Zoom account.
 * Gated on integrations.zoho-calendar-sync. No published_at: it publishes when
 * the migration runs.
 * Copy: whats_new.entries.zoom-meetings-from-crm.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'zoom-meetings-from-crm',
            'category' => 'meetings',
            'kind' => 'new',
            'feature_flag' => 'integrations.zoho-calendar-sync',
            'audience' => 'staff',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('zoom-meetings-from-crm');
    }
};
