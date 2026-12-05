import { router } from "@inertiajs/react";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import { Modal } from "@/Components/Redesign/primitives/Modal";
import useTranslation from "@/Hooks/useTranslation";
import { formatReleaseDate } from "../adapters/dates";
import { categoryIcon, entryKey } from "../config/whatsNewConfig";
import type { WhatsNewEntryState } from "../hooks/useWhatsNewEntries";
import type { TourLaunchFailure } from "../hooks/useLaunchTour";

interface EntryModalProps {
    entry: WhatsNewEntryState | null;
    onClose: () => void;
    onStartTour: (entry: WhatsNewEntryState) => void;
    launching: boolean;
    failure: TourLaunchFailure | null;
}

/** A feature's details: what it is, how to use it, and the action that starts its guided tour. */
export default function EntryModal({ entry, onClose, onStartTour, launching, failure }: EntryModalProps) {
    const { t, locale } = useTranslation();

    if (!entry) return null;

    const steps = Array.from({ length: entry.guideSteps }, (_, i) => t(entryKey(entry.slug, `guide.${i + 1}`)));
    const failureReason = failure && failure.id === entry.tourId ? failure.reason : null;

    const footer = (
        <div className="wn-modal__footer">
            <Button variant="ghost" onClick={onClose}>
                {t("whats_new.page.close")}
            </Button>
            {entry.tourId ? (
                <Button
                    variant="primary"
                    icon={<Icon name="target" size={14} />}
                    loading={launching}
                    onClick={() => onStartTour(entry)}
                >
                    {launching ? t("whats_new.page.starting_tour") : t("whats_new.page.start_tour")}
                </Button>
            ) : entry.targetUrl ? (
                <Button
                    variant="primary"
                    icon={<Icon name="arrow-right" size={14} />}
                    onClick={() => router.visit(entry.targetUrl!)}
                >
                    {t("whats_new.page.go_to_feature")}
                </Button>
            ) : null}
        </div>
    );

    return (
        <Modal
            open
            title={t(entryKey(entry.slug, "title"))}
            subtitle={
                <span className="wn-modal__subtitle">
                    <Badge variant={entry.kind === "improved" ? "blue" : "green"}>
                        {t(entry.kind === "improved" ? "whats_new.page.kind_improved" : "whats_new.page.kind_new")}
                    </Badge>
                    <span className="wn-modal__category">
                        <Icon name={categoryIcon(entry.category)} size={13} />
                        {t(`whats_new.categories.${entry.category}`)}
                    </span>
                    <span>·</span>
                    <span>{t("whats_new.page.published_on", { date: formatReleaseDate(entry.publishedAt, locale) })}</span>
                </span>
            }
            onClose={onClose}
            closeOnBackdrop
            closeAriaLabel={t("whats_new.page.close")}
            maxWidth={600}
            footer={footer}
        >
            <div className="wn-modal">
                <p className="wn-modal__lead">{t(entryKey(entry.slug, "summary"))}</p>
                <p className="wn-modal__body">{t(entryKey(entry.slug, "body"))}</p>

                {steps.length > 0 ? (
                    <section aria-labelledby={`wn-howto-${entry.slug}`} className="wn-modal__howto">
                        <h3 id={`wn-howto-${entry.slug}`} className="wn-section-label">
                            {t("whats_new.page.how_to_use")}
                        </h3>
                        <ol className="wn-steps">
                            {steps.map((step, index) => (
                                <li key={index} className="wn-steps__item">
                                    <span className="wn-steps__number" aria-hidden="true">
                                        {index + 1}
                                    </span>
                                    <span>{step}</span>
                                </li>
                            ))}
                        </ol>
                    </section>
                ) : null}

                {failureReason ? (
                    <p className="wn-modal__error" role="alert">
                        {t(failureReason === "no_target" ? "whats_new.errors.no_tour_target" : "whats_new.errors.tour_failed")}
                    </p>
                ) : null}
            </div>
        </Modal>
    );
}
