<?php

namespace Tests\Unit\CalendarSync;

use App\Http\Controllers\CalendarSyncController;
use App\Jobs\SyncCalendarEventJob;
use App\Models\DealFollowUp;
use App\Models\User;
use App\Services\CalendarSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * A plain calendar meeting is synced to the host's Zoho Calendar only when
 * they have Zoho Calendar connected; Zoom meetings always go to OL.
 */
class ZohoCalendarSkipTest extends TestCase
{
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ol.base_url' => 'https://ol.test/v1',
            'services.ol.api_key' => 'test-key',
            'services.ol.timeout' => 5,
        ]);
        $this->setFeatureFlag('integrations.zoho-calendar-sync', true);
        $this->setFeatureFlag('crm.zoom-meeting-sync', true);
        $this->setFeatureFlag('crm.meeting-host', true);

        foreach (['zoom_meeting_obligations', 'lead_follow_up', 'leads', 'deals', 'meeting_types'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('lead_follow_up', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('added_by')->nullable();
            $table->unsignedBigInteger('host_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('deal_id')->nullable();
            $table->unsignedBigInteger('meeting_type_id')->nullable();
            $table->string('location')->nullable();
            $table->string('meeting_link')->nullable();
            $table->string('meeting_id')->nullable();
            $table->string('meeting_provider')->nullable();
            $table->string('status')->nullable();
            $table->string('zoho_calendar_job_id')->nullable();
            $table->string('zoho_calendar_sync_status')->nullable();
            $table->text('zoho_calendar_sync_error')->nullable();
            $table->timestamps();
        });
        foreach (['leads', 'deals', 'meeting_types'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
            });
        }
        Schema::create('zoom_meeting_obligations', function (Blueprint $table) {
            $table->unsignedBigInteger('follow_up_id')->primary();
            $table->unsignedBigInteger('organizer_user_id');
            $table->timestamp('requested_at');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach (['zoom_meeting_obligations', 'lead_follow_up', 'leads', 'deals', 'meeting_types'] as $table) {
            Schema::dropIfExists($table);
        }
        Auth::logout();
        Mockery::close();
        parent::tearDown();
    }

    private function meeting(array $attributes): DealFollowUp
    {
        $followUp = new DealFollowUp;
        $followUp->forceFill(array_merge([
            'added_by' => 9,
            'host_id' => 9,
            'status' => 'scheduled',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
        ], $attributes));
        $followUp->saveQuietly();

        return $followUp;
    }

    public function test_has_zoho_calendar_reads_the_hosts_connection_from_ol(): void
    {
        Http::fake([
            'ol.test/v1/crm/events/integrations/9' => Http::response(['data' => [
                'integrations' => [
                    ['slug' => 'zoom-oauth', 'connected' => true],
                    ['slug' => 'zoho-calendar', 'connected' => false],
                ],
            ]]),
            'ol.test/v1/crm/events/integrations/10' => Http::response(['data' => [
                'integrations' => [['slug' => 'zoho-calendar', 'connected' => true]],
            ]]),
            'ol.test/v1/crm/events/integrations/11' => Http::response([], 500),
        ]);

        $service = app(CalendarSyncService::class);

        $this->assertFalse($service->hasZohoCalendar(9));
        $this->assertTrue($service->hasZohoCalendar(10));
        $this->assertNull($service->hasZohoCalendar(11));
    }

    public function test_plain_meeting_is_not_synced_when_the_host_has_no_zoho_calendar(): void
    {
        $followUp = $this->meeting(['location' => 'office']);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->with(9)->andReturn(false);
        $syncService->shouldNotReceive('enqueueEvent');

        (new SyncCalendarEventJob($followUp->id))->handle($syncService);

        $followUp->refresh();
        $this->assertNull($followUp->zoho_calendar_sync_status);
        $this->assertNull($followUp->zoho_calendar_sync_error);
        $this->assertNull($followUp->zoho_calendar_job_id);
    }

    public function test_plain_meeting_is_synced_when_the_host_has_zoho_calendar(): void
    {
        $followUp = $this->meeting(['location' => 'office']);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->with(9)->andReturn(true);
        $syncService->shouldReceive('enqueueEvent')->once()->andReturn('ol-job-1');

        (new SyncCalendarEventJob($followUp->id))->handle($syncService);

        $this->assertSame('ol-job-1', $followUp->refresh()->zoho_calendar_job_id);
    }

    public function test_plain_meeting_still_syncs_when_ol_cannot_say(): void
    {
        $followUp = $this->meeting(['location' => 'office']);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->andReturn(null);
        $syncService->shouldReceive('enqueueEvent')->once()->andReturn('ol-job-2');

        (new SyncCalendarEventJob($followUp->id))->handle($syncService);

        $this->assertSame('ol-job-2', $followUp->refresh()->zoho_calendar_job_id);
    }

    public function test_zoom_meeting_goes_to_ol_without_a_zoho_calendar_check(): void
    {
        $followUp = $this->meeting(['location' => 'zoom', 'meeting_link' => '']);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldNotReceive('hasZohoCalendar');
        $syncService->shouldReceive('enqueueEvent')
            ->once()
            ->with(Mockery::type(DealFollowUp::class), CalendarSyncService::PLATFORM_ZOOM, 9)
            ->andReturn('ol-zoom-job');

        (new SyncCalendarEventJob($followUp->id, 9))->handle($syncService);

        $this->assertSame('ol-zoom-job', $followUp->refresh()->zoho_calendar_job_id);
    }

    private function controllerAs(int $userId): CalendarSyncController
    {
        $user = new User;
        $user->id = $userId;
        Auth::setUser($user);

        return new class extends CalendarSyncController
        {
            public function __construct() {}
        };
    }

    public function test_status_hides_a_stored_failure_when_the_host_has_no_zoho_calendar(): void
    {
        $followUp = $this->meeting([
            'location' => 'office',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
            'zoho_calendar_sync_error' => 'Zoho Calendar is not connected',
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->with(9)->andReturn(false);
        $syncService->shouldNotReceive('getJobStatus');

        $response = $this->controllerAs(9)->status($followUp, $syncService);

        $data = $response->getData(true)['data'];
        $this->assertFalse($data['zohoCalendarConnected']);
        $this->assertNull($data['syncStatus']);
        $followUp->refresh();
        $this->assertNull($followUp->zoho_calendar_sync_status);
        $this->assertNull($followUp->zoho_calendar_sync_error);
    }

    public function test_status_keeps_a_failure_when_the_host_has_zoho_calendar(): void
    {
        $followUp = $this->meeting([
            'location' => 'office',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
            'zoho_calendar_sync_error' => 'Zoho rejected the event',
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->andReturn(true);

        $data = $this->controllerAs(9)->status($followUp, $syncService)->getData(true)['data'];

        $this->assertArrayNotHasKey('zohoCalendarConnected', $data);
        $this->assertSame('failed', $data['syncStatus']);
        $this->assertSame('Zoho rejected the event', $data['error']['message']);
    }

    public function test_a_zoom_meeting_without_zoho_calendar_says_so_but_keeps_its_state(): void
    {
        $followUp = $this->meeting([
            'location' => 'zoom',
            'meeting_link' => '',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
            'zoho_calendar_sync_error' => 'Zoom is not connected',
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->with(9)->andReturn(false);

        $data = $this->controllerAs(9)->status($followUp, $syncService)->getData(true)['data'];

        // The page hides calendar sync, as for any meeting without Zoho
        // Calendar, yet still sees that the Zoom meeting failed.
        $this->assertFalse($data['zohoCalendarConnected']);
        $this->assertSame('failed', $data['syncStatus']);
        $this->assertSame('Zoom is not connected', $data['error']['message']);
        $this->assertSame(DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED, $followUp->refresh()->zoho_calendar_sync_status);
    }

    public function test_a_zoom_meetings_job_is_still_asked_without_zoho_calendar(): void
    {
        $followUp = $this->meeting([
            'location' => 'zoom',
            'meeting_link' => '',
            'zoho_calendar_job_id' => 'ol-zoom-job',
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->andReturn(false);
        $syncService->shouldReceive('getJobStatus')->once()->with('ol-zoom-job')->andReturn(null);

        $data = $this->controllerAs(9)->status($followUp, $syncService)->getData(true)['data'];

        $this->assertFalse($data['zohoCalendarConnected']);
        $this->assertSame('ol-zoom-job', $followUp->refresh()->zoho_calendar_job_id);
    }

    public function test_a_cancelled_zoom_meeting_does_not_ask_ol_about_the_calendar(): void
    {
        $followUp = $this->meeting([
            'location' => 'zoom',
            'meeting_link' => '',
            'status' => 'cancelled',
            'zoho_calendar_job_id' => 'ol-zoom-job',
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldNotReceive('hasZohoCalendar');

        $response = $this->controllerAs(9)->retry($followUp, $syncService);

        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_a_zoom_meeting_with_zoho_calendar_shows_calendar_sync(): void
    {
        $followUp = $this->meeting([
            'location' => 'zoom',
            'meeting_link' => '',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->andReturn(true);

        $data = $this->controllerAs(9)->status($followUp, $syncService)->getData(true)['data'];

        $this->assertArrayNotHasKey('zohoCalendarConnected', $data);
    }

    public function test_retry_does_not_enqueue_when_the_host_has_no_zoho_calendar(): void
    {
        $followUp = $this->meeting([
            'location' => 'office',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->andReturn(false);
        $syncService->shouldNotReceive('enqueueEvent');
        $syncService->shouldNotReceive('retryEvent');

        $response = $this->controllerAs(9)->retry($followUp, $syncService);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['data']['zohoCalendarConnected']);
        $this->assertNull($followUp->refresh()->zoho_calendar_sync_status);
    }

    public function test_status_asks_the_ol_job_while_one_is_tracked(): void
    {
        $followUp = $this->meeting([
            'location' => 'office',
            'zoho_calendar_job_id' => 'ol-job-7',
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldNotReceive('hasZohoCalendar');
        $syncService->shouldReceive('getJobStatus')->once()->with('ol-job-7')->andReturn(null);

        $data = $this->controllerAs(9)->status($followUp, $syncService)->getData(true)['data'];

        $this->assertArrayNotHasKey('zohoCalendarConnected', $data);
        $this->assertSame('ol-job-7', $followUp->refresh()->zoho_calendar_job_id);
    }

    public function test_retry_keeps_outstanding_zoom_work_after_the_zoom_flag_is_turned_off(): void
    {
        $this->setFeatureFlag('crm.zoom-meeting-sync', false);
        $followUp = $this->meeting([
            'location' => 'zoom',
            'meeting_link' => '',
            'zoho_calendar_job_id' => 'ol-zoom-job',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->andReturn(false);

        $this->controllerAs(9)->retry($followUp, $syncService);

        $this->assertSame('ol-zoom-job', $followUp->refresh()->zoho_calendar_job_id);
    }

    public function test_a_sync_saved_meanwhile_is_not_cleared(): void
    {
        $followUp = $this->meeting([
            'location' => 'office',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->andReturnUsing(function () use ($followUp) {
            // A new sync job is saved while OL is being asked.
            DealFollowUp::query()->withoutGlobalScopes()->whereKey($followUp->id)->toBase()->update([
                'zoho_calendar_job_id' => 'ol-new-job',
                'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING,
            ]);

            return false;
        });

        $data = $this->controllerAs(9)->status($followUp, $syncService)->getData(true)['data'];

        $this->assertArrayNotHasKey('zohoCalendarConnected', $data);
        $followUp->refresh();
        $this->assertSame('ol-new-job', $followUp->zoho_calendar_job_id);
        $this->assertSame(DealFollowUp::ZOHO_CALENDAR_SYNC_PENDING, $followUp->zoho_calendar_sync_status);
    }

    public function test_an_already_cleared_meeting_still_reads_as_no_zoho_calendar(): void
    {
        $followUp = $this->meeting([
            'location' => 'office',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
        ]);

        $syncService = Mockery::mock(CalendarSyncService::class)->makePartial();
        $syncService->shouldReceive('hasZohoCalendar')->once()->andReturnUsing(function () use ($followUp) {
            // Another request (or the sync job) cleared it meanwhile.
            DealFollowUp::query()->withoutGlobalScopes()->whereKey($followUp->id)->toBase()->update([
                'zoho_calendar_sync_status' => null,
            ]);

            return false;
        });

        $data = $this->controllerAs(9)->status($followUp, $syncService)->getData(true)['data'];

        $this->assertFalse($data['zohoCalendarConnected']);
    }

    public function test_a_meeting_deleted_meanwhile_does_not_fail_the_clear(): void
    {
        $followUp = $this->meeting([
            'location' => 'office',
            'zoho_calendar_sync_status' => DealFollowUp::ZOHO_CALENDAR_SYNC_FAILED,
        ]);
        DealFollowUp::query()->withoutGlobalScopes()->whereKey($followUp->id)->toBase()->delete();

        $this->assertTrue($followUp->clearZohoCalendarSyncIfUnchanged());
    }

    public function test_a_connected_zoho_calendar_is_cached_briefly_but_not_connected_is_not(): void
    {
        Http::fake([
            'ol.test/v1/crm/events/integrations/9' => Http::response(['data' => [
                'integrations' => [['slug' => 'zoho-calendar', 'connected' => false]],
            ]]),
            'ol.test/v1/crm/events/integrations/10' => Http::response(['data' => [
                'integrations' => [['slug' => 'zoho-calendar', 'connected' => true]],
            ]]),
        ]);
        $service = app(CalendarSyncService::class);

        $service->hasZohoCalendar(9);
        $service->hasZohoCalendar(9);
        $service->hasZohoCalendar(10);
        $service->hasZohoCalendar(10);

        Http::assertSentCount(3);
    }
}
