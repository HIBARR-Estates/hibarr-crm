<?php

use App\Models\FeatureAnnouncement;
use App\Services\WhatsNew\WhatsNewService;
use Illuminate\Database\Migrations\Migration;

/**
 * The agent teams What's New entry pointed at /agent-teams-settings, which does not exist:
 * the page lives under the account prefix. Only the URL is corrected (not re-upserted), so the
 * entry keeps its original publish date and is not shown as new again.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncement::where('slug', 'agent-teams')
            ->where('target_url', '/agent-teams-settings')
            ->update(['target_url' => '/account/agent-teams-settings']);

        WhatsNewService::bumpVersion();
    }

    public function down(): void
    {
        FeatureAnnouncement::where('slug', 'agent-teams')
            ->where('target_url', '/account/agent-teams-settings')
            ->update(['target_url' => '/agent-teams-settings']);

        WhatsNewService::bumpVersion();
    }
};
