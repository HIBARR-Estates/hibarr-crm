<?php

namespace Tests\Feature;

use App\Models\SoftphoneDevice;
use App\Models\User;
use App\Services\CallBridge\LineConcurrencyManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * A line's platform decides the WebSocket endpoint and SIP URI it registers
 * with, so a create without one would store a line the softphone cannot use.
 *
 * Covers the validation rules behind the settings form:
 *  - the provider is required on create;
 *  - only platforms the CRM can resolve defaults for are accepted;
 *  - a platform that builds the SIP URI from the username needs one.
 */
class TelephonySoftphoneDeviceValidationTest extends TestCase
{
    use SetsFeatureFlags;

    private const COMPANY_ID = 1;

    private const USER_ID = 99;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createMinimalSchema();

        $this->setFeatureFlag('crm.softphone', true);

        // Resolve connection defaults from the local registry, never a real OL.
        Config::set('services.call_bridge.api_key', '');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Schema::dropIfExists('softphone_devices');

        parent::tearDown();
    }

    public function test_creating_a_line_without_a_provider_is_refused(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'authorization_username' => '4711',
            'authorization_password' => 'secret',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider');
    }

    public function test_creating_a_line_with_an_unknown_provider_is_refused(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'provider' => 'twilio',
            'authorization_username' => '4711',
            'authorization_password' => 'secret',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider')
            ->assertJsonPath(
                'errors.provider.0',
                'This CRM does not support the "twilio" provider yet.'
            );
    }

    public function test_a_line_created_with_a_provider_takes_the_platform_connection(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'provider' => 'sipgate',
            'authorization_username' => '4711',
            'authorization_password' => 'secret',
        ])->assertOk();

        $device = DB::table('softphone_devices')->first();

        $this->assertSame('sipgate', $device->provider);
        $this->assertSame('wss://sip.sipgate.de', $device->wss_url);
        $this->assertSame('sip:4711@sipgate.de', $device->uri);
    }

    public function test_a_line_whose_platform_builds_the_uri_from_a_username_requires_one(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'provider' => 'sipgate',
            'authorization_password' => 'secret',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('authorization_username');

        $this->assertSame(0, DB::table('softphone_devices')->count());
    }

    public function test_a_line_takes_ols_platform_defaults_when_the_bridge_answers(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();
        Config::set('services.call_bridge.base_url', 'https://ol.test/v1');
        Config::set('services.call_bridge.api_key', 'test-key');
        Http::fake([
            'https://ol.test/v1/call-bridge/integrations/providers/sipgate' => Http::response([
                'success' => true,
                'data' => ['wss' => 'wss://ol.example/de', 'sipUriFormat' => 'sip:{username}@ol.example'],
            ]),
        ]);

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'provider' => 'sipgate',
            'authorization_username' => '4711',
            'authorization_password' => 'secret',
        ])->assertOk();

        $device = DB::table('softphone_devices')->first();

        $this->assertSame('wss://ol.example/de', $device->wss_url);
        $this->assertSame('sip:4711@ol.example', $device->uri);
    }

    public function test_a_3cx_line_needs_its_own_endpoint_and_uri(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'PBX',
            'provider' => '3cx',
            'authorization_username' => '100',
            'authorization_password' => 'secret',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('wss_url');

        $this->assertSame(0, DB::table('softphone_devices')->count());
    }

    public function test_a_3cx_line_is_stored_with_the_entered_endpoint_and_uri(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'PBX',
            'provider' => '3cx',
            'wss_url' => 'wss://acme.3cx.eu',
            'uri' => 'sip:100@acme.3cx.eu',
            'authorization_username' => '100',
            'authorization_password' => 'secret',
        ])->assertOk();

        $device = DB::table('softphone_devices')->first();

        $this->assertSame('3cx', $device->provider);
        $this->assertSame('wss://acme.3cx.eu', $device->wss_url);
        $this->assertSame('sip:100@acme.3cx.eu', $device->uri);
    }

    public function test_the_device_list_carries_the_locally_supported_providers(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $response = $this->getJson(route('telephony.softphone.devices.index'))
            ->assertOk()
            ->assertJsonPath('data.providers', ['sipgate', 'telnyx', '3cx', 'voximplant'])
            ->assertJsonPath('data.platforms.telnyx.profile.username_header', 'X-Telnyx-Username')
            ->assertJsonPath('data.platforms.telnyx.wss', 'wss://sip.telnyx.com:7443');

        // Every registry platform must ship complete form defaults.
        foreach (\App\Support\SipProviderRegistry::names() as $name) {
            $response->assertJsonStructure(['data' => ['platforms' => [$name => ['wss', 'sipUriFormat', 'profile']]]]);
            $response->assertJsonPath("data.platforms.{$name}.profile.key", $name);
        }
    }

    public function test_updating_only_the_label_keeps_the_stored_connection(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'provider' => 'sipgate',
            'wss_url' => 'wss://custom.example/de',
            'uri' => 'sip:4711@custom.example',
            'authorization_username' => '4711',
            'authorization_password' => 'secret',
        ])->assertOk();

        $id = (int) DB::table('softphone_devices')->value('id');

        // A label-only edit sends neither wss_url nor uri; the stored values
        // must survive untouched.
        $this->putJson(route('telephony.softphone.devices.update', $id), [
            'label' => 'German 2',
        ])->assertOk();

        $device = DB::table('softphone_devices')->find($id);

        $this->assertSame('German 2', $device->label);
        $this->assertSame('sipgate', $device->provider);
        $this->assertSame('wss://custom.example/de', $device->wss_url);
        $this->assertSame('sip:4711@custom.example', $device->uri);
    }

    public function test_changing_the_username_rebuilds_the_sip_uri_and_keeps_the_endpoint(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'provider' => 'sipgate',
            'wss_url' => 'wss://custom.example/de',
            'authorization_username' => '4711',
            'authorization_password' => 'secret',
        ])->assertOk();

        $id = (int) DB::table('softphone_devices')->value('id');

        // The form no longer builds the URI; the server must notice the new
        // username on its own.
        $this->putJson(route('telephony.softphone.devices.update', $id), [
            'label' => 'German',
            'provider' => 'sipgate',
            'authorization_username' => '4712',
        ])->assertOk();

        $device = DB::table('softphone_devices')->find($id);

        $this->assertSame('sip:4712@sipgate.de', $device->uri);
        // Only the platform decides the endpoint; a username change is not a
        // reason to replace a custom one.
        $this->assertSame('wss://custom.example/de', $device->wss_url);
    }

    public function test_switching_the_provider_re_resolves_the_connection(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        // A line stored before providers existed (provider = null).
        $legacy = new SoftphoneDevice;
        $legacy->company_id = self::COMPANY_ID;
        $legacy->label = 'Legacy';
        $legacy->wss_url = 'wss://legacy.example';
        $legacy->uri = 'sip:old@legacy.example';
        $legacy->authorization_username = 'old';
        $legacy->authorization_password = 'secret';
        $legacy->save();

        $this->putJson(route('telephony.softphone.devices.update', $legacy->id), [
            'label' => 'Legacy',
            'provider' => 'sipgate',
            'authorization_username' => '4711',
        ])->assertOk();

        $device = DB::table('softphone_devices')->find($legacy->id);

        $this->assertSame('sipgate', $device->provider);
        $this->assertSame('wss://sip.sipgate.de', $device->wss_url);
        $this->assertSame('sip:4711@sipgate.de', $device->uri);
    }

    public function test_a_line_created_defaults_to_provider_max_concurrent_calls(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $response = $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'German',
            'provider' => 'sipgate',
            'authorization_username' => '4711',
            'authorization_password' => 'secret',
        ])->assertOk();

        $id = $response->json('data.id');
        $device = DB::table('softphone_devices')->find($id);

        $this->assertSame(2, (int) $device->max_concurrent_calls);
    }

    public function test_a_line_can_be_created_with_custom_max_concurrent_calls(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $response = $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'Swedish',
            'provider' => 'sipgate',
            'authorization_username' => '4712',
            'authorization_password' => 'secret',
            'max_concurrent_calls' => 5,
        ])->assertOk();

        $id = $response->json('data.id');
        $device = DB::table('softphone_devices')->find($id);

        $this->assertSame(5, (int) $device->max_concurrent_calls);
    }

    public function test_a_line_can_update_max_concurrent_calls(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $line = new SoftphoneDevice;
        $line->company_id = self::COMPANY_ID;
        $line->label = 'Primary';
        $line->provider = 'sipgate';
        $line->wss_url = 'wss://sip.sipgate.de';
        $line->uri = 'sip:4711@sipgate.de';
        $line->authorization_username = '4711';
        $line->authorization_password = 'secret';
        $line->max_concurrent_calls = 2;
        $line->save();

        $this->putJson(route('telephony.softphone.devices.update', $line->id), [
            'label' => 'Primary Updated',
            'max_concurrent_calls' => 8,
        ])->assertOk();

        $device = DB::table('softphone_devices')->find($line->id);
        $this->assertSame(8, (int) $device->max_concurrent_calls);
    }

    public function test_reserving_capacity_takes_a_slot_until_it_is_released(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $line = new SoftphoneDevice;
        $line->company_id = self::COMPANY_ID;
        $line->label = 'Line A';
        $line->provider = 'sipgate';
        $line->wss_url = 'wss://sip.sipgate.de';
        $line->uri = 'sip:4711@sipgate.de';
        $line->authorization_username = '4711';
        $line->authorization_password = 'secret';
        $line->max_concurrent_calls = 1;
        $line->save();

        // Another agent is already on the line's only slot.
        LineConcurrencyManager::reserve($line, 999);

        $this->postJson(route('telephony.softphone.devices.capacity.reserve', $line->id))
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.max_concurrent_calls', 1)
            ->assertJsonPath('data.active_calls_count', 1);

        LineConcurrencyManager::release((int) $line->id, 999);

        $this->postJson(route('telephony.softphone.devices.capacity.reserve', $line->id))
            ->assertOk()
            ->assertJsonPath('data.available', true);
        $this->assertSame(1, LineConcurrencyManager::activeCallsCount((int) $line->id));

        $this->postJson(route('telephony.softphone.devices.capacity.release', $line->id))->assertOk();
        $this->assertSame(0, LineConcurrencyManager::activeCallsCount((int) $line->id));
    }

    // ─── Helpers ────────────────────────────────────────────────────────

    public function test_advanced_settings_are_saved_without_blank_values(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $id = $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'Telnyx',
            'provider' => 'telnyx',
            'authorization_username' => 'alice',
            'authorization_password' => 'secret',
            'advanced_settings' => [
                'caller_id' => '+4930123456',
                'dial_prefix' => '',
                'user_agent' => '   ',
                'extra_headers' => [
                    ['name' => 'X-Tenant', 'value' => '7', 'on' => 'both'],
                    ['name' => '', 'value' => 'dropped'],
                ],
            ],
        ])->assertOk()->json('data.id');

        $stored = SoftphoneDevice::findOrFail($id)->advanced_settings;

        $this->assertSame('+4930123456', $stored['caller_id']);
        $this->assertArrayNotHasKey('dial_prefix', $stored);
        $this->assertArrayNotHasKey('user_agent', $stored);
        $this->assertSame(
            [['name' => 'X-Tenant', 'value' => '7', 'on' => 'both']],
            $stored['extra_headers'],
        );

        $this->getJson(route('telephony.softphone.devices.show', $id))
            ->assertOk()
            ->assertJsonPath('data.advanced_settings.caller_id', '+4930123456');
    }

    public function test_advanced_settings_the_softphone_cannot_honour_are_refused(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $this->postJson(route('telephony.softphone.devices.store'), [
            'label' => 'Telnyx',
            'provider' => 'telnyx',
            'authorization_username' => 'alice',
            'authorization_password' => 'secret',
            'advanced_settings' => [
                'register_expires' => 5,
                'identity_header' => 'Evil',
                'extra_headers' => [
                    ['name' => 'Authorization', 'value' => 'x'],
                    ['name' => 'X-Ok', 'value' => "a\r\nVia: b"],
                ],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'advanced_settings.register_expires',
                'advanced_settings.identity_header',
                'advanced_settings.extra_headers.0.name',
                'advanced_settings.extra_headers.1.value',
            ]);

        $this->assertSame(0, SoftphoneDevice::count());
    }

    public function test_updating_with_an_empty_advanced_object_clears_the_overrides(): void
    {
        $this->withoutMiddleware();
        $this->actingAsAdmin();

        $device = new SoftphoneDevice;
        $device->company_id = self::COMPANY_ID;
        $device->label = 'Telnyx';
        $device->provider = 'telnyx';
        $device->wss_url = 'wss://sip.telnyx.com:7443';
        $device->uri = 'sip:alice@sip.telnyx.com';
        $device->authorization_username = 'alice';
        $device->authorization_password = 'secret';
        $device->advanced_settings = ['dial_prefix' => '00'];
        $device->save();

        // An update that does not mention them leaves them alone ...
        $this->putJson(route('telephony.softphone.devices.update', $device->id), ['label' => 'Renamed'])
            ->assertOk();
        $this->assertSame(['dial_prefix' => '00'], $device->fresh()->advanced_settings);

        // ... an empty object clears them.
        $this->putJson(route('telephony.softphone.devices.update', $device->id), [
            'label' => 'Renamed',
            'advanced_settings' => [],
        ])->assertOk();
        $this->assertNull($device->fresh()->advanced_settings);
    }

    private function actingAsAdmin(): void
    {
        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = self::USER_ID;
        $user->company_id = self::COMPANY_ID;
        $user->shouldReceive('hasRole')->andReturn(true);

        $this->actingAs($user);
        session(['user' => $user, 'company' => (object) ['id' => self::COMPANY_ID]]);
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('softphone_devices');

        Schema::create('softphone_devices', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->string('label');
            // SIP platform the line belongs to (e.g. sipgate).
            $table->string('provider')->nullable();
            $table->string('wss_url');
            $table->string('uri');
            $table->string('authorization_username')->nullable();
            $table->text('authorization_password'); // encrypted at rest
            $table->string('display_name')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('max_concurrent_calls')->default(2);
            $table->json('advanced_settings')->nullable();
            $table->unsignedInteger('added_by')->nullable();
            $table->unsignedInteger('last_updated_by')->nullable();
            $table->timestamps();
        });
    }
}
