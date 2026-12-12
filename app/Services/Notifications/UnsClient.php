<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class UnsClient
{
    private string $baseUrl;

    private int $timeout;

    private ?string $internalApiKey;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.notification_service.base_url', ''), '/');
        $this->timeout = (int) config('services.notification_service.timeout', 15);
        $apiKey = config('services.notification_service.internal_api_key');
        $this->internalApiKey = is_string($apiKey) && trim($apiKey) !== '' ? trim($apiKey) : null;
    }

    /**
     * Outcome of the most recent send() call on this instance — status code,
     * response body and/or transport error. Read by UnsRoutingTransport so the
     * delivery log can show what UNS actually answered, not just that it failed.
     *
     * @var array<string, mixed>|null
     */
    private ?array $lastResult = null;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload): bool
    {
        $this->lastResult = null;

        if ($this->baseUrl === '') {
            Log::error('UNS email routing failed: Notification service base URL is not configured.');
            $this->lastResult = ['error' => 'Notification service base URL is not configured.'];

            return false;
        }

        $request = Http::timeout($this->timeout);

        if ($this->internalApiKey !== null) {
            $request = $request->withHeaders([
                'X-Internal-API-Key' => $this->internalApiKey,
            ]);
        }

        try {
            $response = $request->post($this->baseUrl.'/v1/notifications', $payload);
        } catch (\Throwable $exception) {
            Log::error('UNS email routing failed: request exception.', [
                'error' => $exception->getMessage(),
            ]);
            $this->lastResult = ['error' => $exception->getMessage()];

            return false;
        }

        $this->lastResult = [
            'status' => $response->status(),
            'body' => $response->body(),
            'notification_id' => $response->json('notificationId'),
            'uns_status' => $response->json('status'),
        ];

        if (in_array($response->status(), [200, 202, 409], true)) {
            Log::info('UNS email routing accepted.', [
                'status' => $response->status(),
                'idempotencyKey' => $payload['idempotencyKey'] ?? null,
                'notificationId' => $response->json('notificationId'),
                'unsStatus' => $response->json('status'),
                'response' => $response->status() === 202 ? null : $response->body(),
            ]);

            return true;
        }

        Log::error('UNS email routing failed: non-success response.', [
            'status' => $response->status(),
            'response' => $response->body(),
        ]);

        return false;
    }

    /**
     * Send a Nova (Zoho Cliq bot) message synchronously via UNS (/v1/nova/send-sync).
     *
     * @param  string[]  $emails
     * @return array{success: bool, status: int|null, message_id: string|null, error: string|null, body: string|null}
     */
    public function sendNovaSync(
        array $emails,
        string $message,
        ?string $title = null,
        string $event = 'CRM_AUTOMATION_NOVA',
    ): array {
        $this->lastResult = null;

        if ($this->baseUrl === '') {
            $error = 'Notification service base URL is not configured.';
            Log::error('UNS Nova send failed: '.$error);
            $this->lastResult = ['error' => $error];

            return [
                'success' => false,
                'status' => null,
                'message_id' => null,
                'error' => $error,
                'body' => null,
            ];
        }

        $request = Http::timeout($this->timeout);

        if ($this->internalApiKey !== null) {
            $request = $request->withHeaders([
                'X-Internal-API-Key' => $this->internalApiKey,
            ]);
        }

        $data = [
            'emails' => array_values($emails),
            'message' => $message,
        ];

        if ($title !== null && trim($title) !== '') {
            $data['title'] = trim($title);
        }

        try {
            $response = $request->post($this->baseUrl.'/v1/nova/send-sync', [
                'event' => $event,
                'data' => $data,
            ]);
        } catch (\Throwable $exception) {
            Log::error('UNS Nova send failed: request exception.', [
                'error' => $exception->getMessage(),
            ]);
            $this->lastResult = ['error' => $exception->getMessage()];

            return [
                'success' => false,
                'status' => null,
                'message_id' => null,
                'error' => $exception->getMessage(),
                'body' => null,
            ];
        }

        $status = $response->status();
        $body = $response->body();
        $json = $response->json();
        $jsonArray = is_array($json) ? $json : [];
        $messageId = isset($jsonArray['messageId']) && is_string($jsonArray['messageId'])
            ? $jsonArray['messageId']
            : null;
        $error = isset($jsonArray['error']) && is_string($jsonArray['error'])
            ? $jsonArray['error']
            : (isset($jsonArray['message']) && is_string($jsonArray['message']) ? $jsonArray['message'] : null);

        $success = $response->successful() && (($jsonArray['success'] ?? true) !== false);

        $this->lastResult = [
            'status' => $status,
            'body' => $body,
            'message_id' => $messageId,
            'error' => $success ? null : ($error ?? "HTTP {$status}"),
        ];

        if ($success) {
            Log::info('UNS Nova message sent.', [
                'status' => $status,
                'event' => $event,
                'recipients_count' => count($emails),
                'message_id' => $messageId,
            ]);

            return [
                'success' => true,
                'status' => $status,
                'message_id' => $messageId,
                'error' => null,
                'body' => $body,
            ];
        }

        Log::error('UNS Nova send failed: non-success response.', [
            'status' => $status,
            'event' => $event,
            'response' => $body,
        ]);

        return [
            'success' => false,
            'status' => $status,
            'message_id' => null,
            'error' => $error ?? "UNS Nova API returned HTTP {$status}",
            'body' => $body,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastResult(): ?array
    {
        return $this->lastResult;
    }

    /**
     * List the Plunk email templates UNS knows about, for the "pick a Plunk
     * template" dropdown on Email Templates. Normalized to
     * [['id' => ..., 'name' => ...], ...] — the endpoint's exact response
     * shape isn't documented here, so this tries several plausible id/name
     * key names and several plausible wrapper shapes (bare array, or an
     * array under 'data'/'templates'). Returns [] on any failure so the
     * caller can fall back to manual entry — never throws.
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function listEmailTemplates(): array
    {
        if ($this->baseUrl === '') {
            Log::warning('UNS listEmailTemplates skipped: Notification service base URL is not configured.');

            return [];
        }

        $request = Http::timeout($this->timeout);

        if ($this->internalApiKey !== null) {
            $request = $request->withHeaders([
                'X-Internal-API-Key' => $this->internalApiKey,
            ]);
        }

        try {
            $response = $request->get($this->baseUrl.'/v1/email/templates');
        } catch (\Throwable $exception) {
            Log::error('UNS listEmailTemplates failed: request exception.', [
                'error' => $exception->getMessage(),
            ]);

            return [];
        }

        if (! $response->successful()) {
            Log::error('UNS listEmailTemplates failed: non-success response.', [
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return [];
        }

        $payload = $response->json();
        $list = $payload['data'] ?? $payload['templates'] ?? $payload;

        if (! is_array($list)) {
            return [];
        }

        $templates = [];

        foreach ($list as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $item['id'] ?? $item['templateId'] ?? $item['template_id'] ?? $item['slug'] ?? null;

            if ($id === null || $id === '') {
                continue;
            }

            $name = $item['name'] ?? $item['label'] ?? $item['title'] ?? $item['subject'] ?? (string) $id;

            $templates[] = ['id' => (string) $id, 'name' => (string) $name];
        }

        return $templates;
    }
}
