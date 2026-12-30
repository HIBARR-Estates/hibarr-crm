<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry. Copy: whats_new.entries.deal-lead-search.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'deal-lead-search',
            'category' => 'deals',
            'kind' => 'improved',
            'target_url' => '/account/deals',
            'audience' => 'staff',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('deal-lead-search');
    }
};
