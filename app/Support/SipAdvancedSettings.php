<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * Per-line overrides for everything a SIP provider may need beyond its
 * registry defaults (the "Advanced" phone line modal).
 *
 * Stored as the `advanced_settings` JSON column of a softphone device. An
 * absent key means "use the provider's default"; nothing here ever holds a
 * secret, so the whole object is safe to hand to the browser.
 *
 * Keys:
 *   - `sip_domain`          domain used for dial targets and URI-less lines
 *   - `digest_realm`        extra realm the signing endpoint accepts
 *   - `digest_algorithms`   Digest algorithms the line's provider challenges with
 *   - `identity_header`     header carrying the caller identity on INVITEs
 *                           (`none` sends no header)
 *   - `caller_id`           user part of that identity (E.164 number, extension)
 *                           instead of the SIP username
 *   - `username_in_contact` put the SIP username in the Contact user part
 *   - `username_header`     header carrying the SIP username on INVITEs
 *                           (e.g. Telnyx's `X-Telnyx-Username`)
 *   - `extra_headers`       list of {name, value, on} custom SIP headers
 *   - `stun_servers`        extra STUN servers for ICE
 *   - `register_expires`    REGISTER expiry in seconds
 *   - `user_agent`          User-Agent header value
 *   - `dial_prefix`         digits put in front of every dialled number
 *   - `strip_plus`          drop the leading "+" of dialled numbers
 */
class SipAdvancedSettings
{
    public const IDENTITY_HEADERS = ['P-Preferred-Identity', 'P-Asserted-Identity', 'Remote-Party-ID', 'none'];

    public const HEADER_SCOPES = ['invite', 'register', 'both'];

    public const MAX_EXTRA_HEADERS = 10;

    /**
     * Headers sip.js builds itself or that carry authentication or routing;
     * letting a line override them would break the dialog or the signing.
     */
    public const RESERVED_HEADERS = [
        'via', 'from', 'to', 'call-id', 'cseq', 'contact', 'max-forwards',
        'route', 'record-route', 'content-length', 'content-type',
        'authorization', 'proxy-authorization', 'www-authenticate',
        'proxy-authenticate', 'require', 'supported', 'allow',
    ];

    /** @return array<string, mixed> validator rules, keyed under `advanced_settings`. */
    public static function rules(): array
    {
        $header = ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9!%*_+`\'~.-]+$/', function (string $attribute, mixed $value, \Closure $fail): void {
            if (in_array(strtolower((string) $value), self::RESERVED_HEADERS, true)) {
                $fail("The {$attribute} header is managed by the softphone and cannot be overridden.");
            }
        }];

        return [
            'advanced_settings' => ['sometimes', 'nullable', 'array'],
            'advanced_settings.sip_domain' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-:\[\]]+$/'],
            'advanced_settings.digest_realm' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-:\[\]_]+$/'],
            'advanced_settings.digest_algorithms' => ['nullable', 'array', 'max:'.count(SipProviderRegistry::SUPPORTED_DIGEST_ALGORITHMS)],
            'advanced_settings.digest_algorithms.*' => ['string', Rule::in(SipProviderRegistry::SUPPORTED_DIGEST_ALGORITHMS)],
            'advanced_settings.identity_header' => ['nullable', 'string', Rule::in(self::IDENTITY_HEADERS)],
            'advanced_settings.caller_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9+*#._\-]+$/'],
            'advanced_settings.username_in_contact' => ['nullable', 'boolean'],
            'advanced_settings.username_header' => array_merge(['nullable'], array_slice($header, 1)),
            'advanced_settings.extra_headers' => ['nullable', 'array', 'max:'.self::MAX_EXTRA_HEADERS],
            'advanced_settings.extra_headers.*.name' => array_merge(['nullable'], array_slice($header, 1)),
            // No CR/LF: a value must never be able to start a second header.
            'advanced_settings.extra_headers.*.value' => ['nullable', 'string', 'max:255', 'regex:/^[^\r\n]*$/'],
            'advanced_settings.extra_headers.*.on' => ['nullable', 'string', Rule::in(self::HEADER_SCOPES)],
            'advanced_settings.stun_servers' => ['nullable', 'array', 'max:5'],
            'advanced_settings.stun_servers.*' => ['string', 'max:255', 'regex:/^stuns?:[A-Za-z0-9.\-\[\]:]+$/i'],
            'advanced_settings.register_expires' => ['nullable', 'integer', 'min:30', 'max:3600'],
            'advanced_settings.user_agent' => ['nullable', 'string', 'max:120', 'regex:/^[^\r\n]*$/'],
            'advanced_settings.dial_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+*#]*$/'],
            'advanced_settings.strip_plus' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Drop blank values so a stored line only holds what the admin changed.
     * Returns null when nothing is left (the line uses pure provider defaults).
     *
     * @param  array<string, mixed>|null  $input
     * @return array<string, mixed>|null
     */
    public static function normalize(?array $input): ?array
    {
        if ($input === null) {
            return null;
        }

        $out = [];

        foreach (['sip_domain', 'digest_realm', 'caller_id', 'username_header', 'user_agent', 'dial_prefix'] as $key) {
            $value = trim((string) ($input[$key] ?? ''));
            if ($value !== '') {
                $out[$key] = $value;
            }
        }

        if (! empty($input['identity_header'])) {
            $out['identity_header'] = (string) $input['identity_header'];
        }

        foreach (['username_in_contact', 'strip_plus'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $out[$key] = (bool) $input[$key];
            }
        }

        if (! empty($input['register_expires'])) {
            $out['register_expires'] = (int) $input['register_expires'];
        }

        if (! empty($input['digest_algorithms'])) {
            $out['digest_algorithms'] = array_values(array_unique(array_map('strtoupper', $input['digest_algorithms'])));
        }

        if (! empty($input['stun_servers'])) {
            $out['stun_servers'] = array_values(array_unique(array_map('trim', $input['stun_servers'])));
        }

        $headers = [];
        foreach ($input['extra_headers'] ?? [] as $header) {
            $name = trim((string) ($header['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $headers[] = [
                'name' => $name,
                'value' => trim((string) ($header['value'] ?? '')),
                'on' => $header['on'] ?? 'invite',
            ];
        }
        if ($headers !== []) {
            $out['extra_headers'] = $headers;
        }

        return $out === [] ? null : $out;
    }

    /**
     * Lay a line's overrides over the provider's client profile.
     *
     * @param  array<string, mixed>  $profile  SipProviderRegistry::clientProfile()
     * @param  array<string, mixed>|null  $advanced
     * @return array<string, mixed>
     */
    public static function applyToProfile(array $profile, ?array $advanced): array
    {
        $advanced ??= [];

        if (isset($advanced['sip_domain'])) {
            $profile['sip_domain'] = $advanced['sip_domain'];
        }
        if (isset($advanced['digest_algorithms'])) {
            $profile['digest_algorithms'] = array_values(array_intersect(
                $advanced['digest_algorithms'],
                SipProviderRegistry::SUPPORTED_DIGEST_ALGORITHMS,
            ));
        }
        if (isset($advanced['identity_header'])) {
            $profile['identity_header'] = $advanced['identity_header'] === 'none' ? null : $advanced['identity_header'];
        }
        if (isset($advanced['username_in_contact'])) {
            $profile['username_in_contact'] = (bool) $advanced['username_in_contact'];
        }
        if (array_key_exists('username_header', $advanced)) {
            $profile['username_header'] = $advanced['username_header'];
        }
        foreach ($advanced['stun_servers'] ?? [] as $stun) {
            $profile['ice_servers'][] = ['urls' => $stun];
        }

        $profile['caller_id'] = $advanced['caller_id'] ?? null;
        $profile['extra_headers'] = $advanced['extra_headers'] ?? [];
        $profile['register_expires'] = $advanced['register_expires'] ?? null;
        $profile['user_agent'] = $advanced['user_agent'] ?? null;
        $profile['dial_prefix'] = $advanced['dial_prefix'] ?? '';
        $profile['strip_plus'] = (bool) ($advanced['strip_plus'] ?? false);

        return $profile;
    }
}
