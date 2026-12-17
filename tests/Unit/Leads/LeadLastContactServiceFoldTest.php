<?php

namespace Tests\Unit\Leads;

use App\Models\DealFollowUp;
use App\Services\LeadLastContactService;
use Carbon\CarbonImmutable;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The counting rules of "last contacted" that need no database: which side an event is on, how events fold
 * into the day-by-day rhythm, and what resets the unanswered-call count. (forLeads/forLead are the thin
 * query layer on top of these.)
 */
class LeadLastContactServiceFoldTest extends TestCase
{
    private function fold(array $events, CarbonImmutable $since, int $days): array
    {
        $service = new LeadLastContactService;
        $empty = new ReflectionMethod($service, 'empty');
        $empty->setAccessible(true);
        $fold = new ReflectionMethod($service, 'fold');
        $fold->setAccessible(true);

        // fold() expects events newest first, like forLeads() sorts them.
        usort($events, fn ($a, $b) => strcmp($b['occurred_at'], $a['occurred_at']));

        return $fold->invoke($service, $empty->invoke($service, $days), $events, $since, $days);
    }

    private function event(string $slug, string $side, string $at, string $channel = 'call'): array
    {
        return [
            'model_type' => 'App\Models\Lead', 'model_id' => 1, 'slug' => $slug,
            'side' => $side, 'channel' => $channel, 'occurred_at' => $at,
        ];
    }

    public function test_side_of_events(): void
    {
        $service = new LeadLastContactService;
        $side = new ReflectionMethod($service, 'side');
        $side->setAccessible(true);

        $this->assertSame('out', $side->invoke($service, 'email_sent', null));
        $this->assertSame('in', $side->invoke($service, 'whatsapp_message_received', null));
        $this->assertSame('out', $side->invoke($service, 'call_ended', 'outbound'));
        $this->assertSame('in', $side->invoke($service, 'call_ended', 'inbound'));
        // A call logged with no direction counts as ours instead of vanishing.
        $this->assertSame('out', $side->invoke($service, 'call_ended', null));
        // Notes, tasks and the like are not contact at all.
        $this->assertNull($side->invoke($service, 'note_added', null));
    }

    public function test_window_edges_and_day_buckets(): void
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $since = $today->subDays(13);

        $row = $this->fold([
            $this->event('email_sent', 'out', $today->setTime(10, 0)->toIso8601String(), 'email'),
            $this->event('email_sent', 'out', $since->setTime(9, 0)->toIso8601String(), 'email'),
            // One day before the window: ignored.
            $this->event('email_sent', 'out', $since->subDay()->setTime(23, 0)->toIso8601String(), 'email'),
        ], $since, 14);

        $this->assertCount(14, $row['rhythm']);
        $this->assertSame(1, $row['rhythm'][13], 'today is the last cell');
        $this->assertSame(1, $row['rhythm'][0], 'the first day of the window is the first cell');
        $this->assertSame(2, array_sum(array_map(fn ($c) => $c === 0 ? 0 : 1, $row['rhythm'])));
    }

    public function test_our_outreach_wins_over_their_reply_on_the_same_day(): void
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $since = $today->subDays(13);

        $row = $this->fold([
            $this->event('whatsapp_message_received', 'in', $today->setTime(9, 0)->toIso8601String(), 'whatsapp'),
            $this->event('whatsapp_message_sent', 'out', $today->setTime(11, 0)->toIso8601String(), 'whatsapp'),
            $this->event('email_received', 'in', $today->subDay()->setTime(9, 0)->toIso8601String(), 'email'),
        ], $since, 14);

        $this->assertSame(1, $row['rhythm'][13]);
        $this->assertSame(2, $row['rhythm'][12]);
        $this->assertSame('whatsapp', $row['channel']);
    }

    public function test_unanswered_call_tries_reset_only_by_a_conversation(): void
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $since = $today->subDays(13);

        // Missed call yesterday, email today: the email is not a conversation, so the try still counts.
        $row = $this->fold([
            $this->event('call_missed', 'out', $today->subDay()->setTime(9, 0)->toIso8601String()),
            $this->event('email_sent', 'out', $today->setTime(9, 0)->toIso8601String(), 'email'),
        ], $since, 14);
        $this->assertSame(1, $row['tries_since']);

        // An answered call after the tries starts the count again.
        $row = $this->fold([
            $this->event('call_busy', 'out', $today->subDays(2)->setTime(9, 0)->toIso8601String()),
            $this->event('call_voicemail', 'out', $today->subDay()->setTime(9, 0)->toIso8601String()),
            $this->event('call_ended', 'out', $today->setTime(9, 0)->toIso8601String()),
        ], $since, 14);
        $this->assertSame(0, $row['tries_since']);

        // So does anything they send.
        $row = $this->fold([
            $this->event('call_missed', 'out', $today->subDays(2)->setTime(9, 0)->toIso8601String()),
            $this->event('email_received', 'in', $today->subDay()->setTime(9, 0)->toIso8601String(), 'email'),
            $this->event('call_declined', 'out', $today->setTime(9, 0)->toIso8601String()),
        ], $since, 14);
        $this->assertSame(1, $row['tries_since']);
    }

    public function test_a_counted_meeting_is_our_outreach_and_a_conversation(): void
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $since = $today->subDays(13);

        // Missed calls before the meeting are forgiven by it; the newest outreach is the meeting.
        $row = $this->fold([
            $this->event('call_missed', 'out', $today->subDays(3)->setTime(9, 0)->toIso8601String()),
            $this->event('call_busy', 'out', $today->subDays(2)->setTime(9, 0)->toIso8601String()),
            $this->event('meeting_held', 'out', $today->subDay()->setTime(14, 0)->toIso8601String(), 'meeting'),
        ], $since, 14);
        $this->assertSame(0, $row['tries_since']);
        $this->assertSame(1, $row['rhythm'][12]);
        $this->assertSame('meeting', $row['channel']);

        // A missed call after the meeting is a new try.
        $row = $this->fold([
            $this->event('meeting_held', 'out', $today->subDay()->setTime(14, 0)->toIso8601String(), 'meeting'),
            $this->event('call_missed', 'out', $today->setTime(9, 0)->toIso8601String()),
        ], $since, 14);
        $this->assertSame(1, $row['tries_since']);
    }

    public function test_when_a_meeting_counts_as_contact(): void
    {
        $service = new LeadLastContactService;
        $at = new ReflectionMethod($service, 'meetingContactAt');
        $at->setAccessible(true);
        $now = CarbonImmutable::parse('2026-12-17 12:00:00', config('app.timezone'));
        $meeting = fn (string $outcome, ?string $start, ?string $logged) => (new DealFollowUp)->forceFill([
            'attendance_outcome' => $outcome,
            'next_follow_up_date' => $start,
            'attendance_outcome_logged_at' => $logged,
        ]);

        // Attended and partial: at the meeting's start.
        $this->assertSame('2026-12-15 10:00', $at->invoke($service, $meeting('attended', '2026-12-15 10:00:00', '2026-12-16 09:00:00'), $now)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-15 10:00', $at->invoke($service, $meeting('partial', '2026-12-15 10:00:00', '2026-12-16 09:00:00'), $now)->format('Y-m-d H:i'));

        // Rescheduled: when the outcome was logged, even if the row's date has moved to the new slot.
        $this->assertSame('2026-12-16 09:00', $at->invoke($service, $meeting('rescheduled', '2026-12-20 10:00:00', '2026-12-16 09:00:00'), $now)->format('Y-m-d H:i'));

        // An attended outcome logged ahead of a future slot counts from when it was logged.
        $this->assertSame('2026-12-16 09:00', $at->invoke($service, $meeting('attended', '2026-12-20 10:00:00', '2026-12-16 09:00:00'), $now)->format('Y-m-d H:i'));

        // An attended meeting moved by a reschedule keeps its old outcome: once the new slot passes, it still
        // counts at the log time, not at the new slot.
        $this->assertSame('2026-12-16 09:00', $at->invoke($service, $meeting('attended', '2026-12-17 08:00:00', '2026-12-16 09:00:00'), $now)->format('Y-m-d H:i'));

        // Past slot, later log time: the two rules disagree here, so this pins rescheduled to the log time.
        $this->assertSame('2026-12-16 09:00', $at->invoke($service, $meeting('rescheduled', '2026-12-14 10:00:00', '2026-12-16 09:00:00'), $now)->format('Y-m-d H:i'));

        // A rescheduled meeting with no log time never falls back to its (possibly new) slot.
        $this->assertNull($at->invoke($service, $meeting('rescheduled', '2026-12-15 10:00:00', null), $now));

        // Nothing in the future, nothing without a time.
        $this->assertNull($at->invoke($service, $meeting('rescheduled', '2026-12-20 10:00:00', '2026-12-18 09:00:00'), $now));
        $this->assertNull($at->invoke($service, $meeting('attended', null, null), $now));
    }
}
