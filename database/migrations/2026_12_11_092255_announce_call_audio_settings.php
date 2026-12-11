<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry. Copy: whats_new.entries.call-audio-settings.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'call-audio-settings',
            'category' => 'calls',
            'kind' => 'new',
            'target_url' => '/account/settings/call-bridge',
            'feature_flag' => 'crm.softphone',
            'permission' => 'manage_calls',
            'audience' => 'staff',
            'published_at' => '2026-12-18',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('call-audio-settings');
    }
};
