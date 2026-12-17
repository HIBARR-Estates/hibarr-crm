import { Popover } from "antd";
import axios from "axios";
import { useCallback, useRef, useState, type ReactNode } from "react";
import useTranslation from "@/Hooks/useTranslation";
import { REDESIGN_TOKENS as T } from "./tokens";

/** One thing that counted as contact on a day (`GET lead-contact/{id}/last-contact/{date}`). */
export interface ContactDayEvent {
    at: string;
    channel: "call" | "email" | "whatsapp" | "meeting";
    side: "out" | "in";
    /** The event slug, e.g. `call_ended` (answered) or `call_missed` (no answer). */
    kind: string;
}

/** Calendar date (YYYY-MM-DD) of rhythm cell `index`, counting from the date of cell 0. Pure calendar maths. */
export function rhythmCellDate(rhythmFrom: string, index: number): string {
    const [y, m, d] = rhythmFrom.split("-").map(Number);
    const date = new Date(y, (m ?? 1) - 1, (d ?? 1) + index);
    const pad = (n: number) => String(n).padStart(2, "0");
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

const CACHE_MS = 30_000;
const cache = new Map<string, { at: number; events: ContactDayEvent[] }>();

type State =
    | { status: "idle" }
    | { status: "loading" }
    | { status: "error" }
    | { status: "ready"; events: ContactDayEvent[] };

interface ContactDayPopoverProps {
    leadId: number;
    /** YYYY-MM-DD of the day this cell stands for. */
    date: string;
    /** The cell itself: 0 none, 1 we reached out, 2 they replied. */
    cell: 0 | 1 | 2;
    children: ReactNode;
}

/**
 * Hover popover for one rhythm cell: what happened that day (calls, meetings, emails, WhatsApp), with the
 * time and who reached whom, never content. Loaded on first hover and kept for 30 seconds. Empty days open
 * without a request.
 */
export default function ContactDayPopover({
    leadId,
    date,
    cell,
    children,
}: ContactDayPopoverProps) {
    const { t } = useTranslation();
    const [state, setState] = useState<State>({ status: "idle" });
    const inFlight = useRef(false);

    const load = useCallback(async () => {
        if (cell === 0 || inFlight.current) return;
        const key = `${leadId}:${date}`;
        const hit = cache.get(key);
        if (hit && Date.now() - hit.at < CACHE_MS) {
            setState({ status: "ready", events: hit.events });
            return;
        }
        inFlight.current = true;
        setState({ status: "loading" });
        try {
            const res = await axios.get(
                route("lead-contact.last-contact-day", {
                    leadId,
                    date,
                }),
            );
            const events = (res.data?.data ?? []) as ContactDayEvent[];
            cache.set(key, { at: Date.now(), events });
            setState({ status: "ready", events });
        } catch {
            setState({ status: "error" });
        } finally {
            inFlight.current = false;
        }
    }, [cell, date, leadId]);

    const title = new Date(`${date}T12:00:00`).toLocaleDateString(undefined, {
        weekday: "short",
        day: "numeric",
        month: "short",
    });

    return (
        <Popover
            trigger="hover"
            placement="top"
            mouseEnterDelay={0.15}
            onOpenChange={(open) => {
                if (open) void load();
            }}
            title={<span style={{ fontSize: 13 }}>{title}</span>}
            content={
                <div style={{ minWidth: 190, maxWidth: 260, fontSize: 13 }}>
                    {cell === 0 ? (
                        <Muted>{t("pages.leads.last_contact.day.empty")}</Muted>
                    ) : state.status === "error" ? (
                        <Muted>{t("pages.leads.last_contact.day.error")}</Muted>
                    ) : state.status !== "ready" ? (
                        <Muted>{t("pages.leads.last_contact.day.loading")}</Muted>
                    ) : state.events.length === 0 ? (
                        <Muted>{t("pages.leads.last_contact.day.empty")}</Muted>
                    ) : (
                        <ul
                            className="m-0 p-0"
                            style={{ listStyle: "none", display: "grid", gap: 6 }}
                        >
                            {state.events.map((event, index) => (
                                <li
                                    key={`${event.at}-${index}`}
                                    className="flex items-center"
                                    style={{ gap: 8 }}
                                >
                                    <span
                                        aria-hidden
                                        style={{
                                            width: 8,
                                            height: 8,
                                            borderRadius: 2,
                                            flex: "none",
                                            background:
                                                event.side === "out"
                                                    ? T.NAVY
                                                    : T.BLUE,
                                        }}
                                    />
                                    <span style={{ flex: 1, color: T.TEXT }}>
                                        {eventLabel(event, t)}
                                    </span>
                                    <span
                                        style={{
                                            color: T.TEXT_MUTED,
                                            fontVariantNumeric: "tabular-nums",
                                        }}
                                    >
                                        {new Date(event.at).toLocaleTimeString(
                                            undefined,
                                            { hour: "2-digit", minute: "2-digit" },
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            }
        >
            {children}
        </Popover>
    );
}

function Muted({ children }: { children: ReactNode }) {
    return <span style={{ color: T.TEXT_MUTED }}>{children}</span>;
}

function eventLabel(
    event: ContactDayEvent,
    t: (key: string, options?: Record<string, unknown>) => string,
): string {
    const base =
        event.channel === "meeting"
            ? t("pages.leads.last_contact.day.meeting")
            : t(`pages.leads.last_contact.day.${event.channel}_${event.side}`);
    if (event.channel !== "call") return base;
    const outcome =
        event.kind === "call_ended"
            ? t("pages.leads.last_contact.day.answered")
            : t("pages.leads.last_contact.day.no_answer");

    return `${base} · ${outcome}`;
}
