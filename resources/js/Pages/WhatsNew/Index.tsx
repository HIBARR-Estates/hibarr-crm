import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Deferred, usePage } from "@inertiajs/react";
import DashboardLayout, { type PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import ProductTour, { type ProductTourHandle } from "@/Components/ProductTour/ProductTour";
import Button from "@/Components/Redesign/primitives/Button";
import EmptyState from "@/Components/Redesign/primitives/EmptyState";
import Icon from "@/Components/Redesign/primitives/Icon";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import { REDESIGN_FONT_STACK } from "@/Components/Redesign/tokens";
import { useWhatsNewSummary } from "@/Components/WhatsNew/whatsNewSummary";
import useTranslation from "@/Hooks/useTranslation";
import type { WhatsNewEntry, WhatsNewTour } from "@/Types/whats-new";
import { monthKey, monthLabel } from "./adapters/dates";
import EntryCard from "./components/EntryCard";
import EntryModal from "./components/EntryModal";
import EntryRow from "./components/EntryRow";
import GuidedToursPanel from "./components/GuidedToursPanel";
import { CardsSkeleton, RowsSkeleton } from "./components/WhatsNewSkeleton";
import {
    EARLIER_PAGE_SIZE,
    ENTRY_QUERY_PARAM,
    NEW_PAGE_SIZE,
    WHATS_NEW_TOUR_ID,
    WHATS_NEW_TOUR_LABELS,
    WHATS_NEW_TOUR_STEPS,
    entryKey,
} from "./config/whatsNewConfig";
import useLaunchTour from "./hooks/useLaunchTour";
import useWhatsNewEntries, { type WhatsNewEntryState } from "./hooks/useWhatsNewEntries";
import "@/Components/Redesign/redesign.css";
import "./whats-new.css";

interface WhatsNewPageProps extends PageProps {
    tours: WhatsNewTour[];
    /** Deferred. */
    entries?: WhatsNewEntry[];
}

const ALL = "all";

function readEntryParam(): string | null {
    if (typeof window === "undefined") return null;
    return new URLSearchParams(window.location.search).get(ENTRY_QUERY_PARAM);
}

/** Keeps `?entry=<slug>` in step with the open modal (no navigation, no reload). */
function writeEntryParam(slug: string | null): void {
    try {
        const url = new URL(window.location.href);
        if (slug) url.searchParams.set(ENTRY_QUERY_PARAM, slug);
        else url.searchParams.delete(ENTRY_QUERY_PARAM);
        window.history.replaceState(window.history.state, "", url.toString());
    } catch {
        // history unavailable — the modal still works.
    }
}

export default function WhatsNewIndex() {
    const { props } = usePage<WhatsNewPageProps>();
    const { t, locale } = useTranslation();
    const summary = useWhatsNewSummary();
    const tourRef = useRef<ProductTourHandle>(null);
    const { entries, markOpened, markTourStarted } = useWhatsNewEntries(props.entries);
    const { launch, launchingId, failure } = useLaunchTour();

    const [category, setCategory] = useState<string>(ALL);
    const [query, setQuery] = useState("");
    const [openSlug, setOpenSlug] = useState<string | null>(readEntryParam);
    // Rendering is paged: each section shows a page and grows by one on "Show more".
    const [newShown, setNewShown] = useState(NEW_PAGE_SIZE);
    const [earlierShown, setEarlierShown] = useState(EARLIER_PAGE_SIZE);

    // A new filter or search starts again from the first page.
    useEffect(() => {
        setNewShown(NEW_PAGE_SIZE);
        setEarlierShown(EARLIER_PAGE_SIZE);
    }, [category, query]);

    const tours = props.tours ?? [];
    const completedTours = props.auth?.user?.seen_product_tours ?? [];
    const toursById = useMemo(() => new Map(tours.map((tour) => [tour.id, tour])), [tours]);

    const openEntry = useMemo(
        () => entries?.find((entry) => entry.slug === openSlug) ?? null,
        [entries, openSlug],
    );

    const openDetails = useCallback((entry: WhatsNewEntryState) => {
        setOpenSlug(entry.slug);
        writeEntryParam(entry.slug);
    }, []);

    const closeDetails = useCallback(() => {
        setOpenSlug(null);
        writeEntryParam(null);
    }, []);

    // Opening the details is what clears an entry from the sidebar count,
    // including when it was opened through a ?entry= link.
    useEffect(() => {
        if (openEntry) markOpened(openEntry);
    }, [openEntry, markOpened]);

    // A ?entry= link to something this user can't see: drop it quietly.
    useEffect(() => {
        if (entries && openSlug && !openEntry) closeDetails();
    }, [entries, openSlug, openEntry, closeDetails]);

    const replayPageTour = useCallback(() => {
        closeDetails();
        tourRef.current?.restart();
    }, [closeDetails]);

    const startTour = useCallback(
        (tour: WhatsNewTour, entry?: WhatsNewEntryState) => {
            const linked = entry ?? entries?.find((e) => e.tourId === tour.id);
            if (tour.id === WHATS_NEW_TOUR_ID) {
                if (linked) void markTourStarted(linked);
                replayPageTour();
                return;
            }
            void launch(tour, linked ? () => markTourStarted(linked) : undefined);
        },
        [entries, launch, markTourStarted, replayPageTour],
    );

    const startEntryTour = useCallback(
        (entry: WhatsNewEntryState) => {
            const tour = entry.tourId ? toursById.get(entry.tourId) : undefined;
            if (tour) startTour(tour, entry);
        },
        [toursById, startTour],
    );

    // Filters: area of the CRM + free-text search over the translated copy.
    const categoryOptions = useMemo(() => {
        const counts = new Map<string, number>();
        (entries ?? []).forEach((entry) => counts.set(entry.category, (counts.get(entry.category) ?? 0) + 1));
        return [
            { value: ALL, label: t("whats_new.page.all_categories"), count: entries?.length ?? undefined },
            ...[...counts.entries()].map(([value, count]) => ({
                value,
                label: t(`whats_new.categories.${value}`),
                count,
            })),
        ];
    }, [entries, t]);

    const filtered = useMemo(() => {
        if (!entries) return null;
        const needle = query.trim().toLocaleLowerCase();
        return entries.filter((entry) => {
            if (category !== ALL && entry.category !== category) return false;
            if (!needle) return true;
            const haystack = [
                t(entryKey(entry.slug, "title")),
                t(entryKey(entry.slug, "summary")),
                t(`whats_new.categories.${entry.category}`),
            ]
                .join(" ")
                .toLocaleLowerCase();
            return haystack.includes(needle);
        });
    }, [entries, category, query, t]);

    const fresh = useMemo(() => (filtered ?? []).filter((entry) => entry.newOnLoad), [filtered]);
    const hero = useMemo(() => fresh.find((entry) => entry.isHighlighted) ?? null, [fresh]);
    const freshRest = useMemo(() => fresh.filter((entry) => entry !== hero), [fresh, hero]);
    // The hero card is always shown; the page size applies to the cards after it.
    const freshShown = useMemo(() => freshRest.slice(0, newShown), [freshRest, newShown]);
    const freshHidden = freshRest.length - freshShown.length;

    const earlier = useMemo(() => (filtered ?? []).filter((entry) => !entry.newOnLoad), [filtered]);
    const earlierHidden = Math.max(0, earlier.length - earlierShown);

    const earlierByMonth = useMemo(() => {
        const groups = new Map<string, { label: string; items: WhatsNewEntryState[] }>();
        earlier
            .slice(0, earlierShown)
            .forEach((entry) => {
                const key = monthKey(entry.publishedAt);
                if (!groups.has(key)) groups.set(key, { label: monthLabel(entry.publishedAt, locale), items: [] });
                groups.get(key)!.items.push(entry);
            });
        return [...groups.entries()].sort(([a], [b]) => (a < b ? 1 : -1)).map(([key, group]) => ({ key, ...group }));
    }, [earlier, earlierShown, locale]);

    const filtering = category !== ALL || query.trim() !== "";
    const unseenCount = summary?.unseenCount ?? 0;

    return (
        <DashboardLayout>
            <PageLayout title={t("whats_new.page.title")} config={{ showTitle: false }}>
                <ProductTour
                    ref={tourRef}
                    tourId={WHATS_NEW_TOUR_ID}
                    steps={WHATS_NEW_TOUR_STEPS}
                    labels={WHATS_NEW_TOUR_LABELS}
                />

                <div className="wn-page" style={{ fontFamily: REDESIGN_FONT_STACK }}>
                    <header className="wn-hero" data-tour="whats-new-header">
                        <span className="wn-hero__icon" aria-hidden="true">
                            <Icon name="spark" size={22} />
                        </span>
                        <div className="wn-hero__text">
                            <h1 className="wn-hero__title">
                                {t("whats_new.page.title")}
                                {unseenCount > 0 ? (
                                    <span className="wn-hero__count">
                                        {t("whats_new.menu.unseen_count", { count: unseenCount })}
                                    </span>
                                ) : null}
                            </h1>
                            <p className="wn-hero__subtitle">{t("whats_new.page.subtitle")}</p>
                        </div>
                        <div className="wn-hero__actions">
                            <Button variant="ghost" size="sm" onClick={replayPageTour}>
                                {t("whats_new.page.replay_guide")}
                            </Button>
                        </div>
                    </header>

                    <div className="wn-toolbar" data-tour="whats-new-filters">
                        <div className="wn-toolbar__filters">
                            <Segmented
                                value={category}
                                options={categoryOptions}
                                onChange={(value) => setCategory(String(value))}
                                ariaLabel={t("whats_new.page.filter_label")}
                            />
                        </div>
                        <label className="wn-search">
                            <Icon name="search" size={15} />
                            <span className="wn-sr-only">{t("whats_new.page.search_label")}</span>
                            <input
                                type="search"
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                                placeholder={t("whats_new.page.search_placeholder")}
                            />
                        </label>
                    </div>

                    <div className="wn-layout">
                        <div className="wn-main">
                            <section className="wn-section" data-tour="whats-new-new-for-you" aria-labelledby="wn-new">
                                <div className="wn-section__head">
                                    <h2 id="wn-new" className="wn-section__title">
                                        {t("whats_new.page.new_for_you")}
                                        {fresh.length > 0 ? <span className="wn-section__count">{fresh.length}</span> : null}
                                    </h2>
                                    <p className="wn-section__hint">{t("whats_new.page.new_for_you_hint")}</p>
                                </div>
                                <Deferred data="entries" fallback={<CardsSkeleton />}>
                                    {filtered === null ? (
                                        <CardsSkeleton />
                                    ) : fresh.length === 0 ? (
                                        <EmptyState
                                            icon="check"
                                            title={filtering ? t("whats_new.page.no_results") : t("whats_new.page.empty_new")}
                                        />
                                    ) : (
                                        <div className="wn-cards">
                                            {hero ? <EntryCard entry={hero} hero onOpen={openDetails} /> : null}
                                            {freshShown.map((entry) => (
                                                <EntryCard key={entry.slug} entry={entry} onOpen={openDetails} />
                                            ))}
                                        </div>
                                    )}
                                    {freshHidden > 0 ? (
                                        <div className="wn-more">
                                            <Button variant="ghost" size="sm" onClick={() => setNewShown((n) => n + NEW_PAGE_SIZE)}>
                                                {t("whats_new.page.show_more", { count: freshHidden })}
                                            </Button>
                                        </div>
                                    ) : null}
                                </Deferred>
                            </section>

                            <section className="wn-section" data-tour="whats-new-earlier" aria-labelledby="wn-earlier">
                                <div className="wn-section__head">
                                    <h2 id="wn-earlier" className="wn-section__title">
                                        {t("whats_new.page.earlier")}
                                    </h2>
                                </div>
                                <Deferred data="entries" fallback={<RowsSkeleton />}>
                                    {filtered === null ? (
                                        <RowsSkeleton />
                                    ) : earlierByMonth.length === 0 ? (
                                        <p className="wn-section__empty">
                                            {filtering
                                                ? t("whats_new.page.no_results")
                                                : (entries?.length ?? 0) === 0
                                                  ? t("whats_new.page.empty_all")
                                                  : null}
                                        </p>
                                    ) : (
                                        earlierByMonth.map((group) => (
                                            <div key={group.key} className="wn-month">
                                                <h3 className="wn-section-label">{group.label}</h3>
                                                <ul className="wn-rows">
                                                    {group.items.map((entry) => (
                                                        <EntryRow key={entry.slug} entry={entry} onOpen={openDetails} />
                                                    ))}
                                                </ul>
                                            </div>
                                        ))
                                    )}
                                    {earlierHidden > 0 ? (
                                        <div className="wn-more">
                                            <Button variant="ghost" size="sm" onClick={() => setEarlierShown((n) => n + EARLIER_PAGE_SIZE)}>
                                                {t("whats_new.page.show_more", { count: earlierHidden })}
                                            </Button>
                                        </div>
                                    ) : null}
                                </Deferred>
                            </section>
                        </div>

                        <aside className="wn-side">
                            <GuidedToursPanel
                                tours={tours}
                                completed={completedTours}
                                launchingId={launchingId}
                                failure={failure}
                                onStart={(tour) => startTour(tour)}
                            />
                        </aside>
                    </div>
                </div>

                <EntryModal
                    entry={openEntry}
                    onClose={closeDetails}
                    onStartTour={startEntryTour}
                    launching={!!openEntry?.tourId && launchingId === openEntry?.tourId}
                    failure={failure}
                />
            </PageLayout>
        </DashboardLayout>
    );
}
