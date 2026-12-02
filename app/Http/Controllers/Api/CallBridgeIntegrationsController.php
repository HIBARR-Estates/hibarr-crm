<?php

namespace App\Http\Controllers\Api;

use App\Services\CallBridge\SipPlatformResolver;
use App\Support\FeatureFlags;
use App\Support\SipProviderRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Http\Request;

/**
 * CallBridge SIP Provider Integrations API
 *
 * Endpoints:
 *   GET /api/v1/call-bridge/integrations/providers
 *   GET /api/v1/call-bridge/integrations/providers/{platform}
 *
 * OL is the source of truth for the supported SIP platforms — it exposes the
 * same contract at `/v1/call-bridge/integrations/providers` behind an
 * `x-api-key` header. The CRM reads it through the configured call bridge
 * connection (config `services.call_bridge.*`) and re-exposes it here for the
 * browser (session cookie) and services (API token), so no key ever reaches
 * client code. When the bridge is not configured, or OL cannot be reached,
 * the local SipProviderRegistry is served instead so the settings form keeps
 * working.
 *
 * Feature flag: callbridge.integrations gates the entire CallBridge domain.
 * Authentication is handled by the api.token.or.session middleware on the routes.
 */
class CallBridgeIntegrationsController extends Controller
{
    /**
     * GET /api/v1/call-bridge/integrations/providers
     *
     * Returns the list of supported CallBridge SIP providers.
     *
     * Response 200:
     * {
     *   "status": "success",
     *   "data": {
     *     "providers": ["sipgate", "telnyx", "3cx", "voximplant"]
     *   }
     * }
     *
     * Response 404 if callbridge.integrations feature flag is disabled.
     */
    public function providers(Request $request): JsonResponse
    {
        // Gate the entire CallBridge domain behind the feature flag
        if (! FeatureFlags::enabled('callbridge.integrations')) {
            abort(404, 'CallBridge integrations feature flag is disabled.');
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'providers' => $this->resolver()->providers(),
            ],
        ]);
    }

    /**
     * GET /api/v1/call-bridge/integrations/providers/{platform}
     *
     * Returns SIP connection defaults for the given platform.
     *
     * Path param:
     *   platform - One of the values returned by /providers
     *
     * Response 200:
     * {
     *   "status": "success",
     *   "data": {
     *     "wss": "wss://sip.sipgate.de",
     *     "sipUriFormat": "sip:{username}@sipgate.de"
     *   }
     * }
     *
     * Error responses:
     *   400 — unknown platform (rejected by OL, or unknown to the local
     *         registry when OL is unavailable)
     *   401 — missing credentials
     *   403 — API key not permitted / OIDC caller lacks permission
     */
    public function platform(Request $request, string $platform): JsonResponse
    {
        // Gate the entire CallBridge domain behind the feature flag
        if (! FeatureFlags::enabled('callbridge.integrations')) {
            abort(404, 'CallBridge integrations feature flag is disabled.');
        }

        $defaults = $this->resolver()->defaults($platform);

        if ($defaults === null) {
            abort(400, "Invalid platform: {$platform}.");
        }

        // How this CRM's softphone behaves for the platform (wording, ICE,
        // Digest algorithms), so the settings form can test an unsaved line
        // the same way a saved one runs. Always the local registry: OL does
        // not know about the browser client.
        if (SipProviderRegistry::supports($platform)) {
            $defaults['profile'] = SipProviderRegistry::clientProfile($platform);
        }

        return response()->json([
            'status' => 'success',
            'data' => $defaults,
        ]);
    }

    private function resolver(): SipPlatformResolver
    {
        return app(SipPlatformResolver::class);
    }
}
