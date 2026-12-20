<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * The "Zoom meetings from the CRM" What's New entry shows only while
 * crm.zoom-meeting-sync is on, the flag that now gates the feature (HIB-2168).
 * Same fields as 2026_12_18_120100 otherwise; published_at keeps its date.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->announce('crm.zoom-meeting-sync');
    }

    public function down(): void
    {
        $this->announce('integrations.zoho-calendar-sync');
    }

    private function announce(string $flag): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'zoom-meetings-from-crm',
            'category' => 'meetings',
            'kind' => 'new',
            'feature_flag' => $flag,
            'audience' => 'staff',
            'guide_steps' => 3,
        ]);
    }
};
