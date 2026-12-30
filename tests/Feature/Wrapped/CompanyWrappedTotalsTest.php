<?php

namespace Tests\Feature\Wrapped;

use App\Models\ApiToken;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class CompanyWrappedTotalsTest extends TestCase
{
    use SetsFeatureFlags;

    private const COMPANY = 1;

    private const OTHER_COMPANY = 2;

    private const CALL_ENDED = 10;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        $this->setFeatureFlag('crm.wrapped', true);
        Carbon::setTestNow('2027-01-05 09:00:00');

        DB::table('companies')->insert([
            ['id' => self::COMPANY, 'timezone' => 'Asia/Nicosia'],
            ['id' => self::OTHER_COMPANY, 'timezone' => 'UTC'],
        ]);
        DB::table('countries')->insert([
            ['iso' => 'DE', 'iso3' => 'DEU', 'name' => 'GERMANY', 'nicename' => 'Germany'],
            ['iso' => 'AT', 'iso3' => 'AUT', 'name' => 'AUSTRIA', 'nicename' => 'Austria'],
        ]);
        DB::table('api_tokens')->insert([
            'token' => ApiToken::hashToken('test-token'),
            'company_id' => self::COMPANY,
            'unrestricted' => true,
            'revoked' => false,
        ]);
        DB::table('crm_event_types')->insert(['id' => self::CALL_ENDED, 'company_id' => null, 'slug' => 'call_ended']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_is_hidden_while_the_flag_is_off(): void
    {
        $this->setFeatureFlag('crm.wrapped', false);

        $this->totals()->assertNotFound();
    }

    public function test_it_needs_a_token(): void
    {
        $this->getJson('/api/v1/internal/wrapped/2026/company')->assertUnauthorized();
    }

    public function test_a_scoped_token_without_the_scope_is_refused(): void
    {
        DB::table('api_tokens')->update([
            'unrestricted' => false,
            'permissions' => json_encode(['scopes' => ['api.internal.commissions.levels.index']]),
        ]);
        $this->totals()->assertForbidden();

        DB::table('api_tokens')->update([
            'permissions' => json_encode(['scopes' => ['api.internal.wrapped.company.show']]),
        ]);
        $this->totals()->assertOk();
    }

    public function test_a_year_outside_the_range_is_rejected(): void
    {
        $this->totals('2028')->assertUnprocessable();
        $this->totals('2010')->assertUnprocessable();
        $this->totals('abcd')->assertUnprocessable();
    }

    public function test_an_empty_year_returns_zeros(): void
    {
        $this->totals()
            ->assertOk()
            ->assertJsonPath('data.periodClosed', true)
            ->assertJsonPath('data.countries.total', 0)
            ->assertJsonPath('data.deals.won', 0)
            ->assertJsonPath('data.meetings.held', 0)
            ->assertJsonPath('data.calls.answered', 0)
            ->assertJsonPath('data.calls.byWeekday', [0, 0, 0, 0, 0, 0, 0]);
    }

    public function test_a_running_year_is_marked_open(): void
    {
        Carbon::setTestNow('2026-12-26 09:00:00');

        $this->totals()->assertJsonPath('data.periodClosed', false);
    }

    public function test_countries_are_matched_across_spellings(): void
    {
        foreach (['Germany', 'deutschland', ' DE ', 'Austria', 'Atlantis', ''] as $country) {
            $this->lead($country);
        }
        $this->lead('Austria', ['deleted_at' => '2026-06-01 00:00:00']);
        $this->lead('Austria', ['company_id' => self::OTHER_COMPANY]);
        $this->lead('Austria', ['created_at' => '2025-05-01 10:00:00']);

        $this->totals()
            ->assertJsonPath('data.countries.total', 2)
            ->assertJsonPath('data.countries.leadsWithCountry', 4)
            ->assertJsonPath('data.countries.unrecognised', 1)
            ->assertJsonPath('data.countries.top', [
                ['iso' => 'DE', 'name' => 'Germany', 'leads' => 3],
                ['iso' => 'AT', 'name' => 'Austria', 'leads' => 1],
            ]);
    }

    public function test_the_year_starts_at_midnight_in_the_company_time_zone(): void
    {
        // Nicosia is two hours ahead of UTC in winter.
        $this->lead('Germany', ['created_at' => '2025-12-31 21:59:59']);
        $this->lead('Germany', ['created_at' => '2025-12-31 22:00:00']);
        $this->lead('Germany', ['created_at' => '2026-12-31 21:59:59']);
        $this->lead('Germany', ['created_at' => '2026-12-31 22:00:00']);

        $this->totals()->assertJsonPath('data.countries.leadsWithCountry', 2);
    }

    public function test_it_counts_through_the_day_it_is_asked_for(): void
    {
        // 26 December ends at 22:00 UTC in Nicosia.
        $this->lead('Germany', ['created_at' => '2026-12-26 21:59:59']);
        $this->lead('Germany', ['created_at' => '2026-12-26 22:00:00']);
        Carbon::setTestNow('2026-12-26 21:59:59');

        $this->totals('2026', '?through=2026-12-26')
            ->assertJsonPath('data.through', '2026-12-26')
            ->assertJsonPath('data.periodClosed', false)
            ->assertJsonPath('data.countries.leadsWithCountry', 1);

        Carbon::setTestNow('2026-12-26 22:00:00');
        $this->totals('2026', '?through=2026-12-26')->assertJsonPath('data.periodClosed', true);
    }

    public function test_the_last_day_must_be_a_real_day_of_that_year(): void
    {
        foreach (['2025-12-26', '2026-02-30', '26.12.2026', 'today'] as $through) {
            $this->totals('2026', "?through={$through}")->assertUnprocessable();
        }
    }

    public function test_won_deals_and_their_homes(): void
    {
        DB::table('properties')->insert([['id' => 1, 'product_id' => 100], ['id' => 2, 'product_id' => 101]]);

        $two = $this->deal(['won_at' => '2026-05-02 10:00:00']);
        $undated = $this->deal(['won_at' => null, 'updated_at' => '2026-08-01 10:00:00']);
        $package = $this->deal(['won_at' => '2026-05-03 10:00:00']);
        // Won earlier, only edited this year: not a 2026 sale.
        $old = $this->deal(['won_at' => '2025-05-03 10:00:00', 'updated_at' => '2026-05-03 10:00:00']);
        $this->deal(['outcome_status' => 'lost', 'updated_at' => '2026-05-03 10:00:00']);
        $foreign = $this->deal(['company_id' => self::OTHER_COMPANY, 'won_at' => '2026-05-03 10:00:00']);

        foreach ([[$two, 100], [$two, 101], [$two, 101], [$undated, 100], [$package, 500], [$old, 100], [$foreign, 100]] as [$deal, $product]) {
            DB::table('lead_products')->insert(['deal_id' => $deal, 'product_id' => $product]);
        }

        $this->totals()->assertJsonPath('data.deals', ['won' => 3, 'estimated' => 1, 'homes' => 3]);
    }

    public function test_held_meetings_and_answered_calls(): void
    {
        $deal = $this->deal([]);
        $lead = $this->lead('Germany');
        $foreignDeal = $this->deal(['company_id' => self::OTHER_COMPANY]);

        // 22:30 UTC on Monday 7 September is already Tuesday in Nicosia. The other meeting has no saved length.
        $this->meeting(['deal_id' => $deal, 'next_follow_up_date' => '2026-09-07 22:30:00', 'status' => 'completed', 'duration' => 45]);
        $this->meeting(['lead_id' => $lead, 'next_follow_up_date' => '2026-09-07 08:00:00', 'status' => 'completed']);
        $this->meeting(['deal_id' => $deal, 'next_follow_up_date' => '2026-09-08 08:00:00', 'status' => 'scheduled']);
        $this->meeting(['deal_id' => $deal, 'next_follow_up_date' => '2026-09-08 08:00:00', 'status' => 'cancelled']);
        $this->meeting(['deal_id' => $foreignDeal, 'next_follow_up_date' => '2026-09-08 08:00:00', 'status' => 'completed']);

        // One call that rang two phones, one other call, one in another company.
        $this->answeredCall('a', '2026-09-09 08:00:00', 300);
        $this->answeredCall('a', '2026-09-09 08:00:01', 310);
        $this->answeredCall('b', '2026-09-09 09:00:00', 60);
        $this->answeredCall('c', '2026-09-09 09:00:00', 60, self::OTHER_COMPANY);

        $this->totals()
            ->assertJsonPath('data.meetings', ['held' => 2, 'minutes' => 45, 'byWeekday' => [1, 1, 0, 0, 0, 0, 0]])
            ->assertJsonPath('data.calls.answered', 2)
            ->assertJsonPath('data.calls.minutes', 6)
            ->assertJsonPath('data.calls.complete', true)
            ->assertJsonPath('data.calls.firstRecordedAt', '2026-09-09T08:00:00+00:00')
            ->assertJsonPath('data.calls.byWeekday', [0, 0, 2, 0, 0, 0, 0]);
    }

    public function test_calls_whose_key_was_never_saved_count_one_by_one(): void
    {
        $lead = $this->lead('Germany');
        $of = ['model_type' => 'lead', 'model_id' => $lead];
        $this->answeredCall('a', '2026-09-09 08:00:00', 60, user: 30, extra: $of);
        $this->answeredCall('a', '2026-09-09 08:00:01', 60, user: 30, extra: $of);
        $this->answeredCall(null, '2026-09-10 08:00:00', 120, user: 30, extra: $of);
        $this->answeredCall(null, '2026-09-10 09:00:00', 180, user: 30, extra: $of);

        $this->totals()
            ->assertJsonPath('data.calls.answered', 3)
            ->assertJsonPath('data.calls.minutes', 6)
            ->assertJsonPath('data.calls.complete', true);
        $this->totals('2026', '', 'people')->assertJsonPath('data.people.0.callsByMonth.8', 3);
        $this->totals('2026', '', 'clients')
            ->assertJsonPath('data.clients.0.calls', 3)
            ->assertJsonPath('data.clients.0.callMinutes', 6);
    }

    public function test_calls_are_incomplete_once_some_of_the_year_was_archived(): void
    {
        DB::table('crm_events_archive')->insert([
            'company_id' => self::COMPANY,
            'event_type_id' => self::CALL_ENDED,
            'occurred_at' => '2026-03-01 08:00:00',
        ]);

        $this->totals()->assertJsonPath('data.calls.complete', false);
    }

    public function test_each_user_gets_their_own_counts(): void
    {
        DB::table('lead_agents')->insert(['id' => 3, 'user_id' => 30]);
        DB::table('properties')->insert(['id' => 1, 'product_id' => 100]);
        $german = $this->lead('Germany');
        $austrian = $this->lead('Austria');
        $sold = $this->deal(['lead_id' => $german, 'agent_id' => 3, 'won_at' => '2026-05-02 10:00:00']);
        DB::table('lead_products')->insert(['deal_id' => $sold, 'product_id' => 100]);

        // User 30 met the same client twice, once as host of a meeting someone else booked.
        $this->meeting(['deal_id' => $sold, 'added_by' => 30, 'next_follow_up_date' => '2026-03-02 08:00:00', 'status' => 'completed']);
        $this->meeting(['deal_id' => $sold, 'host_id' => 30, 'added_by' => 40, 'next_follow_up_date' => '2026-09-07 08:00:00', 'status' => 'completed']);
        // 22:30 UTC on 30 September is already October in Nicosia.
        $this->meeting(['lead_id' => $austrian, 'added_by' => 40, 'next_follow_up_date' => '2026-09-30 22:30:00', 'status' => 'completed']);
        $this->meeting(['lead_id' => $austrian, 'added_by' => 40, 'next_follow_up_date' => '2026-12-27 08:00:00', 'status' => 'completed']);
        // The call rang two phones and user 30 took it.
        $this->answeredCall('a', '2026-09-09 08:00:00', 300, self::COMPANY, 30);
        $this->answeredCall('b', '2026-09-09 08:00:00', 300, self::OTHER_COMPANY, 30);
        // Late on 6 September in UTC, on the 7th in Nicosia: the same day as the meeting.
        $this->answeredCall('d', '2026-09-06 21:30:00', 1500, self::COMPANY, 30);

        $response = $this->totals('2026', '?through=2026-12-26', 'people')->assertOk()->assertJsonPath('data.callsComplete', true);
        $people = collect($response->json('data.people'))->keyBy('userId');

        $this->assertSame([30, 40], $people->keys()->all());
        $this->assertSame([0, 0, 1, 0, 0, 0, 0, 0, 1, 0, 0, 0], $people[30]['meetingsByMonth']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 2, 0, 0, 0], $people[30]['callsByMonth']);
        $this->assertSame([2, 0, 0, 0, 0, 0, 0], $people[30]['meetingsByWeekday']);
        $this->assertSame([1, 0, 1, 0, 0, 0, 0], $people[30]['callsByWeekday']);
        $this->assertSame(30, $people[30]['callMinutes']);
        $this->assertSame(25, $people[30]['longestCallMinutes']);
        $this->assertSame(['date' => '2026-09-07', 'count' => 2], $people[30]['busiestDay']);
        $this->assertSame(1, $people[30]['clients']);
        $this->assertSame([['iso' => 'DE', 'name' => 'Germany', 'clients' => 1]], $people[30]['countries']);
        $this->assertSame(1, $people[30]['homes']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 0, 0], $people[40]['meetingsByMonth']);
        $this->assertSame(0, $people[40]['homes']);
    }

    public function test_two_equally_busy_days_are_no_busiest_day_and_archived_calls_do_not_make_one(): void
    {
        $lead = $this->lead('Germany');
        foreach (['2026-03-02 08:00:00', '2026-03-03 08:00:00'] as $at) {
            $this->meeting(['lead_id' => $lead, 'added_by' => 30, 'next_follow_up_date' => $at, 'status' => 'completed']);
        }
        $this->totals('2026', '', 'people')->assertJsonPath('data.people.0.busiestDay', null);

        $this->answeredCall('a', '2026-03-03 08:00:00', 60, user: 30);
        $this->totals('2026', '', 'people')->assertJsonPath('data.people.0.busiestDay', ['date' => '2026-03-03', 'count' => 2]);

        DB::table('crm_events_archive')->insert(['company_id' => self::COMPANY, 'event_type_id' => self::CALL_ENDED, 'occurred_at' => '2026-03-01 08:00:00']);
        $this->totals('2026', '', 'people')->assertJsonPath('data.people.0.busiestDay', null);
    }

    public function test_first_contacts_are_counted_for_the_one_who_made_them(): void
    {
        $lead = 0;
        $clock = function (array $row) use (&$lead) {
            DB::table('lead_contact_slas')->insert($row + [
                'lead_id' => ++$lead,
                'company_id' => self::COMPANY,
                'status' => 'met',
                'started_at' => '2026-11-30 08:00:00',
                'contacted_at' => '2026-12-01 08:00:00',
                'contacted_by_user_id' => 30,
                'elapsed_working_seconds' => 720,
                'met_in_time' => true,
            ]);
        };
        $clock([]);
        // The same lead through another channel, whose clock had already run out.
        $clock(['lead_id' => 1, 'elapsed_working_seconds' => 7200, 'met_in_time' => false]);
        $clock(['elapsed_working_seconds' => 5]); // Too quick to be a real call.
        $clock(['elapsed_working_seconds' => 90000, 'met_in_time' => false]);
        $clock(['status' => 'running', 'contacted_at' => null, 'contacted_by_user_id' => null]);
        $clock(['started_at' => null]);
        $clock(['contacted_at' => '2026-12-27 08:00:00']);
        $clock(['company_id' => self::OTHER_COMPANY, 'started_at' => '2026-01-01 08:00:00']);

        $this->totals('2026', '?through=2026-12-26', 'people')->assertOk()
            ->assertJsonPath('data.firstContactsSince', '2026-11-30')
            ->assertJsonCount(1, 'data.people')
            ->assertJsonPath('data.people.0.firstContacts', ['total' => 3, 'inTime' => 1, 'fastestMinutes' => 12]);
    }

    public function test_landed_clients_count_once_for_who_looks_after_them(): void
    {
        DB::table('lead_agents')->insert([['id' => 3, 'user_id' => 30], ['id' => 4, 'user_id' => 40]]);
        $flight = fn (int $lead, string $at, array $extra = []) => DB::table('lead_flight_itineraries')->insert($extra + ['lead_id' => $lead, 'direction' => 'arrival', 'status' => 'arrived', 'flight_date' => $at]);
        $first = $this->lead('Germany', ['lead_owner' => 30]);
        $flight($first, '2026-07-31 23:30:00');
        $flight($first, '2026-09-01 12:00:00');
        $second = $this->lead('Austria', ['lead_owner' => 30]);
        $flight($second, '2026-08-02 12:00:00', ['deal_id' => $this->deal(['lead_id' => $second, 'agent_id' => 4])]);
        $flight($this->lead('Austria', ['lead_owner' => 30]), '2026-08-02 12:00:00', ['status' => 'not arrived']);

        // A later trip looked after by somebody else is still the same client.
        $flight($first, '2026-10-01 12:00:00', ['deal_id' => $this->deal(['lead_id' => $first, 'agent_id' => 4])]);

        $people = collect($this->totals('2026', '?through=2026-12-26', 'people')->assertOk()->json('data.people'))->keyBy('userId');

        $this->assertSame([0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0], $people[30]['tripsByMonth']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0], $people[40]['tripsByMonth']);
    }

    public function test_notes_emails_and_the_longest_road_are_each_users_own(): void
    {
        DB::table('lead_agents')->insert(['id' => 3, 'user_id' => 30]);
        DB::table('properties')->insert(['id' => 1, 'product_id' => 100]);
        DB::table('crm_event_types')->insert(['id' => 11, 'company_id' => null, 'slug' => 'email_sent']);
        $lead = $this->lead('Germany', ['created_at' => '2025-12-01 10:00:00']);
        $dated = $this->deal(['lead_id' => $lead, 'agent_id' => 3, 'won_at' => '2026-03-11 10:00:00']);
        // Its date is only a guess, so it makes no longest road.
        $undated = $this->deal(['lead_id' => $lead, 'agent_id' => 3, 'updated_at' => '2026-12-01 10:00:00']);
        DB::table('lead_products')->insert([['deal_id' => $dated, 'product_id' => 100], ['deal_id' => $undated, 'product_id' => 100]]);

        $foreign = $this->lead('Germany', ['company_id' => self::OTHER_COMPANY]);
        $note = ['added_by' => 30, 'integration_origin' => null, 'created_at' => '2026-05-01 10:00:00'];
        DB::table('lead_notes')->insert([['lead_id' => $lead] + $note, ['lead_id' => $lead, 'integration_origin' => 'zoho'] + $note, ['lead_id' => $foreign] + $note]);
        DB::table('deal_notes')->insert([['deal_id' => $dated] + $note, ['deal_id' => $dated, 'created_at' => '2025-05-01 10:00:00'] + $note]);

        $email = ['company_id' => self::COMPANY, 'event_type_id' => 11, 'user_id' => 30, 'generation_type' => 'user_generated', 'occurred_at' => '2026-05-01 10:00:00'];
        DB::table('crm_events')->insert([$email, ['generation_type' => 'system_generated'] + $email]);
        DB::table('crm_events_archive')->insert($email);

        $this->totals('2026', '?through=2026-12-26', 'people')->assertOk()
            ->assertJsonPath('data.people.0.homes', 2)
            ->assertJsonPath('data.people.0.longestRoadDays', 100)
            ->assertJsonPath('data.people.0.notes', 2)
            ->assertJsonPath('data.people.0.emails', 2);
    }

    public function test_new_features_leave_out_improvements_and_what_is_switched_off(): void
    {
        $this->setFeatureFlag('crm.off', false);
        $row = ['kind' => 'new', 'feature_flag' => null, 'published_at' => '2026-12-02 10:00:00'];
        DB::table('feature_announcements')->insert([
            $row,
            ['feature_flag' => 'crm.wrapped'] + $row,
            ['feature_flag' => 'crm.off'] + $row,
            ['kind' => 'improved'] + $row,
            ['published_at' => '2026-12-27 10:00:00'] + $row,
        ]);

        $this->totals('2026', '?through=2026-12-26', 'people')->assertJsonPath('data.newFeatures', 2);

        // One that is planned for later today is not out yet.
        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->totals('2026', '', 'people')->assertJsonPath('data.newFeatures', 0);
    }

    public function test_a_count_that_fails_is_left_out_and_named(): void
    {
        $this->answeredCall('a', '2026-03-03 10:00:00', 60, user: 30);
        Schema::drop('lead_notes');

        $response = $this->totals('2026', '', 'people')->assertOk()->assertJsonPath('data.people.0.emails', 0);
        $this->assertSame(['notes'], $response->json('data.failedParts.*.part'));
        $this->assertNotNull($response->json('data.failedParts.0.code'));
        $this->assertArrayNotHasKey('notes', $response->json('data.people.0'));
    }

    public function test_a_failure_that_stops_the_answer_says_where_but_not_the_query(): void
    {
        Schema::drop('lead_products');

        foreach (['company' => 'deals', 'people' => 'homes'] as $kind => $part) {
            $response = $this->totals('2026', '', $kind)->assertStatus(500)->assertJsonPath('failedParts.0.part', $part);
            $this->assertStringNotContainsStringIgnoringCase('select', $response->getContent());
        }
    }

    public function test_lead_origins_carry_signals_but_no_personal_data(): void
    {
        DB::table('properties')->insert(['id' => 1, 'product_id' => 100]);
        $fromAd = $this->lead('Germany', ['source_id' => 10]);
        $plain = $this->lead('Atlantis');
        $this->lead('Germany', ['company_id' => self::OTHER_COMPANY]);
        DB::table('lead_marketing')->insert([
            'lead_id' => $fromAd, 'utm_source' => 'facebook', 'utm_medium' => 'paid', 'utm_campaign' => 'spring',
            'facebook_click_id' => 'fb.1.1777600000000.abc', 'facebook_lead_id' => null,
        ]);
        $deal = $this->deal(['lead_id' => $fromAd, 'won_at' => '2026-06-02 10:00:00']);
        DB::table('lead_products')->insert(['deal_id' => $deal, 'product_id' => 100]);
        $this->meeting(['deal_id' => $deal, 'next_follow_up_date' => '2026-05-07 08:00:00', 'status' => 'completed']);

        $this->totals('2026', '', 'lead-origins')->assertOk()->assertJsonPath('data.leads', [
            [
                'leadId' => $fromAd, 'createdAt' => '2026-05-01T10:00:00+00:00', 'sourceId' => 10,
                'utmSource' => 'facebook', 'utmMedium' => 'paid', 'utmCampaign' => 'spring',
                'facebookForm' => false, 'facebookClickedAt' => '2026-05-01T01:46:40+00:00',
                'country' => ['iso' => 'DE', 'name' => 'Germany'], 'met' => true, 'homes' => 1,
            ],
            [
                'leadId' => $plain, 'createdAt' => '2026-05-01T10:00:00+00:00', 'sourceId' => null,
                'utmSource' => null, 'utmMedium' => null, 'utmCampaign' => null,
                'facebookForm' => false, 'facebookClickedAt' => null, 'country' => null, 'met' => false, 'homes' => 0,
            ],
        ]);
    }

    public function test_a_client_gets_their_own_year_from_the_first_real_contact(): void
    {
        DB::table('properties')->insert(['id' => 1, 'product_id' => 100]);
        $buyer = $this->lead('Germany');
        $deal = $this->deal(['lead_id' => $buyer, 'won_at' => '2026-06-21 22:30:00']);
        DB::table('lead_products')->insert(['deal_id' => $deal, 'product_id' => 100]);

        // The first meeting was the year before; only this year's are counted.
        $this->meeting(['lead_id' => $buyer, 'next_follow_up_date' => '2025-11-20 08:00:00', 'status' => 'completed']);
        $this->meeting(['deal_id' => $deal, 'next_follow_up_date' => '2026-03-02 08:00:00', 'status' => 'completed', 'duration' => 45]);
        $this->meeting(['deal_id' => $deal, 'next_follow_up_date' => '2026-03-03 08:00:00', 'status' => 'cancelled']);
        // One call on the client that rang two phones, one on their deal.
        $onLead = ['model_type' => 'App\Models\Lead', 'model_id' => $buyer];
        $this->answeredCall('a', '2026-02-11 08:00:00', 600, extra: $onLead);
        $this->answeredCall('a', '2026-02-11 08:00:01', 660, extra: $onLead);
        $this->answeredCall('b', '2026-02-12 08:00:00', 120, extra: ['model_type' => 'deal', 'model_id' => $deal]);
        DB::table('lead_flight_itineraries')->insert([
            ['lead_id' => $buyer, 'direction' => 'arrival', 'status' => 'not arrived', 'flight_date' => '2026-04-01 12:00:00'],
            ['lead_id' => $buyer, 'direction' => 'arrival', 'status' => 'arrived', 'flight_date' => '2026-04-14 12:00:00'],
            ['lead_id' => $buyer, 'direction' => 'departure', 'status' => 'departed', 'flight_date' => '2026-04-18 12:00:00'],
        ]);

        $this->totals('2026', '?through=2026-12-26', 'clients')->assertOk()
            ->assertJsonPath('data.callsComplete', true)
            ->assertJsonPath('data.clients', [[
                'leadId' => $buyer, 'meetings' => 1, 'meetingMinutes' => 45, 'calls' => 2, 'callMinutes' => 13,
                'firstMetOn' => '2025-11-20', 'firstCalledOn' => '2026-02-11',
                // Half past ten in the evening UTC is already the next day in Nicosia.
                'homes' => 1, 'boughtOn' => '2026-06-22', 'boughtOtherwise' => false,
                'trip' => ['arrivedOn' => '2026-04-14', 'leftOn' => '2026-04-18'],
            ]]);
    }

    public function test_earlier_and_undated_buyers_are_marked_and_strangers_left_out(): void
    {
        DB::table('properties')->insert(['id' => 1, 'product_id' => 100]);
        $earlier = $this->lead('Germany');
        $undated = $this->lead('Germany');
        $deleted = $this->lead('Germany', ['deleted_at' => '2026-06-01 00:00:00']);
        $foreign = $this->lead('Germany', ['company_id' => self::OTHER_COMPANY]);
        $this->lead('Germany'); // never spoke to us
        $quiet = $this->lead('Germany');
        foreach ([[$earlier, '2025-05-02 10:00:00'], [$undated, null], [$quiet, '2024-05-02 10:00:00']] as [$lead, $wonAt]) {
            $deal = $this->deal(['lead_id' => $lead, 'won_at' => $wonAt]);
            DB::table('lead_products')->insert(['deal_id' => $deal, 'product_id' => 100]);
        }
        foreach ([$earlier, $undated, $deleted, $foreign] as $lead) {
            $this->meeting(['lead_id' => $lead, 'next_follow_up_date' => '2026-03-02 08:00:00', 'status' => 'completed']);
        }

        $clients = $this->totals('2026', '', 'clients')->assertOk()->json('data.clients');

        $this->assertSame([$earlier, $undated, $quiet], array_column($clients, 'leadId'));
        $this->assertSame([true, true, true], array_column($clients, 'boughtOtherwise'));
        $this->assertSame([0, 0, 0], array_column($clients, 'homes'));
    }

    public function test_a_client_who_bought_after_the_last_day_is_still_a_buyer(): void
    {
        DB::table('properties')->insert(['id' => 1, 'product_id' => 100]);
        $lead = $this->lead('Germany');
        $deal = $this->deal(['lead_id' => $lead, 'won_at' => '2026-12-27 10:00:00']);
        DB::table('lead_products')->insert(['deal_id' => $deal, 'product_id' => 100]);

        $this->totals('2026', '?through=2026-12-26', 'clients')->assertOk()
            ->assertJsonPath('data.clients.0.homes', 0)
            ->assertJsonPath('data.clients.0.boughtOn', null)
            ->assertJsonPath('data.clients.0.boughtOtherwise', true);
    }

    public function test_a_client_known_only_by_their_trip_is_listed(): void
    {
        $lead = $this->lead('Germany');
        DB::table('lead_flight_itineraries')->insert(['lead_id' => $lead, 'direction' => 'arrival', 'status' => 'arrived', 'flight_date' => '2026-04-14 12:00:00']);

        $this->totals('2026', '?through=2026-12-26', 'clients')->assertOk()
            ->assertJsonCount(1, 'data.clients')
            ->assertJsonPath('data.clients.0.leadId', $lead)
            ->assertJsonPath('data.clients.0.trip', ['arrivedOn' => '2026-04-14', 'leftOn' => null]);
    }

    public function test_the_first_call_is_unknown_once_older_calls_were_archived(): void
    {
        $lead = $this->lead('Germany');
        $this->answeredCall('a', '2026-02-11 08:00:00', 600, extra: ['model_type' => 'lead', 'model_id' => $lead]);
        DB::table('crm_events_archive')->insert(['company_id' => self::COMPANY, 'event_type_id' => self::CALL_ENDED, 'occurred_at' => '2025-03-01 08:00:00']);

        $this->totals('2026', '', 'clients')->assertOk()
            ->assertJsonPath('data.callsComplete', true)
            ->assertJsonPath('data.clients.0.calls', 1)
            ->assertJsonPath('data.clients.0.firstCalledOn', null);
    }

    public function test_the_other_endpoints_have_the_same_guards(): void
    {
        foreach (['people' => 'people', 'lead-origins' => 'lead-origins', 'clients' => 'clients'] as $path => $scope) {
            $this->getJson("/api/v1/internal/wrapped/2026/{$path}")->assertUnauthorized();
            DB::table('api_tokens')->update(['unrestricted' => false, 'permissions' => json_encode(['scopes' => ['api.internal.wrapped.company.show']])]);
            $this->totals('2026', '', $path)->assertForbidden();
            DB::table('api_tokens')->update(['permissions' => json_encode(['scopes' => ["api.internal.wrapped.{$scope}.show"]])]);
            $this->totals('2026', '', $path)->assertOk();
        }

        $this->setFeatureFlag('crm.wrapped', false);
        $this->totals('2026', '', 'clients')->assertNotFound();
    }

    private function totals(string $year = '2026', string $query = '', string $kind = 'company')
    {
        return $this->getJson("/api/v1/internal/wrapped/{$year}/{$kind}{$query}", [
            'X-API-TOKEN' => 'test-token',
            'X-COMPANY-ID' => (string) self::COMPANY,
        ]);
    }

    private function lead(string $country, array $extra = []): int
    {
        return DB::table('leads')->insertGetId($extra + [
            'company_id' => self::COMPANY,
            'country' => $country,
            'created_at' => '2026-05-01 10:00:00',
        ]);
    }

    private function deal(array $extra): int
    {
        return DB::table('deals')->insertGetId($extra + [
            'company_id' => self::COMPANY,
            'outcome_status' => 'won',
            'updated_at' => '2024-01-01 10:00:00',
        ]);
    }

    private function meeting(array $extra): void
    {
        DB::table('lead_follow_up')->insert($extra + ['duration' => null]);
    }

    private function answeredCall(?string $key, string $at, int $seconds, int $company = self::COMPANY, ?int $user = null, array $extra = []): void
    {
        DB::table('crm_events')->insert($extra + [
            'company_id' => $company,
            'event_type_id' => self::CALL_ENDED,
            'call_key' => $key,
            'user_id' => $user,
            'metadata' => json_encode(['duration' => $seconds]),
            'occurred_at' => $at,
        ]);
    }

    private function createSchema(): void
    {
        $tables = [
            'companies' => fn (Blueprint $t) => [$t->increments('id'), $t->string('timezone')],
            'countries' => fn (Blueprint $t) => [$t->increments('id'), $t->string('iso'), $t->string('iso3')->nullable(), $t->string('name'), $t->string('nicename')],
            'api_tokens' => fn (Blueprint $t) => [$t->increments('id'), $t->string('token'), $t->unsignedInteger('company_id'), $t->text('permissions')->nullable(), $t->boolean('unrestricted'), $t->boolean('revoked'), $t->timestamp('last_used_at')->nullable(), $t->timestamps()],
            'leads' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('company_id'), $t->string('country')->nullable(), $t->unsignedInteger('source_id')->nullable(), $t->unsignedInteger('lead_owner')->nullable(), $t->timestamps(), $t->softDeletes()],
            'deals' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('company_id'), $t->string('outcome_status')->nullable(), $t->unsignedInteger('lead_id')->nullable(), $t->unsignedInteger('agent_id')->nullable(), $t->timestamp('won_at')->nullable(), $t->timestamps()],
            'lead_products' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('deal_id'), $t->unsignedInteger('product_id')],
            'properties' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('product_id')],
            'lead_follow_up' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('deal_id')->nullable(), $t->unsignedInteger('lead_id')->nullable(), $t->unsignedInteger('host_id')->nullable(), $t->unsignedInteger('added_by')->nullable(), $t->dateTime('next_follow_up_date'), $t->string('status'), $t->integer('duration')->nullable()],
            'crm_event_types' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('company_id')->nullable(), $t->string('slug')],
            'crm_events' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('company_id'), $t->unsignedInteger('event_type_id'), $t->string('generation_type')->default('user_generated'), $t->unsignedInteger('user_id')->nullable(), $t->string('call_key')->nullable(), $t->string('model_type')->nullable(), $t->unsignedInteger('model_id')->nullable(), $t->json('metadata')->nullable(), $t->timestamp('occurred_at')],
            'lead_agents' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('user_id')],
            'lead_flight_itineraries' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('lead_id'), $t->unsignedInteger('deal_id')->nullable(), $t->string('direction'), $t->string('status'), $t->dateTime('flight_date')->nullable()],
            'lead_marketing' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('lead_id'), $t->string('utm_source')->nullable(), $t->string('utm_medium')->nullable(), $t->string('utm_campaign')->nullable(), $t->string('facebook_click_id')->nullable(), $t->string('facebook_lead_id')->nullable()],
            'crm_events_archive' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('company_id'), $t->unsignedInteger('event_type_id'), $t->string('generation_type')->default('user_generated'), $t->unsignedInteger('user_id')->nullable(), $t->timestamp('occurred_at')],
            'lead_contact_slas' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('lead_id'), $t->unsignedInteger('company_id'), $t->string('status'), $t->timestamp('started_at')->nullable(), $t->timestamp('contacted_at')->nullable(), $t->unsignedInteger('contacted_by_user_id')->nullable(), $t->unsignedInteger('elapsed_working_seconds')->nullable(), $t->boolean('met_in_time')->nullable()],
            'lead_notes' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('lead_id'), $t->unsignedInteger('added_by')->nullable(), $t->string('integration_origin')->nullable(), $t->timestamps()],
            'deal_notes' => fn (Blueprint $t) => [$t->increments('id'), $t->unsignedInteger('deal_id'), $t->unsignedInteger('added_by')->nullable(), $t->string('integration_origin')->nullable(), $t->timestamps()],
            'feature_announcements' => fn (Blueprint $t) => [$t->increments('id'), $t->string('kind'), $t->string('feature_flag')->nullable(), $t->timestamp('published_at')],
        ];

        foreach ($tables as $name => $columns) {
            Schema::dropIfExists($name);
            Schema::create($name, function (Blueprint $table) use ($columns): void {
                $columns($table);
            });
        }
    }
}
