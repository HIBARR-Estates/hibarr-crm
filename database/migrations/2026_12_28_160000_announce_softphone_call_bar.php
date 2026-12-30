<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/** What's New entry. Copy: whats_new.entries.softphone-call-bar.* in resources/lang/{eng,de,tr,ru}/whats_new.php. */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'softphone-call-bar',
            'category' => 'calls',
            'kind' => 'improved',
            'feature_flag' => 'crm.softphone',
            'audience' => 'staff',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('softphone-call-bar');
    }
};
