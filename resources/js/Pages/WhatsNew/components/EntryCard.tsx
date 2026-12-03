import Badge from "@/Components/Redesign/primitives/Badge";
import Icon from "@/Components/Redesign/primitives/Icon";
import useTranslation from "@/Hooks/useTranslation";
import { formatReleaseDate } from "../adapters/dates";
import { categoryIcon, entryKey } from "../config/whatsNewConfig";
import type { WhatsNewEntryState } from "../hooks/useWhatsNewEntries";

interface EntryCardProps {
    entry: WhatsNewEntryState;
    /** The large card at the top of New for you. */
    hero?: boolean;
    onOpen: (entry: WhatsNewEntryState) => void;
}

/** A feature in "New for you": category, kind, title, summary, date and whether it has a tour. */
export default function EntryCard({ entry, hero = false, onOpen }: EntryCardProps) {
    const { t, locale } = useTranslation();
    const unread = entry.isNew && !entry.opened;

    return (
        <button
            type="button"
            className={`wn-card${hero ? " wn-card--hero" : ""}${unread ? " wn-card--unread" : ""}`}
            onClick={() => onOpen(entry)}
            aria-label={`${t(entryKey(entry.slug, "title"))} — ${t("whats_new.page.view_details")}`}
        >
            <span className="wn-card__top">
                <span className="wn-card__icon" aria-hidden="true">
                    <Icon name={categoryIcon(entry.category)} size={hero ? 20 : 16} />
                </span>
                <span className="wn-card__category">{t(`whats_new.categories.${entry.category}`)}</span>
                <span className="wn-card__spacer" />
                <Badge variant={entry.kind === "improved" ? "blue" : "green"}>
                    {t(entry.kind === "improved" ? "whats_new.page.kind_improved" : "whats_new.page.kind_new")}
                </Badge>
                {unread ? (
                    <span className="wn-unread-dot" title={t("whats_new.page.unread")}>
                        <span className="wn-sr-only">{t("whats_new.page.unread")}</span>
                    </span>
                ) : null}
            </span>
            <span className="wn-card__title">{t(entryKey(entry.slug, "title"))}</span>
            <span className="wn-card__summary">{t(entryKey(entry.slug, "summary"))}</span>
            {hero ? <span className="wn-card__body">{t(entryKey(entry.slug, "body"))}</span> : null}
            <span className="wn-card__foot">
                <span className="wn-card__date">
                    {t("whats_new.page.published_on", { date: formatReleaseDate(entry.publishedAt, locale) })}
                </span>
                {entry.tourId ? (
                    <span className="wn-chip">
                        <Icon name="target" size={12} />
                        {t("whats_new.page.has_tour")}
                    </span>
                ) : null}
                <span className="wn-card__spacer" />
                <span className="wn-card__more">
                    {t("whats_new.page.view_details")}
                    <Icon name="arrow-right" size={14} />
                </span>
            </span>
        </button>
    );
}
