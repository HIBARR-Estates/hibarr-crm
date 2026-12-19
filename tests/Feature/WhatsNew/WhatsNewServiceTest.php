<?php

namespace Tests\Feature\WhatsNew;

use App\Models\Lead;
use App\Models\UserFeatureAnnouncement;
use App\Models\UserProductTour;
use App\Services\WhatsNew\WhatsNewService;
use Illuminate\Support\Carbon;

class WhatsNewServiceTest extends WhatsNewTestCase
{
    private WhatsNewService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearAnnouncements();
        $this->service = app(WhatsNewService::class);
    }

    // ---------- what counts as new ----------

    public function test_a_recent_entry_published_after_the_user_joined_is_new_and_counted(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page']);

        $this->assertSame(1, $this->service->summaryFor($user)['unseenCount']);
        $this->assertTrue($this->entry($user, 'calls-page')['isNew']);
    }

    public function test_an_entry_is_no_longer_new_after_the_default_fourteen_days(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page', 'published_at' => Carbon::now()->subDays(14)]);

        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);
        $this->assertFalse($this->entry($user, 'calls-page')['isNew']);
    }

    public function test_the_new_window_follows_config_when_the_entry_sets_none(): void
    {
        config(['whats-new.new_for_days' => 30]);
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page', 'published_at' => Carbon::now()->subDays(20)]);

        $this->assertTrue($this->entry($user, 'calls-page')['isNew']);
    }

    public function test_an_entry_can_set_its_own_new_window(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'short', 'new_for_days' => 3, 'published_at' => Carbon::now()->subDays(4)]);
        $this->announce(['slug' => 'long', 'new_for_days' => 30, 'published_at' => Carbon::now()->subDays(20)]);

        $this->assertFalse($this->entry($user, 'short')['isNew']);
        $this->assertTrue($this->entry($user, 'long')['isNew']);
        $this->assertSame(1, $this->service->summaryFor($user)['unseenCount']);
    }

    public function test_entries_published_before_the_user_joined_are_listed_but_not_new(): void
    {
        $user = $this->staffUser();
        $user->created_at = Carbon::now()->subDay();
        $user->save();
        $this->announce(['slug' => 'calls-page', 'published_at' => Carbon::now()->subDays(3)]);

        $this->assertNotNull($this->entry($user, 'calls-page'));
        $this->assertFalse($this->entry($user, 'calls-page')['isNew']);
        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);
    }

    public function test_an_entry_scheduled_for_later_is_not_shown_until_it_is_published(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'next-week', 'published_at' => Carbon::now()->addWeek()]);

        $this->assertNull($this->entry($user, 'next-week'));
        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);

        Carbon::setTestNow(Carbon::now()->addWeek()->addHour());

        $this->assertNotNull($this->entry($user, 'next-week'));
        $this->assertTrue($this->entry($user, 'next-week')['isNew']);
    }

    // ---------- interactions ----------

    public function test_opening_an_entry_removes_it_from_the_count_for_that_user_only(): void
    {
        $alice = $this->staffUser();
        $bob = $this->staffUser();
        $entry = $this->announce(['slug' => 'calls-page']);
        $this->announce(['slug' => 'other-page']);

        $this->assertSame(2, $this->service->summaryFor($alice)['unseenCount']);

        $this->service->markOpened($alice, $entry);

        $this->assertSame(1, $this->service->summaryFor($alice)['unseenCount']);
        $this->assertFalse($this->entry($alice, 'calls-page')['isNew']);
        $this->assertTrue($this->entry($alice, 'calls-page')['opened']);
        $this->assertSame(2, $this->service->summaryFor($bob)['unseenCount']);
    }

    public function test_starting_the_tour_from_whats_new_also_clears_it(): void
    {
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'deals-list', 'tour_id' => 'deals-list-v1']);

        $this->service->markTourStarted($user, $entry);

        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);
        $this->assertFalse($this->entry($user, 'deals-list')['opened']);
    }

    public function test_an_entry_whose_tour_the_user_already_finished_is_not_new(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'deals-list', 'tour_id' => 'deals-list-v1']);

        $this->assertSame(1, $this->service->summaryFor($user)['unseenCount']);

        UserProductTour::markSeen($user->id, 'deals-list-v1');

        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);
    }

    public function test_opening_twice_keeps_the_first_timestamp_and_one_row(): void
    {
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'calls-page']);

        $this->service->markOpened($user, $entry);
        $first = UserFeatureAnnouncement::where('user_id', $user->id)->first()->opened_at;

        Carbon::setTestNow(Carbon::now()->addHour());
        $this->service->markOpened($user, $entry);

        $rows = UserFeatureAnnouncement::where('user_id', $user->id)->get();
        $this->assertCount(1, $rows);
        $this->assertTrue($rows->first()->opened_at->equalTo($first));
    }

    public function test_a_row_already_written_by_a_concurrent_request_is_filled_in_not_duplicated(): void
    {
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'calls-page']);

        // What the other tab's request left behind: the row exists, nothing recorded on it yet.
        UserFeatureAnnouncement::query()->insert([
            'user_id' => $user->id,
            'feature_announcement_id' => $entry->id,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
        $this->assertSame(1, $this->service->summaryFor($user)['unseenCount']);

        $row = $this->service->markOpened($user, $entry);

        $this->assertNotNull($row->opened_at);
        $this->assertSame(1, UserFeatureAnnouncement::where('user_id', $user->id)->count());
        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);
    }

    public function test_opening_and_starting_the_tour_share_one_row(): void
    {
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'deals-list', 'tour_id' => 'deals-list-v1']);

        $this->service->markOpened($user, $entry);
        $this->service->markTourStarted($user, $entry);

        $rows = UserFeatureAnnouncement::where('user_id', $user->id)->get();
        $this->assertCount(1, $rows);
        $this->assertNotNull($rows->first()->opened_at);
        $this->assertNotNull($rows->first()->tour_started_at);
    }

    public function test_the_cached_summary_follows_a_permission_change_without_waiting_for_the_ttl(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'team', 'permission' => 'view_team_dashboard']);

        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);

        $this->givePermissions($user, ['view_team_dashboard' => 'all']);

        $this->assertSame(1, $this->service->summaryFor($user)['unseenCount']);
    }

    public function test_the_cached_summary_picks_up_a_newly_announced_entry(): void
    {
        $user = $this->staffUser();
        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);

        $this->announce(['slug' => 'calls-page']);

        $this->assertSame(1, $this->service->summaryFor($user)['unseenCount']);
    }

    // ---------- who sees what ----------

    public function test_an_entry_behind_a_flag_that_is_off_is_hidden_and_not_counted(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page', 'feature_flag' => 'crm.softphone']);
        $this->setFeatureFlag('crm.softphone', false);

        $this->assertNull($this->entry($user, 'calls-page'));
        $this->assertSame(0, $this->service->summaryFor($user)['unseenCount']);

        $this->setFeatureFlag('crm.softphone', true);

        $this->assertNotNull($this->entry($user, 'calls-page'));
        $this->assertSame(1, $this->service->summaryFor($user)['unseenCount']);
    }

    public function test_an_entry_needing_a_permission_is_hidden_when_the_user_lacks_it_or_holds_none(): void
    {
        $this->announce(['slug' => 'team', 'permission' => 'view_team_dashboard']);

        $missing = $this->staffUser();
        $none = $this->staffUser(['view_team_dashboard' => 'none']);
        $owned = $this->staffUser(['view_team_dashboard' => 'owned']);

        $this->assertNull($this->entry($missing, 'team'));
        $this->assertNull($this->entry($none, 'team'));
        $this->assertNotNull($this->entry($owned, 'team'));
    }

    public function test_audience_decides_whether_staff_or_partners_see_an_entry(): void
    {
        $this->announce(['slug' => 'staff-only', 'audience' => 'staff']);
        $this->announce(['slug' => 'partner-only', 'audience' => 'partner']);
        $this->announce(['slug' => 'everyone', 'audience' => 'all']);

        $staff = $this->staffUser();
        $partner = $this->partnerUser();

        $this->assertNotNull($this->entry($staff, 'staff-only'));
        $this->assertNull($this->entry($staff, 'partner-only'));
        $this->assertNotNull($this->entry($staff, 'everyone'));

        $this->assertNull($this->entry($partner, 'staff-only'));
        $this->assertNotNull($this->entry($partner, 'partner-only'));
        $this->assertNotNull($this->entry($partner, 'everyone'));
    }

    public function test_entries_are_newest_first(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'older', 'published_at' => Carbon::now()->subDays(5)]);
        $this->announce(['slug' => 'newest', 'published_at' => Carbon::now()->subDay()]);
        $this->announce(['slug' => 'middle', 'published_at' => Carbon::now()->subDays(3)]);

        $this->assertSame(
            ['newest', 'middle', 'older'],
            array_column($this->service->entriesFor($user), 'slug'),
        );
    }

    public function test_the_tour_link_is_dropped_when_the_tour_is_not_available_but_the_entry_still_shows(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'tasks', 'tour_id' => 'tasks-list-v1']);
        $this->setFeatureFlag('crm.tasks-workspace-redesign', false);

        $entry = $this->entry($user, 'tasks');

        $this->assertNotNull($entry);
        $this->assertNull($entry['tourId']);
    }

    // ---------- nav badges ----------

    public function test_a_nav_badge_shows_through_its_last_day_and_not_after(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page', 'nav_key' => 'calls', 'nav_badge_until' => '2026-12-15']);

        $this->assertSame(['calls'], $this->service->summaryFor($user)['navBadges']);

        Carbon::setTestNow(Carbon::parse('2026-12-15 23:00:00'));
        $this->assertSame(['calls'], $this->service->summaryFor($user)['navBadges']);

        Carbon::setTestNow(Carbon::parse('2026-12-16 00:30:00'));
        $this->assertSame([], $this->service->summaryFor($user)['navBadges']);
    }

    public function test_a_nav_badge_ends_on_the_companys_calendar_day(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page', 'nav_key' => 'calls', 'nav_badge_until' => '2026-12-15']);

        // 22:30 UTC on the 15th is already the 16th in Istanbul (UTC+3).
        Carbon::setTestNow(Carbon::parse('2026-12-15 22:30:00', 'UTC'));

        $this->setCompanyTimezone($user, 'UTC');
        $this->assertSame(['calls'], $this->service->navBadges($this->service->visibleFor($user), $user));

        $this->setCompanyTimezone($user, 'Europe/Istanbul');
        $this->assertSame([], $this->service->navBadges($this->service->visibleFor($user), $user));
    }

    public function test_opening_an_entry_does_not_clear_its_nav_badge(): void
    {
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'calls-page', 'nav_key' => 'calls', 'nav_badge_until' => '2026-12-20']);

        $this->service->markOpened($user, $entry);

        $this->assertSame(['calls'], $this->service->summaryFor($user)['navBadges']);
    }

    public function test_a_nav_badge_without_a_date_lasts_fourteen_days_from_release(): void
    {
        $entry = $this->announce(['slug' => 'calls-page', 'nav_key' => 'calls', 'published_at' => '2026-12-08 09:00:00']);

        $this->assertSame('2026-12-22', $entry->nav_badge_until->toDateString());
    }

    public function test_no_nav_badge_for_an_entry_the_user_cannot_see(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page', 'nav_key' => 'calls', 'feature_flag' => 'crm.softphone']);
        $this->setFeatureFlag('crm.softphone', false);

        $this->assertSame([], $this->service->summaryFor($user)['navBadges']);
    }

    // ---------- where tours run ----------

    public function test_a_url_tour_runs_on_its_page(): void
    {
        $user = $this->staffUser(['view_deals' => 'all']);

        $this->assertSame('/account/deals', $this->service->tourTargetUrl($user, 'deals-list-v1'));
    }

    public function test_no_target_for_an_unknown_or_unavailable_tour(): void
    {
        $user = $this->staffUser(['view_deals' => 'all']);

        $this->assertNull($this->service->tourTargetUrl($user, 'not-a-tour'));

        $this->setFeatureFlag('crm.list-product-tours', false);
        $this->assertNull($this->service->tourTargetUrl($user, 'deals-list-v1'));
    }

    public function test_a_record_tour_has_no_target_when_the_user_can_see_no_record(): void
    {
        $user = $this->staffUser(['view_lead' => 'added']);

        $this->assertNull($this->service->tourTargetUrl($user, 'lead-redesign-v1'));
    }

    public function test_a_record_tour_opens_the_most_recently_updated_lead_the_user_may_view(): void
    {
        $user = $this->staffUser(['view_lead' => 'added']);

        $mine = Lead::factory()->create(['added_by' => $user->id]);
        $mine->forceFill(['updated_at' => Carbon::now()->subDay()])->saveQuietly();

        $someoneElses = Lead::factory()->create(['added_by' => null]);
        $someoneElses->forceFill(['updated_at' => Carbon::now()])->saveQuietly();

        $this->assertSame('/account/lead-contact/'.$mine->id, $this->service->tourTargetUrl($user, 'lead-redesign-v1'));
    }

    // ---------- banner ----------

    public function test_there_is_no_banner_while_the_banner_flag_is_off(): void
    {
        $user = $this->staffUser();
        $this->announce(['slug' => 'calls-page']);

        $this->assertNull($this->service->summaryFor($user)['banner']);
    }

    public function test_the_banner_announces_the_newest_entry_that_is_new_for_the_user(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $this->announce(['slug' => 'older', 'published_at' => Carbon::now()->subDays(5)]);
        $this->announce(['slug' => 'newer', 'published_at' => Carbon::now()->subDay(), 'category' => 'leads', 'kind' => 'improved']);

        $this->assertSame(
            ['slug' => 'newer', 'kind' => 'improved', 'category' => 'leads', 'moreCount' => 1],
            $this->service->summaryFor($user)['banner'],
        );
    }

    public function test_there_is_no_banner_when_nothing_is_new(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $this->announce(['slug' => 'old', 'published_at' => Carbon::now()->subDays(20)]);

        $this->assertNull($this->service->summaryFor($user)['banner']);
    }

    public function test_closing_the_banner_hides_it_but_the_entry_stays_new_and_counted(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'calls-page']);

        $this->service->markBannerDismissed($user, $entry);

        $summary = $this->service->summaryFor($user);
        $this->assertNull($summary['banner']);
        $this->assertSame(1, $summary['unseenCount']);
        $this->assertTrue($this->entry($user, 'calls-page')['isNew']);
        $this->assertFalse($this->entry($user, 'calls-page')['opened']);
    }

    public function test_a_closed_banner_is_not_replaced_by_an_older_new_entry(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $this->announce(['slug' => 'older', 'published_at' => Carbon::now()->subDays(5)]);
        $newer = $this->announce(['slug' => 'newer', 'published_at' => Carbon::now()->subDay()]);

        $this->service->markBannerDismissed($user, $newer);

        $this->assertNull($this->service->summaryFor($user)['banner']);
    }

    public function test_a_newer_release_brings_the_banner_back(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $first = $this->announce(['slug' => 'first', 'published_at' => Carbon::now()->subDay()]);
        $this->service->markBannerDismissed($user, $first);

        $this->announce(['slug' => 'second', 'published_at' => Carbon::now()]);
        WhatsNewService::bumpVersion();

        $banner = $this->service->summaryFor($user)['banner'];
        $this->assertSame('second', $banner['slug']);
        $this->assertSame(1, $banner['moreCount']);
    }

    public function test_opening_the_entry_ends_its_banner(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'calls-page']);

        $this->service->markOpened($user, $entry);

        $this->assertNull($this->service->summaryFor($user)['banner']);
    }

    public function test_after_the_newest_entry_is_opened_the_next_unread_one_becomes_the_banner(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $user = $this->staffUser();
        $this->announce(['slug' => 'older', 'published_at' => Carbon::now()->subDays(5)]);
        $newer = $this->announce(['slug' => 'newer', 'published_at' => Carbon::now()->subDay()]);

        $this->assertSame('newer', $this->service->summaryFor($user)['banner']['slug']);

        $this->service->markOpened($user, $newer);

        $banner = $this->service->summaryFor($user)['banner'];
        $this->assertSame('older', $banner['slug']);
        $this->assertSame(0, $banner['moreCount']);
    }

    public function test_the_banner_is_per_user_and_follows_visibility(): void
    {
        $this->setFeatureFlag('crm.whats-new-banner', true);
        $alice = $this->staffUser();
        $bob = $this->staffUser();
        $partner = $this->partnerUser();
        $entry = $this->announce(['slug' => 'staff-only', 'audience' => 'staff']);

        $this->service->markBannerDismissed($alice, $entry);

        $this->assertNull($this->service->summaryFor($alice)['banner']);
        $this->assertSame('staff-only', $this->service->summaryFor($bob)['banner']['slug']);
        $this->assertNull($this->service->summaryFor($partner)['banner']);
    }

    public function test_closing_the_banner_twice_keeps_the_first_timestamp_and_one_row(): void
    {
        $user = $this->staffUser();
        $entry = $this->announce(['slug' => 'calls-page']);

        $this->service->markBannerDismissed($user, $entry);
        $first = UserFeatureAnnouncement::where('user_id', $user->id)->first()->banner_dismissed_at;

        Carbon::setTestNow(Carbon::now()->addHour());
        $this->service->markBannerDismissed($user, $entry);

        $this->assertSame(1, UserFeatureAnnouncement::where('user_id', $user->id)->count());
        $this->assertEquals($first, UserFeatureAnnouncement::where('user_id', $user->id)->first()->banner_dismissed_at);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function entry($user, string $slug): ?array
    {
        foreach ($this->service->entriesFor($user) as $entry) {
            if ($entry['slug'] === $slug) {
                return $entry;
            }
        }

        return null;
    }
}
