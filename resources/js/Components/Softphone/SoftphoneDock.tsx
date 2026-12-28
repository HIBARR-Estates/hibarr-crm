import { playFallbackVoiceMessage } from "./playFallbackVoiceMessage";
import { useTranslation } from "react-i18next";
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from "react";
import { Bell, BellOff, ExternalLink, Minus, Phone, PhoneForwarded, PhoneIncoming, PhoneOff, UserPlus, X } from "lucide-react";
import useSoftphone from "@/Hooks/useSoftphone";
import useCallSounds from "@/Hooks/useCallSounds";
import axios from "axios";
import { Link, usePage } from "@inertiajs/react";
import { softphone } from "@/lib/softphone/SoftphoneClient";
import SaveLeadModal from "@/Features/Leads/SaveLead/SaveLeadModal";
import SoftphoneMicDiagnostics from "./SoftphoneMicDiagnostics";
import {
    savePendingRecording,
    getPendingRecordings,
    removePendingRecording,
    uploadRecordingWithRetries,
    type PendingRecording,
} from "@/lib/softphone/recordingUploadQueue";
import "./SoftphoneDock.css";
import type {
    SoftphoneCall,
    SoftphoneCallEndReason,
    SoftphoneCallFailure,
    SoftphoneCallPhase,
    SoftphoneCallStage,
    SoftphoneDeviceSummary,
    SoftphoneRegistrationState,
} from "@/Types/api/softphone";

/** How often to re-check the caller's number and rotation state while ringing. */
const LEAD_MATCH_POLL_MS = 3000;

type MatchedLead = {
    id: number;
    name: string;
    url: string;
};

type RotationUser = {
    id: number;
    name: string;
    role: "owner" | "pool" | "default_fallback" | "admin_fallback";
    priority?: number;
};

type CallRouting = {
    matched: boolean;
    match_count?: number;
    lead_id: number | null;
    owner_id: number | null;
    owner_name?: string | null;
    name: string | null;
    url: string | null;
    route: "owner" | "pool" | "all" | null;
    can_ring: boolean;
    pool_user_ids: number[];
    rotation_users?: RotationUser[];
    /** Server-held position in `rotation_users`; equal to its length once the rotation is exhausted. */
    rotation_index?: number;
    /** Seconds left in the current rotation step, by the server clock. */
    slot_remaining_seconds?: number;
    /** The line is at its concurrent-call limit, so this call rings nobody. */
    capacity_reached?: boolean;
    passed_user_ids?: number[];
    fallback_seconds: number;
    fallback_voice_message?: {
        enabled: boolean;
        url?: string | null;
        text?: string | null;
        repeat_count: number;
    };
    user_can_receive_calls?: boolean;
    current_user_id: number | null;
    call_status?: "answered" | "ended" | null;
    answered_by_user_id?: number | null;
};

import type { CallRecordingItem } from "./dock/types";
import { STATUS_DOT, STAGE_LABEL } from "./dock/types";
import { formatDuration, initialsOf, useElapsed } from "./dock/utils";
import CallIdentity from "./dock/components/CallIdentity";
import CallStateBadge from "./dock/components/CallStateBadge";
import CallWaitingBanner from "./dock/components/CallWaitingBanner";
import CallFailedNotice from "./dock/components/CallFailedNotice";
import MinimizedCallBar from "./dock/components/MinimizedCallBar";
import { readCallMinimized, saveCallMinimized } from "./dock/callViewPreference";
import { publishIncomingCall } from "./dock/incomingCallBridge";
import { useTd } from "@/Hooks/useDynamicTranslation";

/**
 * POST a softphone call event, retrying transient failures (no response,
 * 429, 5xx) with backoff. Send an `event_id` so a retry whose first attempt
 * reached the server is logged only once. Gives up quietly after the last
 * attempt or on a 4xx, which a retry cannot fix.
 */
async function postCallEventWithRetry(payload: Record<string, unknown>, attempts = 4): Promise<void> {
    for (let attempt = 1; ; attempt++) {
        try {
            await axios.post(route("telephony.softphone.events.store"), payload);
            return;
        } catch (error) {
            const status = axios.isAxiosError(error) ? error.response?.status : undefined;
            const transient = status === undefined || status === 429 || status >= 500;
            if (!transient || attempt >= attempts) {
                return;
            }
            await new Promise((resolve) => window.setTimeout(resolve, 1000 * 2 ** (attempt - 1)));
        }
    }
}

/**
 * Call-control widget for the in-browser softphone (sipgate Neo via SIP.js).
 * No dialer — calls are originated by click-to-call elsewhere; this surface
 * auto-opens while a call is ringing/active and shows answer/decline or
 * mute/hold/hangup. Audio is browser ↔ sipgate; the CRM timeline is driven
 * by the OL call-bridge poll and is unaffected here.
 *
 * `liveCallInDock={false}` leaves the controls of a running call to the
 * caller (the agent workspace shows them in its dock pill); everything else,
 * including ringing, recording and lead matching, still runs here.
 * `incomingInDock={false}` does the same for a call that is ringing in: the
 * caller draws it from `incomingCallBridge`, which this component feeds.
 */
export default function SoftphoneDock({
    liveCallInDock = true,
    incomingInDock = false,
}: { liveCallInDock?: boolean; incomingInDock?: boolean } = {}) {
    const { td } = useTd();
    const { t } = useTranslation();
    const { props } = usePage();
    const isAdmin = (props.auth?.user?.roles ?? []).some(
        (role: { name?: string }) => role?.name === "admin",
    );
    const canRecord =
        isAdmin ||
        ["all", "added"].includes(
            props.auth?.permissions?.make_softphone_calls as string,
        );
    const appEnv = String((props as { appEnv?: string }).appEnv ?? "").toLowerCase();
    const isProduction =
        appEnv === "production" ||
        appEnv === "staging" ||
        appEnv === "prod";
    const isDevEnv =
        !isProduction &&
        (appEnv === "local" ||
            appEnv === "development" ||
            appEnv === "testing" ||
            appEnv === "codecanyon" ||
            (typeof import.meta !== "undefined" && Boolean(import.meta.env?.DEV)) ||
            (typeof window !== "undefined" &&
                (window.location.hostname === "localhost" ||
                    window.location.hostname === "127.0.0.1" ||
                    window.location.hostname.endsWith(".test") ||
                    window.location.hostname.endsWith(".local"))));
    const {
        isEnabled,
        state,
        devices,
        activeDevice,
        activeDeviceId,
        setActiveDevice,
        attachRemoteAudio,
        call,
        answer,
        reject,
        hangup,
        answerWaiting,
        dismissWaiting,
        setMuted,
        setHold,
        isActiveTab,
        clearCallFailure,
    } = useSoftphone();

    const [pinnedOpen, setPinnedOpen] = useState(false);
    const [position, setPosition] = useState(() => {
        try {
            const raw = window.localStorage.getItem("softphone.dock.position");
            if (raw) {
                const v = JSON.parse(raw) as { right: number; bottom: number };
                if (v && Number.isFinite(v.right) && Number.isFinite(v.bottom)) {
                    return v;
                }
            }
        } catch {
            // ignore
        }
        return { right: 20, bottom: 20 };
    });
    const dragRef = useRef<{ x: number; y: number; position: { right: number; bottom: number } } | null>(null);
    const activeCall = state.call;
    const activeCallId = activeCall?.id ?? null;
    const [callMinimized, setCallMinimized] = useState(readCallMinimized);
    // Whichever button switches the view: "minimise" in the popup, "open" in the bar.
    const callViewToggleRef = useRef<HTMLButtonElement | null>(null);
    const moveFocusToToggleRef = useRef(false);
    // Each call opens the way the agent last left it, also when that was in another tab.
    useEffect(() => {
        if (activeCallId !== null) setCallMinimized(readCallMinimized());
    }, [activeCallId]);
    const changeCallView = (minimized: boolean) => {
        moveFocusToToggleRef.current = true;
        setCallMinimized(minimized);
        saveCallMinimized(minimized);
    };
    // The clicked button is gone after the switch: keep keyboard focus on its counterpart.
    useLayoutEffect(() => {
        if (!moveFocusToToggleRef.current) return;
        moveFocusToToggleRef.current = false;
        callViewToggleRef.current?.focus();
    }, [callMinimized]);
    const remoteAudioRef = useRef<HTMLAudioElement | null>(null);
    // Stable ref callback: an inline arrow would be re-run on every render, detaching/reattaching the audio element (and resetting playback).
    const remoteAudioCallback = useCallback(
        (node: HTMLAudioElement | null) => {
            remoteAudioRef.current = node;
            attachRemoteAudio(node);
        },
        [attachRemoteAudio],
    );
    const recordChunksRef = useRef<Blob[]>([]);
    const recordContextRef = useRef<AudioContext | null>(null);
    const recordStreamRef = useRef<MediaStream | null>(null);
    const recordMicStreamRef = useRef<MediaStream | null>(null);
    const recordStartedAtRef = useRef<number | null>(null);
    const recordRecorderRef = useRef<MediaRecorder | null>(null);
    const [recordingUploading, setRecordingUploading] = useState(false);
    const [recordingUploadAttempt, setRecordingUploadAttempt] = useState<{ current: number; max: number } | null>(null);
    const [failedRecordings, setFailedRecordings] = useState<PendingRecording[]>([]);
    const [isRetryingUpload, setIsRetryingUpload] = useState(false);
    const [lastRecordingUrl, setLastRecordingUrl] = useState<string | null>(null);
    const [recordings, setRecordings] = useState<CallRecordingItem[]>([]);
    const [matchedLeadState, setMatchedLead] = useState<MatchedLead | null>(null);
    const [matchCountState, setMatchCount] = useState<number | null>(null);
    const [inboundRouteState, setInboundRoute] = useState<CallRouting | null>(null);
    /** The call the lead/route lookup above belongs to. */
    const [lookupCallId, setLookupCallId] = useState<string | null>(null);
    // The lookup results belong to one call. A waiting call promoted straight
    // after the last one ended can render without an empty call in between;
    // until its own lookup lands, the previous call's lead and route must not
    // be shown or logged against it. With no call (the ended-call notices),
    // the last lookup stays readable.
    const lookupIsForOtherCall = activeCall !== null && lookupCallId !== activeCall.id;
    const matchedLead = lookupIsForOtherCall ? null : matchedLeadState;
    const matchCount = lookupIsForOtherCall ? null : matchCountState;
    const inboundRoute = lookupIsForOtherCall ? null : inboundRouteState;
    const [routingMode, setRoutingMode] = useState<"owner" | "pool" | "all">("all");
    const [rotationIndex, setRotationIndex] = useState(0);
    const [passedCallId, setPassedCallId] = useState<string | null>(null);
    const [isRingingMuted, setIsRingingMuted] = useState(false);
    const [unmatchedPromptPhone, setUnmatchedPromptPhone] = useState<string | null>(null);
    const [lastInboundPhone, setLastInboundPhone] = useState<string | null>(null);
    const [inboundNoticeDetails, setInboundNoticeDetails] = useState<{
        isAnsweredElsewhere: boolean;
        answeredByUserId: number | null;
    } | null>(null);
    const fallbackRef = useRef<ReturnType<typeof setTimeout> | null>(null);
    /**
     * Where the server says the call is in its rotation. Every agent's browser
     * follows this instead of counting on its own, so a browser that joins
     * late or misses a poll still agrees with the others on who rings now.
     */
    const serverSlotRef = useRef<{ index: number; deadline: number } | null>(null);
    const followServerRotation = useCallback((data: CallRouting | null) => {
        if (typeof data?.rotation_index !== "number") {
            return;
        }
        const index = data.rotation_index;
        serverSlotRef.current = {
            index,
            deadline:
                Date.now() +
                (data.slot_remaining_seconds ?? data.fallback_seconds) * 1000,
        };
        // Never step back: the local timer may reach the next step a moment
        // before the server reports it.
        setRotationIndex((prev) => Math.max(prev, index));
    }, []);
    const routeInitializedCallIdRef = useRef<string | null>(null);
    // Guards against double-logging when Answer is clicked in the dock while the island alert for the same call is also on screen.
    const inboundLoggedRef = useRef<string | null>(null);

    const isOnCallList = Boolean((props.auth?.user as any)?.is_on_call_list ?? false);
    const [canReceiveCalls, setCanReceiveCalls] = useState<boolean>(() => {
        return (props.auth?.user as any)?.can_receive_calls ?? true;
    });
    const lastToggledAtRef = useRef<number>(0);
    const [togglingReceiveCalls, setTogglingReceiveCalls] = useState(false);
    const [isPlayingVoiceMessage, setIsPlayingVoiceMessage] = useState(false);
    const [voiceMessageStatus, setVoiceMessageStatus] = useState<string | null>(null);

    useEffect(() => {
        if (typeof inboundRoute?.user_can_receive_calls === "boolean") {
            const isRecentToggle = Date.now() - lastToggledAtRef.current < 5000;
            if (!isRecentToggle) {
                setCanReceiveCalls(inboundRoute.user_can_receive_calls);
            }
        }
    }, [inboundRoute?.user_can_receive_calls]);

    useEffect(() => {
        const onAvailabilityChanged = (event: Event) => {
            const ce = event as CustomEvent<{ can_receive_calls: boolean }>;
            if (typeof ce.detail?.can_receive_calls === "boolean") {
                lastToggledAtRef.current = Date.now();
                setCanReceiveCalls(ce.detail.can_receive_calls);
                setInboundRoute((prev) => (prev ? { ...prev, user_can_receive_calls: ce.detail.can_receive_calls } : prev));
            }
        };
        window.addEventListener("softphone:availability-changed", onAvailabilityChanged);
        return () => window.removeEventListener("softphone:availability-changed", onAvailabilityChanged);
    }, []);

    const handleToggleReceiveCalls = async () => {
        const nextVal = !canReceiveCalls;
        lastToggledAtRef.current = Date.now();
        setCanReceiveCalls(nextVal);
        setInboundRoute((prev) => (prev ? { ...prev, user_can_receive_calls: nextVal } : prev));
        setTogglingReceiveCalls(true);
        try {
            await axios.post(
                route("telephony.softphone.toggle-receive-calls"),
                { can_receive_calls: nextVal },
                { headers: { Accept: "application/json" } },
            );
            if (props.auth?.user) {
                (props.auth.user as any).can_receive_calls = nextVal;
            }
            window.dispatchEvent(
                new CustomEvent("softphone:availability-changed", {
                    detail: { can_receive_calls: nextVal },
                }),
            );
        } catch {
            // rollback on failure
            lastToggledAtRef.current = 0;
            setCanReceiveCalls(!nextVal);
            setInboundRoute((prev) => (prev ? { ...prev, user_can_receive_calls: !nextVal } : prev));
        } finally {
            setTogglingReceiveCalls(false);
        }
    };

    const currentUserId = Number(
        props.auth?.user?.id ?? inboundRoute?.current_user_id ?? -1,
    );

    /** Ordered rotation sequence of active users (lead owner first if present, then pool agents by priority). */
    const rotationUsers = useMemo<RotationUser[]>(() => {
        if (!inboundRoute) return [];
        if (Array.isArray(inboundRoute.rotation_users)) {
            return inboundRoute.rotation_users;
        }
        const list: RotationUser[] = [];
        if (inboundRoute.owner_id != null) {
            list.push({
                id: Number(inboundRoute.owner_id),
                name: inboundRoute.owner_name || `User #${inboundRoute.owner_id}`,
                role: "owner",
            });
        }
        for (const uid of inboundRoute.pool_user_ids ?? []) {
            if (Number(uid) !== Number(inboundRoute.owner_id ?? -1)) {
                list.push({
                    id: Number(uid),
                    name: `User #${uid}`,
                    role: "pool",
                });
            }
        }
        return list;
    }, [inboundRoute]);

    const passedUserIds = inboundRoute?.passed_user_ids ?? [];

    /** True only when the call has actually rotated past at least one earlier user in the sequence. */
    const isForwarded =
        activeCall?.direction === "inbound" &&
        rotationIndex > 0 &&
        rotationUsers.length > 0;

    /** The user who most recently had the call before it was forwarded. Null when not forwarded. */
    const lastForwardedUser = useMemo<RotationUser | null>(() => {
        if (!isForwarded || rotationUsers.length === 0) {
            return null;
        }
        const lastIdx = Math.min(rotationIndex - 1, rotationUsers.length - 1);
        return rotationUsers[lastIdx] ?? null;
    }, [isForwarded, rotationIndex, rotationUsers]);

    const currentRotationTarget =
        rotationIndex < rotationUsers.length
            ? rotationUsers[rotationIndex]
            : null;

    const elapsed = useElapsed(
        activeCall?.connectedAt ?? activeCall?.answeredAt ?? null,
    );

    /** The lead this call is about: matched from the number or supplied by the caller's entry point. */
    const callLead = useMemo<MatchedLead | null>(() => {
        if (matchedLead) {
            return matchedLead;
        }
        const context = activeCall?.context;
        if (context?.leadId) {
            return {
                id: context.leadId,
                name: context.leadName ?? "",
                url: route("lead-contact.show", context.leadId),
            };
        }
        return null;
    }, [activeCall?.context, matchedLead]);

    /**
     * Stable reference for the current call. Shared by the hang-up timeline event and the recording upload so the two can be linked afterwards.
     * Owned by one call id: a waiting call promoted straight after the last one ended can arrive without an empty render in between, and must not inherit its reference.
     */
    const callRefRef = useRef<{ callId: string; ref: string } | null>(null);
    const callRef = useMemo(() => {
        if (activeCall === null) {
            callRefRef.current = null;
            return null;
        }
        if (callRefRef.current?.callId !== activeCall.id) {
            callRefRef.current = {
                callId: activeCall.id,
                ref:
                    typeof crypto !== "undefined" && "randomUUID" in crypto
                        ? crypto.randomUUID()
                        : `call-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`,
            };
        }
        return callRefRef.current.ref;
    }, [activeCall?.id]);

    const lastActiveCallRef = useRef<string | null>(null);
    useEffect(() => {
        if (callRef) {
            lastActiveCallRef.current = callRef;
        }
    }, [callRef]);

    /** Why this call reached this agent. Shown in the ringing popup and stored on the recording so the audio can be traced back to its cause. */
    const callRoutingReason = useMemo(() => {
        if (activeCall?.direction !== "inbound") {
            return "outbound";
        }
        if (!inboundRoute?.matched) {
            return "unmatched";
        }
        if (routingMode === "owner" && !isForwarded) {
            return "lead_owner";
        }
        return "pool_fallback";
    }, [activeCall?.direction, inboundRoute?.matched, routingMode, isForwarded]);

    const forwardedInfoRef = useRef<{
        isForwarded: boolean;
        lastForwardedUser: RotationUser | null;
        callRoutingReason: string;
    }>({
        isForwarded: false,
        lastForwardedUser: null,
        callRoutingReason: "outbound",
    });
    useEffect(() => {
        forwardedInfoRef.current = {
            isForwarded,
            lastForwardedUser,
            callRoutingReason,
        };
    }, [isForwarded, lastForwardedUser, callRoutingReason]);

    const hasPassedCurrentCall =
        (activeCall !== null && passedCallId === activeCall.id) ||
        passedUserIds.includes(currentUserId);

    // Step-by-step rotation: only the one user at rotationIndex rings. Nothing
    // rings until the route resolves, so users outside the rotation never do.
    const isMyRotationTurn =
        inboundRoute !== null &&
        inboundRoute.can_ring &&
        currentRotationTarget !== null &&
        Number(currentRotationTarget.id) === currentUserId;

    const ringingInbound =
        activeCall?.phase === "inbound" &&
        canReceiveCalls &&
        !hasPassedCurrentCall &&
        isMyRotationTurn;

    useEffect(() => {
        try {
            window.localStorage.setItem(
                "softphone.dock.position",
                JSON.stringify(position),
            );
        } catch {
            // ignore storage errors
        }
    }, [position]);

    const handleDragStart = (e: React.PointerEvent) => {
        dragRef.current = {
            x: e.clientX,
            y: e.clientY,
            position: { ...position },
        };
        const onMove = (ev: PointerEvent) => {
            if (!dragRef.current) return;
            const dx = ev.clientX - dragRef.current.x;
            const dy = ev.clientY - dragRef.current.y;
            setPosition({
                right: Math.max(0, dragRef.current.position.right - dx),
                bottom: Math.max(0, dragRef.current.position.bottom - dy),
            });
        };
        const onUp = () => {
            dragRef.current = null;
            window.removeEventListener("pointermove", onMove);
            window.removeEventListener("pointerup", onUp);
        };
        window.addEventListener("pointermove", onMove);
        window.addEventListener("pointerup", onUp);
        e.preventDefault();
    };

    const [connectionQuality, setConnectionQuality] = useState<"good" | "unstable" | "poor">("good");
    useEffect(() => {
        if (!activeCall || activeCall.phase !== "active") {
            setConnectionQuality("good");
            return;
        }
        let cancelled = false;
        const id = window.setInterval(async () => {
            try {
                const report = await softphone.getStats();
                if (cancelled || !report) return;
                let lost = 0;
                let received = 0;
                let jitter = 0;
                let found = false;
                report.forEach((r: Record<string, unknown>) => {
                    if (r.type === "inbound-rtp" && r.kind === "audio") {
                        lost += Number(r.packetsLost || 0);
                        received += Number(r.packetsReceived || 0);
                        if (typeof r.jitter === "number") jitter = Number(r.jitter);
                        found = true;
                    }
                });
                if (!found || cancelled) return;
                const lossRate = lost / Math.max(1, lost + received);
                if (lossRate > 0.1 || jitter > 0.08) setConnectionQuality("poor");
                else if (lossRate > 0.02 || jitter > 0.03) setConnectionQuality("unstable");
                else setConnectionQuality("good");
            } catch {
                // quality is cosmetic only
            }
        }, 4000);
        return () => {
            cancelled = true;
            window.clearInterval(id);
        };
    }, [activeCall?.id, activeCall?.phase]);

    // Ring/state sounds come from real MP3s in public/audio/softphone rather than a synthesised oscillator tone.
    const {
        playIncoming,
        startRinging,
        stopRinging,
        playEnded,
        stopAll,
        unlock,
    } = useCallSounds();

    // Allow playback once the user has interacted with the page (autoplay policy).
    useEffect(() => {
        const opts = { once: true, passive: true } as const;
        window.addEventListener("pointerdown", unlock, opts);
        window.addEventListener("keydown", unlock, opts);
        return () => {
            window.removeEventListener("pointerdown", unlock);
            window.removeEventListener("keydown", unlock);
        };
    }, [unlock]);

    const isOutboundRinging =
        activeCall !== null &&
        (activeCall.phase === "outbound" ||
            activeCall.stage === "calling" ||
            activeCall.stage === "ringing");
    const isRinging =
        activeCall?.phase === "inbound"
            ? ringingInbound
            : isOutboundRinging;

    // Reset ringing mute when call identity changes.
    useEffect(() => {
        setIsRingingMuted(false);
    }, [activeCall?.id]);

    // Drive the sounds from the call state. Only the owning tab should ring, and for inbound calls only when this user's session is currently ringing.
    useEffect(() => {
        if (!isActiveTab || !isRinging || isRingingMuted) {
            stopRinging();
            if (!isActiveTab || isRingingMuted) {
                stopAll();
            }
            return;
        }

        if (activeCall?.phase === "inbound") {
            playIncoming();
        }
        startRinging();

        return () => stopRinging();
    }, [activeCall?.id, activeCall?.phase === "inbound", isRinging, isActiveTab, isRingingMuted, playIncoming, startRinging, stopRinging, stopAll]);

    // One-shot "call finished" cue when a live call drops.
    const wasInCallRef = useRef(false);
    useEffect(() => {
        const isConnected =
            activeCall !== null &&
            (activeCall.phase === "active" ||
                activeCall.stage === "connecting" ||
                activeCall.stage === "connected");

        if (isRinging) {
            wasInCallRef.current = true;
            return;
        }

        if (isConnected) {
            wasInCallRef.current = true;
            stopRinging();
            return;
        }

        if (wasInCallRef.current) {
            wasInCallRef.current = false;
            stopAll();
            playEnded();
        }
    }, [activeCall, isRinging, stopRinging, stopAll, playEnded]);

    // Lead matching by phone number. When a single lead matches the peer's number we display its name and link; when zero or multiple leads match we report the number of matches instead of rendering a blank title.
    const matchedLeadRef = useRef<MatchedLead | null>(null);
    useEffect(() => {
        matchedLeadRef.current = matchedLead;
    }, [matchedLead]);

    const callPhaseRef = useRef<SoftphoneCallPhase | null>(null);
    callPhaseRef.current = activeCall?.phase ?? null;

    const lookupStartedForCallIdRef = useRef<string | null>(null);
    useEffect(() => {
        const call = activeCall;
        if (call === null) {
            lookupStartedForCallIdRef.current = null;
            matchedLeadRef.current = null;
            routeInitializedCallIdRef.current = null;
            serverSlotRef.current = null;
            setMatchedLead(null);
            setMatchCount(null);
            setInboundRoute(null);
            setRoutingMode("all");
            setRotationIndex(0);
            setPassedCallId(null);
            return;
        }

        if (lookupStartedForCallIdRef.current !== call.id) {
            lookupStartedForCallIdRef.current = call.id;
            matchedLeadRef.current = null;
            setMatchedLead(null);
            setMatchCount(null);
            setInboundRoute(null);
            setRoutingMode("all");
            setLookupCallId(call.id);
        }

        const phone = call.peer;
        if (!phone) {
            return;
        }
        if (call.direction === "inbound") {
            setLastInboundPhone(phone);
            if (routeInitializedCallIdRef.current !== call.id) {
                routeInitializedCallIdRef.current = call.id;
                serverSlotRef.current = null;
                setRotationIndex(0);
                setPassedCallId(null);
                if (isActiveTab) {
                    void axios
                        .post(route("telephony.softphone.events.store"), {
                            phone,
                            device_id: activeDeviceId,
                            call_id: call.id,
                            event: "incoming_call",
                            direction: "inbound",
                            status: "ringing",
                            ...(callRef ? { call_ref: callRef } : {}),
                        })
                        .catch(() => {
                            // best-effort
                        });
                }
            }
        }

        let cancelled = false;
        const lookup = async () => {
            try {
                const response = await axios.get(route("telephony.softphone.lead-match"), {
                    params: { phone, device_id: activeDeviceId, call_id: call.id },
                });
                if (cancelled) return;
                const data = response.data?.data as CallRouting | null;
                // Only "answered by someone else" is acted on. An "ended"
                // status is deliberately ignored: forked legs share one SIP
                // Call-ID, so another agent's/tab's failed or declined event
                // would otherwise kill a call that is still ringing here. If
                // the caller really hung up, our own SIP session terminates.
                if (
                    call.direction === "inbound" &&
                    data?.call_status === "answered" &&
                    data?.answered_by_user_id != null &&
                    data.answered_by_user_id !== currentUserId
                ) {
                    stopRinging();
                    stopAll();
                    softphone.notifyCallNotice(
                        "answered_elsewhere",
                        "This call was answered on another device.",
                    );
                    return;
                }
                const count =
                    typeof data?.match_count === "number"
                        ? data.match_count
                        : data?.matched
                          ? 1
                          : 0;
                setMatchCount(count);
                if (
                    call.direction === "inbound" &&
                    count === 0 &&
                    !data?.matched &&
                    !data?.lead_id &&
                    !call.context?.leadId
                ) {
                    confirmedUnmatchedCallIdRef.current = call.id;
                }
                if (call.direction === "inbound") {
                    // Routing only applies to inbound calls.
                    followServerRotation(data);
                    setInboundRoute((prev) => {
                        if (prev === null) {
                            setRoutingMode(data?.route === "owner" ? "owner" : "all");
                        }
                        if (!data) return null;
                        const isRecentToggle = Date.now() - lastToggledAtRef.current < 5000;
                        const effectiveCanReceive = isRecentToggle
                            ? canReceiveCalls
                            : (typeof data.user_can_receive_calls === "boolean" ? data.user_can_receive_calls : canReceiveCalls);
                        return {
                            ...data,
                            user_can_receive_calls: effectiveCanReceive,
                        };
                    });
                }
                const lead = data?.matched && data.lead_id ? {
                    id: data.lead_id,
                    name: data.name || `Lead #${data.lead_id}`,
                    url: data.url ?? "",
                } : null;
                matchedLeadRef.current = lead;
                setMatchedLead(lead);
                if (lead) {
                    // Tell the client who this call is about: it copies this onto the call (and onto a failure notice if the call dies).
                    softphone.setCallContext({ leadId: lead.id, leadName: lead.name });
                }
            } catch {
                if (!cancelled) {
                    setMatchedLead(null);
                    setMatchCount(0);
                    if (call.direction === "inbound") {
                        setInboundRoute(null);
                        setRoutingMode("all");
                    }
                }
            }
        };

        void lookup();
        const poll = window.setInterval(() => {
            const isInboundRinging = call.direction === "inbound" && callPhaseRef.current === "inbound";
            const isUnresolvedOutbound =
                call.direction !== "inbound" &&
                callPhaseRef.current === "outbound" &&
                !matchedLeadRef.current;
            if (isInboundRinging || isUnresolvedOutbound) {
                void lookup();
            }
        }, LEAD_MATCH_POLL_MS);

        return () => {
            cancelled = true;
            window.clearInterval(poll);
        };
        // Keyed on the call id only: the phase changes as the call progresses, and re-running then would wipe a match we already have.
    }, [activeCall?.id, activeDeviceId]);

    // Advance rotationIndex immediately past any users who explicitly declined/passed this call.
    useEffect(() => {
        if (rotationUsers.length === 0 || passedUserIds.length === 0) return;
        setRotationIndex((prev) => {
            let next = prev;
            while (
                next < rotationUsers.length &&
                passedUserIds.includes(Number(rotationUsers[next].id))
            ) {
                next += 1;
            }
            return next;
        });
    }, [rotationUsers, passedUserIds]);

    // Step through rotationUsers one active user at a time using fallback_seconds.
    // Keyed on stable primitives (not the inboundRoute / rotationUsers objects) so a lead-match poll that returns equivalent data does not restart the timeout.
    const hasInboundRoute = inboundRoute !== null;
    const routeFallbackSeconds = inboundRoute?.fallback_seconds ?? null;
    const rotationUsersKey = rotationUsers
        .map((u) => `${u.id}:${u.role ?? ""}`)
        .join("|");
    const currentTarget =
        rotationIndex < rotationUsers.length
            ? rotationUsers[rotationIndex]
            : null;
    const currentTargetId = currentTarget?.id ?? null;

    useEffect(() => {
        if (!activeCall || activeCall.phase !== "inbound" || !hasInboundRoute) return;

        // How long this step rings: until the server's shared deadline when it
        // tracks the call, otherwise a full window from now.
        const serverSlot = serverSlotRef.current;
        const slotMs =
            serverSlot !== null && serverSlot.index === rotationIndex
                ? Math.max(250, serverSlot.deadline - Date.now())
                : Math.max(1, routeFallbackSeconds ?? 20) * 1000;

        if (rotationIndex >= rotationUsers.length) {
            setRoutingMode("pool");

            const voiceConfig = inboundRoute.fallback_voice_message;
            if (voiceConfig?.enabled) {
                stopRinging();
                const cancelPlay = playFallbackVoiceMessage({
                    config: voiceConfig,
                    onProgress: (statusText) => {
                        setIsPlayingVoiceMessage(true);
                        setVoiceMessageStatus(statusText);
                    },
                    onComplete: () => {
                        setIsPlayingVoiceMessage(false);
                        stopAll();
                        void reject("missed");
                    },
                });

                // Safety deadline: if playback stalls for any reason, force reject after bounded duration
                const safetySeconds = Math.max(1, (routeFallbackSeconds ?? 20) + 15);
                const voiceDeadlineTimer = setTimeout(() => {
                    cancelPlay();
                    setIsPlayingVoiceMessage(false);
                    stopAll();
                    void reject("missed");
                }, safetySeconds * 1000);

                return () => {
                    clearTimeout(voiceDeadlineTimer);
                    cancelPlay();
                };
            }

            // Final fallback tier timeout: if no one answers within fallback seconds, mark call as missed
            fallbackRef.current = setTimeout(() => {
                stopRinging();
                stopAll();
                void reject("missed");
            }, slotMs);

            return () => {
                if (fallbackRef.current) {
                    clearTimeout(fallbackRef.current);
                    fallbackRef.current = null;
                }
            };
        }

        setRoutingMode(currentTarget?.role === "owner" ? "owner" : "pool");

        fallbackRef.current = setTimeout(() => {
            // When the current user's rotation session times out without an answer,
            // mark them as passed so the call stops ringing for them and advances to the next session.
            if (currentTargetId !== null && Number(currentTargetId) === currentUserId) {
                setPassedCallId(activeCall.id);
                stopRinging();
                if (activeCall.peer) {
                    void axios
                        .post(
                            route("telephony.softphone.pass"),
                            {
                                phone: activeCall.peer,
                                device_id: activeDeviceId,
                                call_id: activeCall.id,
                                ...(callRef ? { call_ref: callRef } : {}),
                            },
                            { timeout: 3000 },
                        )
                        .catch(() => {
                            // ignore
                        });
                }
            }
            setRotationIndex((prev) => Math.min(rotationUsers.length, prev + 1));
        }, slotMs);

        return () => {
            if (fallbackRef.current) {
                clearTimeout(fallbackRef.current);
                fallbackRef.current = null;
            }
        };
    }, [
        activeCall?.id,
        activeCall?.peer,
        activeCall?.phase,
        hasInboundRoute,
        rotationIndex,
        rotationUsersKey,
        routeFallbackSeconds,
        currentTargetId,
        currentUserId,
        activeDeviceId,
        callRef,
        stopRinging,
        stopAll,
        reject,
    ]);

    /** Another user is left in the rotation to take the call after this one. */
    const canPassInbound =
        rotationUsers.some(
            (u, idx) =>
                idx > rotationIndex &&
                Number(u.id) !== currentUserId &&
                !passedUserIds.includes(Number(u.id)),
        ) || !isAdmin;

    /** Hand the call to the next user in the rotation without ending it for the caller. */
    const handlePassInbound = useCallback(async () => {
        if (!activeCall?.peer) return;

        setPassedCallId(activeCall.id);
        stopRinging();
        try {
            await axios.post(
                route("telephony.softphone.pass"),
                {
                    phone: activeCall.peer,
                    device_id: activeDeviceId,
                    call_id: activeCall.id,
                    ...(callRef ? { call_ref: callRef } : {}),
                },
                { timeout: 5000 },
            );
            const res = await axios.get(route("telephony.softphone.lead-match"), {
                params: {
                    phone: activeCall.peer,
                    device_id: activeDeviceId,
                    call_id: activeCall.id,
                },
            });
            const updated = res.data?.data as CallRouting | null;
            if (updated) {
                followServerRotation(updated);
                const isRecentToggle = Date.now() - lastToggledAtRef.current < 5000;
                setInboundRoute({
                    ...updated,
                    user_can_receive_calls: isRecentToggle
                        ? canReceiveCalls
                        : (typeof updated.user_can_receive_calls === "boolean" ? updated.user_can_receive_calls : canReceiveCalls),
                });
            }
        } catch {
            // Local pass already hid the call on this browser.
        }
    }, [activeCall, stopRinging, activeDeviceId, callRef, followServerRotation]);

    // ─── Call waiting ────────────────────────────────────────────────────
    // A second call that arrived while this agent is on one. It goes through
    // the same routing as any ringing call, and is only offered here when the
    // rotation says it is this agent's turn — which, for an agent already on
    // a call, means nobody else is free.
    const waitingCall = state.waitingCall;
    const [waitingRoute, setWaitingRoute] = useState<CallRouting | null>(null);

    useEffect(() => {
        if (!waitingCall || !isActiveTab) {
            setWaitingRoute(null);
            return;
        }
        let cancelled = false;
        const lookup = async () => {
            try {
                const response = await axios.get(route("telephony.softphone.lead-match"), {
                    params: { phone: waitingCall.peer, device_id: activeDeviceId, call_id: waitingCall.id },
                });
                if (!cancelled) {
                    setWaitingRoute((response.data?.data as CallRouting | null) ?? null);
                }
            } catch {
                if (!cancelled) {
                    setWaitingRoute(null);
                }
            }
        };
        void lookup();
        const poll = window.setInterval(() => void lookup(), LEAD_MATCH_POLL_MS);
        return () => {
            cancelled = true;
            window.clearInterval(poll);
        };
    }, [waitingCall?.id, isActiveTab, activeDeviceId]);

    /** Who the waiting call is ringing right now, per the shared rotation. */
    const waitingTarget = useMemo<RotationUser | null>(() => {
        const users = waitingRoute?.rotation_users ?? [];
        if (typeof waitingRoute?.rotation_index === "number") {
            return users[waitingRoute.rotation_index] ?? null;
        }
        const passed = waitingRoute?.passed_user_ids ?? [];
        return users.find((u) => !passed.includes(Number(u.id))) ?? null;
    }, [waitingRoute]);

    const showCallWaiting =
        waitingCall !== null &&
        activeCall !== null &&
        canReceiveCalls &&
        waitingRoute !== null &&
        waitingRoute.can_ring &&
        waitingRoute.call_status !== "answered" &&
        !(waitingRoute.passed_user_ids ?? []).includes(currentUserId) &&
        waitingTarget !== null &&
        Number(waitingTarget.id) === currentUserId;

    // One short chime when the waiting call is first offered — the looping
    // ring would play over the conversation.
    const chimedWaitingIdRef = useRef<string | null>(null);
    useEffect(() => {
        if (showCallWaiting && waitingCall && chimedWaitingIdRef.current !== waitingCall.id) {
            chimedWaitingIdRef.current = waitingCall.id;
            playIncoming();
        }
    }, [showCallWaiting, waitingCall?.id, playIncoming]);

    const handleAnswerWaiting = useCallback(() => {
        void answerWaiting();
    }, [answerWaiting]);

    const handleDeclineWaiting = useCallback(() => {
        if (!waitingCall) return;
        dismissWaiting();
        // Hand it to the next agent now rather than when this turn times out.
        void axios
            .post(
                route("telephony.softphone.pass"),
                { phone: waitingCall.peer, device_id: activeDeviceId, call_id: waitingCall.id },
                { timeout: 5000 },
            )
            .catch(() => {
                // The rotation moves on by itself when the turn times out.
            });
    }, [waitingCall, dismissWaiting, activeDeviceId]);

    const callWaitingBanner = showCallWaiting && waitingCall ? (
        <CallWaitingBanner
            name={waitingRoute?.name ?? null}
            peer={waitingCall.peer}
            onAnswer={handleAnswerWaiting}
            onDecline={handleDeclineWaiting}
        />
    ) : null;

    const handleDeclineInbound = useCallback(async () => {
        if (!activeCall) return;

        if (canPassInbound && activeCall.peer) {
            await handlePassInbound();
            return;
        }

        await reject("declined");
    }, [activeCall, canPassInbound, handlePassInbound, reject]);

    /** One-shot "call finished" cue when a live call drops. Shared by the dock Answer button and the notification island Answer action, and keyed on the call id so one answered call can only ever log once. */
    const logInboundCallStarted = useCallback(
        async (callId: string, peer: string | null) => {
            if (!peer) {
                return;
            }
            if (inboundLoggedRef.current === callId) {
                return;
            }
            inboundLoggedRef.current = callId;
            const fwd = forwardedInfoRef.current;
            await axios
                .post(route("telephony.softphone.events.store"), {
                    phone: peer,
                    device_id: activeDeviceId,
                    call_id: callId,
                    // Only sent when this agent may see the lead; otherwise the
                    // server matches the number itself, so the call still lands
                    // on the lead (or in the Calls page as unlinked).
                    ...(inboundRoute?.matched && inboundRoute.lead_id
                        ? { entity_type: "lead", entity_id: inboundRoute.lead_id }
                        : (matchedLead?.id ? { entity_type: "lead", entity_id: matchedLead.id } : {})),
                    event: "call.started",
                    direction: "inbound",
                    status: "answered",
                    routing_reason: fwd.callRoutingReason,
                    ...(callRef ? { call_ref: callRef } : {}),
                    ...(fwd.isForwarded && fwd.lastForwardedUser
                        ? {
                              is_forwarded: true,
                              forwarded_from_user_id: fwd.lastForwardedUser.id,
                              forwarded_from_user_name: fwd.lastForwardedUser.name,
                          }
                        : {}),
                })
                .catch(() => {
                    // Timeline logging is best-effort only.
                    inboundLoggedRef.current = null;
                });
        },
        [inboundRoute, activeDeviceId, callRef],
    );

    /**
     * Snapshot metadata while a call is live so that when `state.lastEndedCall`
     * fires (after `activeCall` is cleared), the terminal status event still
     * carries the call's callRef, entity, device, and forwarding info.
     */
    const liveCallMetaRef = useRef<{
        id: string;
        callRef: string | null;
        entityType: "lead" | "deal" | null;
        entityId: number | null;
        deviceId: number | null;
        fwd: {
            isForwarded: boolean;
            lastForwardedUser: RotationUser | null;
            callRoutingReason: string;
        };
    } | null>(null);
    const endedLoggedRef = useRef<string | null>(null);

    // Free this agent's slot on the line whenever their call is over, however
    // it ended (hung up, failed, never connected). Only the tab that owns the
    // call does it; a call that never took a slot makes this a no-op.
    const lineSlotDeviceRef = useRef<number | null>(null);
    useEffect(() => {
        if (!isActiveTab) {
            lineSlotDeviceRef.current = null;
            return;
        }
        if (activeCall) {
            lineSlotDeviceRef.current = activeDeviceId ?? null;
            return;
        }
        const deviceId = lineSlotDeviceRef.current;
        lineSlotDeviceRef.current = null;
        if (deviceId !== null) {
            void axios
                .post(route("telephony.softphone.devices.capacity.release", deviceId))
                .catch(() => {
                    // The slot expires on its own if this never arrives.
                });
        }
    }, [activeCall?.id, activeDeviceId, isActiveTab]);

    // Keep metadata snapshotted while a call is live, and log inbound answer.
    useEffect(() => {
        if (!isActiveTab) {
            liveCallMetaRef.current = null;
            return;
        }
        if (!activeCall) {
            return;
        }
        const ctxEntityType = activeCall.context?.entityType ?? null;
        const ctxEntityId = activeCall.context?.entityId ?? null;
        const entityType: "lead" | "deal" | null =
            ctxEntityType && ctxEntityId
                ? ctxEntityType
                : callLead?.id
                  ? "lead"
                  : inboundRoute?.matched && inboundRoute.lead_id
                    ? "lead"
                    : null;
        const entityId: number | null =
            ctxEntityType && ctxEntityId
                ? ctxEntityId
                : (callLead?.id ?? (inboundRoute?.matched ? inboundRoute.lead_id : null) ?? null);

        liveCallMetaRef.current = {
            id: activeCall.id,
            callRef,
            entityType,
            entityId,
            deviceId: activeDeviceId ?? null,
            fwd: { ...forwardedInfoRef.current },
        };

        if (activeCall.phase === "active" && activeCall.direction === "inbound" && activeCall.peer) {
            void logInboundCallStarted(activeCall.id, activeCall.peer);
        }
    }, [
        activeCall?.id,
        activeCall?.phase,
        activeCall?.context?.entityType,
        activeCall?.context?.entityId,
        callRef,
        callLead?.id,
        inboundRoute?.matched,
        inboundRoute?.lead_id,
        activeDeviceId,
        isActiveTab,
        isForwarded,
        lastForwardedUser,
        callRoutingReason,
        logInboundCallStarted,
    ]);

    // Unified call-end logger: whenever ANY SIP call ends (connected, user hangup
    // while calling/ringing, unanswered incoming timeout, caller hangup, declined,
    // busy, failed...), update the call status from "started" to its terminal
    // outcome on the Calls page. Keyed on callId so every call logs once.
    const lastEndedCall = state.lastEndedCall ?? null;
    useEffect(() => {
        if (!isActiveTab || !lastEndedCall || !lastEndedCall.peer) {
            return;
        }
        if (endedLoggedRef.current === lastEndedCall.callId) {
            return;
        }
        endedLoggedRef.current = lastEndedCall.callId;

        if (lastEndedCall.reason === "answered_elsewhere") {
            return;
        }

        const meta =
            liveCallMetaRef.current?.id === lastEndedCall.callId
                ? liveCallMetaRef.current
                : null;
        if (meta) {
            liveCallMetaRef.current = null;
        }

        const entityType =
            lastEndedCall.context?.entityType ??
            meta?.entityType ??
            (lastEndedCall.context?.leadId ? "lead" : null);
        const entityId =
            lastEndedCall.context?.entityId ??
            meta?.entityId ??
            lastEndedCall.context?.leadId ??
            null;

        const outcomeEventByReason: Record<
            Exclude<SoftphoneCallEndReason, "answered_elsewhere">,
            { event: string; status: string }
        > = {
            completed: { event: "call.ended", status: "completed" },
            missed: { event: "call.missed", status: "missed" },
            declined: { event: "call.declined", status: "declined" },
            busy: { event: "call.busy", status: "busy" },
            voicemail: { event: "call.voicemail", status: "voicemail" },
            failed: { event: "call.failed", status: "failed" },
        };
        const mapped = outcomeEventByReason[lastEndedCall.reason];

        const effectiveCallRef =
            meta?.callRef ??
            (typeof crypto !== "undefined" && "randomUUID" in crypto
                ? crypto.randomUUID()
                : `call-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`);

        const fwd = meta?.fwd ?? forwardedInfoRef.current;
        const duration =
            lastEndedCall.reason === "completed"
                ? lastEndedCall.answeredAt
                    ? Math.max(1, Math.round((lastEndedCall.endedAt - lastEndedCall.answeredAt) / 1000))
                    : 0
                : undefined;

        // The terminal outcome is the only record of how the call ended, so it
        // is retried until the server accepts it; the fixed event_id makes a
        // retry whose first attempt did land a no-op on the server.
        void postCallEventWithRetry({
                event_id: `${lastEndedCall.callId}:end`,
                phone: lastEndedCall.peer,
                device_id: meta?.deviceId ?? activeDeviceId,
                call_id: lastEndedCall.callId,
                call_ref: effectiveCallRef,
                ...(entityType && entityId ? { entity_type: entityType, entity_id: entityId } : {}),
                direction: lastEndedCall.direction,
                ...mapped,
                ...(duration !== undefined ? { duration } : {}),
                ...(lastEndedCall.reason !== "completed" && lastEndedCall.failureCode
                    ? { failure_reason: lastEndedCall.failureCode }
                    : {}),
                ...(lastEndedCall.reason !== "completed" && lastEndedCall.failureMessage
                    ? { failure_message: lastEndedCall.failureMessage.slice(0, 255) }
                    : {}),
                routing_reason: fwd.callRoutingReason,
                ...(fwd.isForwarded && fwd.lastForwardedUser
                    ? {
                          is_forwarded: true,
                          forwarded_from_user_id: fwd.lastForwardedUser.id,
                          forwarded_from_user_name: fwd.lastForwardedUser.name,
                      }
                    : {}),
            });
    }, [lastEndedCall, isActiveTab, activeDeviceId]);

    // Incoming calls are surfaced in the softphone dock only. The dock auto-opens while a call is ringing or live and owns Answer/Decline/Hang up.

    const [createLeadModalOpen, setCreateLeadModalOpen] = useState(false);
    const prevCallRef = useRef<SoftphoneCall | null>(null);
    const lastCallHadLeadRef = useRef<boolean>(false);
    const confirmedUnmatchedCallIdRef = useRef<string | null>(null);

    useEffect(() => {
        if (activeCall) {
            prevCallRef.current = activeCall;
            const hasLead = Boolean(
                matchedLead?.id ||
                activeCall.context?.leadId ||
                (matchCount !== null && matchCount > 0) ||
                inboundRoute?.matched
            );
            if (hasLead) {
                lastCallHadLeadRef.current = true;
            }
        }
    }, [activeCall, matchedLead?.id, matchCount, inboundRoute?.matched]);

    useEffect(() => {
        if (activeCall === null && prevCallRef.current !== null) {
            const endedCall = prevCallRef.current;
            prevCallRef.current = null;
            const hadLead = lastCallHadLeadRef.current;
            lastCallHadLeadRef.current = false;

            const isConfirmedUnmatched = confirmedUnmatchedCallIdRef.current === endedCall.id;
            confirmedUnmatchedCallIdRef.current = null;

            const isAnsweredElsewhere =
                inboundNoticeDetails?.isAnsweredElsewhere ||
                state.callFailure?.code === "answered_elsewhere";

            const wasAnsweredByMe =
                endedCall.answeredAt !== null ||
                endedCall.connectedAt !== null ||
                endedCall.phase === "active";

            // Only show the post-call Create Lead prompt to the user who actually answered the call
            if (
                isConfirmedUnmatched &&
                endedCall.direction === "inbound" &&
                wasAnsweredByMe &&
                !hadLead &&
                !isAnsweredElsewhere &&
                endedCall.peer &&
                endedCall.peer !== "Unknown caller"
            ) {
                setUnmatchedPromptPhone(endedCall.peer);
            }
        }
    }, [activeCall, inboundNoticeDetails?.isAnsweredElsewhere, state.callFailure?.code]);

    const hasActiveCall = activeCall !== null;

    useEffect(() => {
        void loadRecordings();
    }, [canRecord]);
    const loadRecordings = async () => {
        if (!canRecord) return;
        try {
            const response = await axios.get(route("call-recordings.index"));
            setRecordings(response.data?.data ?? []);
        } catch {
            // ignore — list is optional
        }
    };

    useEffect(() => {
        if (!isActiveTab || !hasActiveCall || !canRecord || activeCall?.phase !== "active") return;

        let cancelled = false;
        const started = async () => {
            if (cancelled || recordRecorderRef.current) return;
            const audioEl = remoteAudioRef.current;
            const remoteStream = audioEl?.srcObject instanceof MediaStream ? audioEl.srcObject : null;
            // Prefer the live WebRTC sender track directly from SIP.js before falling back
            // to a second getUserMedia capture, preventing dual-capture gating on Windows/Chrome.
            let micStream: MediaStream | null = softphone.getLocalSendStream();
            const usedWebRtcSender = micStream !== null;
            if (!micStream) {
                try {
                    micStream = await navigator.mediaDevices.getUserMedia({
                        audio: {
                            echoCancellation: true,
                            noiseSuppression: false, // Prevents Chrome's aggressive frequency gating and robotic tone
                            autoGainControl: true,
                            channelCount: 1,
                        },
                    });
                } catch (err) {
                    console.warn("[softphone] Microphone access unavailable for recording, recording remote audio only:", err);
                }
            }

            if (cancelled) {
                micStream?.getTracks().forEach((track) => track.stop());
                return;
            }
            recordMicStreamRef.current = micStream;

            const ctx = new AudioContext();
            if (ctx.state === "suspended") {
                await ctx.resume().catch(() => undefined);
            }
            if (cancelled) {
                micStream?.getTracks().forEach((track) => track.stop());
                if (recordMicStreamRef.current === micStream) {
                    recordMicStreamRef.current = null;
                }
                void ctx.close().catch(() => undefined);
                return;
            }
            const destination = ctx.createMediaStreamDestination();

            // Dynamics compressor/limiter prevents harsh digital clipping when both parties speak simultaneously
            const compressor = ctx.createDynamicsCompressor();
            compressor.threshold.setValueAtTime(-6, ctx.currentTime);
            compressor.knee.setValueAtTime(10, ctx.currentTime);
            compressor.ratio.setValueAtTime(12, ctx.currentTime);
            compressor.attack.setValueAtTime(0.003, ctx.currentTime);
            compressor.release.setValueAtTime(0.25, ctx.currentTime);
            compressor.connect(destination);

            if (remoteStream) {
                const remoteSource = ctx.createMediaStreamSource(remoteStream);
                const remoteGain = ctx.createGain();
                remoteGain.gain.setValueAtTime(0.8, ctx.currentTime);
                remoteSource.connect(remoteGain).connect(compressor);
            }
            if (micStream) {
                const micSource = ctx.createMediaStreamSource(micStream);
                const micGain = ctx.createGain();
                const gainValue = usedWebRtcSender ? 1.0 : softphone.getAudioConfig().mic_gain;
                micGain.gain.setValueAtTime(gainValue, ctx.currentTime);
                micSource.connect(micGain).connect(compressor);
            }

            // Target audio-only formats (prioritize MP4/OGG, fallback to audio-only WebM/Opus).
            const AUDIO_MIME_CANDIDATES = [
                "audio/mp4",
                "audio/mp4;codecs=mp4a.40.2",
                "audio/ogg;codecs=opus",
                "audio/ogg",
                "audio/webm;codecs=opus",
                "audio/webm",
            ];
            const mimeType = AUDIO_MIME_CANDIDATES.find((type) => MediaRecorder.isTypeSupported(type));

            const recorder = new MediaRecorder(
                destination.stream,
                mimeType ? { mimeType, audioBitsPerSecond: 128000 } : { audioBitsPerSecond: 128000 },
            );
            recorder.onerror = (event: any) => {
                console.error("[softphone] MediaRecorder runtime error:", event?.error || event);
            };
            // This recording's own buffer: a later recording replaces the ref,
            // and this recording's stop callback must not read or reset it.
            const chunks: Blob[] = [];
            recordChunksRef.current = chunks;
            recorder.ondataavailable = (event) => {
                if (event.data.size > 0) {
                    chunks.push(event.data);
                }
            };

            const recordingStartedAt = Date.now();
            const callConnectedAt = activeCall?.connectedAt || activeCall?.answeredAt || recordingStartedAt;

            recorder.onstop = async () => {
                const blob = new Blob(chunks, { type: recorder.mimeType || mimeType || "audio/mp4" });
                if (recordChunksRef.current === chunks) {
                    recordChunksRef.current = [];
                }
                const stopTime = Date.now();
                const elapsedRecording = recordingStartedAt ? (stopTime - recordingStartedAt) / 1000 : 0;
                const elapsedCall = callConnectedAt ? (stopTime - callConnectedAt) / 1000 : 0;
                const duration = Math.max(1, Math.round(Math.max(elapsedRecording, elapsedCall)));
                if (recordStartedAtRef.current === recordingStartedAt) {
                    recordStartedAtRef.current = null;
                }

                // Release recording stream tracks (cloned WebRTC stream or isolated mic stream)
                micStream?.getTracks().forEach((track) => track.stop());
                if (recordMicStreamRef.current === micStream) {
                    recordMicStreamRef.current = null;
                }
                destination.stream.getTracks().forEach((track) => track.stop());
                if (recordStreamRef.current === destination.stream) {
                    recordStreamRef.current = null;
                }
                // Only this recording's context and recorder: the refs may
                // already belong to the next recording.
                if (recordContextRef.current === ctx) {
                    recordContextRef.current = null;
                }
                if (recordRecorderRef.current === recorder) {
                    recordRecorderRef.current = null;
                }
                if (ctx.state !== "closed") {
                    try {
                        await ctx.close();
                    } catch {
                        // ignore
                    }
                }

                if (blob.size === 0) {
                    console.warn("[softphone] Recording empty (0 bytes). Skipping upload.");
                    if (callRef && isActiveTab) {
                        void axios.post(route("telephony.softphone.events.store"), {
                            phone: activeCall?.peer ?? lastInboundPhone ?? "",
                            event: "call.recording_failed",
                            call_ref: callRef,
                            recording_status: "failed",
                            recording_error: "Empty audio recording (0 bytes captured)",
                        }).catch(() => undefined);
                    }
                    return;
                }

                const pendingItem: PendingRecording = {
                    callRef: callRef || `call-${Date.now()}`,
                    blob,
                    duration,
                    deviceId: activeDeviceId ?? null,
                    entityType: callLead ? "lead" : undefined,
                    entityId: callLead?.id,
                    leadName: callLead?.name,
                    phone: activeCall?.peer ?? lastInboundPhone ?? "",
                    direction: activeCall?.direction === "inbound" ? "inbound" : "outbound",
                    routingReason: forwardedInfoRef.current.callRoutingReason,
                    isForwarded: forwardedInfoRef.current.isForwarded,
                    forwardedFromUserId: forwardedInfoRef.current.lastForwardedUser?.id,
                    forwardedFromUserName: forwardedInfoRef.current.lastForwardedUser?.name,
                    attempts: 0,
                    createdAt: Date.now(),
                };

                await savePendingRecording(pendingItem);
                setRecordingUploading(true);

                const result = await uploadRecordingWithRetries(pendingItem, {
                    maxAttempts: 3,
                    onProgress: (attempt, max) => {
                        setRecordingUploadAttempt({ current: attempt, max });
                    },
                });

                setRecordingUploading(false);
                setRecordingUploadAttempt(null);

                if (result.success) {
                    if (result.playUrl) {
                        setLastRecordingUrl(result.playUrl);
                    }
                    void loadRecordings();
                    setFailedRecordings((prev) => prev.filter((r) => r.callRef !== pendingItem.callRef));
                } else {
                    const list = await getPendingRecordings();
                    setFailedRecordings(list);
                }
            };
            recordContextRef.current = ctx;
            recordStreamRef.current = destination.stream;
            recordRecorderRef.current = recorder;
            recordStartedAtRef.current = recordingStartedAt;
            recorder.start(1000);
        };

        void started();
        return () => {
            cancelled = true;
            const recorder = recordRecorderRef.current;
            if (recorder && recorder.state !== "inactive") {
                try {
                    recorder.stop();
                } catch {
                    // ignore
                }
            }
            recordRecorderRef.current = null;
            recordMicStreamRef.current?.getTracks().forEach((track) => track.stop());
            recordMicStreamRef.current = null;
            recordStreamRef.current?.getTracks().forEach((track) => track.stop());
            recordStreamRef.current = null;
            recordContextRef.current?.close().catch(() => undefined);
            recordContextRef.current = null;
            recordStartedAtRef.current = null;
        };
    }, [activeCall?.id, activeCall?.phase, canRecord, hasActiveCall, isActiveTab]);

    // Load any un-uploaded recordings from local IndexedDB queue on mount
    useEffect(() => {
        void getPendingRecordings().then((list) => {
            if (list.length > 0) {
                setFailedRecordings(list);
            }
        });
    }, []);

    const handleManualRetry = useCallback(async (item: PendingRecording) => {
        setIsRetryingUpload(true);
        setRecordingUploading(true);
        const result = await uploadRecordingWithRetries(item, {
            maxAttempts: 3,
            onProgress: (attempt, max) => {
                setRecordingUploadAttempt({ current: attempt, max });
            },
        });
        setIsRetryingUpload(false);
        setRecordingUploading(false);
        setRecordingUploadAttempt(null);

        if (result.success) {
            if (result.playUrl) {
                setLastRecordingUrl(result.playUrl);
            }
            void loadRecordings();
            setFailedRecordings((prev) => prev.filter((r) => r.callRef !== item.callRef));
        } else {
            const list = await getPendingRecordings();
            setFailedRecordings(list);
        }
    }, [loadRecordings]);

    const handleDismissFailedRecording = useCallback(async (callRef: string) => {
        await removePendingRecording(callRef);
        setFailedRecordings((prev) => prev.filter((r) => r.callRef !== callRef));
    }, []);

    const hasCall = activeCall !== null;

    // Auto-open while a call rings or is live; collapse once it ends. In dev, pinned open / pending recordings can keep the dock open for testing. In production, the dock only opens for live calls or failure notices.
    const callFailure = state.callFailure;
    const open = isDevEnv
        ? (pinnedOpen || hasCall || callFailure !== null || failedRecordings.length > 0)
        : (hasCall || callFailure !== null);

    const isNotice = callFailure?.direction === "inbound" || callFailure?.code === "disconnected";
    const isAnsweredElsewhere =
        inboundNoticeDetails?.isAnsweredElsewhere ||
        callFailure?.code === "answered_elsewhere";
    const isCallerDisconnected =
        callFailure?.code === "disconnected" ||
        (callFailure?.direction === "inbound" && !isAnsweredElsewhere);

    // Call disconnected message stays on the screen for 10 more seconds (16s)
    const failureNoticeMs = isCallerDisconnected
        ? 16_000
        : isNotice
          ? 6_000
          : Math.max(
                1,
                Number(
                    (props.company as { incoming_call_fallback_seconds?: number } | null | undefined)
                        ?.incoming_call_fallback_seconds ?? 30,
                ),
            ) * 1000;

    useEffect(() => {
        if (!callFailure || callFailure.direction !== "inbound") {
            setInboundNoticeDetails(null);
            return;
        }

        if (callFailure.code === "answered_elsewhere") {
            setInboundNoticeDetails({ isAnsweredElsewhere: true, answeredByUserId: null });
            return;
        }

        let cancelled = false;
        const phone = callFailure.peer;
        if (!phone) return;

        void axios
            .get(route("telephony.softphone.lead-match"), {
                params: { phone, device_id: activeDeviceId },
            })
            .then((res) => {
                if (cancelled) return;
                const data = res.data?.data as CallRouting | null;
                if (
                    data?.call_status === "answered" &&
                    data?.answered_by_user_id != null &&
                    data.answered_by_user_id !== currentUserId
                ) {
                    setInboundNoticeDetails({
                        isAnsweredElsewhere: true,
                        answeredByUserId: data.answered_by_user_id,
                    });
                }
            })
            .catch(() => {
                // ignore
            });

        return () => {
            cancelled = true;
        };
    }, [callFailure, activeDeviceId, currentUserId]);

    useEffect(() => {
        if (!callFailure) {
            return;
        }
        const timer = window.setTimeout(() => clearCallFailure(), failureNoticeMs);
        return () => window.clearTimeout(timer);
    }, [callFailure, clearCallFailure, failureNoticeMs]);

    // Log setup failures that prevented a SIP session from ever starting (no line,
    // not registered, line at capacity, invalid number). Failures on an actual SIP
    // call carry `callId` and are logged by the unified `lastEndedCall` effect above.
    const loggedFailureRef = useRef<typeof callFailure>(null);
    useEffect(() => {
        if (
            !isActiveTab ||
            !callFailure ||
            callFailure.callId ||
            loggedFailureRef.current === callFailure
        ) {
            return;
        }

        loggedFailureRef.current = callFailure;

        const entityType =
            callFailure.context?.entityType ??
            (callFailure.context?.leadId ? "lead" : null);
        const entityId =
            callFailure.context?.entityId ??
            callFailure.context?.leadId ??
            null;

        const freshRef =
            typeof crypto !== "undefined" && "randomUUID" in crypto
                ? crypto.randomUUID()
                : `call-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;

        void axios
            .post(route("telephony.softphone.events.store"), {
                phone: callFailure.peer,
                device_id: activeDeviceId,
                call_id: freshRef,
                call_ref: freshRef,
                ...(entityType && entityId ? { entity_type: entityType, entity_id: entityId } : {}),
                direction: callFailure.direction,
                event: "call.failed",
                status: "failed",
                failure_reason: callFailure.code,
                failure_message: (callFailure.reason || "").slice(0, 255),
                routing_reason: "outbound",
            })
            .catch(() => {
                // Timeline logging is best-effort only.
            });
    }, [callFailure, isActiveTab, activeDeviceId]);

    const retryFailedCall = () => {
        const failure = callFailure;
        clearCallFailure();
        if (failure?.peer) {
            void call(
                failure.peer,
                failure.context,
                activeDeviceId ?? undefined,
            );
        }
    };

    if (!isEnabled) {
        return null;
    }

    const inCall =
        activeCall !== null &&
        (activeCall.phase === "active" || activeCall.phase === "outbound");

    const quality =
        connectionQuality === "poor"
            ? "poor"
            : connectionQuality === "unstable"
                ? "fair"
                : "good";

    const connectingLine = devices.find((d) => d.id === activeDeviceId);
    const statusDotClass =
        state.registration === "registered"
            ? "sp__dot sp__dot--registered"
            : state.registration === "registering"
                ? "sp__dot sp__dot--registering"
                : "sp__dot sp__dot--unregistered";

    // When a single lead is matched, show its name and link.
    // When no lead matches (unknown caller) or when multiple leads match (ambiguous), do not use a fake person name like "0 matches" or "7 matches".
    const contextLeadName = activeCall?.context?.leadName?.trim() || "";
    const isOutbound = activeCall?.direction !== "inbound";
    const hasContextLead = Boolean(contextLeadName && activeCall?.context?.leadId);
    const isUnmatched =
        !hasContextLead &&
        !matchedLead &&
        (matchCount === 0 || (inboundRoute !== null && !inboundRoute.matched));
    const isMultipleMatches =
        !hasContextLead && !matchedLead && matchCount !== null && matchCount > 1;
    const matchSummaryLabel = isMultipleMatches
        ? `Multiple matching leads (${matchCount})`
        : isUnmatched
          ? "Could not match the lead"
          : null;
    const titleName = matchedLead?.name
        ? matchedLead.name
        : isOutbound && hasContextLead
          ? contextLeadName
          : isUnmatched || isMultipleMatches
            ? ""
            : contextLeadName || "";
    const displayLeadUrl = matchedLead?.url
        ? matchedLead.url
        : isOutbound && hasContextLead && activeCall?.context?.leadId
          ? route("lead-contact.show", activeCall.context.leadId)
          : matchCount === null && contextLeadName && activeCall?.context?.leadId
            ? route("lead-contact.show", activeCall.context.leadId)
            : null;
    const displayMultipleMatchesUrl =
        isMultipleMatches && activeCall?.peer
            ? route("lead-contact.index", { search: activeCall.peer })
            : null;

    const handleAnswerInbound = () => {
        if (!activeCall) return;
        const callId = activeCall.id;
        const peer = activeCall.peer;
        void answer().then(() => logInboundCallStarted(callId, peer));
    };

    // The agent workspace draws the ringing call itself: hand it what this dock knows.
    // The handlers go through a ref so the published view only changes when the call does.
    const incomingActionsRef = useRef({ answer: handleAnswerInbound, pass: handlePassInbound, decline: handleDeclineInbound });
    incomingActionsRef.current = { answer: handleAnswerInbound, pass: handlePassInbound, decline: handleDeclineInbound };
    const ringStartedRef = useRef<{ id: string; at: number } | null>(null);
    const incomingId = ringingInbound && activeCall ? activeCall.id : null;
    const incomingPeer = ringingInbound && activeCall ? activeCall.peer : "";
    const incomingLeadId = matchedLead?.id ?? (hasContextLead ? (activeCall?.context?.leadId ?? null) : null);
    const incomingName = matchedLead?.name || (hasContextLead ? contextLeadName : "");
    // The server leaves the lead out for a viewer who may not open it, but says the number matched.
    const incomingHidden =
        incomingId !== null && !incomingLeadId && !hasContextLead && inboundRoute?.matched === true && !inboundRoute.lead_id;
    const incomingMultiple = incomingId !== null && isMultipleMatches ? matchCount : null;
    const incomingUnmatched = incomingId !== null && isUnmatched && !incomingHidden;
    const incomingLine: "own" | "pool" = callRoutingReason === "lead_owner" ? "own" : "pool";
    const incomingOwnLead = inboundRoute?.owner_id != null && Number(inboundRoute.owner_id) === currentUserId;
    useEffect(() => {
        if (!incomingInDock) return;
        if (incomingId === null) {
            publishIncomingCall(null);
            return;
        }
        if (ringStartedRef.current?.id !== incomingId) {
            ringStartedRef.current = { id: incomingId, at: Date.now() };
        }
        publishIncomingCall({
            id: incomingId,
            peer: incomingPeer,
            startedAt: ringStartedRef.current.at,
            leadId: incomingLeadId,
            name: incomingName,
            hidden: incomingHidden,
            multiple: incomingMultiple,
            unmatched: incomingUnmatched,
            line: incomingLine,
            ownLead: incomingOwnLead,
            canPass: canPassInbound,
            answer: () => incomingActionsRef.current.answer(),
            pass: () => void incomingActionsRef.current.pass(),
            decline: () => void incomingActionsRef.current.decline(),
        });
    }, [
        incomingInDock,
        incomingId,
        incomingPeer,
        incomingLeadId,
        incomingName,
        incomingHidden,
        incomingMultiple,
        incomingUnmatched,
        incomingLine,
        incomingOwnLead,
        canPassInbound,
    ]);
    useEffect(() => () => publishIncomingCall(null), []);

    const headerTitle = activeDevice
        ? `Phone · ${activeDevice.label}`
        : "Phone";

    // No floating FAB is shipped — the dock opens on its own when a call arrives, and stays pinned in development for testing.

    return (
        <>
            <audio ref={remoteAudioCallback} className="hidden" />

            {/* Call notice or failed attempt — clean notice for inbound, error panel for outbound. */}
            {callFailure && !hasCall && (
                <CallFailedNotice
                    failure={callFailure}
                    devices={devices}
                    activeDeviceId={activeDeviceId}
                    onSelectDevice={setActiveDevice}
                    onRetry={retryFailedCall}
                    onClose={clearCallFailure}
                    isAnsweredElsewhere={
                        inboundNoticeDetails?.isAnsweredElsewhere ||
                        callFailure.code === "answered_elsewhere"
                    }
                />
            )}

            {/* Call was not matched to a lead — popup prompt (similar to check-in dock prompt) to create a lead using SaveLeadModal */}
            {unmatchedPromptPhone && !hasCall && !callFailure && (
                <section
                    className="sp sp--notice"
                    role="dialog"
                    aria-label={td("Create lead for new caller", { source: "en" })}
                >
                    <header className="sp__head">
                        <span className="sp__dot sp__dot--notice" />
                        {t("pages.softphone.new_caller_create_lead")}
                    </header>
                    <div className="sp__body">
                        <div className="sp__avatar sp__avatar--notice" aria-hidden="true">
                            <UserPlus size={28} strokeWidth={1.8} />
                        </div>
                        <h2 className="sp__name">{t("pages.softphone.create_lead")}</h2>
                        <p className="sp__number">
                            {unmatchedPromptPhone}
                        </p>
                        <p className="sp__reason sp__reason--notice">
                            {td("No matching CRM lead was found for this call. Would you like to create one now?", { source: "en" })}
                        </p>
                        <div className="sp__actions">
                            <button
                                type="button"
                                className="act"
                                onClick={() => setCreateLeadModalOpen(true)}
                            >
                                <span className="act__btn">
                                    <UserPlus size={24} strokeWidth={2} />
                                </span>
                                {t("pages.softphone.create_lead")}
                            </button>
                            <button
                                type="button"
                                className="act"
                                onClick={() => setUnmatchedPromptPhone(null)}
                            >
                                <span className="act__btn">
                                    <X size={24} strokeWidth={2} />
                                </span>
                                {t("pages.softphone.dismiss")}
                            </button>
                        </div>
                    </div>
                </section>
            )}

            {/* Save Lead Modal (opens directly in-place without page refresh) */}
            {createLeadModalOpen && unmatchedPromptPhone && (
                <SaveLeadModal
                    open={createLeadModalOpen}
                    onClose={() => {
                        setCreateLeadModalOpen(false);
                        setUnmatchedPromptPhone(null);
                    }}
                    lead={{
                        client_name: "",
                        mobile: unmatchedPromptPhone,
                        cell: unmatchedPromptPhone,
                    } as any}
                />
            )}

            {/* Idle state — line picker + status (Dev only). In production, the dock stays completely off-screen until a call rings or is placed. */}
            {isDevEnv && !hasCall && !callFailure && open && (
                <section className="sp" aria-label={td("Phone status", { source: "en" })}>
                    <header className="sp__head">
                        <span className={statusDotClass} />
                        {headerTitle}
                        <span className="sp__signal" data-quality={quality} title={`Connection: ${quality}`}>
                            <i />
                            <i />
                            <i />
                        </span>
                    </header>
                    <div className="sp__idle">
                        {state.lastCallError && (
                            <p className="sp__note sp__note--danger">{state.lastCallError}</p>
                        )}
                        {state.registration === "failed" && (
                            <p className="sp__note sp__note--danger">
                                {state.registrationError ?? "Registration failed."}
                            </p>
                        )}
                        {state.registration === "registering" && (
                            <p className="sp__note">
                                {t("pages.softphone.connecting_to_provider", {
                                    provider: connectingLine?.provider || connectingLine?.label || "",
                                })}
                            </p>
                        )}
                        {devices.length === 0 && (
                            <p className="sp__note">{td("No phone lines configured — add one in Settings.", { source: "en" })}</p>
                        )}
                        {devices.length > 0 && (
                            <div className="sp__field">
                                <span>{td("Active line", { source: "en" })}</span>
                                <select
                                    value={activeDeviceId ?? ""}
                                    onChange={(e) => setActiveDevice(Number(e.target.value))}
                                    className="sp__select"
                                >
                                    {devices.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.label}
                                        </option>
                                    ))}
                                </select>
                                {state.registration === "registered" && (
                                    <p className="sp__note sp__note--ok">
                                        {td("Ready — calls are placed from the CRM.", { source: "en" })}
                                    </p>
                                )}
                            </div>
                        )}
                        {state.registration === "unregistered" && (
                            <p className="sp__note">{td("Not registered.", { source: "en" })}</p>
                        )}
                        {!isActiveTab && (
                            <p className="sp__note">{td("Another browser tab is handling calls.", { source: "en" })}</p>
                        )}
                        {lastRecordingUrl ? (
                            <div className="sp__card">
                                <p className="sp__note" style={{ marginBottom: 6 }}>{td("Latest recording", { source: "en" })}</p>
                                <audio controls preload="none" src={lastRecordingUrl} style={{ width: "100%" }} />
                            </div>
                        ) : null}
                        {recordingUploading ? (
                            <p className="sp__note">
                                {recordingUploadAttempt
                                    ? t("pages.calls.uploading_recording_attempt", {
                                          current: recordingUploadAttempt.current,
                                          max: recordingUploadAttempt.max,
                                      })
                                    : t("pages.calls.uploading_recording")}
                            </p>
                        ) : null}
                        {failedRecordings.length > 0 && (
                            <div className="sp__card" style={{ borderLeft: "3px solid #ff4d4f", marginTop: 8 }}>
                                <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
                                    <span style={{ fontSize: 12, fontWeight: 600, color: "#cf1322" }}>
                                        {t("pages.calls.recording_failed")}
                                    </span>
                                    <span style={{ fontSize: 11, color: "#8c8c8c" }}>
                                        {failedRecordings[0].phone}
                                    </span>
                                </div>
                                <p style={{ fontSize: 11, color: "#595959", margin: "4px 0 8px", wordBreak: "break-word" }}>
                                    {failedRecordings[0].error || t("pages.calls.upload_failed")}
                                </p>
                                <div style={{ display: "flex", gap: 6 }}>
                                    <button
                                        type="button"
                                        disabled={isRetryingUpload}
                                        onClick={() => void handleManualRetry(failedRecordings[0])}
                                        style={{
                                            fontSize: 11,
                                            padding: "3px 8px",
                                            background: "#1890ff",
                                            color: "#fff",
                                            borderRadius: 4,
                                            border: "none",
                                            cursor: isRetryingUpload ? "not-allowed" : "pointer",
                                        }}
                                    >
                                        {isRetryingUpload ? t("pages.calls.retrying_upload") : t("pages.calls.retry_upload")}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => void handleDismissFailedRecording(failedRecordings[0].callRef)}
                                        style={{
                                            fontSize: 11,
                                            padding: "3px 8px",
                                            background: "transparent",
                                            color: "#8c8c8c",
                                            borderRadius: 4,
                                            border: "1px solid #d9d9d9",
                                            cursor: "pointer",
                                        }}
                                    >
                                        {t("pages.softphone.dismiss")}
                                    </button>
                                </div>
                            </div>
                        )}
                        {/* Mic Test & WebRTC Audio Diagnostics (Idle Mode, Dev only) */}
                        {isDevEnv && <SoftphoneMicDiagnostics inCall={false} />}

                        <button type="button" className="sp__close" onClick={() => setPinnedOpen(false)}>
                            {td("Hide", { source: "en" })}
                        </button>
                    </div>
                </section>
            )}

            {/* Inbound ringing */}
            {ringingInbound && activeCall && !incomingInDock && (
                <section className="sp sp--incoming" aria-label={td("Phone, incoming call", { source: "en" })}>
                    <header className="sp__head">
                        <span className={statusDotClass} />
                        {headerTitle}
                        {isOnCallList && (
                            <button
                                type="button"
                                onClick={() => void handleToggleReceiveCalls()}
                                disabled={togglingReceiveCalls}
                                title={canReceiveCalls ? "You are receiving calls. Click to pause." : "Incoming calls paused. Click to receive calls."}
                                style={{
                                    display: "inline-flex",
                                    alignItems: "center",
                                    gap: 4,
                                    fontSize: 11,
                                    padding: "2px 8px",
                                    borderRadius: 999,
                                    border: "1px solid",
                                    borderColor: canReceiveCalls ? "rgba(16, 185, 129, 0.4)" : "rgba(148, 163, 184, 0.4)",
                                    background: canReceiveCalls ? "rgba(16, 185, 129, 0.1)" : "rgba(148, 163, 184, 0.1)",
                                    color: canReceiveCalls ? "#10b981" : "#94a3b8",
                                    cursor: "pointer",
                                    fontWeight: 600,
                                    marginLeft: "auto",
                                    marginRight: 6,
                                }}
                            >
                                <span
                                    style={{
                                        width: 6,
                                        height: 6,
                                        borderRadius: "50%",
                                        background: canReceiveCalls ? "#10b981" : "#94a3b8",
                                    }}
                                />
                                {canReceiveCalls ? "Calls ON" : "Calls OFF"}
                            </button>
                        )}
                        <span className="sp__signal" data-quality={quality} title={`Connection: ${connectionQuality}`}>
                            <i />
                            <i />
                            <i />
                        </span>
                    </header>
                    <div className="sp__body">
                        <CallIdentity name={titleName} peer={activeCall.peer} leadUrl={displayLeadUrl}>
                            {isAdmin && isForwarded && lastForwardedUser ? (
                                <span className="sp__lead" data-forwarded="true">
                                    Forwarded · Last user: {lastForwardedUser.name}
                                </span>
                            ) : inboundRoute?.matched ? (
                                <span className="sp__lead">
                                    {callRoutingReason === "lead_owner" ? "Lead owner" : "Call pool"}
                                </span>
                            ) : matchSummaryLabel ? (
                                displayMultipleMatchesUrl ? (
                                    <Link
                                        href={displayMultipleMatchesUrl}
                                        className="sp__lead sp__lead--link"
                                        title={`View ${matchCount} matching leads in CRM`}
                                    >
                                        {matchSummaryLabel}
                                        <ExternalLink size={12} style={{ display: "inline", marginLeft: 4, verticalAlign: "-1px" }} />
                                    </Link>
                                ) : (
                                    <span className="sp__lead">{matchSummaryLabel}</span>
                                )
                            ) : null}
                        </CallIdentity>
                        <CallStateBadge stage={activeCall.stage} />
                        {isPlayingVoiceMessage && (
                            <div style={{
                                padding: "8px 12px",
                                background: "rgba(59, 130, 246, 0.1)",
                                border: "1px solid rgba(59, 130, 246, 0.2)",
                                borderRadius: 6,
                                color: "#1d4ed8",
                                fontSize: 12,
                                textAlign: "center",
                                margin: "8px 0"
                            }}>
                                <strong>{td("Voice Fallback:", { source: "en" })}</strong> {voiceMessageStatus}
                            </div>
                        )}
                        <div className="sp__actions">
                            <button type="button" className="act act--danger" onClick={() => void handleDeclineInbound()}>
                                <span className="act__btn">
                                    <svg viewBox="0 0 24 24" style={{ transform: "rotate(135deg)" }}>
                                        <path d="M5.5 4h2.6a1.5 1.5 0 0 1 1.5.8l1 3a1.5 1.5 0 0 1-.4 1.6l-1.6 1.4a16 16 0 0 0 5.6 5.6l1.4-1.6a1.5 1.5 0 0 1 1.6-.4l3 1.1a1.5 1.5 0 0 1 .8 1.4v2.6A1.5 1.5 0 0 1 18.4 20 17 17 0 0 1 4 5.6 1.5 1.5 0 0 1 5.5 4z" />
                                    </svg>
                                </span>
                                {td("Decline", { source: "en" })}
                            </button>
                            <button
                                type="button"
                                className="act"
                                aria-pressed={isRingingMuted}
                                onClick={() => setIsRingingMuted((prev) => !prev)}
                                title={isRingingMuted ? "Unmute incoming call ringing" : "Mute incoming call ringing"}
                            >
                                <span className="act__btn">
                                    {isRingingMuted ? (
                                        <BellOff size={24} strokeWidth={2} />
                                    ) : (
                                        <Bell size={24} strokeWidth={2} />
                                    )}
                                </span>
                                {isRingingMuted ? t("pages.softphone.unmute_ring") : t("pages.softphone.mute_ring")}
                            </button>
                            <button type="button" className="act act--ok" onClick={handleAnswerInbound}>
                                <span className="act__btn">
                                    <svg viewBox="0 0 24 24">
                                        <path d="M5.5 4h2.6a1.5 1.5 0 0 1 1.5.8l1 3a1.5 1.5 0 0 1-.4 1.6l-1.6 1.4a16 16 0 0 0 5.6 5.6l1.4-1.6a1.5 1.5 0 0 1 1.6-.4l3 1.1a1.5 1.5 0 0 1 .8 1.4v2.6A1.5 1.5 0 0 1 18.4 20 17 17 0 0 1 4 5.6 1.5 1.5 0 0 1 5.5 4z" />
                                    </svg>
                                </span>
                                {td("Answer", { source: "en" })}
                            </button>
                        </div>
                    </div>
                </section>
            )}

            {/* Call waiting, when the live call is drawn outside the dock */}
            {!liveCallInDock && callWaitingBanner && (
                <section className="sp sp--waiting" aria-label={td("Phone, call waiting", { source: "en" })}>
                    <div className="sp__body">{callWaitingBanner}</div>
                </section>
            )}

            {/* Live / outbound call */}
            {liveCallInDock && inCall && activeCall && callMinimized && (
                <MinimizedCallBar
                    call={activeCall}
                    name={titleName}
                    elapsed={elapsed}
                    error={activeCall.stage === "connecting" ? (state.lastCallError ?? null) : null}
                    callWaiting={callWaitingBanner}
                    expandRef={callViewToggleRef}
                    onExpand={() => changeCallView(false)}
                    onToggleMute={() => setMuted(!activeCall.muted)}
                    onEnd={() => void hangup()}
                />
            )}
            {/* Hidden, not removed, while minimised: the mic diagnostics inside keep their recording. */}
            {liveCallInDock && inCall && activeCall && (
                <section className="sp sp--active" hidden={callMinimized} aria-label={td("Phone, in call", { source: "en" })}>
                    <header className="sp__head">
                        <span className={statusDotClass} />
                        {headerTitle}
                        {isOnCallList && (
                            <button
                                type="button"
                                onClick={() => void handleToggleReceiveCalls()}
                                disabled={togglingReceiveCalls}
                                title={canReceiveCalls ? "You are receiving calls. Click to pause." : "Incoming calls paused. Click to receive calls."}
                                style={{
                                    display: "inline-flex",
                                    alignItems: "center",
                                    gap: 4,
                                    fontSize: 11,
                                    padding: "2px 8px",
                                    borderRadius: 999,
                                    border: "1px solid",
                                    borderColor: canReceiveCalls ? "rgba(16, 185, 129, 0.4)" : "rgba(148, 163, 184, 0.4)",
                                    background: canReceiveCalls ? "rgba(16, 185, 129, 0.1)" : "rgba(148, 163, 184, 0.1)",
                                    color: canReceiveCalls ? "#10b981" : "#94a3b8",
                                    cursor: "pointer",
                                    fontWeight: 600,
                                    marginLeft: "auto",
                                    marginRight: 6,
                                }}
                            >
                                <span
                                    style={{
                                        width: 6,
                                        height: 6,
                                        borderRadius: "50%",
                                        background: canReceiveCalls ? "#10b981" : "#94a3b8",
                                    }}
                                />
                                {canReceiveCalls ? "Calls ON" : "Calls OFF"}
                            </button>
                        )}
                        <span className="sp__signal" data-quality={quality} title={`Connection: ${connectionQuality}`}>
                            <i />
                            <i />
                            <i />
                        </span>
                        <button
                            ref={callMinimized ? undefined : callViewToggleRef}
                            type="button"
                            className="sp__minimize"
                            onClick={() => changeCallView(true)}
                            aria-label={t("pages.softphone.minimize_call")}
                            title={t("pages.softphone.minimize_call")}
                        >
                            <Minus size={18} aria-hidden="true" />
                        </button>
                    </header>
                    <div className="sp__body">
                        {!callMinimized && callWaitingBanner}
                        <CallIdentity name={titleName} peer={activeCall.peer} leadUrl={displayLeadUrl}>
                            {isAdmin && isForwarded && lastForwardedUser ? (
                                <span className="sp__lead" data-forwarded="true">
                                    Forwarded · Last user: {lastForwardedUser.name}
                                </span>
                            ) : matchedLead ? (
                                <span className="sp__lead">{td("Matching lead", { source: "en" })}</span>
                            ) : matchSummaryLabel ? (
                                displayMultipleMatchesUrl ? (
                                    <Link
                                        href={displayMultipleMatchesUrl}
                                        className="sp__lead sp__lead--link"
                                        title={`View ${matchCount} matching leads in CRM`}
                                    >
                                        {matchSummaryLabel}
                                        <ExternalLink size={12} style={{ display: "inline", marginLeft: 4, verticalAlign: "-1px" }} />
                                    </Link>
                                ) : (
                                    <span className="sp__lead">{matchSummaryLabel}</span>
                                )
                            ) : null}
                        </CallIdentity>
                        <CallStateBadge stage={activeCall.stage} />
                        {/* Only once media actually flows — a running timer over "Calling…" was the confusing part this replaces. */}
                        {activeCall.stage === "connected" && elapsed !== null && (
                            <p className="sp__timer" role="timer">{elapsed}</p>
                        )}
                        {activeCall.stage === "connecting" && state.lastCallError && (
                            <p className="sp__note sp__note--danger">{state.lastCallError}</p>
                        )}
                        <div className="sp__actions">
                            <button type="button" className="act" aria-pressed={activeCall.muted} onClick={() => setMuted(!activeCall.muted)}>
                                <span className="act__btn">
                                    <svg viewBox="0 0 24 24">
                                        <rect x="9" y="3" width="6" height="11" rx="3" />
                                        <path d="M5 11a7 7 0 0 0 14 0M12 18v3" />
                                        {!activeCall.muted && <path d="M3 3l18 18" />}
                                    </svg>
                                </span>
                                {activeCall.muted ? "Unmute" : "Mute"}
                            </button>
                            <button type="button" className="act act--danger" onClick={() => {
                                // "call ended" is logged by the effect that watches the
                                // call end, so a hang-up from the other side logs too.
                                void hangup();
                            }}>
                                <span className="act__btn">
                                    <svg viewBox="0 0 24 24" style={{ transform: "rotate(135deg)" }}>
                                        <path d="M5.5 4h2.6a1.5 1.5 0 0 1 1.5.8l1 3a1.5 1.5 0 0 1-.4 1.6l-1.6 1.4a16 16 0 0 0 5.6 5.6l1.4-1.6a1.5 1.5 0 0 1 1.6-.4l3 1.1a1.5 1.5 0 0 1 .8 1.4v2.6A1.5 1.5 0 0 1 18.4 20 17 17 0 0 1 4 5.6 1.5 1.5 0 0 1 5.5 4z" />
                                    </svg>
                                </span>
                                {td("End", { source: "en" })}
                            </button>
                        </div>

                        {/* Mic Test Diagnostic Section during call (Dev only) */}
                        {isDevEnv && (
                            <SoftphoneMicDiagnostics
                                inCall={true}
                                activeCallId={activeCall.id}
                                isCallConnected={activeCall.stage === "connected"}
                            />
                        )}
                    </div>
                </section>
            )}

            {/* Floating Launcher Pill when dock is collapsed/idle (Dev only) */}
            {isDevEnv && !open && !hasCall && !callFailure && (
                <button
                    type="button"
                    className="sp__launcher"
                    onClick={() => setPinnedOpen(true)}
                    aria-label={td("Phone & Mic Test", { source: "en" })}
                    title={td("Open Phone & Mic Test", { source: "en" })}
                >
                    <span className={statusDotClass} />
                    <Phone size={14} />
                    <span>{headerTitle}</span>
                </button>
            )}

        </>
    );
}
