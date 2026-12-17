import { Deferred, usePage } from "@inertiajs/react";
import useTranslation from "@/Hooks/useTranslation";
import {
    CONTACT_AGE_COLORS,
    contactAgeDays,
    contactAgeTone,
} from "@/Components/Redesign/ContactRhythmStrip";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import type { LeadLastContact } from "../../types";

interface ContactRhythmCardProps {
    lastContact: LeadLastContact | null | undefined;
    /** Lost / not fit: the age reads grey whatever it is. */
    closed?: boolean;
}

const LABEL_STYLE = {
    fontSize: 12,
    fontWeight: 600,
    letterSpacing: "0.08em",
    textTransform: "uppercase" as const,
    color: T.TEXT_MUTED,
};

/**
 * Lead page card under the AI summary: how often the lead was really contacted in the last 30 days (navy day =
 * we reached out, blue day = they replied) and how long ago we last did. Gaps stand out.
 */
export function ContactRhythmCard({
    lastContact,
    closed = false,
}: ContactRhythmCardProps) {
    const { t } = useTranslation();
    const rhythm = lastContact?.rhythm ?? [];
    const days = lastContact?.age_days ?? contactAgeDays(lastContact?.at);
    const never = !lastContact?.at;
    const tone = contactAgeTone(never ? null : days, closed);
    const touches = rhythm.filter((cell) => cell !== 0).length;

    const age =
        days === 0
            ? t("pages.leads.last_contact.today")
            : days === 1
              ? t("pages.leads.last_contact.day_ago")
              : t("pages.leads.last_contact.days_ago", { count: days ?? 0 });

    return (
        <section
            data-tour="lead-contact-rhythm"
            className="mb-4"
            style={{
                border: `1px solid ${T.BORDER}`,
                borderRadius: 12,
                background: T.SURFACE,
                padding: "14px 18px",
            }}
            aria-label={t("pages.leads.last_contact.aria", {
                days: rhythm.length,
            })}
        >
            <div
                className="flex flex-wrap items-baseline"
                style={{ gap: 12, marginBottom: 10 }}
            >
                <span style={LABEL_STYLE}>
                    {t("pages.leads.last_contact.title", {
                        days: rhythm.length,
                    })}
                </span>
                <span
                    style={{
                        fontSize: 14,
                        fontWeight: 700,
                        color: CONTACT_AGE_COLORS[tone].fg,
                    }}
                >
                    {never
                        ? t("pages.leads.last_contact.never")
                        : t("pages.leads.last_contact.last", { age })}
                </span>
                <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                    {t("pages.leads.last_contact.touches", {
                        count: touches,
                    })}
                </span>
            </div>
            <div className="flex" style={{ gap: 3 }} aria-hidden>
                {rhythm.map((cell, index) => {
                    const today = index === rhythm.length - 1;
                    const empty = cell === 0;
                    return (
                        <span
                            key={index}
                            style={{
                                flex: 1,
                                height: 30,
                                borderRadius: 5,
                                boxSizing: "border-box",
                                background:
                                    cell === 1
                                        ? T.NAVY
                                        : cell === 2
                                          ? T.BLUE
                                          : today
                                            ? T.SURFACE
                                            : T.BORDER,
                                border:
                                    today && empty
                                        ? `2px solid ${T.NAVY}`
                                        : undefined,
                            }}
                        />
                    );
                })}
            </div>
            <div
                className="flex items-center justify-between"
                style={{ marginTop: 6, fontSize: 12, color: T.TEXT_MUTED }}
            >
                <span>
                    {t("pages.leads.last_contact.start", {
                        days: rhythm.length,
                    })}
                </span>
                <span className="inline-flex items-center" style={{ gap: 6 }}>
                    <Dot color={T.NAVY} />
                    {t("pages.leads.last_contact.out")}
                    <span aria-hidden>·</span>
                    <Dot color={T.BLUE} />
                    {t("pages.leads.last_contact.inn")}
                </span>
                <span>{t("pages.leads.last_contact.end")}</span>
            </div>
        </section>
    );
}

function Dot({ color }: { color: string }) {
    return (
        <span
            aria-hidden
            style={{
                width: 7,
                height: 7,
                borderRadius: "50%",
                background: color,
                display: "inline-block",
            }}
        />
    );
}

function ContactRhythmContent({ closed }: { closed: boolean }) {
    const { lastContact } = usePage().props as unknown as {
        lastContact?: LeadLastContact | null;
    };
    return <ContactRhythmCard lastContact={lastContact} closed={closed} />;
}

/**
 * Deferred wrapper for the lead page: the rhythm loads after first paint (`lastContact` is a deferred Inertia
 * prop), so it never holds up the page.
 */
export default function ContactRhythmSection({ closed = false }: { closed?: boolean }) {
    return (
        <Deferred
            data="lastContact"
            fallback={
                <div
                    className="mb-4 animate-pulse"
                    style={{
                        height: 92,
                        borderRadius: 12,
                        background: T.SKELETON,
                    }}
                />
            }
        >
            <ContactRhythmContent closed={closed} />
        </Deferred>
    );
}
