<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the "Managed by me" (relationship-manager) pill on the Leads list. The pill also
 * needs crm.record-scope-pills and a view_lead scope beyond added; an entry takes one flag and
 * one permission, so it is gated on the RM feature and the copy states those limits.
 * No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.lead-rm-scope-pill.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'lead-rm-scope-pill',
            'category' => 'leads',
            'kind' => 'improved',
            'feature_flag' => 'crm.lead-relationship-managers',
            'audience' => 'staff',
            'permission' => 'view_lead',
            'target_url' => '/account/lead-contact',
            'guide_steps' => 3,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('lead-rm-scope-pill');
    }
};
