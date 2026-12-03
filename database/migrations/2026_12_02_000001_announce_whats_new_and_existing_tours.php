<?php

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Database\Migrations\Migration;

/**
 * First What's New entries: What's New itself (new for everyone on release, with
 * a two-week "New" badge on its sidebar item, agreed with the developer), plus
 * the features whose guided tours already shipped, dated when they shipped so
 * they appear under "Earlier" rather than as new. Copy: resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    /**
     * @return array<int, array<string, mixed>>
     */
    private function entries(): array
    {
        return [
            [
                'slug' => 'whats-new',
                'category' => 'general',
                'kind' => 'new',
                'tour_id' => 'whats-new-v1',
                'feature_flag' => 'crm.whats-new',
                'audience' => 'all',
                'nav_key' => 'whats-new',
                // nav_badge_until: defaults to 14 days after published_at (the release), as agreed.
                'is_highlighted' => true,
                'guide_steps' => 4,
                // published_at: defaults to when this migration runs, i.e. the release.
            ],
            [
                'slug' => 'team-dashboard',
                'category' => 'dashboard',
                'tour_id' => 'team-dashboard-v1',
                'feature_flag' => 'crm.team-dashboard',
                'permission' => 'view_team_dashboard',
                'guide_steps' => 3,
                'published_at' => '2026-09-21 09:00:00',
            ],
            [
                'slug' => 'personal-dashboard',
                'category' => 'dashboard',
                'tour_id' => 'personal-dashboard-v1',
                'feature_flag' => 'crm.personal-dashboard',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
            [
                'slug' => 'deal-page-redesign',
                'category' => 'deals',
                'tour_id' => 'deal-redesign-v1',
                'feature_flag' => 'crm.deal-view-redesign',
                'permission' => 'view_deals',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
            [
                'slug' => 'lead-page-redesign',
                'category' => 'leads',
                'tour_id' => 'lead-redesign-v1',
                'feature_flag' => 'crm.lead-view-redesign',
                'permission' => 'view_lead',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
            [
                'slug' => 'tasks-workspace',
                'category' => 'tasks',
                'tour_id' => 'tasks-list-v1',
                'feature_flag' => 'crm.tasks-workspace-redesign',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
            [
                'slug' => 'deals-list-guide',
                'category' => 'deals',
                'kind' => 'improved',
                'tour_id' => 'deals-list-v1',
                'feature_flag' => 'crm.list-product-tours',
                'permission' => 'view_deals',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
            [
                'slug' => 'leads-list-guide',
                'category' => 'leads',
                'kind' => 'improved',
                'tour_id' => 'leads-list-v1',
                'feature_flag' => 'crm.list-product-tours',
                'permission' => 'view_lead',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
            [
                'slug' => 'preferences-guide',
                'category' => 'settings',
                'kind' => 'improved',
                'tour_id' => 'preferences-v1',
                'feature_flag' => 'crm.list-product-tours',
                'audience' => 'all',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
            [
                'slug' => 'reminder-preferences-guide',
                'category' => 'settings',
                'kind' => 'improved',
                'tour_id' => 'reminder-preferences-v1',
                'feature_flag' => 'crm.list-product-tours',
                'guide_steps' => 3,
                'published_at' => '2026-09-16 09:00:00',
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->entries() as $entry) {
            FeatureAnnouncements::upsert($entry);
        }
    }

    public function down(): void
    {
        foreach ($this->entries() as $entry) {
            FeatureAnnouncements::remove($entry['slug']);
        }
    }
};
