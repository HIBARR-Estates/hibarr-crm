<?php

namespace App\Support;

/**
 * Settings for the APIs the browser calls directly, printed into the page as
 * window.__CRM_API_CONFIG__ (read by resources/js/lib/config.ts).
 *
 * Read at runtime because the Docker image is built without any .env.
 * Everything here is visible in the page source: only ever read the
 * browser keys (services.browser_api), never the server ones (services.ol).
 */
class BrowserApiConfig
{
    /**
     * @return array<string, mixed>
     */
    public static function forPage(): array
    {
        // Every screen that calls these APIs is behind login.
        if (! auth()->check()) {
            return [];
        }

        $config = (array) config('services.browser_api', []);
        $uploadKey = self::text($config['file_upload']['api_key'] ?? null);

        return [
            'fileUpload' => [
                'baseUrl' => self::text($config['file_upload']['base_url'] ?? null),
                'apiKey' => $uploadKey,
            ],
            'agentInvitation' => [
                'baseUrl' => self::text($config['agent_invitation']['base_url'] ?? null),
                'apiKey' => self::text($config['agent_invitation']['api_key'] ?? null),
            ],
            'ol' => [
                'baseUrl' => self::text($config['ol']['base_url'] ?? null),
                'apiKey' => self::text($config['ol']['api_key'] ?? null) ?: $uploadKey,
            ],
            // Only whether it is on: the key itself is not needed in the browser.
            'aiEnabled' => self::text($config['ai_api_key'] ?? null) !== '',
        ];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
