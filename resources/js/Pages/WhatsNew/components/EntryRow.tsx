import Icon from "@/Components/Redesign/primitives/Icon";
import useTranslation from "@/Hooks/useTranslation";
import { formatReleaseDate } from "../adapters/dates";
import { categoryIcon, entryKey } from "../config/whatsNewConfig";
import type { WhatsNewEntryState } from "../hooks/useWhatsNewEntries";

interface EntryRowProps {
    entry: WhatsNewEntryState;
    onOpen: (entry: WhatsNewEntryState) => void;
}

/** A compact row under "Earlier". */
export default function EntryRow({ entry, onOpen }: EntryRowProps) {
    const { t, locale } = useTranslation();

    return (
        <li>
            <button type="button" className="wn-row" onClick={() => onOpen(entry)}>
                <span className="wn-row__icon" aria-hidden="true">
                    <Icon name={categoryIcon(entry.category)} size={14} />
                </span>
                <span className="wn-row__text">
                    <span className="wn-row__title">{t(entryKey(entry.slug, "title"))}</span>
                    <span className="wn-row__summary">{t(entryKey(entry.slug, "summary"))}</span>
                </span>
                <span className="wn-row__meta">
                    {entry.kind === "improved" ? (
                        <span className="wn-row__kind wn-row__kind--improved">{t("whats_new.page.kind_improved")}</span>
                    ) : null}
                    {entry.tourId ? (
                        <span className="wn-row__tour" title={t("whats_new.page.has_tour")}>
                            <Icon name="target" size={13} />
                            <span className="wn-sr-only">{t("whats_new.page.has_tour")}</span>
                        </span>
                    ) : null}
                    <span className="wn-row__date">{formatReleaseDate(entry.publishedAt, locale)}</span>
                    <Icon name="chevron-right" size={14} />
                </span>
            </button>
        </li>
    );
}
