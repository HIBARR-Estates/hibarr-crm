<?php

namespace Tests\Unit\Notifications;

use App\Services\Notifications\UnsClient;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UnsClientTest extends TestCase
{
    public function test_it_accepts_202_response_as_success(): void
    {
        Config::set('services.notification_service.base_url', 'https://uns.test');
        Config::set('services.notification_service.timeout', 10);
        Config::set('services.notification_service.internal_api_key', 'secret-key');

        Http::fake([
            'https://uns.test/v1/notifications' => Http::response(['ok' => true], 202),
        ]);

        $payload = [
            'event' => 'CRM_EMAIL',
            'userId' => 1,
            'channels' => ['email'],
            'idempotencyKey' => 'id-1',
        ];

        $result = app(UnsClient::class)->send($payload);

        $this->assertTrue($result);
        Http::assertSent(function ($request) use ($payload) {
            return $request->url() === 'https://uns.test/v1/notifications'
                && $request->hasHeader('X-Internal-API-Key', 'secret-key')
                && $request['event'] === $payload['event'];
        });
    }

    public function test_it_treats_409_as_success_for_idempotent_retries(): void
    {
        Config::set('services.notification_service.base_url', 'https://uns.test');

        Http::fake([
            'https://uns.test/v1/notifications' => Http::response(['error' => 'duplicate'], 409),
        ]);

        $result = app(UnsClient::class)->send([
            'event' => 'CRM_EMAIL',
            'userId' => 1,
            'channels' => ['email'],
            'idempotencyKey' => 'id-duplicate',
        ]);

        $this->assertTrue($result);
    }

    public function test_send_nova_sync_posts_to_nova_endpoint_with_optional_title(): void
    {
        Config::set('services.notification_service.base_url', 'https://uns.test');
        Config::set('services.notification_service.timeout', 10);
        Config::set('services.notification_service.internal_api_key', 'secret-key');

        Http::fake([
            'https://uns.test/v1/nova/send-sync' => Http::response([
                'success' => true,
                'messageId' => 'cliq-msg-42',
            ], 200),
        ]);

        $result = app(UnsClient::class)->sendNovaSync(
            ['owner@hibarr.de', 'manager@hibarr.de'],
            'Deal #42 moved to Qualified.',
            'Deal updated',
            'CRM_DEAL_AUTOMATION_NOVA',
        );

        $this->assertTrue($result['success']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('cliq-msg-42', $result['message_id']);
        $this->assertNull($result['error']);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://uns.test/v1/nova/send-sync'
                && $request->hasHeader('X-Internal-API-Key', 'secret-key')
                && $request['event'] === 'CRM_DEAL_AUTOMATION_NOVA'
                && $request['data']['emails'] === ['owner@hibarr.de', 'manager@hibarr.de']
                && $request['data']['title'] === 'Deal updated'
                && $request['data']['message'] === 'Deal #42 moved to Qualified.';
        });
    }

    public function test_send_nova_sync_omits_title_when_blank_and_handles_502_error(): void
    {
        Config::set('services.notification_service.base_url', 'https://uns.test');

        Http::fake([
            'https://uns.test/v1/nova/send-sync' => Http::response([
                'success' => false,
                'error' => 'Nova only sends to @hibarr.de addresses',
            ], 502),
        ]);

        $result = app(UnsClient::class)->sendNovaSync(
            ['outside@gmail.com'],
            'Hello from Nova',
            '   ',
        );

        $this->assertFalse($result['success']);
        $this->assertSame(502, $result['status']);
        $this->assertNull($result['message_id']);
        $this->assertSame('Nova only sends to @hibarr.de addresses', $result['error']);

        Http::assertSent(function ($request) {
            return ! array_key_exists('title', $request['data']);
        });
    }

    public function test_send_nova_sync_fails_cleanly_when_base_url_missing(): void
    {
        Config::set('services.notification_service.base_url', '');
        Http::fake();

        $result = app(UnsClient::class)->sendNovaSync(['owner@hibarr.de'], 'Hi');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('base URL is not configured', (string) $result['error']);
        Http::assertNothingSent();
    }
}
