<?php

namespace Tests\Unit\Support;

use App\Models\User;
use App\Support\BrowserApiConfig;
use Tests\TestCase;

class BrowserApiConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.ol.api_key' => 'server-secret',
            'services.browser_api' => [
                'file_upload' => ['base_url' => 'https://api.test/v1', 'api_key' => 'upload-key'],
                'agent_invitation' => ['base_url' => null, 'api_key' => 'invite-key'],
                'ol' => ['base_url' => 'https://api.test/v1', 'api_key' => ''],
                'ai_api_key' => 'ai-secret',
            ],
        ]);
    }

    public function test_guests_get_no_keys(): void
    {
        $this->assertSame([], BrowserApiConfig::forPage());
        $this->assertStringNotContainsString('upload-key', $this->render());
    }

    public function test_ol_key_falls_back_to_the_upload_key(): void
    {
        $this->actingAs(new User);

        $config = BrowserApiConfig::forPage();

        $this->assertSame('upload-key', $config['ol']['apiKey']);
        $this->assertSame('invite-key', $config['agentInvitation']['apiKey']);
        $this->assertSame('', $config['agentInvitation']['baseUrl']);

        config(['services.browser_api.ol.api_key' => 'ol-key']);
        $this->assertSame('ol-key', BrowserApiConfig::forPage()['ol']['apiKey']);
    }

    public function test_server_only_secrets_never_reach_the_page(): void
    {
        $this->actingAs(new User);
        config(['services.browser_api.file_upload.api_key' => '']);

        $html = $this->render();

        $this->assertStringContainsString('window.__CRM_API_CONFIG__', $html);
        $this->assertStringContainsString('invite-key', $html);
        $this->assertStringNotContainsString('server-secret', $html);
        $this->assertStringNotContainsString('ai-secret', $html);
        $this->assertTrue(BrowserApiConfig::forPage()['aiEnabled']);
    }

    private function render(): string
    {
        return view('layouts.partials.browser_api_config')->render();
    }
}
