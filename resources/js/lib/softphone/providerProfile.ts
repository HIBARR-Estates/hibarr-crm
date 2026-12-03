import type {
    SipProviderMessages,
    SipProviderProfile,
    SoftphoneAdvancedSettings,
    SoftphoneConfig,
} from "@/Types/api/softphone";

/**
 * Used when a config arrives without a profile (an older server, or a form
 * whose provider defaults did not load). Mirrors SipProviderRegistry::
 * DEFAULT_CLIENT_PROFILE so behaviour is the same either way; the server's
 * profile always wins when present.
 */
export const GENERIC_PROVIDER_PROFILE: SipProviderProfile = {
    key: null,
    label: "your SIP provider",
    sip_domain: null,
    ice_servers: [{ urls: "stun:stun.l.google.com:19302" }],
    digest_algorithms: ["MD5"],
    identity_header: "P-Preferred-Identity",
    username_in_contact: false,
    username_header: null,
    caller_id: null,
    extra_headers: [],
    register_expires: null,
    user_agent: null,
    dial_prefix: "",
    strip_plus: false,
    messages: {
        not_registered:
            "Your phone line isn't connected to your SIP provider. Pick a line in the phone panel, then retry.",
        registration_auth_failed: "The line rejected the username or password.",
        registration_rejected: "The line rejected the registration (:status).",
        registration_timeout: "The line did not answer the registration in time.",
        transport_failed:
            "Could not connect to the WSS URL. Check the address and that the server is reachable.",
        invite_failed:
            "The call could not be placed — the request to your SIP provider failed.",
        call_status: {},
    },
};

/** The line's provider profile, filled in with generic defaults. */
export function resolveProviderProfile(
    config: Pick<SoftphoneConfig, "provider_profile" | "stun_url"> | null | undefined,
): SipProviderProfile {
    const profile = config?.provider_profile;
    if (!profile) {
        // Older payloads only carried the provider's STUN server.
        return config?.stun_url
            ? {
                  ...GENERIC_PROVIDER_PROFILE,
                  ice_servers: [
                      ...GENERIC_PROVIDER_PROFILE.ice_servers,
                      { urls: config.stun_url },
                  ],
              }
            : GENERIC_PROVIDER_PROFILE;
    }
    return {
        ...GENERIC_PROVIDER_PROFILE,
        ...profile,
        messages: {
            ...GENERIC_PROVIDER_PROFILE.messages,
            ...profile.messages,
            call_status: {
                ...GENERIC_PROVIDER_PROFILE.messages.call_status,
                ...(profile.messages?.call_status ?? {}),
            },
        },
    };
}

/**
 * Lay a line's Advanced overrides over its provider profile — the browser-side
 * twin of SipAdvancedSettings::applyToProfile, used to test an unsaved line
 * exactly the way the saved one will run.
 */
export function applyAdvancedToProfile(
    profile: SipProviderProfile,
    advanced: SoftphoneAdvancedSettings,
): SipProviderProfile {
    return {
        ...profile,
        sip_domain: advanced.sip_domain ?? profile.sip_domain,
        digest_algorithms: advanced.digest_algorithms?.length
            ? advanced.digest_algorithms
            : profile.digest_algorithms,
        identity_header:
            advanced.identity_header === undefined
                ? profile.identity_header
                : advanced.identity_header === "none"
                  ? null
                  : advanced.identity_header,
        username_in_contact:
            advanced.username_in_contact ?? profile.username_in_contact,
        username_header:
            advanced.username_header === undefined
                ? profile.username_header
                : advanced.username_header,
        ice_servers: [
            ...profile.ice_servers,
            ...(advanced.stun_servers ?? []).map((urls) => ({ urls })),
        ],
        caller_id: advanced.caller_id ?? null,
        extra_headers: advanced.extra_headers ?? [],
        register_expires: advanced.register_expires ?? null,
        user_agent: advanced.user_agent ?? null,
        dial_prefix: advanced.dial_prefix ?? "",
        strip_plus: advanced.strip_plus ?? false,
    };
}

/** The SIP username the line authenticates as. */
export function lineUsername(
    config: Pick<SoftphoneConfig, "authorization_username" | "uri">,
): string {
    // Goes into the Contact URI and a header: no whitespace/URI delimiters.
    const clean = (value: string) => value.replace(/[\s<>@;?]/g, "");
    const explicit = clean(config.authorization_username ?? "");
    if (explicit) {
        return explicit;
    }
    const withoutScheme = (config.uri ?? "").replace(/^sips?:/i, "");
    const at = withoutScheme.indexOf("@");
    return at >= 0 ? clean(withoutScheme.slice(0, at)) : "";
}

/**
 * UserAgent options that must be right from the very FIRST request.
 *
 * `contactName` is the Contact URI's user part. Providers that identify the
 * connection from it (Telnyx credential connections) need the SIP username
 * there on the first INVITE — not only on the authenticated retry — or the
 * call can be matched to the wrong connection and skip its AnchorSite routing.
 */
export function userAgentIdentityOptions(
    profile: SipProviderProfile,
    config: Pick<SoftphoneConfig, "authorization_username" | "uri">,
): { contactName?: string; userAgentString?: string } {
    const username = lineUsername(config);
    return {
        ...(profile.username_in_contact && username
            ? { contactName: username }
            : {}),
        ...(profile.user_agent ? { userAgentString: profile.user_agent } : {}),
    };
}

/**
 * Headers sip.js builds itself or that carry auth/routing; overriding them
 * breaks the dialog or the signing. Mirrors SipAdvancedSettings::
 * RESERVED_HEADERS on the server.
 */
export const RESERVED_SIP_HEADERS: ReadonlySet<string> = new Set([
    "via", "from", "to", "call-id", "cseq", "contact", "max-forwards",
    "route", "record-route", "content-length", "content-type",
    "authorization", "proxy-authorization", "www-authenticate",
    "proxy-authenticate", "require", "supported", "allow",
]);

/** RFC 3261 token characters, the same set the server accepts. */
const HEADER_NAME_PATTERN = /^[A-Za-z0-9!%*_+`'~.-]+$/;

/** null when the name can be sent, otherwise why not. */
export function headerNameProblem(name: string): "invalid" | "reserved" | null {
    const trimmed = name.trim();
    if (!HEADER_NAME_PATTERN.test(trimmed) || trimmed.length > 64) {
        return "invalid";
    }
    return RESERVED_SIP_HEADERS.has(trimmed.toLowerCase()) ? "reserved" : null;
}

/** A value must never be able to start a second SIP header. */
export function sanitizeHeaderValue(value: string): string {
    return value.replace(/[\r\n\0]+/g, " ").trim();
}

function customHeaders(
    profile: SipProviderProfile,
    scope: "invite" | "register",
): string[] {
    return profile.extra_headers
        .filter(
            (h) =>
                headerNameProblem(h.name) === null &&
                (h.on === "both" || h.on === scope),
        )
        .map((h) => `${h.name.trim()}: ${sanitizeHeaderValue(h.value)}`);
}

/** Extra headers for the first (and every) INVITE of an outbound call. */
export function inviteHeaders(
    profile: SipProviderProfile,
    config: Pick<SoftphoneConfig, "authorization_username" | "uri">,
    identityUri: string | null,
): string[] {
    const username = sanitizeHeaderValue(lineUsername(config));
    const headers: string[] = [];

    if (profile.identity_header && identityUri) {
        const callerId = profile.caller_id
            ? sanitizeHeaderValue(profile.caller_id)
            : "";
        const identity = callerId
            ? identityUri.replace(/^(sips?:)[^@]*@/i, `$1${callerId}@`)
            : sanitizeHeaderValue(identityUri);
        headers.push(`${profile.identity_header}: <${identity}>`);
    }
    // Second carrier of the connection username (used when the Contact user
    // part cannot be set by the platform in front of us).
    if (profile.username_header && username) {
        headers.push(`${profile.username_header}: ${username}`);
    }

    return [...headers, ...customHeaders(profile, "invite")];
}

/** Extra headers for REGISTER requests. */
export function registerHeaders(profile: SipProviderProfile): string[] {
    return customHeaders(profile, "register");
}

/** Apply the line's dial rules to an already cleaned-up number. */
export function applyDialRules(
    number: string,
    profile: Pick<SipProviderProfile, "dial_prefix" | "strip_plus">,
): string {
    const base = profile.strip_plus ? number.replace(/^\+/, "") : number;
    return `${profile.dial_prefix}${base}`;
}

/** One of the profile's messages, with `:status` filled in. */
export function providerMessage(
    profile: SipProviderProfile,
    key: Exclude<keyof SipProviderMessages, "call_status">,
    vars: { status?: number | string | null } = {},
): string {
    return profile.messages[key].replace(":status", String(vars.status ?? "unknown"));
}
