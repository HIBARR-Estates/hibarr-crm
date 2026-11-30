<?php

namespace App\Services\CallBridge;

use App\Support\SipProviderRegistry;
use Illuminate\Support\Facades\Log;

/**
 * Which SIP platforms this CRM offers, and the connection defaults of each.
 *
 * OL is the source of truth (`GET /call-bridge/integrations/providers` and
 * `.../providers/{platform}`); the local SipProviderRegistry is the fallback
 * when the bridge is not configured or OL cannot be reached. Both the
 * integrations API (the settings form's dropdown) and the line save path read
 * through here, so the platform list an admin picks from and the endpoint a
 * line is stored with always come from the same place.
 */
class SipPlatformResolver
{
    public function __construct(private readonly CallBridgeClient $client)
    {
    }

    /**
     * Supported platforms: OL when it answers, the local registry otherwise.
     *
     * Only platforms the registry knows are advertised: the registry carries
     * the browser softphone's per-provider behaviour (wording, Digest
     * algorithms) and is what the line save validates against, so a platform
     * OL lists but this build does not know would be offered by the form and
     * then refused on save.
     *
     * @return list<string>
     */
    public function providers(): array
    {
        $client = $this->bridge();

        if ($client !== null) {
            try {
                $supported = array_values(array_intersect(
                    $client->fetchSipProviders(),
                    SipProviderRegistry::names(),
                ));

                if ($supported !== []) {
                    return $supported;
                }
            } catch (\Throwable $e) {
                Log::warning('SipPlatformResolver: OL provider list unavailable; serving the local registry.', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return SipProviderRegistry::names();
    }

    /**
     * Connection defaults for one platform: OL when it answers, the local
     * registry otherwise. Null means the platform is unknown to both.
     *
     * @return array{wss: string, sipUriFormat: string}|null
     */
    public function defaults(?string $platform): ?array
    {
        if ($platform === null || $platform === '') {
            return null;
        }

        $client = $this->bridge();

        if ($client !== null) {
            try {
                $defaults = $client->fetchSipPlatformDefaults($platform);

                if ($defaults !== null) {
                    return $defaults;
                }
            } catch (\Throwable $e) {
                Log::warning('SipPlatformResolver: OL platform defaults unavailable; serving the local registry.', [
                    'platform' => $platform,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $local = SipProviderRegistry::defaults($platform);

        return $local === null ? null : ['wss' => $local['wss'], 'sipUriFormat' => $local['sipUriFormat']];
    }

    /** The OL call bridge connection, when it is configured at all. */
    private function bridge(): ?CallBridgeClient
    {
        return $this->client->configured() ? $this->client : null;
    }
}
