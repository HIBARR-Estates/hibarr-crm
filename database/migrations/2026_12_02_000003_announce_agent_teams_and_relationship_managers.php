<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * What's New entries for agent teams (Settings > Agent teams) and relationship
 * managers on leads. Each is gated by its own flag and by the permission needed
 * to use it. Both publish when this migration runs, i.e. at the release.
 * Copy: whats_new.entries.{agent-teams,lead-relationship-managers}.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'agent-teams',
            'category' => 'settings',
            'kind' => 'new',
            'feature_flag' => 'crm.agent-teams',
            'permission' => 'manage_agent_teams',
            'target_url' => '/account/agent-teams-settings',
            'guide_steps' => 5,
        ]);

        FeatureAnnouncements::upsert([
            'slug' => 'lead-relationship-managers',
            'category' => 'leads',
            'kind' => 'new',
            'feature_flag' => 'crm.lead-relationship-managers',
            'permission' => 'manage_lead_relationship_managers',
            'guide_steps' => 4,
        ]);
    }

    public function down(): void
    {
        FeatureAnnouncements::remove('agent-teams');
        FeatureAnnouncements::remove('lead-relationship-managers');
    }
};
