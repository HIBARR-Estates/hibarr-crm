/**
 * Pure logic for the lead's first-contact timer: which state to show and what to put in it. No React,
 * so it can be tested on its own. The server decides the deadline (it counts only the channel's
 * working hours); the browser only counts down to it, against the server's clock.
 */

export type ContactMethod = "call" | "whatsapp" | "email";

export interface ContactSla {
    id: number;
    lead_entry_id: number;
    status: "awaiting_owner" | "running" | "met";
    first_contact_seconds: number;
    recommended_method: ContactMethod | null;
    window: { timezone: string; days: number[]; start: string; end: string } | null;
    owner: { id: number; name: string | null } | null;
    started_at: string | null;
    due_at: string | null;
    /** Running outside the channel's hours: the deadline waits for the window to reopen. */
    paused: boolean;
    resumes_at: string | null;
    breached: boolean;
    breached_at: string | null;
    contacted_at: string | null;
    contact_method: ContactMethod | null;
    contacted_by: { id: number; name: string | null } | null;
    used_recommended_method: boolean | null;
    elapsed_working_seconds: number | null;
    met_in_time: boolean | null;
    /** Working time left at `server_now` for a running clock with working hours, else null. */
    remaining_working_seconds?: number | null;
    /** When the working period at `server_now` ends: the countdown does not run past it. */
    window_closes_at?: string | null;
    /** A person stopped the clock by hand: it holds `remaining_working_seconds` until resumed. */
    manually_paused?: boolean;
    paused_at?: string | null;
    paused_by?: { id: number; name: string | null } | null;
    pause_reason?: string | null;
    /** The lead came in outside the channel's hours and follows the channel's after-hours rule. */
    after_hours?: boolean;
    /** When the clock starts, while that is still ahead (an after-hours lead's fixed start time). */
    starts_at?: string | null;
    server_now: string;
}

export type SlaPhase =
    | "awaiting_owner"
    | "running"
    | "due_soon"
    | "overdue"
    | "paused"
    | "manual_pause"
    | "scheduled"
    | "met"
    | "met_late";

export interface SlaView {
    phase: SlaPhase;
    /** Seconds left (running, due_soon), seconds past the deadline (overdue), or time taken (met). */
    seconds: number;
}

/** The last quarter of the limit counts as "due soon". */
const DUE_SOON_FRACTION = 0.25;

/** How far the server's clock is ahead of the browser's, so the countdown follows the server. */
export function serverOffsetMs(sla: Pick<ContactSla, "server_now">, clientNowMs: number): number {
    const server = Date.parse(sla.server_now);
    return Number.isFinite(server) ? server - clientNowMs : 0;
}

export function slaView(sla: ContactSla, nowMs: number): SlaView {
    if (sla.status === "awaiting_owner") {
        return { phase: "awaiting_owner", seconds: 0 };
    }
    if (sla.status === "met") {
        return {
            phase: sla.met_in_time === false ? "met_late" : "met",
            seconds: sla.elapsed_working_seconds ?? 0,
        };
    }

    if (sla.manually_paused) {
        // Held by a person: the time left is frozen, and a held clock is never overdue.
        return {
            phase: "manual_pause",
            seconds: Math.max(0, sla.remaining_working_seconds ?? sla.first_contact_seconds),
        };
    }

    const startsAt = sla.starts_at ? Date.parse(sla.starts_at) : NaN;
    if (Number.isFinite(startsAt) && startsAt > nowMs) {
        // An after-hours lead: the clock has not started yet, so nothing counts down.
        return { phase: "scheduled", seconds: sla.first_contact_seconds };
    }

    const due = sla.due_at ? Date.parse(sla.due_at) : NaN;
    if (!Number.isFinite(due)) {
        return { phase: "running", seconds: sla.first_contact_seconds };
    }
    const wallRemaining = Math.ceil((due - nowMs) / 1000);
    const remaining = workingRemaining(sla, nowMs, wallRemaining);
    if (wallRemaining <= 0) {
        // Past the deadline. A window that is closed does not pause an overdue clock: it is late.
        return { phase: "overdue", seconds: Math.abs(wallRemaining) };
    }
    if (sla.paused) {
        return { phase: "paused", seconds: remaining };
    }
    return {
        phase: remaining <= sla.first_contact_seconds * DUE_SOON_FRACTION ? "due_soon" : "running",
        seconds: remaining,
    };
}

/**
 * What the countdown shows. With working hours the wall-clock distance to the deadline would count the
 * hours the channel is closed ("16h left" when nine working minutes are), so the server sends the
 * working time left at its clock and the browser counts that down. It never reaches zero before the
 * deadline does: the window closing is the server's call (the next refresh shows the pause).
 */
function workingRemaining(sla: ContactSla, nowMs: number, wallRemaining: number): number {
    const atServer = sla.remaining_working_seconds;
    const serverNow = Date.parse(sla.server_now);
    if (sla.paused || atServer === null || atServer === undefined || !Number.isFinite(serverNow)) {
        return wallRemaining;
    }
    // Closed time is not working time: stop deducting at the moment the window closes.
    const closesAt = sla.window_closes_at ? Date.parse(sla.window_closes_at) : NaN;
    const countedUntil = Number.isFinite(closesAt) ? Math.min(nowMs, closesAt) : nowMs;
    const elapsed = Math.max(0, Math.floor((countedUntil - serverNow) / 1000));
    return Math.min(wallRemaining, Math.max(1, atServer - elapsed));
}

/** "04:32" under an hour, "2h 05m" from an hour up. Never negative. */
export function formatClock(totalSeconds: number): string {
    const seconds = Math.max(0, Math.floor(totalSeconds));
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const rest = seconds % 60;
    const two = (n: number) => String(n).padStart(2, "0");
    return hours > 0 ? `${hours}h ${two(minutes)}m` : `${two(minutes)}:${two(rest)}`;
}

/** "45s", "5m", "1h 30m": the limit or time taken in short, language-neutral units. */
export function formatDurationShort(totalSeconds: number): string {
    const seconds = Math.max(0, Math.round(totalSeconds));
    if (seconds < 60) return `${seconds}s`;
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const rest = seconds % 60;
    if (hours > 0) return minutes > 0 ? `${hours}h ${minutes}m` : `${hours}h`;
    return rest > 0 ? `${minutes}m ${rest}s` : `${minutes}m`;
}

/** Whether the timer still needs to tick or poll: an ended clock never changes again. */
export function isLive(sla: ContactSla): boolean {
    return sla.status !== "met";
}
