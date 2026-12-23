<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry. Copy: whats_new.entries.qualification-deal-mapping.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'qualification-deal-mapping',
            'category' => 'leads',
            'kind' => 'new',
            'target_url' => '/account/qualification-field-mapping',
            'feature_flag' => 'crm.qualification-deal-mapping',
            'permission' => 'manage_qualification_mapping',
            'audience' => 'staff',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('qualification-deal-mapping');
    }
};
