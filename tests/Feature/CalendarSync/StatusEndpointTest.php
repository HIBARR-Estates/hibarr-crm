<?php

namespace Tests\Feature\CalendarSync;

use App\Models\DealFollowUp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class StatusEndpointTest extends TestCase
{
    use RefreshDatabase;
    use SetsFeatureFlags;

    private function makeFollowUp(User $creator, array $overrides = []): DealFollowUp
    {
        $followUp = new DealFollowUp();
        $followUp->added_by = $creator->id;
        $followUp->next_follow_up_date = now();
        $followUp->duration = 30;
        $followUp->location = 'office';
        $followUp->meeting_link = '';
        $followUp->status = 'scheduled';
        $followUp->participants = [];
        $followUp->zoho_calendar_job_id = 'job-abc';
        $followUp->zoho_calendar_sync_status = DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING;
        foreach ($overrides as $key => $value) {
            $followUp->{$key} = $value;
        }
        $followUp->save();

        return $followUp;
    }

    public function test_it_persists_synced_and_event_uid_when_ol_completed(): void
    {
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);

        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);

        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator);

        Http::fake(function ($request) {
            if (
                $request->url() ===
                    'https://ol.test/v1/crm/events/jobs/job-abc/status' &&
                $request->method() === 'GET'
            ) {
                return Http::response(
                    [
                        'success' => true,
                        'message' => 'Calendar event job status fetched',
                        'data' => [
                            'jobId' => 'job-abc',
                            'meetingId' => '1',
                            'status' => 'completed',
                            'zohoEventId' => 'zoho-event-uid-1',
                            'error' => null,
                            'createdAt' => now()->toISOString(),
                            'updatedAt' => now()->toISOString(),
                        ],
                    ],
                    200,
                );
            }

            return Http::response([], 404);
        });

        $this->actingAs($creator);

        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.syncStatus', DealFollowUp::ZOHO_CALENDAR_SYNC_SYNCED)
            ->assertJsonPath('data.eventUid', 'zoho-event-uid-1');

        $followUp->refresh();
        $this->assertEquals(DealFollowUp::ZOHO_CALENDAR_SYNC_SYNCED, $followUp->zoho_calendar_sync_status);
        $this->assertEquals('zoho-event-uid-1', $followUp->zoho_calendar_event_uid);
    }

    public function test_it_stores_the_zoom_join_link_and_meeting_id_for_zoom_jobs(): void
    {
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);

        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);

        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, ['location' => 'zoom']);

        Http::fake([
            'https://ol.test/v1/crm/events/jobs/job-abc/status' => Http::response([
                'success' => true,
                'data' => [
                    'jobId' => 'job-abc',
                    'meetingId' => (string) $followUp->id,
                    'status' => 'completed',
                    'platform' => 'zoom',
                    'zohoEventId' => 'zoho-mirror-uid',
                    'externalMeetingId' => '81234567890',
                    'joinUrl' => 'https://us06web.zoom.us/j/81234567890?pwd=abc',
                    'error' => null,
                ],
            ], 200),
        ]);

        $this->actingAs($creator);

        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.syncStatus', DealFollowUp::ZOHO_CALENDAR_SYNC_SYNCED);

        $followUp->refresh();
        $this->assertSame('https://us06web.zoom.us/j/81234567890?pwd=abc', $followUp->meeting_link);
        $this->assertSame('81234567890', (string) $followUp->meeting_id);
        $this->assertSame('zoho-mirror-uid', $followUp->zoho_calendar_event_uid);
        $this->assertSame('zoom', $followUp->meeting_provider);
        $this->assertTrue(\App\Services\CalendarSyncService::isZoomManaged($followUp));
    }

    private function fakeZoomCompleted(int $followUpId, string $joinUrl): void
    {
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);

        Http::fake([
            'https://ol.test/v1/crm/events/jobs/job-abc/status' => Http::response([
                'success' => true,
                'data' => [
                    'jobId' => 'job-abc',
                    'meetingId' => (string) $followUpId,
                    'status' => 'completed',
                    'platform' => 'zoom',
                    'zohoEventId' => 'zoom:'.$followUpId,
                    'externalMeetingId' => '81234567890',
                    'joinUrl' => $joinUrl,
                    'error' => null,
                ],
            ], 200),
        ]);
    }

    public function test_a_link_the_user_pasted_during_creation_is_kept(): void
    {
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, [
            'location' => 'zoom',
            'meeting_link' => 'https://us02web.zoom.us/j/55555555555',
        ]);
        $this->fakeZoomCompleted($followUp->id, 'https://us06web.zoom.us/j/81234567890?pwd=abc');

        $this->actingAs($creator);
        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))->assertStatus(200);

        $followUp->refresh();
        $this->assertSame('https://us02web.zoom.us/j/55555555555', $followUp->meeting_link);
        $this->assertNotSame('zoom', $followUp->meeting_provider);
    }

    public function test_a_link_pasted_while_the_status_call_is_in_flight_is_kept(): void
    {
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, ['location' => 'zoom']);

        Http::fake(function () use ($followUp) {
            DealFollowUp::query()->whereKey($followUp->id)
                ->update(['meeting_link' => 'https://us02web.zoom.us/j/55555555555']);

            return Http::response(['data' => [
                'jobId' => 'job-abc', 'meetingId' => (string) $followUp->id, 'status' => 'completed',
                'platform' => 'zoom', 'zohoEventId' => 'zoom:'.$followUp->id,
                'externalMeetingId' => '81234567890', 'joinUrl' => 'https://us06web.zoom.us/j/81234567890',
            ]], 200);
        });

        $this->actingAs($creator);
        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))->assertStatus(200);

        $this->assertSame('https://us02web.zoom.us/j/55555555555', $followUp->fresh()->meeting_link);
    }

    public function test_retry_is_refused_for_a_cancelled_meeting(): void
    {
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
        Http::fake();

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, ['location' => 'zoom', 'status' => 'cancelled']);

        $this->actingAs($creator);
        $this->post(route('calendar_sync.retry', ['followUp' => $followUp->id]))->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame('job-abc', $followUp->fresh()->zoho_calendar_job_id);
    }

    public function test_it_ignores_a_join_link_that_is_not_an_https_url(): void
    {
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, ['location' => 'zoom']);
        $this->fakeZoomCompleted($followUp->id, 'javascript:alert(1)');

        $this->actingAs($creator);
        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))->assertStatus(200);

        $followUp->refresh();
        $this->assertSame('', (string) $followUp->meeting_link);
        $this->assertNull($followUp->meeting_provider);
    }

    public function test_a_meeting_cancelled_during_creation_is_not_attached_and_gets_cleaned_up(): void
    {
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
        \Illuminate\Support\Facades\Queue::fake();

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, ['location' => 'zoom', 'status' => 'cancelled']);
        \Illuminate\Support\Facades\DB::table('zoom_meeting_obligations')->insert([
            'follow_up_id' => $followUp->id, 'organizer_user_id' => $creator->id,
            'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->fakeZoomCompleted($followUp->id, 'https://us06web.zoom.us/j/81234567890?pwd=abc');

        $this->actingAs($creator);
        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))->assertStatus(200);

        $followUp->refresh();
        $this->assertSame('', (string) $followUp->meeting_link);
        $this->assertSame('zoom:'.$followUp->id, $followUp->zoho_calendar_event_uid);
        \Illuminate\Support\Facades\Queue::assertPushed(
            \App\Jobs\CleanupCancelledZoomMeetingJob::class,
            fn ($job) => $job->followUpId === $followUp->id,
        );
    }

    public function test_a_zoom_result_is_not_attached_after_the_location_changed(): void
    {
        // Review: a pending Zoom create finishing after the user picked another location.
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, ['location' => 'office']);
        $this->fakeZoomCompleted($followUp->id, 'https://us06web.zoom.us/j/81234567890?pwd=abc');

        $this->actingAs($creator);
        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))->assertStatus(200);

        $followUp->refresh();
        $this->assertSame('', (string) $followUp->meeting_link);
        $this->assertNull($followUp->meeting_provider);
    }

    public function test_the_status_returns_the_meeting_link_for_the_open_page(): void
    {
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator, ['location' => 'zoom']);
        $this->fakeZoomCompleted($followUp->id, 'https://us06web.zoom.us/j/81234567890?pwd=abc');

        $this->actingAs($creator);
        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.meetingLink', 'https://us06web.zoom.us/j/81234567890?pwd=abc');
    }

    public function test_it_persists_failed_when_ol_status_is_failed(): void
    {
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);

        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);

        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator);

        Http::fake(function ($request) {
            if (
                $request->url() ===
                    'https://ol.test/v1/crm/events/jobs/job-abc/status' &&
                $request->method() === 'GET'
            ) {
                return Http::response(
                    [
                        'success' => true,
                        'message' => 'Calendar event job status fetched',
                        'data' => [
                            'jobId' => 'job-abc',
                            'meetingId' => '1',
                            'status' => 'failed',
                            'zohoEventId' => null,
                            'error' => ['code' => 'ZOHO_ERROR', 'message' => 'Boom'],
                            'createdAt' => now()->toISOString(),
                            'updatedAt' => now()->toISOString(),
                        ],
                    ],
                    200,
                );
            }

            return Http::response([], 404);
        });

        $this->actingAs($creator);

        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.syncStatus', DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED)
            ->assertJsonPath('data.error.code', 'ZOHO_ERROR');

        $followUp->refresh();
        $this->assertEquals(DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED, $followUp->zoho_calendar_sync_status);
    }

    public function test_it_marks_failed_when_ol_returns_404(): void
    {
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);

        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);

        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator);

        Http::fake(function ($request) {
            if (
                $request->url() ===
                    'https://ol.test/v1/crm/events/jobs/job-abc/status' &&
                $request->method() === 'GET'
            ) {
                return Http::response(
                    ['message' => 'Not found', 'data' => ['error' => 'missing']],
                    404,
                );
            }

            return Http::response([], 500);
        });

        $this->actingAs($creator);

        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.syncStatus', DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED);

        $followUp->refresh();
        $this->assertEquals(DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED, $followUp->zoho_calendar_sync_status);
    }

    public function test_it_keeps_pending_while_ol_processing(): void
    {
        config()->set('services.ol.base_url', 'https://ol.test/v1');
        config()->set('services.ol.api_key', 'ol-test-key');
        config()->set('services.ol.timeout', 5);

        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);

        $this->setFeatureFlag('crm.zoom-meeting-sync', true);

        $creator = User::factory()->create();
        $followUp = $this->makeFollowUp($creator);

        Http::fake(function ($request) {
            if (
                $request->url() ===
                    'https://ol.test/v1/crm/events/jobs/job-abc/status' &&
                $request->method() === 'GET'
            ) {
                return Http::response(
                    [
                        'success' => true,
                        'message' => 'Calendar event job status fetched',
                        'data' => [
                            'jobId' => 'job-abc',
                            'meetingId' => '1',
                            'status' => 'processing',
                            'zohoEventId' => null,
                            'error' => null,
                            'createdAt' => now()->toISOString(),
                            'updatedAt' => now()->toISOString(),
                        ],
                    ],
                    200,
                );
            }

            return Http::response([], 404);
        });

        $this->actingAs($creator);

        $this->get(route('calendar_sync.status', ['followUp' => $followUp->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.syncStatus', DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING);

        $followUp->refresh();
        $this->assertEquals(DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING, $followUp->zoho_calendar_sync_status);
    }
}
