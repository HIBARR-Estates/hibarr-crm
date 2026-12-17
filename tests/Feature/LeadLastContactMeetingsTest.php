<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\Lead;
use App\Services\LeadLastContactService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Meetings in "Last contacted": a meeting logged as attended, partial or rescheduled is our outreach, whether it
 * sits on the lead or on one of its deals; no-show, cancelled and unconfirmed meetings are not.
 */
class LeadLastContactMeetingsTest extends TestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->dropTables();
        Schema::create('deals', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('lead_id')->nullable();
        });
        Schema::create('crm_event_types', function (Blueprint $t) {
            $t->increments('id');
            $t->string('slug');
        });
        Schema::create('crm_events', function (Blueprint $t) {
            $t->increments('id');
            $t->string('model_type');
            $t->unsignedInteger('model_id');
            $t->unsignedInteger('event_type_id');
            $t->string('direction')->nullable();
            $t->dateTime('occurred_at');
        });
        Schema::create('lead_follow_up', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('lead_id')->nullable();
            $t->unsignedInteger('deal_id')->nullable();
            $t->string('attendance_outcome')->nullable();
            $t->dateTime('attendance_outcome_logged_at')->nullable();
            $t->dateTime('next_follow_up_date')->nullable();
        });
        DB::table('crm_event_types')->insert([['slug' => 'email_sent'], ['slug' => 'call_missed']]);

        $this->now = CarbonImmutable::parse('2026-12-17 12:00:00', config('app.timezone'));
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function test_attended_meeting_newer_than_the_last_email_is_the_last_contact(): void
    {
        $this->event(1, 'email_sent', '2026-12-10 09:00:00');
        $this->meeting(['lead_id' => 1, 'attendance_outcome' => 'attended', 'next_follow_up_date' => '2026-12-15 10:00:00', 'attendance_outcome_logged_at' => '2026-12-15 11:00:00']);

        $row = $this->forLead(1);

        $this->assertSame('2026-12-15 10:00', $this->time($row['at']));
        $this->assertSame('meeting', $row['channel']);
        $this->assertSame(2, $row['age_days']);
        $this->assertSame(1, $row['rhythm'][27], 'the meeting day is marked as our outreach');
    }

    public function test_meeting_on_a_deal_counts_for_its_lead_and_resets_call_tries(): void
    {
        DB::table('deals')->insert(['id' => 7, 'lead_id' => 1]);
        $this->event(1, 'call_missed', '2026-12-12 09:00:00');
        $this->meeting(['deal_id' => 7, 'attendance_outcome' => 'partial', 'next_follow_up_date' => '2026-12-14 10:00:00', 'attendance_outcome_logged_at' => '2026-12-14 11:00:00']);

        $row = $this->forLead(1);

        $this->assertSame('2026-12-14 10:00', $this->time($row['at']));
        $this->assertSame(0, $row['tries_since']);
    }

    public function test_rescheduled_counts_when_logged_and_other_outcomes_do_not(): void
    {
        $this->meeting(['lead_id' => 1, 'attendance_outcome' => 'rescheduled', 'next_follow_up_date' => '2026-12-22 10:00:00', 'attendance_outcome_logged_at' => '2026-12-16 09:00:00']);
        $this->meeting(['lead_id' => 2, 'attendance_outcome' => 'no_show', 'next_follow_up_date' => '2026-12-15 10:00:00', 'attendance_outcome_logged_at' => '2026-12-15 11:00:00']);
        $this->meeting(['lead_id' => 2, 'attendance_outcome' => 'cancelled', 'next_follow_up_date' => '2026-12-15 10:00:00', 'attendance_outcome_logged_at' => '2026-12-15 11:00:00']);
        $this->meeting(['lead_id' => 2, 'attendance_outcome' => null, 'next_follow_up_date' => '2026-12-15 10:00:00']);

        $rows = app(LeadLastContactService::class)->forLeads([1, 2], 14, $this->now);

        $this->assertSame('2026-12-16 09:00', $this->time($rows[1]['at']));
        $this->assertSame('meeting', $rows[1]['channel']);
        $this->assertNull($rows[2]['at']);
        $this->assertSame(array_fill(0, 14, 0), $rows[2]['rhythm']);
    }

    public function test_meeting_older_than_the_window_still_sets_the_age_and_channel(): void
    {
        $this->meeting(['lead_id' => 1, 'attendance_outcome' => 'attended', 'next_follow_up_date' => '2026-09-01 10:00:00', 'attendance_outcome_logged_at' => '2026-09-01 11:00:00']);

        $row = $this->forLead(1);

        $this->assertSame('2026-09-01 10:00', $this->time($row['at']));
        $this->assertSame('meeting', $row['channel']);
        $this->assertSame(array_fill(0, 30, 0), $row['rhythm']);
    }

    public function test_outreach_logged_only_on_a_deal_counts_for_its_lead(): void
    {
        // The lead has no contact events of its own: the deal's rows are merged into an empty result.
        DB::table('deals')->insert(['id' => 9, 'lead_id' => 3]);
        $this->event(9, 'email_sent', '2026-12-16 09:00:00', Deal::class);

        $row = app(LeadLastContactService::class)->forLeads([3], 14, $this->now)[3];

        $this->assertSame('2026-12-16 09:00', $this->time($row['at']));
        $this->assertSame('email', $row['channel']);
    }

    private function forLead(int $leadId): array
    {
        return app(LeadLastContactService::class)->forLead($leadId, 30, $this->now);
    }

    private function event(int $modelId, string $slug, string $at, string $modelType = Lead::class): void
    {
        DB::table('crm_events')->insert([
            'model_type' => $modelType,
            'model_id' => $modelId,
            'event_type_id' => DB::table('crm_event_types')->where('slug', $slug)->value('id'),
            'direction' => 'outbound',
            'occurred_at' => $at,
        ]);
    }

    private function meeting(array $attributes): void
    {
        DB::table('lead_follow_up')->insert($attributes + ['lead_id' => null, 'deal_id' => null]);
    }

    private function time(?string $iso): ?string
    {
        return $iso === null ? null : CarbonImmutable::parse($iso)->setTimezone(config('app.timezone'))->format('Y-m-d H:i');
    }

    private function dropTables(): void
    {
        foreach (['lead_follow_up', 'crm_events', 'crm_event_types', 'deals'] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
