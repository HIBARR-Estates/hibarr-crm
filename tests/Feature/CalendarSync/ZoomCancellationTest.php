<?php

namespace Tests\Feature\CalendarSync;

use App\Jobs\CleanupCancelledZoomMeetingJob;
use App\Jobs\SyncCalendarEventJob;
use App\Models\DealFollowUp;
use App\Models\User;
use App\Services\CalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/** HIB-2168: cancelling CRM-created Zoom meetings, and routing saves to Zoom. */
class ZoomCancellationTest extends TestCase
{
    use RefreshDatabase;
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
    }

    private function zoomFollowUp(array $overrides = [], bool $withObligation = true): DealFollowUp
    {
        $creator = User::factory()->create();

        $followUp = new DealFollowUp();
        $followUp->added_by = $creator->id;
        $followUp->next_follow_up_date = now();
        $followUp->duration = 30;
        $followUp->location = 'zoom';
        $followUp->meeting_link = 'https://us06web.zoom.us/j/81234567890?pwd=abc';
        $followUp->meeting_id = '81234567890';
        $followUp->meeting_provider = 'zoom';
        $followUp->status = 'scheduled';
        $followUp->participants = [];
        $followUp->zoho_calendar_job_id = 'job-abc';
        $followUp->zoho_calendar_event_uid = 'zoho-mirror-uid';
        foreach ($overrides as $key => $value) {
            $followUp->{$key} = $value;
        }
        $followUp->saveQuietly();

        if ($withObligation) {
            $this->recordObligation($followUp->id, (int) $followUp->added_by);
        }

        return $followUp;
    }

    private function recordObligation(int $followUpId, int $organizerId, ?string $at = null): void
    {
        DB::table('zoom_meeting_obligations')->insert([
            'follow_up_id' => $followUpId,
            'organizer_user_id' => $organizerId,
            'requested_at' => $at ?? now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function runCleanup(int $followUpId, int $organizerId): void
    {
        (new CleanupCancelledZoomMeetingJob($followUpId, $organizerId))->handle(app(CalendarSyncService::class));
    }

    private function fakeZoomDelete(int $followUpId, int $status = 204): void
    {
        Http::fake(['https://ol.test/v1/crm/events/zoom:'.$followUpId => Http::response($status === 204 ? null : ['error' => 'x'], $status)]);
    }

    public function test_cancelling_dispatches_the_cleanup_with_the_recorded_organizer(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp();

        $followUp->update(['status' => 'cancelled']);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class, fn ($job) => $job->followUpId === $followUp->id
            && $job->organizerUserId === (int) $followUp->added_by);
        // Nothing is cleared until OL confirms the delete.
        $this->assertSame('zoho-mirror-uid', $followUp->fresh()->zoho_calendar_event_uid);
    }

    public function test_cancelling_a_meeting_never_sent_to_zoom_does_not_touch_zoom(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp(['meeting_provider' => null], withObligation: false);

        $followUp->update(['status' => 'cancelled']);

        Queue::assertNotPushed(CleanupCancelledZoomMeetingJob::class);
    }

    public function test_cancelling_after_the_user_pasted_their_own_link_still_cleans_up(): void
    {
        // Review: replacing the link must not drop the duty for OL's meeting.
        Queue::fake();
        $followUp = $this->zoomFollowUp();
        $followUp->update(['meeting_link' => 'https://us02web.zoom.us/j/55555555555']);

        $followUp->update(['status' => 'cancelled']);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class);
    }

    public function test_replacing_ols_link_hands_the_meeting_to_the_pasted_link_flow(): void
    {
        $followUp = $this->zoomFollowUp();

        $followUp->update(['meeting_link' => 'https://us06web.zoom.us/j/81234567890?pwd=changed']);

        $followUp->refresh();
        $this->assertNull($followUp->meeting_provider);
        $this->assertSame('zoho', CalendarSyncService::platformFor($followUp));
    }

    public function test_the_cleanup_is_dispatched_even_with_calendar_sync_off(): void
    {
        $this->setFeatureFlag('integrations.zoho-calendar-sync', false);
        Queue::fake();
        $followUp = $this->zoomFollowUp();

        $followUp->update(['status' => 'cancelled']);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class);
    }

    public function test_deleting_a_stale_copy_still_dispatches_the_cleanup(): void
    {
        // Review: a bulk delete of a model loaded before the job id was stored.
        Queue::fake();
        $followUp = $this->zoomFollowUp([
            'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ], withObligation: false);
        $staleCopy = DealFollowUp::query()->find($followUp->id);
        $this->recordObligation($followUp->id, (int) $followUp->added_by);

        // The row goes in one statement; the observer sees only the stale copy.
        DealFollowUp::query()->whereKey($followUp->id)->delete();
        app(\App\Observers\DealFollowUpObserver::class)->deleted($staleCopy);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class, fn ($job) => $job->followUpId === $followUp->id);
    }

    public function test_deleting_a_stale_zoom_copy_also_deletes_the_newer_calendar_event(): void
    {
        // Review: the user pasted their own link and Zoho synced a new event
        // after the deleting code loaded its copy.
        Queue::fake();
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
        $followUp = $this->zoomFollowUp();
        $staleCopy = DealFollowUp::query()->find($followUp->id);
        DealFollowUp::query()->whereKey($followUp->id)->update([
            'meeting_link' => 'https://us02web.zoom.us/j/55555555555',
            'meeting_provider' => null,
            'meeting_id' => null,
            'zoho_calendar_event_uid' => 'zoho-pasted-uid',
        ]);

        $observer = app(\App\Observers\DealFollowUpObserver::class);
        $observer->deleting($staleCopy);
        DealFollowUp::query()->whereKey($followUp->id)->delete();
        $observer->deleted($staleCopy);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class);
        Queue::assertPushed(\App\Jobs\DeleteCalendarSyncEventJob::class);
    }

    public function test_the_sync_job_hands_off_a_meeting_deleted_while_ol_enqueued(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp([
            'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ], withObligation: false);
        Http::fake(function () use ($followUp) {
            DealFollowUp::query()->whereKey($followUp->id)->delete();

            return Http::response(['data' => ['jobId' => 'job-new']], 202);
        });

        (new SyncCalendarEventJob($followUp->id))->handle(app(CalendarSyncService::class));

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class, fn ($job) => $job->followUpId === $followUp->id);
    }

    public function test_retry_hands_off_a_meeting_cancelled_while_ol_enqueued(): void
    {
        // Review: Retry sync gets the same post-enqueue handoff as the sync job.
        Queue::fake();
        $followUp = $this->zoomFollowUp([
            'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ], withObligation: false);
        Http::fake(function () use ($followUp) {
            DealFollowUp::query()->whereKey($followUp->id)->update(['status' => 'cancelled']);

            return Http::response(['data' => ['jobId' => 'job-new']], 202);
        });

        $this->actingAs(User::query()->find($followUp->added_by));
        $this->post(route('calendar_sync.retry', ['followUp' => $followUp->id]));

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class, fn ($job) => $job->followUpId === $followUp->id);
    }

    public function test_the_sync_job_does_not_create_a_meeting_that_is_already_cancelled(): void
    {
        $followUp = $this->zoomFollowUp([
            'status' => 'cancelled', 'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ]);
        Http::fake();

        (new SyncCalendarEventJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertNothingSent();
    }

    public function test_cleanup_deletes_through_the_zoom_uid_and_forgets_the_dead_link(): void
    {
        // Review: a meeting restored later must not keep a dead Join link.
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        $this->fakeZoomDelete($followUp->id);

        $this->runCleanup($followUp->id, (int) $followUp->added_by);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/crm/events/zoom:'.$followUp->id)
            && ($request['creatorUserId'] ?? null) == $followUp->added_by);
        $fresh = $followUp->fresh();
        $this->assertSame('', (string) $fresh->meeting_link);
        $this->assertNull($fresh->meeting_id);
        $this->assertNull($fresh->meeting_provider);
        $this->assertNull($fresh->zoho_calendar_event_uid);
        $this->assertNull($fresh->zoho_calendar_job_id);
        $this->assertDatabaseMissing('zoom_meeting_obligations', ['follow_up_id' => $followUp->id]);
    }

    public function test_cleanup_keeps_a_link_the_user_pasted(): void
    {
        $followUp = $this->zoomFollowUp([
            'status' => 'cancelled', 'meeting_link' => 'https://us02web.zoom.us/j/55555555555',
            'meeting_id' => null, 'meeting_provider' => null,
        ]);
        $this->fakeZoomDelete($followUp->id);

        $this->runCleanup($followUp->id, (int) $followUp->added_by);

        $this->assertSame('https://us02web.zoom.us/j/55555555555', $followUp->fresh()->meeting_link);
    }

    public function test_cleanup_runs_after_the_meeting_was_deleted(): void
    {
        // Review: a missing row is a delete, never a reinstatement.
        $this->fakeZoomDelete(999999);

        $this->runCleanup(999999, 42);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/crm/events/zoom:999999'));
    }

    public function test_cleanup_skips_a_meeting_that_was_reinstated(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'scheduled']);
        Http::fake();

        $this->runCleanup($followUp->id, (int) $followUp->added_by);

        Http::assertNothingSent();
    }

    public function test_cleanup_keeps_the_duty_and_retries_when_the_delete_fails(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        $this->fakeZoomDelete($followUp->id, 502);

        try {
            $this->runCleanup($followUp->id, (int) $followUp->added_by);
            $this->fail('Expected the job to throw so the queue retries it.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame('zoho-mirror-uid', $followUp->fresh()->zoho_calendar_event_uid);
        $this->assertDatabaseHas('zoom_meeting_obligations', ['follow_up_id' => $followUp->id]);
    }

    public function test_cleanup_treats_an_already_deleted_meeting_as_done(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        $this->fakeZoomDelete($followUp->id, 404);

        $this->runCleanup($followUp->id, (int) $followUp->added_by);

        $this->assertDatabaseMissing('zoom_meeting_obligations', ['follow_up_id' => $followUp->id]);
    }

    public function test_cleanup_keeps_a_newer_request_recorded_while_deleting(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        Http::fake(function () use ($followUp) {
            DB::table('zoom_meeting_obligations')->where('follow_up_id', $followUp->id)
                ->update(['requested_at' => now()->addMinute()]);

            return Http::response(null, 204);
        });

        $this->runCleanup($followUp->id, (int) $followUp->added_by);

        $this->assertDatabaseHas('zoom_meeting_obligations', ['follow_up_id' => $followUp->id]);
    }

    public function test_cleanup_leaves_a_successor_job_alone(): void
    {
        // Review: recovery must not erase a newer job stored during the DELETE.
        Queue::fake();
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        Http::fake(function () use ($followUp) {
            DealFollowUp::query()->whereKey($followUp->id)
                ->update(['status' => 'scheduled', 'zoho_calendar_job_id' => 'job-new']);

            return Http::response(null, 204);
        });

        $this->runCleanup($followUp->id, (int) $followUp->added_by);

        $this->assertSame('job-new', $followUp->fresh()->zoho_calendar_job_id);
        Queue::assertNotPushed(SyncCalendarEventJob::class);
    }

    public function test_a_meeting_reinstated_during_the_delete_gets_a_replacement(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        Http::fake(function () use ($followUp) {
            DealFollowUp::query()->whereKey($followUp->id)->update(['status' => 'scheduled']);

            return Http::response(null, 204);
        });

        $this->runCleanup($followUp->id, (int) $followUp->added_by);

        $this->assertSame('', (string) $followUp->fresh()->meeting_link);
        Queue::assertPushed(SyncCalendarEventJob::class);
    }

    public function test_the_sync_job_records_the_duty_and_sends_ol_zoom_meetings_to_zoom(): void
    {
        $followUp = $this->zoomFollowUp([
            'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ], withObligation: false);
        Http::fake(['https://ol.test/v1/crm/events/*' => Http::response(['data' => ['jobId' => 'job-new']], 202)]);

        (new SyncCalendarEventJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/crm/events/zoom'));
        $this->assertDatabaseHas('zoom_meeting_obligations', [
            'follow_up_id' => $followUp->id,
            'organizer_user_id' => $followUp->added_by,
        ]);
    }

    public function test_the_sync_job_keeps_pasted_zoom_links_on_zoho(): void
    {
        $followUp = $this->zoomFollowUp([
            'meeting_link' => 'https://zoom.us/j/999?pwd=x', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ], withObligation: false);
        Http::fake(['https://ol.test/v1/crm/events/*' => Http::response(['data' => ['jobId' => 'job-new']], 202)]);

        (new SyncCalendarEventJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/crm/events/zoho'));
        $this->assertDatabaseMissing('zoom_meeting_obligations', ['follow_up_id' => $followUp->id]);
    }
}
