/** Agent-facing messages a provider may word its own way. */
export interface SipProviderMessages {
    not_registered: string;
    registration_auth_failed: string;
    /** `:status` is replaced with the SIP status code. */
    registration_rejected: string;
    registration_timeout: string;
    transport_failed: string;
    invite_failed: string;
    /** Overrides for a call's negative final response, keyed by SIP status. */
    call_status: Record<string, string>;
}

/**
 * How the softphone behaves for one SIP provider (SipProviderRegistry::
 * clientProfile). Server-owned so a new provider is a registry entry.
 */
export interface SipProviderProfile {
    /** Registry key (e.g. "sipgate"), null for an unknown provider. */
    key: string | null;
    /** Name shown to agents in messages. */
    label: string;
    /** SIP domain used when the line's URI has none. */
    sip_domain: string | null;
    ice_servers: Array<{ urls: string }>;
    /** Digest algorithms the server signs for (e.g. ["MD5"]). */
    digest_algorithms: string[];
    /** Header carrying the line's URI on outgoing INVITEs, or null for none. */
    identity_header: string | null;
    /** Send the SIP username as the Contact user part (first request on). */
    username_in_contact: boolean;
    /** Header carrying the SIP username on INVITEs (e.g. X-Telnyx-Username). */
    username_header: string | null;
    /** User part of the identity header instead of the SIP username. */
    caller_id: string | null;
    /** Custom SIP headers from the line's Advanced settings. */
    extra_headers: SipExtraHeader[];
    /** REGISTER expiry in seconds; null keeps the SIP library default. */
    register_expires: number | null;
    user_agent: string | null;
    /** Digits put in front of every dialled number. */
    dial_prefix: string;
    /** Drop the leading "+" of dialled numbers. */
    strip_plus: boolean;
    messages: SipProviderMessages;
}

export type SipHeaderScope = "invite" | "register" | "both";

export interface SipExtraHeader {
    name: string;
    value: string;
    on: SipHeaderScope;
}

/**
 * Per-line overrides of the provider defaults (the Advanced phone line modal;
 * SipAdvancedSettings on the server). A missing key means "provider default".
 */
export interface SoftphoneAdvancedSettings {
    sip_domain?: string;
    digest_realm?: string;
    digest_algorithms?: string[];
    identity_header?: string;
    caller_id?: string;
    username_in_contact?: boolean;
    username_header?: string;
    extra_headers?: SipExtraHeader[];
    stun_servers?: string[];
    register_expires?: number;
    user_agent?: string;
    dial_prefix?: string;
    strip_plus?: boolean;
}

/** WebRTC config for one device/line (from its credentials). */
export interface SoftphoneConfig {
    /** Saved line id, used by server-side SIP Digest challenge signing. */
    id?: number;
    wss_url: string;
    uri: string;
    authorization_username: string | null;
    /** Absent for saved lines (server signs SIP Digest challenges instead). */
    authorization_password?: string;
    /** Deprecated fallback; saved lines use `auth_mode: "challenge"`. */
    authorization_ha1?: string;
    /** "challenge" = server signs 401/407 SIP Digest challenges without exposing secrets. */
    auth_mode?: "challenge" | "password" | "ha1";
    display_name: string | null;
    provider?: string | null;
    stun_url?: string | null;
    max_concurrent_calls?: number;
    /** Provider behaviour and wording; generic defaults when absent. */
    provider_profile?: SipProviderProfile | null;
}

/** A device/line as listed for the picker + settings (no secrets). */
export interface SoftphoneDeviceSummary {
    id: number;
    label: string;
    is_default: boolean;
    /** false = disabled: no credentials, cannot place or receive calls. */
    is_active?: boolean;
    /** Maximum concurrent calls allowed on this line (defaults to 2). */
    max_concurrent_calls?: number;
    provider?: string | null;
    phone_number?: string | null;
}

export interface SoftphoneDevicesResponse {
    status: "success" | "fail";
    message?: string | null;
    data?: {
        devices: SoftphoneDeviceSummary[];
        /** Platforms this CRM can create lines for (local fallback list). */
        providers?: string[];
    };
}

/** Connection settings for the admin edit form (never includes the password). */
export interface SoftphoneDeviceDetails extends SoftphoneDeviceSummary {
    /** SIP platform the line belongs to (e.g. sipgate), when known. */
    provider: string | null;
    wss_url: string;
    uri: string;
    authorization_username: string | null;
    display_name: string | null;
    has_password: boolean;
    max_concurrent_calls?: number;
    advanced_settings?: SoftphoneAdvancedSettings | null;
}

/** Full credentials for one device so the browser can register it. */
export interface SoftphoneDeviceCredentials extends SoftphoneConfig {
    id: number;
    label: string;
    /** SIP platform the line belongs to (e.g. sipgate), when known. */
    provider: string | null;
    max_concurrent_calls?: number;
}

export interface SoftphoneDeviceCredentialsResponse {
    status: "success" | "fail";
    message?: string | null;
    data?: SoftphoneDeviceCredentials;
}

export type SoftphoneRegistrationState =
    | "idle"
    | "registering"
    | "registered"
    | "unregistered"
    | "failed";

export type SoftphoneCallPhase =
    | "outbound"
    | "inbound"
    | "active"
    | "ended";

/**
 * Where the call is in its lifecycle, for the UI to narrate.
 *
 * Independent of `phase`, which only records *whose* call it is (direction)
 * and whether it is established (used for recording + timeline logging):
 *
 *   calling    — INVITE sent, no response from the callee yet
 *   ringing    — inbound: ringing us / outbound: callee's phone is ringing
 *   connecting — answered (200 OK), media path (ICE/DTLS) still negotiating
 *   connected  — media is flowing both ways; the call timer runs from here
 *   ended      — the session terminated (the call object is dropped then)
 */
export type SoftphoneCallStage =
    | "calling"
    | "ringing"
    | "connecting"
    | "connected"
    | "ended";

export interface SoftphoneCall {
    id: string;
    direction: "outbound" | "inbound";
    /** Remote party (number or sip identity) as best we know it. */
    peer: string;
    phase: SoftphoneCallPhase;
    /** Lifecycle stage, for the status line ("Calling…", "Connected"). */
    stage: SoftphoneCallStage;
    /** Lead the caller already knew about, when the entry point had one. */
    context: SoftphoneCallContext | null;
    /** Epoch ms once the call is established (answered); null before. */
    answeredAt: number | null;
    /** Epoch ms once media actually flows (ICE connected); null before. */
    connectedAt: number | null;
    muted: boolean;
    onHold: boolean;
}

export type SoftphoneConnectionQuality =
    | "good"
    | "unstable"
    | "poor"
    | "unknown";

/**
 * What the caller already knew about who they are dialling.
 *
 * Only passed by entry points that have the lead in hand (a task's quick-action,
 * a phone shown next to a lead). A click-to-call from an arbitrary screen passes
 * nothing — that call then carries just the number.
 */
export interface SoftphoneCallContext {
    leadId: number | null;
    leadName?: string | null;
    entityType?: "lead" | "deal" | null;
    entityId?: number | null;
}

/** Terminal outcome for a call that just ended (maps directly to Calls page outcomes). */
export type SoftphoneCallEndReason =
    | "completed"
    | "missed"
    | "declined"
    | "busy"
    | "voicemail"
    | "failed"
    | "answered_elsewhere";

/** Snapshot emitted whenever any SIP call ends so the dock always logs its final status. */
export interface SoftphoneEndedCall {
    callId: string;
    peer: string;
    direction: "outbound" | "inbound";
    stage: SoftphoneCallStage;
    wasAnswered: boolean;
    answeredAt: number | null;
    endedAt: number;
    endedByUser: boolean;
    reason: SoftphoneCallEndReason;
    failureCode: SoftphoneCallFailureCode | null;
    failureMessage: string | null;
    context: SoftphoneCallContext | null;
}

/** Why a call ended before it ever connected. */
export type SoftphoneCallFailureCode =
    | "busy"
    | "declined"
    | "unreachable"
    | "no-answer"
    | "not-found"
    | "cancelled"
    | "media"
    | "terminated"
    | "answered_elsewhere"
    | "disconnected"
    | "connection_failed"
    | "unknown";

/**
 * A failed call, kept in state after the session is torn down so the dock can
 * explain what happened instead of vanishing silently. Dismissed by the agent,
 * or automatically after a while.
 */
export interface SoftphoneCallFailure {
    code: SoftphoneCallFailureCode;
    /** Agent-facing sentence, e.g. "The line is busy." */
    reason: string;
    peer: string;
    direction: "outbound" | "inbound";
    /** Kept so "Try again" redials the same number with the same context. */
    context: SoftphoneCallContext | null;
    /** SIP Call-ID of the failed call, shared with every other agent's leg of it. */
    callId?: string;
}

/** A second inbound call that arrived while this agent was on a call. */
export interface SoftphoneWaitingCall {
    /** SIP Call-ID, shared with every other agent's leg of the call. */
    id: string;
    peer: string;
    /** Epoch ms it started waiting. */
    receivedAt: number;
}

export interface SoftphoneState {
    registration: SoftphoneRegistrationState;
    registrationError: string | null;
    call: SoftphoneCall | null;
    /** A call waiting behind the current one; null when none is. */
    waitingCall: SoftphoneWaitingCall | null;
    /** Set when a call ends without connecting; cleared by the dock. */
    callFailure: SoftphoneCallFailure | null;
    /** Set whenever any live call ends (answered, missed, failed, declined, busy). */
    lastEndedCall?: SoftphoneEndedCall | null;
    /** Last error raised by a call attempt, cleared on a successful sale. */
    lastCallError: string | null;
    /** Rough audio/connection quality while a call is active. */
    quality: SoftphoneConnectionQuality;
}

export type SoftphoneMicProfile =
    | "clear"
    | "multi_speaker_room"
    | "pstn_call"
    | "raw";

export type SoftphoneAudioCodec = "opus" | "g722" | "pcmu" | "pcma";

/**
 * Call audio an admin sets for every call (SoftphoneAudioSettings on the
 * server): microphone capture + processing, and the codec offer order.
 */
export interface SoftphoneAudioSettings {
    mic_profile: SoftphoneMicProfile;
    /** Manual pre-amp multiplier, 0.5 to 20. */
    mic_gain: number;
    rnnoise: boolean;
    echo_cancellation: boolean;
    noise_suppression: boolean;
    auto_gain_control: boolean;
    /** Codecs in the order the SDP offers them. */
    codec_order: SoftphoneAudioCodec[];
}

export type SoftphoneAudioSettingKey = keyof SoftphoneAudioSettings;

/** Only the keys an admin overrode; the rest inherit. */
export type SoftphoneAudioOverrides = Partial<SoftphoneAudioSettings>;

/** Where an effective value comes from. */
export type SoftphoneAudioSource = "default" | "all_lines" | "line";

export interface SoftphoneAudioResolved {
    settings: SoftphoneAudioSettings;
    sources: Record<SoftphoneAudioSettingKey, SoftphoneAudioSource>;
}

export interface SoftphoneAudioLine {
    id: number;
    label: string;
    is_active: boolean;
    /** Null when the line follows "all lines". */
    overrides: SoftphoneAudioOverrides | null;
    effective: SoftphoneAudioResolved;
}

/** Everything the Audio settings tab shows. */
export interface SoftphoneAudioConfigsPayload {
    defaults: SoftphoneAudioSettings;
    all_lines: {
        overrides: SoftphoneAudioOverrides;
        effective: SoftphoneAudioResolved;
    };
    lines: SoftphoneAudioLine[];
}

export interface SoftphoneAudioConfigsResponse {
    status: "success" | "fail";
    data: SoftphoneAudioConfigsPayload;
}

/** Effective audio for the one line a call is about to use. */
export interface SoftphoneAudioConfigResponse {
    status: "success" | "fail";
    data: SoftphoneAudioResolved;
}
