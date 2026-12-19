<?php

namespace Tests\Feature\CalendarSync;

use App\Jobs\CleanupCancelledZoomMeetingJob;
use App\Jobs\SyncCalendarEventJob;
use App\Models\DealFollowUp;
use App\Models\User;
use App\Services\CalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    }

    private function zoomFollowUp(array $overrides = []): DealFollowUp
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

        return $followUp;
    }

    public function test_cancelling_an_ol_zoom_meeting_dispatches_the_cleanup(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp();

        $followUp->update(['status' => 'cancelled']);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class, fn ($job) => $job->followUpId === $followUp->id);
        // The uid stays until OL confirms the delete.
        $this->assertSame('zoho-mirror-uid', $followUp->fresh()->zoho_calendar_event_uid);
    }

    public function test_cancelling_while_creation_is_pending_still_dispatches_the_cleanup(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp([
            'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null, 'zoho_calendar_event_uid' => null,
        ]);

        $followUp->update(['status' => 'cancelled']);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class);
    }

    public function test_cancelling_a_pasted_zoom_link_does_not_touch_zoom(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp(['meeting_provider' => null]);

        $followUp->update(['status' => 'cancelled']);

        Queue::assertNotPushed(CleanupCancelledZoomMeetingJob::class);
    }

    public function test_the_cleanup_is_dispatched_even_with_calendar_sync_off(): void
    {
        // Review: the meeting exists in Zoom whatever the flag says now.
        $this->setFeatureFlag('integrations.zoho-calendar-sync', false);
        Queue::fake();
        $followUp = $this->zoomFollowUp();

        $followUp->update(['status' => 'cancelled']);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class);
    }

    public function test_cancelling_a_copy_loaded_before_the_job_id_was_stored_still_dispatches_the_cleanup(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp([
            'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ]);
        $staleCopy = DealFollowUp::query()->find($followUp->id);

        // SyncCalendarEventJob stores its job id after the copy was loaded.
        DealFollowUp::query()->whereKey($followUp->id)->update(['zoho_calendar_job_id' => 'job-late']);

        $staleCopy->update(['status' => 'cancelled']);

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class, fn ($job) => $job->jobId === 'job-late');
        $this->assertSame('job-late', $followUp->fresh()->zoho_calendar_job_id);
    }

    public function test_deleting_an_ol_zoom_meeting_hands_a_snapshot_to_the_cleanup(): void
    {
        Queue::fake();
        $followUp = $this->zoomFollowUp(['zoho_calendar_event_uid' => null]);
        $id = $followUp->id;
        $creator = (int) $followUp->added_by;

        $followUp->delete();

        Queue::assertPushed(CleanupCancelledZoomMeetingJob::class, fn ($job) => $job->followUpId === $id
            && $job->jobId === 'job-abc'
            && $job->creatorUserId === $creator);
    }

    public function test_cleanup_runs_from_its_snapshot_after_the_meeting_was_deleted(): void
    {
        Http::fake([
            'https://ol.test/v1/crm/events/jobs/job-abc/status' => Http::response([
                'data' => ['status' => 'completed', 'zohoEventId' => 'zoom:999999'],
            ], 200),
            'https://ol.test/v1/crm/events/*' => Http::response(null, 204),
        ]);

        (new CleanupCancelledZoomMeetingJob(999999, 'job-abc', null, 42))->handle(app(CalendarSyncService::class));

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/crm/events/zoom:999999'));
    }

    public function test_cleanup_retries_instead_of_giving_up_when_ol_status_is_down(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled', 'zoho_calendar_event_uid' => null]);
        Http::fake(['https://ol.test/v1/crm/events/jobs/job-abc/status' => Http::response(['message' => 'down'], 503)]);

        (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        $this->assertSame('job-abc', $followUp->fresh()->zoho_calendar_job_id);
    }

    public function test_cleanup_does_not_delete_a_meeting_reinstated_during_the_status_call(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled', 'zoho_calendar_event_uid' => null]);
        Http::fake(function ($request) use ($followUp) {
            if (str_contains($request->url(), '/jobs/job-abc/status')) {
                DealFollowUp::query()->whereKey($followUp->id)->update(['status' => 'scheduled']);

                return Http::response(['data' => ['status' => 'completed', 'zohoEventId' => 'zoho-mirror-uid']], 200);
            }

            return Http::response(null, 204);
        });

        (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_cleanup_keeps_a_newer_job_id_installed_while_deleting(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        Http::fake(function ($request) use ($followUp) {
            DealFollowUp::query()->whereKey($followUp->id)->update(['zoho_calendar_job_id' => 'job-new']);

            return Http::response(null, 204);
        });

        (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));

        $this->assertSame('job-new', $followUp->fresh()->zoho_calendar_job_id);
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

    public function test_cleanup_deletes_and_clears_the_uid_only_after_ol_confirms(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        Http::fake(['https://ol.test/v1/crm/events/zoho-mirror-uid' => Http::response(null, 204)]);

        (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertSent(fn ($request) => $request->method() === 'DELETE');
        $this->assertNull($followUp->fresh()->zoho_calendar_event_uid);
        $this->assertNull($followUp->fresh()->zoho_calendar_job_id);
    }

    public function test_cleanup_treats_an_already_deleted_meeting_as_done(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        Http::fake(['https://ol.test/v1/crm/events/zoho-mirror-uid' => Http::response(['error' => 'not found'], 404)]);

        (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));

        $this->assertNull($followUp->fresh()->zoho_calendar_event_uid);
    }

    public function test_cleanup_is_unique_per_meeting(): void
    {
        $job = new CleanupCancelledZoomMeetingJob(42);

        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, $job);
        $this->assertSame('42', $job->uniqueId());
    }

    public function test_cleanup_keeps_the_uid_and_retries_when_the_delete_fails(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'cancelled']);
        Http::fake(['https://ol.test/v1/crm/events/zoho-mirror-uid' => Http::response(['error' => 'down'], 502)]);

        try {
            (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));
            $this->fail('Expected the job to throw so the queue retries it.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame('zoho-mirror-uid', $followUp->fresh()->zoho_calendar_event_uid);
    }

    public function test_cleanup_deletes_the_meeting_once_a_pending_creation_completes(): void
    {
        $followUp = $this->zoomFollowUp([
            'status' => 'cancelled', 'meeting_link' => '', 'meeting_id' => null,
            'meeting_provider' => null, 'zoho_calendar_event_uid' => null,
        ]);
        Http::fake([
            'https://ol.test/v1/crm/events/jobs/job-abc/status' => Http::response([
                'data' => ['status' => 'completed', 'zohoEventId' => 'zoom:'.$followUp->id],
            ], 200),
            'https://ol.test/v1/crm/events/*' => Http::response(null, 204),
        ]);

        (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/crm/events/zoom:'.$followUp->id));
    }

    public function test_cleanup_skips_a_meeting_that_was_reinstated(): void
    {
        $followUp = $this->zoomFollowUp(['status' => 'scheduled']);
        Http::fake();

        (new CleanupCancelledZoomMeetingJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertNothingSent();
    }

    public function test_the_sync_job_sends_ol_zoom_meetings_to_the_zoom_platform(): void
    {
        $followUp = $this->zoomFollowUp([
            'meeting_link' => '', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ]);
        Http::fake(['https://ol.test/v1/crm/events/*' => Http::response(['data' => ['jobId' => 'job-new']], 202)]);

        (new SyncCalendarEventJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/crm/events/zoom'));
    }

    public function test_the_sync_job_keeps_pasted_zoom_links_on_zoho(): void
    {
        $followUp = $this->zoomFollowUp([
            'meeting_link' => 'https://zoom.us/j/999?pwd=x', 'meeting_id' => null, 'meeting_provider' => null,
            'zoho_calendar_job_id' => null, 'zoho_calendar_event_uid' => null,
        ]);
        Http::fake(['https://ol.test/v1/crm/events/*' => Http::response(['data' => ['jobId' => 'job-new']], 202)]);

        (new SyncCalendarEventJob($followUp->id))->handle(app(CalendarSyncService::class));

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/crm/events/zoho'));
    }
}
