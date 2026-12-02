<?php

namespace Tests\Feature\WhatsNew;

use App\Models\FeatureAnnouncement;
use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/** The helper migrations use to write What's New entries. */
class FeatureAnnouncementsTest extends WhatsNewTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->clearAnnouncements();
    }

    public function test_upsert_creates_then_updates_the_same_slug(): void
    {
        FeatureAnnouncements::upsert(['slug' => 'calls-page', 'category' => 'calls']);
        FeatureAnnouncements::upsert(['slug' => 'calls-page', 'category' => 'calls', 'kind' => 'improved', 'guide_steps' => 2]);

        $this->assertSame(1, FeatureAnnouncement::where('slug', 'calls-page')->count());
        $row = FeatureAnnouncement::where('slug', 'calls-page')->first();
        $this->assertSame('improved', $row->kind);
        $this->assertSame(2, $row->guide_steps);
    }

    public function test_updating_an_entry_without_a_date_keeps_its_release_and_badge_dates(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'calls-page',
            'nav_key' => 'calls',
            'nav_badge_until' => '2026-12-20',
            'published_at' => '2026-12-01 09:00:00',
        ]);

        // A later migration changes the guide only.
        Carbon::setTestNow(Carbon::parse('2027-01-15 10:00:00'));
        $row = FeatureAnnouncements::upsert(['slug' => 'calls-page', 'nav_key' => 'calls', 'guide_steps' => 4]);

        $this->assertSame('2026-12-01 09:00:00', $row->published_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-20', $row->nav_badge_until->toDateString());
        $this->assertSame(4, $row->guide_steps);
    }

    public function test_an_update_can_still_move_the_dates_when_it_passes_them(): void
    {
        FeatureAnnouncements::upsert(['slug' => 'calls-page', 'nav_key' => 'calls', 'published_at' => '2026-12-01']);

        $row = FeatureAnnouncements::upsert([
            'slug' => 'calls-page',
            'nav_key' => 'calls',
            'published_at' => '2026-12-05',
            'nav_badge_until' => '2026-12-31',
        ]);

        $this->assertSame('2026-12-05', $row->published_at->toDateString());
        $this->assertSame('2026-12-31', $row->nav_badge_until->toDateString());
    }

    public function test_moving_the_badge_to_another_nav_item_gets_a_fresh_end_date(): void
    {
        FeatureAnnouncements::upsert(['slug' => 'calls-page', 'nav_key' => 'calls', 'nav_badge_until' => '2026-12-20', 'published_at' => '2026-12-01']);

        $row = FeatureAnnouncements::upsert(['slug' => 'calls-page', 'nav_key' => 'meetings']);

        // Kept release date + the default 14 days, not the old item's date.
        $this->assertSame('2026-12-15', $row->nav_badge_until->toDateString());
    }

    public function test_remove_deletes_by_slug_and_ignores_unknown_slugs(): void
    {
        FeatureAnnouncements::upsert(['slug' => 'calls-page']);

        FeatureAnnouncements::remove('calls-page');
        FeatureAnnouncements::remove('never-existed');

        $this->assertSame(0, FeatureAnnouncement::count());
    }

    public function test_published_at_defaults_to_now_so_a_migration_publishes_on_release(): void
    {
        $row = FeatureAnnouncements::upsert(['slug' => 'calls-page']);

        $this->assertTrue($row->published_at->equalTo(Carbon::now()));
    }

    public function test_nav_badge_date_is_only_set_when_there_is_a_nav_key(): void
    {
        $without = FeatureAnnouncements::upsert(['slug' => 'no-nav', 'nav_badge_until' => '2026-12-31']);
        $with = FeatureAnnouncements::upsert(['slug' => 'with-nav', 'nav_key' => 'calls', 'nav_badge_until' => '2026-12-31']);

        $this->assertNull($without->nav_badge_until);
        $this->assertSame('2026-12-31', $with->nav_badge_until->toDateString());
    }

    public function test_nav_badge_defaults_to_the_configured_days_after_release(): void
    {
        config(['whats-new.nav_badge_days' => 21]);

        $row = FeatureAnnouncements::upsert(['slug' => 'calls-page', 'nav_key' => 'calls', 'published_at' => '2026-12-01']);

        $this->assertSame('2026-12-22', $row->nav_badge_until->toDateString());
    }

    /**
     * @dataProvider invalidEntries
     *
     * @param  array<string, mixed>  $attributes
     */
    public function test_invalid_entries_are_refused(array $attributes, string $messagePart): void
    {
        try {
            FeatureAnnouncements::upsert($attributes);
            $this->fail('Expected the entry to be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());
        }

        $this->assertSame(0, FeatureAnnouncement::count());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidEntries(): array
    {
        return [
            'slug with capitals' => [['slug' => 'Calls_Page'], 'slug'],
            'empty slug' => [['slug' => ''], 'slug'],
            'unknown category' => [['slug' => 'x', 'category' => 'nonsense'], 'category'],
            'unknown kind' => [['slug' => 'x', 'kind' => 'removed'], 'kind'],
            'unknown audience' => [['slug' => 'x', 'audience' => 'clients'], 'audience'],
            'tour not in registry' => [['slug' => 'x', 'tour_id' => 'no-such-tour-v1'], 'tour-registry.json'],
            'flag not registered' => [['slug' => 'x', 'feature_flag' => 'crm.not-a-flag'], 'known_flags'],
            'absolute target url' => [['slug' => 'x', 'target_url' => 'https://example.com'], 'target_url'],
            'negative new window' => [['slug' => 'x', 'new_for_days' => -1], 'new_for_days'],
            'too many guide steps' => [['slug' => 'x', 'guide_steps' => 11], 'guide_steps'],
        ];
    }
}
