<?php

namespace Tests\Feature\WhatsNew;

use App\Models\FeatureAnnouncement;
use App\Services\WhatsNew\WhatsNewService;
use Illuminate\Support\Carbon;

/**
 * The first entries, written by 2026_12_02_000001_announce_whats_new_and_existing_tours.
 * RefreshDatabase runs migrations once per process, before any test clock is
 * set, so "release" is whenever the suite started; the clock is moved to just
 * after it.
 */
class WhatsNewBackfillTest extends WhatsNewTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $release = FeatureAnnouncement::where('slug', 'whats-new')->value('published_at');
        Carbon::setTestNow(Carbon::parse($release)->addHour());
    }

    public function test_whats_new_itself_is_announced_to_everyone_with_a_two_week_nav_badge(): void
    {
        $entry = FeatureAnnouncement::where('slug', 'whats-new')->firstOrFail();

        $this->assertSame('all', $entry->audience);
        $this->assertSame('whats-new', $entry->nav_key);
        $this->assertSame('whats-new-v1', $entry->tour_id);
        $this->assertTrue($entry->is_highlighted);
        $this->assertSame(
            $entry->published_at->copy()->addDays(14)->toDateString(),
            $entry->nav_badge_until->toDateString(),
        );
    }

    public function test_every_shipped_tour_is_linked_from_an_entry(): void
    {
        $this->assertEqualsCanonicalizing(
            [
                'whats-new-v1',
                'personal-dashboard-v1',
                'team-dashboard-v1',
                'leads-list-v1',
                'lead-redesign-v1',
                'deals-list-v1',
                'deal-redesign-v1',
                'tasks-list-v1',
                'preferences-v1',
                'reminder-preferences-v1',
            ],
            FeatureAnnouncement::whereNotNull('tour_id')->pluck('tour_id')->all(),
        );
    }

    public function test_features_that_shipped_before_are_listed_as_earlier_not_new(): void
    {
        $user = $this->staffUser([
            'view_deals' => 'all',
            'view_lead' => 'all',
            'view_team_dashboard' => 'all',
        ]);

        $entries = collect(app(WhatsNewService::class)->entriesFor($user))->keyBy('slug');

        $this->assertTrue($entries['whats-new']['isNew']);
        foreach ($entries->except('whats-new') as $slug => $entry) {
            $this->assertFalse($entry['isNew'], "{$slug} shipped before What's New and should not be new.");
        }
        $this->assertSame(1, app(WhatsNewService::class)->summaryFor($user)['unseenCount']);
    }

    public function test_partners_see_whats_new_and_the_entries_meant_for_everyone(): void
    {
        $partner = $this->partnerUser();

        $slugs = array_column(app(WhatsNewService::class)->entriesFor($partner), 'slug');

        $this->assertContains('whats-new', $slugs);
        $this->assertContains('preferences-guide', $slugs);
        $this->assertNotContains('deal-page-redesign', $slugs);
    }

    public function test_rolling_back_removes_the_entries(): void
    {
        $migration = require database_path('migrations/2026_12_02_000001_announce_whats_new_and_existing_tours.php');

        $migration->down();
        $this->assertSame(0, FeatureAnnouncement::count());

        Carbon::setTestNow(Carbon::now()->addDay());
        $migration->up();
        $this->assertSame(10, FeatureAnnouncement::count());
    }
}
