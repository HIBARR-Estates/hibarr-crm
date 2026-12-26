<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'authorize' => [
        'login' => env('AUTHORIZE_PAYMENT_API_LOGIN_ID'),
        'transaction' => env('AUTHORIZE_PAYMENT_TRANSACTION_KEY'),
        'sandbox' => env('AUTHORIZE_SANDBOX', true),
    ],

    'square' => [
        'application_id' => env('SQUARE_APPLICATION_ID'),
        'access_token' => env('SQUARE_ACCESS_TOKEN'),
        'location_id' => env('SQUARE_ACCESS_TOKEN'),
        'environment' => env('SQUARE_ENVIRONMENT', 'sandbox'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'telegram-bot-api' => [
        'token' => env('TELEGRAM_BOT_TOKEN', 'YOUR BOT TOKEN HERE')
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT'),
        'redirect_uri' => (env('APP_URL') . '/account/settings/google-auth'),
        // Let the user know what we will be using from his Google account.
        'scopes' => [
            // Getting access to the user's email.
            \Google_Service_Oauth2::USERINFO_EMAIL,
            \Google_Service_Oauth2::USERINFO_PROFILE,
            // Managing the user's calendars and events.
            \Google_Service_Calendar::CALENDAR,
        ],
        // Enables automatic token refresh.
        'approval_prompt' => 'force',
        'access_type' => 'offline',
        // Enables incremental scopes (useful if in the future we need access to another type of data).
        'include_granted_scopes' => true,
    ],

    'sentry' => [
        'enabled' => env('SENTRY_ENABLED', false)
    ],
    'onesignal' => [
        'app_id' => 'YOUR-APP-ID-HERE',
        'rest_api_key' => 'YOUR-REST-API-KEY-HERE',
    ],

    'meta' => [
        'pixel_id' => env('META_PIXEL_ID'),
        'access_token' => env('META_ACCESS_TOKEN'),
        // Graph API version for the Conversions API. Meta retires each version
        // after ~2 years — keep this in step with the backend's
        // facebook-nodejs-business-sdk major (v23 -> 'v23.0'). `?:` (not a
        // default arg) so an empty META_CONVERSIONS_API_VERSION= in .env still
        // falls back instead of producing a malformed URL.
        'api_version' => env('META_CONVERSIONS_API_VERSION') ?: 'v23.0',
    ],

    'property_recommendation' => [
        'base_url' => env('PROPERTY_RECOMMENDATION_API_URL', 'https://pre.hibarr.org'),
        'timeout' => env('PROPERTY_RECOMMENDATION_API_TIMEOUT', 30),
        'cache_ttl' => env('PROPERTY_RECOMMENDATION_CACHE_TTL', 900), // 15 minutes
    ],

    'dynamic_translation' => [
        'base_url' => env('DYNAMIC_TRANSLATION_API_URL', env('AI_BASE_URL', '')),
        'timeout' => (int) env('DYNAMIC_TRANSLATION_API_TIMEOUT', env('AI_TIMEOUT', 30)),
        'api_key' => env('DYNAMIC_TRANSLATION_API_KEY', env('AI_API_KEY')),
        // When true, legacy lang keys (app/modules/messages/email/permissions) that have
        // no de/tr/ru value are machine-translated from English instead of shown in English.
        // Opt-in: translate inline English in Reply messages. Off by default because some call sites
        // interpolate record names, which would be stored and sent to the translation API.
        'reply_fallback' => (bool) env('DYNAMIC_TRANSLATION_REPLY_FALLBACK', false),
        'legacy_lang_fallback' => (bool) env('DYNAMIC_TRANSLATION_LEGACY_LANG_FALLBACK', false),
    ],

    'notification_service' => [
        'base_url' => env('NOTIFICATION_SERVICE_BASE_URL', ''),
        'timeout' => (int) env('NOTIFICATION_SERVICE_TIMEOUT', 15),
        'internal_api_key' => env('NOTIFICATION_SERVICE_INTERNAL_API_KEY'),
        'default_user_id' => (int) env('NOTIFICATION_SERVICE_DEFAULT_USER_ID', 1),
    ],

    'social_auth' => [
        // social_auth_setting() cache TTL, in seconds. Bounds how long a write
        // to social_auth_settings made outside SocialAuthSettingController
        // (migration, tinker, another admin path) can leave a stale row cached.
        'settings_cache_ttl' => (int) env('SOCIAL_AUTH_SETTINGS_CACHE_TTL', 60),
    ],

    'keycloak' => [
        'client_id'     => env('KEYCLOAK_CLIENT_ID'),
        'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
        'redirect'      => env('KEYCLOAK_REDIRECT_URI'),
        'base_url'      => env('KEYCLOAK_BASE_URL'),
        'realms'        => env('KEYCLOAK_REALM'),
        // Where Keycloak sends the user after ending its session; defaults to the login route.
        'post_logout_redirect' => env('KEYCLOAK_POST_LOGOUT_REDIRECT_URI'),
    ],

    'ai' => [
        'base_url' => env('AI_BASE_URL', ''),
        'timeout'  => (int) env('AI_TIMEOUT', 45),
        'provider' => env('AI_PROVIDER', 'openai'),
        'model'    => env('AI_MODEL', 'gpt-4o'),
        'api_key'  => env('AI_API_KEY'),
        // Saved AI config the lead summary runs (POST {base_url}/ai/execute/{slug}).
        // Its prompt, provider, model and token budget live on that config in the
        // AI service, not in this app. Seeded by hibarr-backend.
        'lead_summary_slug' => env('AI_LEAD_SUMMARY_SLUG', 'lead-summary'),
    ],

    'ol_webhook' => [
        'enabled' => (bool) env('OL_WEBHOOK_ENABLED', false),
        'endpoint' => env('OL_WEBHOOK_ENDPOINT'),
        'timeout' => (int) env('OL_WEBHOOK_TIMEOUT', 10),
        'api_key' => env('OL_WEBHOOK_API_KEY'),
        'api_key_header' => env('OL_WEBHOOK_API_KEY_HEADER', 'X-API-KEY'),
        'queue' => env('OL_WEBHOOK_QUEUE', 'ol_webhooks'),
        // Short first retries so a transient failure right after a deal is created doesn't
        // leave OL without it for minutes (payment requests read OL's copy); longer tail
        // keeps a brief OL outage from exhausting the delivery.
        'tries' => (int) env('OL_WEBHOOK_TRIES', 5),
        'backoff' => array_map('intval', explode(',', (string) env('OL_WEBHOOK_BACKOFF', '5,30,120,600,1800'))),
    ],

    /*
     * PostHog product analytics for the React/Inertia screens.
     *
     * Shipped to the browser through Inertia shared props rather than a build-time
     * env var, because two asset pipelines coexist here (Mix reads process.env.MIX_*,
     * Vite reads import.meta.env.VITE_*) and a build-time key would have to be
     * declared twice and rebuilt to rotate. The project key is a publishable
     * client-side key, so serving it in the page payload is its intended use.
     *
     * Leave POSTHOG_KEY empty to switch analytics off — that is the default, so
     * nothing is sent until someone deliberately configures it.
     */
    'posthog' => [
        'key' => env('POSTHOG_KEY'),
        'host' => env('POSTHOG_HOST', 'https://eu.i.posthog.com'),
    ],

    'ol' => [
        // Used for OL integration endpoints (e.g. Zoho Calendar sync jobs).
        // Default includes `/v1` to match frontend configuration.
        'base_url' => env('OL_BASE_URL', env('MIX_OL_BASE_URL', 'https://develop-api.hibarr.org/v1')),
        'api_key' => env('OL_API_KEY', env('MIX_OL_API_KEY')),
        'timeout' => (int) env('OL_API_TIMEOUT', 15),
        // The CRM user OL used to stamp on every new lead before routing took over (OL's own default).
        // assign_lead_owner's "overwrite if default owner" treats this user as "nobody chose this lead".
        'default_lead_owner_id' => (int) env('OL_DEFAULT_LEAD_OWNER_ID', 1),
        // Provisional HIB-1185 path; override via env when OL locks the contract.
        'payment_review_decision_path' => env(
            'OL_PAYMENT_REVIEW_DECISION_PATH',
            '/internal/payments/review-decision'
        ),
        'deal_payment_request_path' => env(
            'OL_DEAL_PAYMENT_REQUEST_PATH',
            '/internal/payments/deal-requests'
        ),
        'telephony_calls_path' => env(
            'OL_TELEPHONY_CALLS_PATH',
            '/telephony/calls'
        ),
    ],

    // APIs the browser calls directly. These keys are printed into the page
    // (App\Support\BrowserApiConfig), so never point them at the server's OL_API_KEY.
    'browser_api' => [
        'file_upload' => [
            'base_url' => env('MIX_FILE_UPLOAD_BASE_URL'),
            'api_key' => env('MIX_FILE_UPLOAD_API_KEY'),
        ],
        'agent_invitation' => [
            'base_url' => env('MIX_AGENT_INVITATION_BASE_URL'),
            'api_key' => env('MIX_AGENT_INVITATION_API_KEY'),
        ],
        'ol' => [
            'base_url' => env('MIX_OL_BASE_URL'),
            'api_key' => env('MIX_OL_API_KEY'), // falls back to the file upload key
        ],
        'ai_api_key' => env('MIX_AI_API_KEY'), // only on/off reaches the page
    ],

    'call_bridge' => [
        'base_url' => env('OL_CALL_BRIDGE_BASE_URL', env('OL_BASE_URL', 'https://develop-api.hibarr.org/v1')),
        'api_key' => env('OL_CALL_BRIDGE_API_KEY', env('OL_API_KEY')),
        'timeout' => (int) env('OL_CALL_BRIDGE_TIMEOUT', 15),
        'poll_interval' => (int) env('OL_CALL_BRIDGE_POLL_INTERVAL', 30),
        'paths' => [
            'start_call' => env('OL_CALL_BRIDGE_START_CALL_PATH', '/call-bridge/calls/start'),
            'events' => env('OL_CALL_BRIDGE_EVENTS_PATH', '/call-bridge/events'),
            'emit' => env('OL_CALL_BRIDGE_EMIT_PATH', env('OL_CALL_BRIDGE_EMIT_EVENT_PATH', '/call-bridge/emit')),
            'emit_event' => env('OL_CALL_BRIDGE_EMIT_PATH', env('OL_CALL_BRIDGE_EMIT_EVENT_PATH', '/call-bridge/emit')),
            // Registers a CRM-stored softphone recording against its OL call log.
            'emit_recording' => env('OL_CALL_BRIDGE_EMIT_RECORDING_PATH', '/call-bridge/emit/recording'),
            // SIP provider integrations: which platforms OL supports and the
            // connection defaults for one of them. `platform` keeps a
            // `{platform}` placeholder the client substitutes.
            'providers' => env('OL_CALL_BRIDGE_PROVIDERS_PATH', '/call-bridge/integrations/providers'),
            'platform' => env('OL_CALL_BRIDGE_PLATFORM_PATH', '/call-bridge/integrations/providers/{platform}'),
        ],
        // Task categories (task_category.category_name) the bridge links call
        // events to. Compared after normalising to lowercase alphanumerics, so
        // "Call Back", "call-back" and "callback" all match "call back".
        'task_categories' => ['call', 'call back'],
        // Move matching open call/callback tasks to the done column when a
        // call for their linked entity ends answered.
        'complete_tasks_on_call_end' => (bool) env('OL_CALL_BRIDGE_COMPLETE_TASKS', true),
    ],
    // Live crypto -> fiat rates for lead financial assessments (CryptoRateService).
    // Keys come from env only; fiat conversion uses the keyless ECB feed instead.
    'crypto_rates' => [
        'provider' => env('CRYPTO_RATE_PROVIDER', 'coingecko'),
        'coingecko' => [
            'api_key' => env('COINGECKO_API_KEY'),
            'base_url' => env('COINGECKO_BASE_URL', 'https://api.coingecko.com/api/v3'),
        ],
        'coinmarketcap' => [
            'api_key' => env('COINMARKETCAP_API_KEY'),
            'base_url' => env('COINMARKETCAP_BASE_URL', 'https://pro-api.coinmarketcap.com/v1'),
        ],
        'cache_seconds' => (int) env('CRYPTO_RATE_CACHE_SECONDS', 300),
    ],
];
