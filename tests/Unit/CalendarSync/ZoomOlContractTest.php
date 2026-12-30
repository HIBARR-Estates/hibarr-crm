<?php

namespace Tests\Unit\CalendarSync;

use App\Http\Controllers\CalendarSyncController;
use App\Jobs\CleanupCancelledZoomMeetingJob;
use App\Jobs\SyncCalendarEventJob;
use App\Models\Deal;
use App\Models\DealFollowUp;
use App\Models\Lead;
use App\Models\MeetingType;
use App\Models\User;
use App\Services\CalendarSyncDispatcher;
use App\Services\CalendarSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * OL contract wiring for HIB-2168: zoomUserId in enqueueEvent, eventTitle
 * fallbacks, dispatcher auth capture/gating, and SyncCalendarEventJob
 * backward-compatible deserialization. Runs without a database.
 */
class ZoomOlContractTest extends TestCase
{
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ol.base_url' => 'https://ol.test/v1',
            'services.ol.api_key' => 'test-key',
            'services.ol.timeout' => 5,
            'app.main_app_url' => 'https://crm.test',
        ]);
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
        $this->setFeatureFlag('crm.meeting-host', true);
    }

    private function inMemoryFollowUp(array $attributes = []): DealFollowUp
    {
        $followUp = new class extends DealFollowUp
        {
            public function updateQuietly(array $attributes = [], array $options = [])
            {
                $this->forceFill($attributes);

                return true;
            }
        };

        $followUp->forceFill(array_merge([
            'id' => 42,
            'added_by' => 9,
            'host_id' => 9,
            'location' => 'zoom',
            'meeting_link' => '',
            'duration' => 30,
            'remark' => 'Agenda',
            'timezone' => 'Europe/Bucharest',
            'next_follow_up_date' => Carbon::parse('2026-12-21 10:00:00', 'UTC'),
            'participants' => [],
        ], $attributes));

        $meetingType = new MeetingType();
        $meetingType->name = 'Consultation';

        $lead = new Lead();
        $lead->id = 55;
        $lead->client_name = 'Jane Lead';
        $lead->client_email = 'jane@example.test';

        $followUp->setRelation('meetingType', $meetingType);
        $followUp->setRelation('host', null);
        $followUp->setRelation('lead', $lead);
        $followUp->setRelation('deal', null);

        return $followUp;
    }

    public function test_enqueue_event_includes_zoom_user_id_only_for_zoom_platform(): void
    {
        Http::fake([
            'ol.test/*' => Http::response(['data' => ['jobId' => 'ol-job-1']], 202),
        ]);

        $service = app(CalendarSyncService::class);
        $followUp = $this->inMemoryFollowUp(['host_id' => 9]);

        $this->assertSame('ol-job-1', $service->enqueueEvent($followUp, CalendarSyncService::PLATFORM_ZOOM, 17));
        $this->assertSame('ol-job-1', $service->enqueueEvent($followUp, CalendarSyncService::PLATFORM_ZOHO, 17));
        $this->assertSame('ol-job-1', $service->enqueueEvent($followUp, CalendarSyncService::PLATFORM_ZOOM, null));

        $recorded = Http::recorded();
        $this->assertCount(3, $recorded);

        // Zoom with actor id: sends zoomUserId alongside host's creatorUserId and lead title.
        [$zoomRequest] = $recorded[0];
        $this->assertSame('https://ol.test/v1/crm/events/zoom', $zoomRequest->url());
        $this->assertSame(17, $zoomRequest['zoomUserId']);
        $this->assertSame(9, $zoomRequest['creatorUserId']);
        $this->assertSame('Consultation with Jane Lead', $zoomRequest['title']);

        // Zoho platform: omits zoomUserId even when passed.
        [$zohoRequest] = $recorded[1];
        $this->assertSame('https://ol.test/v1/crm/events/zoho', $zohoRequest->url());
        $this->assertArrayNotHasKey('zoomUserId', $zohoRequest->data());

        // Zoom without actor id: omits zoomUserId.
        [$zoomNoActorRequest] = $recorded[2];
        $this->assertArrayNotHasKey('zoomUserId', $zoomNoActorRequest->data());
    }

    public function test_event_title_prefers_deal_client_name_then_lead_then_meeting_type_or_default(): void
    {
        $meetingType = new MeetingType();
        $meetingType->name = 'Discovery Call';

        $lead = new Lead();
        $lead->client_name = 'Lead Name';

        $deal = new Deal();
        $deal->client_name = 'Deal Client';
        $deal->setRelation('contact', $lead);

        // Deal client_name preferred over lead client_name.
        $withDeal = new DealFollowUp();
        $withDeal->setRelation('meetingType', $meetingType);
        $withDeal->setRelation('lead', $lead);
        $withDeal->setRelation('deal', $deal);
        $this->assertSame('Discovery Call with Deal Client', CalendarSyncService::eventTitle($withDeal));

        // Falls back to lead client_name when deal has none.
        $dealWithoutName = new Deal();
        $dealWithoutName->setRelation('contact', $lead);
        $withDealContact = new DealFollowUp();
        $withDealContact->setRelation('meetingType', $meetingType);
        $withDealContact->setRelation('lead', null);
        $withDealContact->setRelation('deal', $dealWithoutName);
        $this->assertSame('Discovery Call with Lead Name', CalendarSyncService::eventTitle($withDealContact));

        // Meeting type alone when lead is unnamed.
        $unnamedLead = new Lead();
        $unnamedLead->client_name = '   ';
        $noLeadName = new DealFollowUp();
        $noLeadName->setRelation('meetingType', $meetingType);
        $noLeadName->setRelation('lead', $unnamedLead);
        $noLeadName->setRelation('deal', null);
        $this->assertSame('Discovery Call', CalendarSyncService::eventTitle($noLeadName));

        // Falls back to "Meeting" when both meeting type and lead name are absent.
        $bare = new DealFollowUp();
        $bare->setRelation('meetingType', null);
        $bare->setRelation('lead', null);
        $bare->setRelation('deal', null);
        $this->assertSame('Meeting', CalendarSyncService::eventTitle($bare));
    }

    public function test_dispatcher_captures_signed_in_user_for_zoom_only_and_clears_it_for_non_zoom(): void
    {
        Bus::fake();

        $user = new User();
        $user->id = 17;
        Auth::setUser($user);

        try {
            $dispatcher = app(CalendarSyncDispatcher::class);

            $zoomFollowUp = $this->inMemoryFollowUp(['id' => 42, 'location' => 'zoom', 'meeting_link' => '']);
            $dispatcher->scheduleSync($zoomFollowUp);

            $officeFollowUp = $this->inMemoryFollowUp(['id' => 43, 'location' => 'office', 'meeting_link' => '']);
            $dispatcher->scheduleSync($officeFollowUp);

            Bus::assertDispatchedAfterResponse(SyncCalendarEventJob::class, function (SyncCalendarEventJob $job) {
                $followUpId = (fn () => $this->followUpId)->call($job);
                $zoomUserId = (fn () => $this->zoomUserId)->call($job);

                return $followUpId === 42 && $zoomUserId === 17;
            });

            Bus::assertDispatchedAfterResponse(SyncCalendarEventJob::class, function (SyncCalendarEventJob $job) {
                $followUpId = (fn () => $this->followUpId)->call($job);
                $zoomUserId = (fn () => $this->zoomUserId)->call($job);

                return $followUpId === 43 && $zoomUserId === null;
            });
        } finally {
            Auth::logout();
        }
    }

    public function test_sync_calendar_event_job_restores_legacy_serialized_payload_without_zoom_user_id(): void
    {
        // Simulates a job queued before $zoomUserId existed on SyncCalendarEventJob.
        $prop = "\0".SyncCalendarEventJob::class."\0followUpId";
        $legacyPayload = sprintf(
            'O:%d:"%s":1:{s:%d:"%s";i:42;}',
            strlen(SyncCalendarEventJob::class),
            SyncCalendarEventJob::class,
            strlen($prop),
            $prop,
        );

        /** @var SyncCalendarEventJob $legacyJob */
        $legacyJob = unserialize($legacyPayload);
        $this->assertSame(42, (fn () => $this->followUpId)->call($legacyJob));
        $this->assertNull((fn () => $this->zoomUserId)->call($legacyJob));

        // Newly queued jobs preserve their explicit actor id across serialization.
        /** @var SyncCalendarEventJob $newJob */
        $newJob = unserialize(serialize(new SyncCalendarEventJob(42, 17)));
        $this->assertSame(42, (fn () => $this->followUpId)->call($newJob));
        $this->assertSame(17, (fn () => $this->zoomUserId)->call($newJob));
    }

    private function createMinimalCalendarSyncTables(): void
    {
        Schema::dropIfExists('zoom_meeting_obligations');
        Schema::dropIfExists('lead_follow_up');

        Schema::create('lead_follow_up', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('added_by')->nullable();
            $table->unsignedBigInteger('last_updated_by')->nullable();
            $table->unsignedBigInteger('host_id')->nullable();
            $table->string('location')->nullable();
            $table->string('meeting_link')->nullable();
            $table->string('meeting_id')->nullable();
            $table->string('meeting_provider')->nullable();
            $table->string('status')->nullable();
            $table->string('zoho_calendar_job_id')->nullable();
            $table->string('zoho_calendar_sync_status')->nullable();
            $table->string('zoho_calendar_event_uid')->nullable();
            $table->text('zoho_calendar_sync_error')->nullable();
            $table->timestamps();
        });

        Schema::create('zoom_meeting_obligations', function (Blueprint $table) {
            $table->unsignedBigInteger('follow_up_id')->primary();
            $table->unsignedBigInteger('organizer_user_id');
            $table->timestamp('requested_at');
            $table->timestamps();
        });
    }

    public function test_retry_without_job_id_passes_signed_in_user_as_zoom_user_id(): void
    {
        $this->createMinimalCalendarSyncTables();

        try {
            $followUp = new DealFollowUp();
            $followUp->forceFill([
                'added_by' => 17,
                'host_id' => 9,
                'location' => 'zoom',
                'meeting_link' => '',
                'status' => 'scheduled',
                'zoho_calendar_job_id' => null,
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
            ]);
            $followUp->saveQuietly();

            $actor = new User();
            $actor->id = 17;
            Auth::setUser($actor);

            $syncService = Mockery::mock(CalendarSyncService::class);
            $syncService->shouldReceive('enqueueEvent')
                ->once()
                ->with(
                    Mockery::on(fn ($m) => $m instanceof DealFollowUp && $m->id === $followUp->id),
                    CalendarSyncService::PLATFORM_ZOOM,
                    17,
                )
                ->andReturn('ol-retry-job-1');
            // The answer says whether calendar sync is shown for the host (9).
            $syncService->shouldReceive('hasZohoCalendar')->with(9)->andReturn(true);

            $controller = new class extends CalendarSyncController
            {
                public function __construct() {}
            };

            $response = $controller->retry($followUp, $syncService);

            $this->assertSame(200, $response->getStatusCode());
            $followUp->refresh();
            $this->assertSame('ol-retry-job-1', $followUp->zoho_calendar_job_id);
        } finally {
            Auth::logout();
            Schema::dropIfExists('zoom_meeting_obligations');
            Schema::dropIfExists('lead_follow_up');
        }
    }

    public function test_cleanup_reinstatement_dispatches_replacement_with_reinstating_user_not_host(): void
    {
        $this->createMinimalCalendarSyncTables();
        Bus::fake();

        try {
            $followUp = new DealFollowUp();
            $followUp->forceFill([
                'added_by' => 9,
                'host_id' => 9,
                'last_updated_by' => 23,
                'location' => 'zoom',
                'meeting_link' => 'https://zoom.us/j/8123',
                'meeting_id' => '8123',
                'meeting_provider' => 'zoom',
                'status' => 'cancelled',
                'zoho_calendar_job_id' => 'ol-job-old',
            ]);
            $followUp->saveQuietly();

            $syncService = Mockery::mock(CalendarSyncService::class);
            $syncService->shouldReceive('deleteEvent')
                ->once()
                ->with('zoom:'.$followUp->id, 9)
                ->andReturnUsing(function () use ($followUp) {
                    // Meeting reinstated by user 23 while the DELETE was in flight.
                    DealFollowUp::whereKey($followUp->id)->update([
                        'status' => 'scheduled',
                        'last_updated_by' => 23,
                    ]);

                    return true;
                });

            $job = new CleanupCancelledZoomMeetingJob($followUp->id, 9);
            $job->handle($syncService);

            Bus::assertDispatched(SyncCalendarEventJob::class, function (SyncCalendarEventJob $dispatched) use ($followUp) {
                $followUpId = (fn () => $this->followUpId)->call($dispatched);
                $zoomUserId = (fn () => $this->zoomUserId)->call($dispatched);

                return $followUpId === $followUp->id && $zoomUserId === 23;
            });
        } finally {
            Schema::dropIfExists('zoom_meeting_obligations');
            Schema::dropIfExists('lead_follow_up');
        }
    }

    public function test_cleanup_reinstatement_without_last_updated_by_marks_failed_instead_of_dispatching(): void
    {
        $this->createMinimalCalendarSyncTables();
        Bus::fake();

        try {
            $followUp = new DealFollowUp();
            $followUp->forceFill([
                'added_by' => 9,
                'host_id' => 9,
                'last_updated_by' => null,
                'location' => 'zoom',
                'meeting_link' => 'https://zoom.us/j/8123',
                'meeting_id' => '8123',
                'meeting_provider' => 'zoom',
                'status' => 'cancelled',
                'zoho_calendar_job_id' => 'ol-job-old',
            ]);
            $followUp->saveQuietly();

            $syncService = Mockery::mock(CalendarSyncService::class);
            $syncService->shouldReceive('deleteEvent')
                ->once()
                ->with('zoom:'.$followUp->id, 9)
                ->andReturnUsing(function () use ($followUp) {
                    // Reinstated without a signed-in saver recorded.
                    DealFollowUp::whereKey($followUp->id)->update([
                        'status' => 'scheduled',
                        'last_updated_by' => null,
                    ]);

                    return true;
                });

            $job = new CleanupCancelledZoomMeetingJob($followUp->id, 9);
            $job->handle($syncService);

            Bus::assertNotDispatched(SyncCalendarEventJob::class);

            $followUp->refresh();
            $this->assertSame(DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED, $followUp->zoho_calendar_sync_status);
            $this->assertNotEmpty($followUp->zoho_calendar_sync_error);
        } finally {
            Schema::dropIfExists('zoom_meeting_obligations');
            Schema::dropIfExists('lead_follow_up');
        }
    }
}
