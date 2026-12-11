<?php

namespace Tests\Feature\Softphone;

use App\Models\SoftphoneAudioConfig;
use App\Models\SoftphoneDevice;
use App\Models\User;
use App\Support\SoftphoneAudioSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * Call audio is admin-set: the merge order (defaults <- all lines <- line),
 * the one-row-per-scope rule, who may read and write it, and isolation
 * between companies.
 */
class SoftphoneAudioConfigTest extends TestCase
{
    use SetsFeatureFlags;

    private const COMPANY_ID = 1;

    private const OTHER_COMPANY_ID = 2;

    private const USER_ID = 99;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        Config::set('database.connections.sqlite.foreign_key_constraints', true);

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();

        $this->setFeatureFlag('crm.softphone', true);
        $this->withoutMiddleware();
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_settings_merge_defaults_then_all_lines_then_line_key_by_key(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig(null, ['mic_gain' => 8.0, 'rnnoise' => false]);
        $this->storeConfig($line->id, ['mic_gain' => 2.5]);

        $resolved = SoftphoneAudioSettings::resolve(self::COMPANY_ID, $line->id);

        $this->assertEquals(2.5, $resolved['settings']['mic_gain']);
        $this->assertFalse($resolved['settings']['rnnoise']);
        $this->assertSame('clear', $resolved['settings']['mic_profile']);
        $this->assertSame('line', $resolved['sources']['mic_gain']);
        $this->assertSame('all_lines', $resolved['sources']['rnnoise']);
        $this->assertSame('default', $resolved['sources']['mic_profile']);
    }

    public function test_a_line_without_overrides_follows_all_lines(): void
    {
        $custom = $this->makeDevice();
        $plain = $this->makeDevice('Plain');
        $this->storeConfig(null, ['mic_profile' => 'pstn_call']);
        $this->storeConfig($custom->id, ['mic_gain' => 3.0]);

        $resolved = SoftphoneAudioSettings::resolve(self::COMPANY_ID, $plain->id);

        $this->assertSame('pstn_call', $resolved['settings']['mic_profile']);
        $this->assertSame(SoftphoneAudioSettings::DEFAULTS['mic_gain'], $resolved['settings']['mic_gain']);
    }

    public function test_resolving_a_line_takes_one_query(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig(null, ['mic_gain' => 8.0]);
        $this->storeConfig($line->id, ['rnnoise' => false]);

        DB::enableQueryLog();
        SoftphoneAudioSettings::resolve(self::COMPANY_ID, $line->id);

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_audio_config_endpoint_returns_effective_values_and_is_never_cached(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig(null, ['mic_gain' => 6.0]);
        $this->actingAsUser();
        $this->assignAgentToLine($line);

        $response = $this->getJson(route('telephony.softphone.devices.audio-config', $line->id))->assertOk();

        $response->assertJsonPath('data.settings.mic_gain', 6)
            ->assertJsonPath('data.sources.mic_gain', 'all_lines');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
    }

    public function test_an_admin_change_reaches_the_very_next_fetch(): void
    {
        $line = $this->makeDevice();
        $this->actingAsUser(isAdmin: true);

        $this->getJson(route('telephony.softphone.devices.audio-config', $line->id))
            ->assertJsonPath('data.settings.mic_gain', 4.5);

        $this->putJson(route('telephony.softphone.audio-configs.upsert', 'all'), ['settings' => ['mic_gain' => 9]])->assertOk();

        $this->getJson(route('telephony.softphone.devices.audio-config', $line->id))
            ->assertJsonPath('data.settings.mic_gain', 9);
    }

    public function test_an_agent_cannot_read_a_line_they_may_not_call_on(): void
    {
        $line = $this->makeDevice();
        $this->actingAsUser(permissions: ['make_softphone_calls' => 'none']);

        $this->getJson(route('telephony.softphone.devices.audio-config', $line->id))->assertForbidden();
    }

    public function test_an_agent_cannot_read_a_line_they_are_not_assigned_to(): void
    {
        $assigned = $this->makeDevice();
        $other = $this->makeDevice('Other');
        $this->actingAsUser();
        $this->assignAgentToLine($assigned);

        $this->getJson(route('telephony.softphone.devices.audio-config', $assigned->id))->assertOk();
        $this->getJson(route('telephony.softphone.devices.audio-config', $other->id))->assertForbidden();
    }

    public function test_upsert_keeps_one_row_per_scope(): void
    {
        $line = $this->makeDevice();
        $this->actingAsUser(isAdmin: true);

        foreach ([3.0, 5.0] as $gain) {
            $this->putJson(route('telephony.softphone.audio-configs.upsert', 'all'), ['settings' => ['mic_gain' => $gain]])->assertOk();
            $this->putJson(route('telephony.softphone.audio-configs.upsert', $line->id), ['settings' => ['mic_gain' => $gain]])->assertOk();
        }

        $this->assertSame(1, $this->rows()->whereNull('softphone_device_id')->count());
        $this->assertSame(1, $this->rows()->where('softphone_device_id', $line->id)->count());
        $this->assertEquals(5.0, $this->rows()->where('softphone_device_id', $line->id)->first()->settings['mic_gain']);
    }

    public function test_the_database_refuses_a_second_row_for_the_same_scope(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig(null, ['mic_gain' => 3.0]);
        $this->storeConfig($line->id, ['mic_gain' => 3.0]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->storeConfig(null, ['mic_gain' => 4.0]);
    }

    public function test_upsert_stores_only_the_overridden_keys_and_returns_the_fresh_payload(): void
    {
        $line = $this->makeDevice();
        $this->actingAsUser(isAdmin: true);

        $response = $this->putJson(route('telephony.softphone.audio-configs.upsert', $line->id), [
            'settings' => ['mic_gain' => 7.5, 'rnnoise' => null, 'mic_profile' => '', 'codec_order' => ['g722', 'opus']],
        ])->assertOk();

        $this->assertSame(
            ['mic_gain' => 7.5, 'codec_order' => ['g722', 'opus']],
            $this->rows()->where('softphone_device_id', $line->id)->first()->settings,
        );
        $response->assertJsonPath('data.lines.0.id', $line->id)
            ->assertJsonPath('data.lines.0.effective.settings.mic_gain', 7.5)
            ->assertJsonPath('data.lines.0.effective.sources.codec_order', 'line')
            ->assertJsonPath('data.lines.0.effective.sources.rnnoise', 'default');
    }

    public function test_upsert_rejects_values_out_of_range(): void
    {
        $this->actingAsUser(isAdmin: true);
        $url = route('telephony.softphone.audio-configs.upsert', 'all');

        $this->putJson($url, ['settings' => ['mic_gain' => 40]])->assertUnprocessable();
        $this->putJson($url, ['settings' => ['mic_profile' => 'studio']])->assertUnprocessable();
        $this->putJson($url, ['settings' => ['codec_order' => ['opus', 'opus']]])->assertUnprocessable();
        $this->putJson($url, ['settings' => ['codec_order' => ['speex']]])->assertUnprocessable();
    }

    public function test_saving_nothing_removes_the_row(): void
    {
        $this->storeConfig(null, ['mic_gain' => 3.0]);
        $this->actingAsUser(isAdmin: true);

        $this->putJson(route('telephony.softphone.audio-configs.upsert', 'all'), ['settings' => ['mic_gain' => null]])->assertOk();

        $this->assertSame(0, $this->rows()->count());
    }

    public function test_deleting_an_override_makes_the_line_follow_all_lines_again(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig(null, ['mic_gain' => 6.0]);
        $this->storeConfig($line->id, ['mic_gain' => 2.0]);
        $this->actingAsUser(isAdmin: true);

        $this->deleteJson(route('telephony.softphone.audio-configs.destroy', $line->id))
            ->assertOk()
            ->assertJsonPath('data.lines.0.overrides', null)
            ->assertJsonPath('data.lines.0.effective.settings.mic_gain', 6);

        $this->assertSame(1, $this->rows()->count());
    }

    public function test_index_lists_overrides_and_effective_values_per_line(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig(null, ['rnnoise' => false]);
        $this->storeConfig($line->id, ['mic_gain' => 2.0]);
        $this->actingAsUser(permissions: ['manage_calls' => 'all']);

        $this->getJson(route('telephony.softphone.audio-configs.index'))
            ->assertOk()
            ->assertJsonPath('data.defaults.mic_gain', 4.5)
            ->assertJsonPath('data.all_lines.overrides.rnnoise', false)
            ->assertJsonPath('data.lines.0.overrides.mic_gain', 2)
            ->assertJsonPath('data.lines.0.effective.sources.rnnoise', 'all_lines');
    }

    public function test_only_call_managers_may_read_or_change_the_overrides(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig($line->id, ['mic_gain' => 2.0]);
        $this->actingAsUser(permissions: ['manage_calls' => 'none']);

        $this->getJson(route('telephony.softphone.audio-configs.index'))->assertForbidden();
        $this->putJson(route('telephony.softphone.audio-configs.upsert', 'all'), ['settings' => ['mic_gain' => 3]])->assertForbidden();
        $this->deleteJson(route('telephony.softphone.audio-configs.destroy', $line->id))->assertForbidden();

        $this->assertEquals(2.0, $this->rows()->first()->settings['mic_gain']);
    }

    public function test_deleting_a_line_removes_its_overrides(): void
    {
        $line = $this->makeDevice();
        $this->storeConfig(null, ['mic_gain' => 6.0]);
        $this->storeConfig($line->id, ['mic_gain' => 2.0]);

        $line->delete();

        $this->assertSame([null], $this->rows()->pluck('softphone_device_id')->all());
    }

    public function test_companies_never_see_each_others_audio(): void
    {
        $line = $this->makeDevice();
        $foreignLine = $this->makeDevice('Foreign', self::OTHER_COMPANY_ID);
        $this->storeConfig(null, ['mic_gain' => 12.0], self::OTHER_COMPANY_ID);
        $this->storeConfig($foreignLine->id, ['mic_gain' => 13.0], self::OTHER_COMPANY_ID);
        $this->actingAsUser(isAdmin: true);

        $this->assertEquals(4.5, SoftphoneAudioSettings::resolve(self::COMPANY_ID, $line->id)['settings']['mic_gain']);

        $this->getJson(route('telephony.softphone.audio-configs.index'))
            ->assertJsonPath('data.all_lines.overrides', [])
            ->assertJsonCount(1, 'data.lines');
        $this->getJson(route('telephony.softphone.devices.audio-config', $foreignLine->id))->assertNotFound();
        $this->putJson(route('telephony.softphone.audio-configs.upsert', $foreignLine->id), ['settings' => ['mic_gain' => 1]])->assertNotFound();
        $this->deleteJson(route('telephony.softphone.audio-configs.destroy', $foreignLine->id))->assertNotFound();

        $this->assertEquals(13.0, $this->rows(self::OTHER_COMPANY_ID)->where('softphone_device_id', $foreignLine->id)->first()->settings['mic_gain']);
    }

    // Helpers

    private function makeDevice(string $label = 'German', int $companyId = self::COMPANY_ID): SoftphoneDevice
    {
        $device = new SoftphoneDevice;
        $device->company_id = $companyId;
        $device->label = $label;
        $device->wss_url = 'wss://sip.example.test';
        $device->uri = 'sip:4711@example.test';
        $device->authorization_password = 'secret';
        $device->save();

        return $device;
    }

    /** @param  array<string, mixed>  $settings */
    private function storeConfig(?int $deviceId, array $settings, int $companyId = self::COMPANY_ID): void
    {
        SoftphoneAudioConfig::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'softphone_device_id' => $deviceId,
            'settings' => $settings,
        ]);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<SoftphoneAudioConfig> */
    private function rows(int $companyId = self::COMPANY_ID)
    {
        return SoftphoneAudioConfig::withoutGlobalScopes()->where('company_id', $companyId);
    }

    private function assignAgentToLine(SoftphoneDevice $line): void
    {
        DB::table('softphone_call_agents')->insert([
            'company_id' => self::COMPANY_ID,
            'device_id' => $line->id,
            'user_id' => self::USER_ID,
            'tier' => 'line',
            'active' => true,
            'priority' => 1,
        ]);
    }

    /** @param  array<string, string>  $permissions */
    private function actingAsUser(bool $isAdmin = false, array $permissions = []): void
    {
        $permissions += ['make_softphone_calls' => 'all', 'manage_calls' => 'none'];

        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = self::USER_ID;
        $user->company_id = self::COMPANY_ID;
        $user->status = 'active';
        $user->login = 'enable';
        $user->shouldReceive('hasRole')->andReturn($isAdmin);
        $user->shouldReceive('permission')->andReturnUsing(fn (string $name) => $permissions[$name] ?? 'none');

        $this->actingAs($user);
        session(['user' => $user, 'company' => (object) ['id' => self::COMPANY_ID]]);
    }

    private function createSchema(): void
    {
        foreach (['softphone_audio_configs', 'softphone_call_agents', 'softphone_devices', 'users', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('companies', function (Blueprint $table) {
            $table->increments('id');
        });
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
        });
        DB::table('companies')->insert([['id' => self::COMPANY_ID], ['id' => self::OTHER_COMPANY_ID]]);
        DB::table('users')->insert(['id' => self::USER_ID]);

        Schema::create('softphone_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->nullable();
            $table->string('label');
            $table->string('provider')->nullable();
            $table->string('wss_url');
            $table->string('uri');
            $table->string('authorization_username')->nullable();
            $table->text('authorization_password');
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('softphone_call_agents', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('device_id')->nullable();
            $table->unsignedInteger('user_id');
            $table->string('tier')->default('line');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('priority')->default(1);
            $table->timestamps();
        });

        (require base_path('database/migrations/2026_12_11_000001_create_softphone_audio_configs_table.php'))->up();
    }
}
