import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import useTranslation from "@/Hooks/useTranslation";
import type { WhatsNewTour } from "@/Types/whats-new";
import { categoryIcon, tourKey } from "../config/whatsNewConfig";
import type { TourLaunchFailure } from "../hooks/useLaunchTour";

interface GuidedToursPanelProps {
    tours: WhatsNewTour[];
    /** Tour ids the user has finished or skipped (auth.user.seen_product_tours). */
    completed: string[];
    launchingId: string | null;
    failure: TourLaunchFailure | null;
    onStart: (tour: WhatsNewTour) => void;
}

/** Every guided tour available to the user, each startable from here. */
export default function GuidedToursPanel({ tours, completed, launchingId, failure, onStart }: GuidedToursPanelProps) {
    const { t } = useTranslation();

    return (
        <section className="wn-panel" data-tour="whats-new-guided-tours" aria-labelledby="wn-guided-tours">
            <header className="wn-panel__head">
                <h2 id="wn-guided-tours" className="wn-panel__title">
                    <Icon name="target" size={16} />
                    {t("whats_new.page.guided_tours")}
                </h2>
                <p className="wn-panel__hint">{t("whats_new.page.guided_tours_hint")}</p>
            </header>

            {tours.length === 0 ? (
                <p className="wn-panel__empty">{t("whats_new.page.no_tours")}</p>
            ) : (
                <ul className="wn-tours">
                    {tours.map((tour) => {
                        const done = completed.includes(tour.id);
                        const failed = failure?.id === tour.id;
                        return (
                            <li key={tour.id} className="wn-tour">
                                <span className="wn-tour__icon" aria-hidden="true">
                                    <Icon name={categoryIcon(tour.category)} size={15} />
                                </span>
                                <span className="wn-tour__text">
                                    <span className="wn-tour__title">
                                        {t(tourKey(tour.id, "title"))}
                                        {done ? <Badge variant="green">{t("whats_new.page.completed")}</Badge> : null}
                                    </span>
                                    <span className="wn-tour__description">{t(tourKey(tour.id, "description"))}</span>
                                    {failed ? (
                                        <span className="wn-tour__error" role="alert">
                                            {t(
                                                failure!.reason === "no_target"
                                                    ? "whats_new.errors.no_tour_target"
                                                    : "whats_new.errors.tour_failed",
                                            )}
                                        </span>
                                    ) : null}
                                </span>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    loading={launchingId === tour.id}
                                    disabled={launchingId !== null && launchingId !== tour.id}
                                    onClick={() => onStart(tour)}
                                    aria-label={`${done ? t("whats_new.page.replay") : t("whats_new.page.start")}: ${t(tourKey(tour.id, "title"))}`}
                                >
                                    {done ? t("whats_new.page.replay") : t("whats_new.page.start")}
                                </Button>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
