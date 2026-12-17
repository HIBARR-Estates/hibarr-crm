import useTranslation from "@/Hooks/useTranslation";
import ContactDayPopover, { rhythmCellDate } from "./ContactDayPopover";
import { REDESIGN_TOKENS as T } from "./tokens";

/** One day of contact: 0 none, 1 we reached out, 2 they reached us. */
export type RhythmCell = 0 | 1 | 2;

export type ContactAgeTone = "green" | "amber" | "red" | "grey";

/** Whole days since `at` (local calendar days), or null when never contacted. */
export function contactAgeDays(
    at: string | null | undefined,
    now: number = Date.now(),
): number | null {
    if (!at) return null;
    const then = new Date(at);
    if (Number.isNaN(then.getTime())) return null;
    const startOf = (d: Date) =>
        new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    return Math.max(
        0,
        Math.round((startOf(new Date(now)) - startOf(then)) / 86_400_000),
    );
}

/** Today to 2 days green, 3 to 6 amber, 7 or more red; closed or never contacted grey. */
export function contactAgeTone(
    days: number | null,
    closed = false,
): ContactAgeTone {
    if (closed || days === null) return "grey";
    if (days <= 2) return "green";
    if (days <= 6) return "amber";
    return "red";
}

export const CONTACT_AGE_COLORS: Record<
    ContactAgeTone,
    { bg: string; fg: string }
> = {
    green: { bg: T.GREEN_LIGHT, fg: T.GREEN },
    amber: { bg: T.AMBER_SOFT, fg: T.AMBER_TEXT },
    red: { bg: T.RED_SOFT, fg: T.RED },
    grey: { bg: T.SURFACE_2, fg: T.TEXT_MUTED },
};

const CELL_COLORS: Record<RhythmCell, string> = {
    0: T.BORDER,
    1: T.NAVY,
    2: T.BLUE,
};

interface ContactRhythmStripProps {
    /** One entry per day, oldest first. */
    rhythm: RhythmCell[];
    lastContactedAt: string | null;
    /** Server-computed age in whole days (`lastContacts[id].age_days`); beats the browser's own count, which can be a day off in another timezone. */
    ageDays?: number | null;
    /** Lost / not fit: the age chip is grey whatever the age. */
    closed?: boolean;
    neverContacted?: boolean;
    /** Hide the age chip, e.g. when the age is written next to the strip. */
    hideChip?: boolean;
    /** With `rhythmFrom`, hovering a cell shows what happened that day. */
    leadId?: number;
    /** Calendar date (YYYY-MM-DD) of the first cell, from the server (`rhythm_from`). */
    rhythmFrom?: string;
}

/**
 * The Leads list's "Last contacted" cell: a strip of day cells (navy = we reached out, blue = they replied)
 * with an age chip. Shared so every list that shows contact rhythm reads the same.
 */
export default function ContactRhythmStrip({
    rhythm,
    lastContactedAt,
    ageDays,
    closed = false,
    neverContacted,
    hideChip = false,
    leadId,
    rhythmFrom,
}: ContactRhythmStripProps) {
    const { t } = useTranslation();
    const days = ageDays ?? contactAgeDays(lastContactedAt);
    const never = neverContacted ?? lastContactedAt == null;
    const tone = contactAgeTone(never ? null : days, closed);
    const colors = CONTACT_AGE_COLORS[tone];
    const label = never
        ? t("pages.leads.last_contact.chip_never")
        : days === 0
          ? t("pages.leads.last_contact.chip_today")
          : t("pages.leads.last_contact.chip_days", { count: days ?? 0 });

    return (
        <span
            className="inline-flex items-center"
            style={{ gap: 10 }}
            role="img"
            aria-label={t("pages.leads.last_contact.aria", {
                days: rhythm.length,
            })}
        >
            <span className="inline-flex" style={{ gap: 2 }}>
                {rhythm.map((cell, index) => {
                    const bar = (
                        <span
                            aria-hidden
                            style={{
                                width: 6,
                                height: 16,
                                borderRadius: 2,
                                background: CELL_COLORS[cell] ?? CELL_COLORS[0],
                            }}
                        />
                    );

                    return leadId != null && rhythmFrom ? (
                        <ContactDayPopover
                            key={index}
                            leadId={leadId}
                            date={rhythmCellDate(rhythmFrom, index)}
                            cell={cell}
                        >
                            {bar}
                        </ContactDayPopover>
                    ) : (
                        <span key={index}>{bar}</span>
                    );
                })}
            </span>
            {!hideChip && (
                <span
                    className="inline-flex items-center whitespace-nowrap"
                    style={{
                        gap: 6,
                        borderRadius: 999,
                        padding: "2px 10px",
                        fontSize: 12,
                        fontWeight: 600,
                        background: colors.bg,
                        color: colors.fg,
                    }}
                >
                    <span
                        aria-hidden
                        style={{
                            width: 7,
                            height: 7,
                            borderRadius: "50%",
                            background: colors.fg,
                        }}
                    />
                    {label}
                </span>
            )}
        </span>
    );
}
