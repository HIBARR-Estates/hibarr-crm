<?php

namespace Tests\Feature\LeadEntries;

use App\Models\CrmEvent;
use App\Models\Lead;
use App\Models\LeadContactSla;
use App\Models\LeadEntry;
use App\Services\LeadContactSlaService;
use App\Services\LeadEntryIntakeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/** The real service, with timeline events captured instead of written. */
class RecordingSlaService extends LeadContactSlaService
{
    /** @var array<int, array{slug: string, extra: array<string, mixed>}> */
    public array $events = [];

    protected function recordCrmEvent(string $eventTypeSlug, ?Model $model = null, array $extra = []): ?CrmEvent
    {
        $this->events[] = ['slug' => $eventTypeSlug, 'extra' => $extra];

        return null;
    }

    /** @return array<int, string> */
    public function slugs(): array
    {
        return array_column($this->events, 'slug');
    }
}

class LeadContactSlaServiceTest extends LeadEntryTestCase
{
    private RecordingSlaService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setFeatureFlag(LeadContactSlaService::FLAG, true);
        $this->service = new RecordingSlaService;
        $this->freeze('2026-11-25 10:00:00');
        // The seeded lead is owned by user 1; owner-less scenarios clear it.
        $this->makeUser(2);
        $this->makeUser(3);
    }

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * Freezes the clock for both Carbon flavours: the service reads CarbonImmutable, while Eloquent
     * stamps created_at from Carbon, and the two must agree.
     */
    private function freeze(string $time, ?string $timezone = null): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($time, $timezone));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($time, $timezone));
    }

    private function lead(): Lead
    {
        return Lead::withoutGlobalScopes()->findOrFail($this->leadId);
    }

    private function setOwner(?int $userId): void
    {
        $this->lead()->forceFill(['lead_owner' => $userId])->saveQuietly();
    }

    /** @param array<string, mixed> $sla */
    private function entry(array $sla = [], string $uuidSuffix = '01'): LeadEntry
    {
        $sla = array_replace(['first_contact_seconds' => 600, 'recommended_method' => 'call', 'window' => null], $sla);

        return app(LeadEntryIntakeService::class)->store($this->leadId, $this->companyId, $this->entryPayload([
            'uuid' => '0193a1c2-0000-7000-8000-0000000002'.$uuidSuffix,
            'sla' => $sla,
        ]));
    }

    private function sla(LeadEntry $entry): LeadContactSla
    {
        return LeadContactSla::withoutGlobalScopes()->where('lead_entry_id', $entry->id)->firstOrFail();
    }

    public function test_an_entry_without_an_sla_opens_no_clock(): void
    {
        $entry = app(LeadEntryIntakeService::class)->store($this->leadId, $this->companyId, $this->entryPayload());

        $this->assertNull($this->service->openForEntry($entry));
        $this->assertSame(0, LeadContactSla::withoutGlobalScopes()->count());
    }

    public function test_nothing_opens_while_the_flag_is_off(): void
    {
        $this->setFeatureFlag(LeadContactSlaService::FLAG, false);

        $this->assertNull($this->service->openForEntry($this->entry()));
    }

    public function test_the_clock_starts_at_once_when_the_lead_already_has_an_owner(): void
    {
        $this->setOwner(2);

        $row = $this->service->openForEntry($this->entry());

        $this->assertSame('running', $row->status);
        $this->assertSame(2, $row->owner_user_id);
        $this->assertSame('2026-11-25 10:00:00', $row->started_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-25 10:10:00', $row->due_at->format('Y-m-d H:i:s'));
        $this->assertSame('call', $row->recommended_method);
        $this->assertSame(['lead_contact_sla_started'], $this->service->slugs());
    }

    public function test_the_clock_waits_for_an_owner_and_starts_when_one_is_assigned(): void
    {
        $this->setOwner(null);
        $entry = $this->entry();

        $row = $this->service->openForEntry($entry);
        $this->assertSame('awaiting_owner', $row->status);
        $this->assertNull($row->due_at);

        $this->freeze('2026-11-25 10:30:00');
        $this->setOwner(3);
        $this->service->ownerAssigned($this->lead());

        $row = $this->sla($entry);
        $this->assertSame('running', $row->status);
        $this->assertSame(3, $row->owner_user_id);
        // Counted from when the agent became responsible, not from when the lead arrived.
        $this->assertSame('2026-11-25 10:40:00', $row->due_at->format('Y-m-d H:i:s'));
    }

    public function test_reassigning_a_running_clock_moves_it_to_the_new_owner_and_keeps_its_deadline(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $this->service->openForEntry($entry);
        $due = $this->sla($entry)->due_at;

        $this->freeze('2026-11-25 10:05:00');
        $this->setOwner(3);
        $this->service->ownerAssigned($this->lead());

        $row = $this->sla($entry);
        $this->assertSame(3, $row->owner_user_id);
        $this->assertTrue($row->due_at->equalTo($due));
    }

    public function test_opening_twice_makes_one_clock(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();

        $first = $this->service->openForEntry($entry);
        $second = $this->service->openForEntry($entry);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, LeadContactSla::withoutGlobalScopes()->count());
    }

    public function test_the_deadline_skips_time_outside_the_working_hours(): void
    {
        $this->setOwner(2);
        // Saturday noon in Berlin; 5 minutes; Monday to Friday 09:00 to 18:00.
        $this->freeze('2026-11-28 12:00:00', 'Europe/Berlin');
        $entry = $this->entry(['first_contact_seconds' => 300, 'window' => [
            'timezone' => 'Europe/Berlin', 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00',
        ]]);

        $row = $this->service->openForEntry($entry);

        $this->assertSame('2026-11-30 09:05:00', CarbonImmutable::instance($row->due_at)->setTimezone('Europe/Berlin')->format('Y-m-d H:i:s'));
    }

    public function test_a_contact_in_time_ends_the_clock_and_records_who_how_and_how_long(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $this->service->openForEntry($entry);
        $this->service->events = [];

        $ended = $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:03:12'));

        $this->assertSame(1, $ended);
        $row = $this->sla($entry);
        $this->assertSame('met', $row->status);
        $this->assertTrue($row->met_in_time);
        $this->assertSame('call', $row->contact_method);
        $this->assertSame(2, $row->contacted_by_user_id);
        $this->assertTrue($row->used_recommended_method);
        $this->assertSame(192, $row->elapsed_working_seconds);
        $this->assertNull($row->breached_at);
        $this->assertSame(['lead_contact_sla_met'], $this->service->slugs());
        $this->assertTrue($this->service->events[0]['extra']['metadata']['contacted_by_owner']);
    }

    public function test_a_late_contact_is_logged_as_missed_and_counts_as_a_breach(): void
    {
        $this->setOwner(2);
        $entry = $this->entry(['recommended_method' => 'whatsapp']);
        $this->service->openForEntry($entry);
        $this->service->events = [];

        $this->service->registerContact($this->leadId, 'email', 3, CarbonImmutable::parse('2026-11-25 10:12:03'));

        $row = $this->sla($entry);
        $this->assertFalse($row->met_in_time);
        $this->assertFalse($row->used_recommended_method);
        $this->assertSame(723, $row->elapsed_working_seconds);
        $this->assertSame('2026-11-25 10:10:00', $row->breached_at->format('Y-m-d H:i:s'));
        $this->assertSame(['lead_contact_sla_missed'], $this->service->slugs());
        $this->assertFalse($this->service->events[0]['extra']['metadata']['contacted_by_owner']);
    }

    public function test_contact_exactly_at_the_deadline_is_in_time(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $this->service->openForEntry($entry);

        $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:10:00'));

        $this->assertTrue($this->sla($entry)->met_in_time);
    }

    public function test_contact_from_before_the_entry_arrived_does_not_count(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $this->service->openForEntry($entry);

        $ended = $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 09:00:00'));

        $this->assertSame(0, $ended);
        $this->assertSame('running', $this->sla($entry)->status);
    }

    public function test_one_contact_ends_every_open_clock_of_the_lead(): void
    {
        $this->setOwner(2);
        $first = $this->entry([], '01');
        $second = $this->entry([], '02');
        $this->service->openForEntry($first);
        $this->service->openForEntry($second);

        $ended = $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:01:00'));

        $this->assertSame(2, $ended);
        $this->assertSame('met', $this->sla($first)->status);
        $this->assertSame('met', $this->sla($second)->status);
        // An ended clock is not ended again.
        $this->assertSame(0, $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:02:00')));
    }

    public function test_a_contact_before_anyone_owned_the_lead_cannot_have_been_late(): void
    {
        $this->setOwner(null);
        $entry = $this->entry();
        $this->service->openForEntry($entry);

        $this->service->registerContact($this->leadId, 'email', 3, CarbonImmutable::parse('2026-11-25 14:00:00'));

        $row = $this->sla($entry);
        $this->assertTrue($row->met_in_time);
        $this->assertSame(0, $row->elapsed_working_seconds);
    }

    public function test_the_breach_scan_flags_a_missed_deadline_once(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $this->service->openForEntry($entry);
        $this->service->events = [];

        $this->assertSame(0, $this->service->flagBreaches(CarbonImmutable::parse('2026-11-25 10:09:59')));
        $this->assertSame(1, $this->service->flagBreaches(CarbonImmutable::parse('2026-11-25 10:10:30')));
        $this->assertSame(0, $this->service->flagBreaches(CarbonImmutable::parse('2026-11-25 10:11:30')));

        $row = $this->sla($entry);
        $this->assertSame('running', $row->status);
        $this->assertSame('2026-11-25 10:10:00', $row->breached_at->format('Y-m-d H:i:s'));
        $this->assertSame(['lead_contact_sla_breached'], $this->service->slugs());
    }

    public function test_the_scan_ignores_clocks_that_ended_or_never_started(): void
    {
        $this->setOwner(null);
        $waiting = $this->entry([], '01');
        $this->service->openForEntry($waiting);
        $this->setOwner(2);
        $met = $this->entry([], '02');
        $this->service->openForEntry($met);
        $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:01:00'));

        $this->assertSame(0, $this->service->flagBreaches(CarbonImmutable::parse('2026-11-26 10:00:00')));
    }

    public function test_only_outbound_calls_emails_and_whatsapp_messages_count_as_contact(): void
    {
        $this->assertSame('email', $this->service->contactMethodOf('email_sent', []));
        $this->assertSame('whatsapp', $this->service->contactMethodOf('whatsapp_message_sent', []));
        $this->assertSame('call', $this->service->contactMethodOf('call_started', []));
        $this->assertSame('call', $this->service->contactMethodOf('call_started', ['direction' => 'outbound']));
        $this->assertSame('call', $this->service->contactMethodOf('phone_call', []));

        $this->assertNull($this->service->contactMethodOf('call_started', ['direction' => 'inbound']));
        $this->assertNull($this->service->contactMethodOf('call_started', ['metadata' => ['direction' => 'Inbound']]));
        $this->assertNull($this->service->contactMethodOf('email_received', []));
        $this->assertNull($this->service->contactMethodOf('whatsapp_message_received', []));
        $this->assertNull($this->service->contactMethodOf('lead_note_added', []));
    }

    public function test_the_lead_page_shows_the_clock_due_first_else_the_latest_ended_one(): void
    {
        $this->setOwner(2);
        $soon = $this->entry(['first_contact_seconds' => 300], '01');
        $later = $this->entry(['first_contact_seconds' => 900], '02');
        $this->service->openForEntry($soon);
        $this->service->openForEntry($later);

        $this->assertSame($soon->id, $this->service->currentFor($this->leadId)['lead_entry_id']);

        $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:01:00'));
        $this->assertSame('met', $this->service->currentFor($this->leadId)['status']);
        $this->assertNull($this->service->currentFor(9999));
    }

    public function test_the_presented_clock_reports_paused_overdue_and_the_servers_time(): void
    {
        $this->setOwner(2);
        $window = ['timezone' => 'Europe/Berlin', 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00'];
        // Friday 17:55 Berlin, 10 minutes: due Monday 09:05.
        $this->freeze('2026-11-27 17:55:00', 'Europe/Berlin');
        $entry = $this->entry(['first_contact_seconds' => 600, 'window' => $window]);
        $row = $this->service->openForEntry($entry);

        $atSaturday = $this->service->present($row, CarbonImmutable::parse('2026-11-28 12:00:00', 'Europe/Berlin'));
        $this->assertTrue($atSaturday['paused']);
        $this->assertFalse($atSaturday['breached']);
        $this->assertSame('2026-11-30T09:00:00+01:00', CarbonImmutable::parse($atSaturday['resumes_at'])->setTimezone('Europe/Berlin')->toIso8601String());

        $atMondayLate = $this->service->present($row, CarbonImmutable::parse('2026-11-30 09:06:00', 'Europe/Berlin'));
        $this->assertFalse($atMondayLate['paused']);
        $this->assertTrue($atMondayLate['breached']);
        $this->assertNotEmpty($atMondayLate['server_now']);
        $this->assertSame('User 2', $this->service->present($row)['owner']['name'] ?? null);
    }

    public function test_a_replay_starts_a_clock_that_was_left_waiting_on_a_lead_that_has_an_owner(): void
    {
        $this->setOwner(null);
        $entry = $this->entry();
        $this->service->openForEntry($entry);
        // Left waiting although the lead now has an owner (a start that failed the first time).
        $this->setOwner(2);
        $this->assertSame('awaiting_owner', $this->sla($entry)->status);

        $row = $this->service->openForEntry($entry);

        $this->assertSame('running', $row->status);
        $this->assertSame(2, $row->owner_user_id);
        $this->assertSame(1, LeadContactSla::withoutGlobalScopes()->count());
    }

    public function test_a_replay_leaves_running_and_ended_clocks_alone(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $this->service->openForEntry($entry);
        $due = $this->sla($entry)->due_at;
        $this->freeze('2026-11-25 10:03:00');
        $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:03:00'));
        $this->service->events = [];

        $row = $this->service->openForEntry($entry);

        $this->assertSame('met', $row->status);
        $this->assertTrue($row->due_at->equalTo($due));
        $this->assertSame([], $this->service->events);
    }

    public function test_nothing_starts_while_the_feature_is_off(): void
    {
        $this->setOwner(null);
        $entry = $this->entry();
        $this->service->openForEntry($entry);

        $this->setFeatureFlag(LeadContactSlaService::FLAG, false);
        $this->setOwner(3);
        $this->service->ownerAssigned($this->lead());

        $this->assertSame('awaiting_owner', $this->sla($entry)->status);
        $this->assertSame([], $this->service->slugs());
    }

    public function test_a_start_does_not_reopen_a_clock_a_contact_just_ended(): void
    {
        $this->setOwner(null);
        $entry = $this->entry();
        $row = $this->service->openForEntry($entry);
        $stale = LeadContactSla::withoutGlobalScopes()->find($row->id);

        $this->service->registerContact($this->leadId, 'call', 3, CarbonImmutable::parse('2026-11-25 10:01:00'));
        $this->service->events = [];
        // A worker that read the clock before the contact still holds it as waiting.
        $this->service->start($stale, 3, $this->lead());

        $this->assertSame('met', $this->sla($entry)->status);
        $this->assertNull($this->sla($entry)->due_at);
        $this->assertSame([], $this->service->events);
    }

    public function test_the_deadline_is_stored_as_the_same_instant_whatever_zone_it_was_worked_out_in(): void
    {
        $this->setOwner(2);
        // 08:00 UTC is 09:00 in Berlin: the window has just opened, so five minutes end at 09:05 Berlin.
        $this->freeze('2026-11-25 08:00:00', 'UTC');
        $entry = $this->entry(['first_contact_seconds' => 300, 'window' => [
            'timezone' => 'Europe/Berlin', 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00',
        ]]);

        $this->service->openForEntry($entry);

        $stored = LeadContactSla::withoutGlobalScopes()->where('lead_entry_id', $entry->id)->value('due_at');
        $this->assertSame('2026-11-25 08:05:00', CarbonImmutable::parse($stored, 'UTC')->format('Y-m-d H:i:s'));
    }

    public function test_the_countdown_counts_working_time_not_the_hours_the_channel_is_closed(): void
    {
        $this->setOwner(2);
        // Monday 16:55 in Berlin with a 10-minute limit: due Tuesday 09:05, five working minutes from now.
        $this->freeze('2026-11-23 16:55:00', 'Europe/Berlin');
        $entry = $this->entry(['first_contact_seconds' => 600, 'window' => [
            'timezone' => 'Europe/Berlin', 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '17:00',
        ]]);
        $row = $this->service->openForEntry($entry);

        $present = $this->service->present($row, CarbonImmutable::parse('2026-11-23 16:56:00', 'Europe/Berlin'));

        $this->assertSame(540, $present['remaining_working_seconds']);
        // Still inside the window at 16:56, which closes at 17:00 Berlin (16:00 UTC).
        $this->assertSame('2026-11-23T16:00:00+00:00', CarbonImmutable::parse($present['window_closes_at'])->setTimezone('UTC')->toIso8601String());
        $this->assertNull($this->service->present($this->service->openForEntry($this->entry(['window' => null], '07')))['remaining_working_seconds']);
    }

    public function test_the_lead_table_lookup_returns_the_running_clock_keyed_by_lead(): void
    {
        $entry = $this->entry();
        $row = $this->sla($entry);

        $many = $this->service->currentForMany([$this->leadId, 999999]);

        $this->assertSame([$this->leadId], array_keys($many));
        $this->assertSame($row->id, $many[$this->leadId]['id']);
        $this->assertSame('running', $many[$this->leadId]['status']);
        $this->assertSame('call', $many[$this->leadId]['recommended_method']);
        $this->assertNotNull($many[$this->leadId]['due_at']);
        // The same clock the lead page shows.
        $this->assertSame($this->service->currentFor($this->leadId)['id'], $many[$this->leadId]['id']);
    }

    public function test_the_lead_table_lookup_prefers_an_open_clock_to_an_ended_one(): void
    {
        $first = $this->entry([], '01');
        $this->service->registerContact($this->leadId, 'call', 1, CarbonImmutable::now()->addMinutes(2));
        $this->assertSame('met', $this->sla($first)->status);

        $second = $this->entry([], '02');
        $many = $this->service->currentForMany([$this->leadId]);

        $this->assertSame($this->sla($second)->id, $many[$this->leadId]['id']);
        $this->assertSame('running', $many[$this->leadId]['status']);
    }

    public function test_the_lead_table_lookup_shows_how_an_ended_clock_went_when_nothing_is_open(): void
    {
        $this->entry();
        $this->service->registerContact($this->leadId, 'email', 1, CarbonImmutable::now()->addMinutes(2));

        $many = $this->service->currentForMany([$this->leadId]);

        $this->assertSame('met', $many[$this->leadId]['status']);
        $this->assertSame('email', $many[$this->leadId]['contact_method']);
        $this->assertFalse($many[$this->leadId]['used_recommended_method']);
    }

    public function test_the_lead_table_lookup_is_empty_when_the_feature_is_off_or_there_are_no_ids(): void
    {
        $this->entry();
        $this->assertSame([], $this->service->currentForMany([]));

        $this->setFeatureFlag(LeadContactSlaService::FLAG, false);
        $this->assertSame([], $this->service->currentForMany([$this->leadId]));
    }

    private const BERLIN_WEEKDAYS = ['timezone' => 'Europe/Berlin', 'days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00'];

    /** The entry arrived at $arrivedBerlin (local time) and carries an after-hours rule. */
    private function afterHoursEntry(string $arrivedBerlin, array $rule, int $seconds = 600): LeadEntry
    {
        $arrived = CarbonImmutable::parse($arrivedBerlin, 'Europe/Berlin');
        $this->freeze($arrivedBerlin, 'Europe/Berlin');

        return app(LeadEntryIntakeService::class)->store($this->leadId, $this->companyId, $this->entryPayload([
            'uuid' => '0193a1c2-0000-7000-8000-000000000a01',
            'occurred_at' => $arrived->utc()->format('Y-m-d\TH:i:s\Z'),
            'sla' => [
                'first_contact_seconds' => $seconds,
                'recommended_method' => 'call',
                'window' => self::BERLIN_WEEKDAYS,
                'after_hours' => $rule,
            ],
        ]));
    }

    private function berlin($value): string
    {
        return CarbonImmutable::instance($value)->setTimezone('Europe/Berlin')->format('Y-m-d H:i:s');
    }

    public function test_an_out_of_hours_lead_starts_at_the_fixed_time_with_its_own_response_time(): void
    {
        $this->setOwner(2);
        // Saturday noon: the channel is closed. Start Monday 10:00 and allow 30 minutes.
        $entry = $this->afterHoursEntry('2026-11-28 12:00:00', ['start_time' => '10:00', 'first_contact_seconds' => 1800]);

        $row = $this->service->openForEntry($entry);

        $this->assertSame('running', $row->status);
        $this->assertSame(1800, $row->first_contact_seconds);
        $this->assertSame('2026-11-30 10:00:00', $this->berlin($row->started_at));
        $this->assertSame('2026-11-30 10:30:00', $this->berlin($row->due_at));
        $this->assertSame('10:00', $row->after_hours['start_time']);
        $this->assertSame(600, $row->after_hours['normal_first_contact_seconds']);
    }

    public function test_an_out_of_hours_lead_without_its_own_response_time_keeps_the_channels(): void
    {
        $this->setOwner(2);
        $entry = $this->afterHoursEntry('2026-11-28 12:00:00', ['start_time' => '10:00', 'first_contact_seconds' => null]);

        $row = $this->service->openForEntry($entry);

        $this->assertSame(600, $row->first_contact_seconds);
        $this->assertSame('2026-11-30 10:10:00', $this->berlin($row->due_at));
    }

    public function test_an_out_of_hours_lead_without_a_start_time_starts_at_assignment_with_its_own_time(): void
    {
        $this->setOwner(2);
        $entry = $this->afterHoursEntry('2026-11-28 12:00:00', ['start_time' => null, 'first_contact_seconds' => 1800]);

        $row = $this->service->openForEntry($entry);

        $this->assertSame(1800, $row->first_contact_seconds);
        // Working time counts from when the channel next opens (Monday 09:00).
        $this->assertSame('2026-11-30 09:30:00', $this->berlin($row->due_at));
    }

    public function test_a_lead_that_arrived_in_hours_ignores_the_after_hours_rule(): void
    {
        $this->setOwner(2);
        $entry = $this->afterHoursEntry('2026-11-25 10:00:00', ['start_time' => '16:00', 'first_contact_seconds' => 1800]);

        $row = $this->service->openForEntry($entry);

        $this->assertSame(600, $row->first_contact_seconds);
        $this->assertNull($row->after_hours);
        $this->assertSame('2026-11-25 10:10:00', $this->berlin($row->due_at));
    }

    public function test_an_out_of_hours_lead_assigned_later_still_waits_for_the_fixed_start(): void
    {
        $this->setOwner(null);
        $entry = $this->afterHoursEntry('2026-11-28 12:00:00', ['start_time' => '10:00', 'first_contact_seconds' => 1800]);
        $this->assertSame('awaiting_owner', $this->service->openForEntry($entry)->status);

        // An agent picks it up on Monday at 09:20, before the fixed start.
        $this->freeze('2026-11-30 09:20:00', 'Europe/Berlin');
        $this->setOwner(3);
        $this->service->ownerAssigned($this->lead());

        $row = $this->sla($entry);
        $this->assertSame('running', $row->status);
        $this->assertSame('2026-11-30 10:00:00', $this->berlin($row->started_at));
        $this->assertSame('2026-11-30 10:30:00', $this->berlin($row->due_at));
        $present = $this->service->present($row, CarbonImmutable::parse('2026-11-30 09:30:00', 'Europe/Berlin'));
        $this->assertTrue($present['after_hours']);
        $this->assertSame('2026-11-30T10:00:00+01:00', CarbonImmutable::parse($present['starts_at'])->setTimezone('Europe/Berlin')->toIso8601String());
        $this->assertSame(1800, $present['remaining_working_seconds']);
    }

    public function test_pausing_holds_the_time_left_and_resuming_moves_the_deadline(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $row = $this->service->openForEntry($entry);
        $this->service->events = [];

        // Four of the ten minutes are used.
        $this->assertSame(LeadContactSlaService::PAUSE_OK, $this->service->pause($row, 3, '  Waiting for documents ', CarbonImmutable::parse('2026-11-25 10:04:00')));

        $held = $this->sla($entry);
        $this->assertSame('running', $held->status);
        $this->assertSame(360, $held->paused_remaining_seconds);
        $this->assertSame(3, $held->paused_by_user_id);
        $this->assertSame('Waiting for documents', $held->pause_reason);

        $present = $this->service->present($held, CarbonImmutable::parse('2026-11-25 11:00:00'));
        $this->assertTrue($present['manually_paused']);
        $this->assertFalse($present['breached']);
        $this->assertFalse($present['paused']);
        $this->assertSame(360, $present['remaining_working_seconds']);
        $this->assertSame('User 3', $present['paused_by']['name'] ?? null);

        // A held clock is never flagged, however late it gets.
        $this->assertSame(0, $this->service->flagBreaches(CarbonImmutable::parse('2026-11-25 12:00:00')));

        $this->assertSame(LeadContactSlaService::PAUSE_OK, $this->service->resume($held, 3, CarbonImmutable::parse('2026-11-25 11:00:00')));
        $resumed = $this->sla($entry);
        $this->assertNull($resumed->paused_at);
        $this->assertNull($resumed->paused_remaining_seconds);
        $this->assertNull($resumed->pause_reason);
        $this->assertSame('2026-11-25 11:06:00', $resumed->due_at->format('Y-m-d H:i:s'));
        $this->assertSame(['lead_contact_sla_paused', 'lead_contact_sla_resumed'], $this->service->slugs());
        $this->assertSame(1, $this->service->flagBreaches(CarbonImmutable::parse('2026-11-25 11:06:30')));
    }

    public function test_a_clock_cannot_be_paused_twice_or_before_it_runs_and_a_running_one_cannot_be_resumed(): void
    {
        $this->setOwner(null);
        $entry = $this->entry();
        $row = $this->service->openForEntry($entry);
        $this->assertSame(LeadContactSlaService::PAUSE_NOT_RUNNING, $this->service->pause($row, 3));

        $this->setOwner(2);
        $this->service->ownerAssigned($this->lead());
        $row = $this->sla($entry);
        $this->assertSame(LeadContactSlaService::PAUSE_NOT_RUNNING, $this->service->resume($row, 3));
        $this->assertSame(LeadContactSlaService::PAUSE_OK, $this->service->pause($row, 3, null, CarbonImmutable::parse('2026-11-25 10:01:00')));
        $this->assertSame(LeadContactSlaService::PAUSE_ALREADY, $this->service->pause($row, 3, null, CarbonImmutable::parse('2026-11-25 10:02:00')));
    }

    public function test_an_overdue_clock_cannot_be_paused(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $row = $this->service->openForEntry($entry);

        $this->assertSame(LeadContactSlaService::PAUSE_OVERDUE, $this->service->pause($row, 3, null, CarbonImmutable::parse('2026-11-25 10:10:00')));
        $this->assertNull($this->sla($entry)->paused_at);
    }

    public function test_a_contact_made_while_the_clock_is_held_counts_as_in_time(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $row = $this->service->openForEntry($entry);
        $this->service->pause($row, 3, 'Hold', CarbonImmutable::parse('2026-11-25 10:04:00'));

        // Long past the original deadline, but the clock was held.
        $ended = $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 15:00:00'));

        $this->assertSame(1, $ended);
        $done = $this->sla($entry);
        $this->assertSame('met', $done->status);
        $this->assertTrue($done->met_in_time);
        $this->assertSame(240, $done->elapsed_working_seconds);
        $this->assertNull($done->paused_at);
    }

    public function test_a_contact_after_a_resume_records_the_time_used_not_the_time_held(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $row = $this->service->openForEntry($entry);

        // Four minutes used, held for 56 minutes, resumed, contacted a minute later.
        $this->service->pause($row, 3, 'Waiting for documents', CarbonImmutable::parse('2026-11-25 10:04:00'));
        $this->service->resume($this->sla($entry), 3, CarbonImmutable::parse('2026-11-25 11:00:00'));
        $this->assertSame(3360, $this->sla($entry)->paused_total_seconds);

        $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 11:01:00'));

        $done = $this->sla($entry);
        $this->assertSame('met', $done->status);
        $this->assertSame(300, $done->elapsed_working_seconds);
        $this->assertTrue($done->met_in_time);
    }

    public function test_every_hold_is_taken_off_the_time_used(): void
    {
        $this->setOwner(2);
        $entry = $this->entry();
        $row = $this->service->openForEntry($entry);

        $this->service->pause($row, 3, null, CarbonImmutable::parse('2026-11-25 10:01:00'));
        $this->service->resume($this->sla($entry), 3, CarbonImmutable::parse('2026-11-25 10:11:00'));
        // Resumed at 10:11 with 9 minutes left: due 10:20. Hold again from 10:12 to 10:42.
        $this->service->pause($this->sla($entry), 3, null, CarbonImmutable::parse('2026-11-25 10:12:00'));
        $this->service->resume($this->sla($entry), 3, CarbonImmutable::parse('2026-11-25 10:42:00'));
        $this->assertSame(2400, $this->sla($entry)->paused_total_seconds);

        $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-25 10:43:00'));

        // 43 minutes since the start, 40 of them held: 3 minutes used.
        $this->assertSame(180, $this->sla($entry)->elapsed_working_seconds);
    }

    public function test_a_hold_that_began_before_the_after_hours_start_does_not_count_the_time_before_it(): void
    {
        $this->setOwner(2);
        // Saturday noon: starts Monday 10:00 with 30 minutes. The owner is assigned, so the clock is running
        // but its start is still ahead.
        $entry = $this->afterHoursEntry('2026-11-28 12:00:00', ['start_time' => '10:00', 'first_contact_seconds' => 1800]);
        $row = $this->service->openForEntry($entry);

        // Held at 09:30 and resumed at 09:40, both before the clock started: nothing was held.
        $this->assertSame(LeadContactSlaService::PAUSE_OK, $this->service->pause($row, 3, null, CarbonImmutable::parse('2026-11-30 09:30:00', 'Europe/Berlin')));
        $this->service->resume($this->sla($entry), 3, CarbonImmutable::parse('2026-11-30 09:40:00', 'Europe/Berlin'));
        $this->assertSame(0, $this->sla($entry)->paused_total_seconds);
        $this->assertSame('2026-11-30 10:30:00', $this->berlin($this->sla($entry)->due_at));

        $this->service->registerContact($this->leadId, 'call', 2, CarbonImmutable::parse('2026-11-30 10:05:00', 'Europe/Berlin'));

        $this->assertSame(300, $this->sla($entry)->elapsed_working_seconds);
    }
}
