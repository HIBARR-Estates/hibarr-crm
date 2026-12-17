<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entry for the redesigned MLM tables (admin ledger, levels, cycles, metrics; agent commissions, deals, network, invitations, level history): columns that fit the screen without sideways scrolling.
 * Gated on crm.mlm-tables-v2. No published_at: it publishes when the migration runs.
 * Copy: whats_new.entries.mlm-tables-v2.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'mlm-tables-v2',
            'category' => 'partners',
            'kind' => 'improved',
            'feature_flag' => 'crm.mlm-tables-v2',
            'audience' => 'staff',
            'target_url' => '/account/mlm/commissions',
            'guide_steps' => 2,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('mlm-tables-v2');
    }
};
