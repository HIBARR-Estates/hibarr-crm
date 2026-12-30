<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry, for every agent: "Save to deals" is on the lead page. Setting up the rules needs a permission,
 * which the guide says. Copy: whats_new.entries.qualification-deal-mapping.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'qualification-deal-mapping',
            'category' => 'leads',
            'kind' => 'new',
            'target_url' => '/account/lead-contact',
            'feature_flag' => 'crm.qualification-deal-mapping',
            'audience' => 'staff',
            'guide_steps' => 5,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('qualification-deal-mapping');
    }
};
