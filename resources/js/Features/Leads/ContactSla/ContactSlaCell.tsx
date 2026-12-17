import { useRef } from "react";
import { Link } from "@inertiajs/react";
import { Tooltip } from "antd";
import { Icon } from "@/Components/Redesign";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import ClickToCallButton from "@/Components/ClickToCallButton";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import { leadCallPhones } from "@/lib/leadCallPhones";
import type { Lead } from "@/Types/api/leads";
import {
    formatClock,
    formatDurationShort,
    serverOffsetMs,
    slaView,
    type ContactMethod,
    type ContactSla,
    type SlaPhase,
} from "@/Pages/Leads/Redesign/adapters/contactSla";
import {
    CONTACT_METHOD_LABELS,
    ctaActionFor,
    leadActionHref,
    whatsappUrl,
    type ContactCtaActions,
} from "./contactCta";
import useSharedNow from "./useSharedNow";

const PHASE_STYLE: Record<
    SlaPhase,
    { bg: string; border: string; color: string }
> = {
    awaiting_owner: { bg: T.SURFACE_2, border: T.BORDER, color: T.TEXT_MUTED },
    running: { bg: T.BLUE_LIGHT, border: T.BORDER, color: T.BLUE_DARK },
    due_soon: { bg: T.AMBER_SOFT, border: T.AMBER_MID, color: T.AMBER },
    overdue: { bg: T.RED_SOFT, border: T.RED, color: T.RED },
    paused: { bg: T.SURFACE_2, border: T.BORDER, color: T.TEXT_MUTED },
    manual_pause: { bg: T.SURFACE_2, border: T.BORDER, color: T.TEXT_MUTED },
    scheduled: { bg: T.SURFACE_2, border: T.BORDER, color: T.TEXT_MUTED },
    met: { bg: T.GREEN_LIGHT, border: T.GREEN_MID, color: T.GREEN },
    met_late: { bg: T.AMBER_SOFT, border: T.AMBER_MID, color: T.AMBER },
};

const METHOD_ICON: Record<ContactMethod, string> = {
    call: "phone",
    whatsapp: "message",
    email: "mail",
};

interface ContactSlaCellProps {
    lead: Lead;
    /** This lead's clock, or undefined when the channel it came through sets none (or it is still loading). */
    sla: ContactSla | undefined;
    /** Whether the clocks have arrived: until then the cell shows a placeholder, not "no clock". */
    loaded: boolean;
    actions: Partial<ContactCtaActions> | null | undefined;
    /** Whether this user can place a call from the CRM (computed once by the page). */
    canCall: boolean;
}

/**
 * The lead table's "time to contact" cell: the countdown (or how first contact went), and, while
 * the lead is still waiting to be contacted, a button for the recommended method. What the button
 * does comes from the company's setting (Settings > Leads): place the call, open WhatsApp, open the
 * lead with the email composer or the log form ready, or just open the lead.
 */
export default function ContactSlaCell({
    lead,
    sla,
    loaded,
    actions,
    canCall,
}: ContactSlaCellProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    const sharedNow = useSharedNow();
    // The browser's clock may differ from the server's; the countdown follows the server's.
    const offset = useRef(0);
    const seen = useRef<string | null>(null);
    if (sla && seen.current !== sla.server_now) {
        seen.current = sla.server_now;
        offset.current = serverOffsetMs(sla, Date.now());
    }

    if (!sla) {
        return (
            <span
                style={{ color: T.TEXT_HINT }}
                aria-label={
                    loaded ? undefined : td("Loading", { source: "en" })
                }
            >
                {loaded ? "—" : "…"}
            </span>
        );
    }

    const view = slaView(sla, sharedNow + offset.current);
    const style = PHASE_STYLE[view.phase];
    const label = {
        awaiting_owner: td("Waiting for an owner", { source: "en" }),
        running: formatClock(view.seconds),
        due_soon: formatClock(view.seconds),
        overdue: `${td("Overdue", { source: "en" })} ${formatClock(view.seconds)}`,
        paused: td("Paused", { source: "en" }),
        manual_pause: `${t("pages.leads.sla.cell_on_hold")} ${formatClock(view.seconds)}`,
        scheduled: t("pages.leads.sla.cell_starts_later"),
        met: `${td("Contacted in", { source: "en" })} ${formatDurationShort(view.seconds)}`,
        met_late: `${td("Contacted late", { source: "en" })} (${formatDurationShort(view.seconds)})`,
    }[view.phase];

    const method = sla.recommended_method;
    const ended = sla.status === "met";
    const leadHref = route("lead-contact.show", lead.id);

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-testid="lead-contact-sla"
            data-phase={view.phase}
        >
            <span
                role="status"
                className="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold tabular-nums"
                style={{
                    background: style.bg,
                    borderColor: style.border,
                    color: style.color,
                }}
            >
                <Icon name={ended ? "check-square" : "clock"} size={13} />
                {label}
            </span>
            {!ended && method && (
                <CtaButton
                    lead={lead}
                    method={method}
                    action={ctaActionFor(method, actions)}
                    canCall={canCall}
                    leadHref={leadHref}
                />
            )}
        </div>
    );
}

function CtaButton({
    lead,
    method,
    action,
    canCall,
    leadHref,
}: {
    lead: Lead;
    method: ContactMethod;
    action: ReturnType<typeof ctaActionFor>;
    canCall: boolean;
    leadHref: string;
}) {
    const { td } = useTd();
    const phones = leadCallPhones(lead);
    const phone = phones[0]?.phone ?? "";
    const label = td(CONTACT_METHOD_LABELS[method], { source: "en" });
    const className =
        "inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors hover:bg-gray-50";
    const style = {
        borderColor: T.BORDER,
        color: T.BLUE_DARK,
        background: T.SURFACE,
    };
    const content = (
        <>
            <Icon name={METHOD_ICON[method]} size={13} />
            {label}
        </>
    );
    // Row clicks must not also open the lead.
    const stop = (event: { stopPropagation: () => void }) =>
        event.stopPropagation();

    if (action === "call" && canCall && phone) {
        return (
            <span onClick={stop}>
                <ClickToCallButton
                    phone={phone}
                    phones={phones}
                    entity={{ type: "lead", id: lead.id }}
                    variant="link"
                    className={className}
                    title={td("Call this lead now", { source: "en" })}
                    ariaLabel={`${label}: ${lead.client_name ?? ""}`}
                    dataAction="contact-cta"
                >
                    {content}
                </ClickToCallButton>
            </span>
        );
    }

    if (action === "open_whatsapp") {
        const url = whatsappUrl(phone);
        if (url) {
            return (
                <Tooltip
                    title={td(
                        "Opens WhatsApp. Log the message on the lead afterwards to stop the clock.",
                        { source: "en" },
                    )}
                >
                    <a
                        href={url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className={className}
                        style={style}
                        onClick={stop}
                        data-action="contact-cta"
                    >
                        {content}
                    </a>
                </Tooltip>
            );
        }
    }

    // Everything else continues on the lead page: with the composer or log form ready, or plain.
    // A call or WhatsApp that could not run here (no line, no number) lands here too.
    const href =
        action === "log_action" || action === "compose_email"
            ? leadActionHref(leadHref, action)
            : leadHref;
    return (
        <Link
            href={href}
            className={className}
            style={style}
            onClick={stop}
            data-action="contact-cta"
        >
            {content}
        </Link>
    );
}
