import { useCallback, useSyncExternalStore } from "react";
import type { MouseEvent } from "react";
import { router, usePage } from "@inertiajs/react";
import axios from "axios";
import Icon from "@/Components/Redesign/primitives/Icon";
import useTranslation from "@/Hooks/useTranslation";
import { usePublishWhatsNewSummary, useWhatsNewSummary } from "./whatsNewSummary";
import "./whats-new-banner.css";

/**
 * Slugs whose banner the user closed in this browser session. Hides the banner
 * at once, and keeps it hidden across Inertia visits until a fresh server
 * summary (which also knows about the dismissal) catches up.
 */
const closed = new Set<string>();
let closedVersion = 0;
const listeners = new Set<() => void>();

function subscribe(listener: () => void) {
    listeners.add(listener);
    return () => {
        listeners.delete(listener);
    };
}

function markClosed(slug: string) {
    if (closed.has(slug)) return;
    closed.add(slug);
    closedVersion += 1;
    listeners.forEach((listener) => listener());
}

/** Tracking must never hold up the page. */
const TRACKING_TIMEOUT_MS = 5000;

interface WhatsNewBannerProps {
    /** `band` sits above the agent workspace's navy band: darker navy with a line below. */
    tone?: "page" | "band";
}

/**
 * A slim, flush strip (no margins, no rounded corners) at the very top of the page, above
 * the page's own top bar, that announces the newest What's New
 * entry that is new for the user. "See what's new" opens What's New with that
 * entry's details open; the close button hides the banner for good (saved on
 * the server) without counting the entry as read. One banner at a time; the
 * server picks the entry (WhatsNewService::banner) and is off with
 * crm.whats-new-banner. Hidden on the What's New page itself.
 */
export default function WhatsNewBanner({ tone = "page" }: WhatsNewBannerProps) {
    const { t } = useTranslation();
    const { url: pageUrl } = usePage();
    const summary = useWhatsNewSummary();
    const publishSummary = usePublishWhatsNewSummary();
    useSyncExternalStore(subscribe, () => closedVersion, () => closedVersion);

    const banner = summary?.banner ?? null;
    const slug = banner?.slug ?? null;

    /** Saves the dismissal. Failure is silent: the banner then simply returns on the next page. */
    const saveDismissal = useCallback(
        async (entrySlug: string) => {
            try {
                const { data } = await axios.post<{ summary?: Parameters<typeof publishSummary>[0] }>(
                    route("whats-new.banner-dismissed", entrySlug),
                    null,
                    { headers: { Accept: "application/json" }, timeout: TRACKING_TIMEOUT_MS },
                );
                if (data?.summary) publishSummary(data.summary);
            } catch {
                // Tracking only.
            }
        },
        [publishSummary],
    );

    if (!summary || !banner || !slug || closed.has(slug)) return null;
    if (pageUrl.split("?")[0].startsWith(summary.url)) return null;

    const detailsUrl = `${summary.url}?entry=${encodeURIComponent(slug)}`;

    const dismiss = () => {
        markClosed(slug);
        void saveDismissal(slug);
    };

    const open = (event: MouseEvent<HTMLAnchorElement>) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
        event.preventDefault();
        dismiss();
        router.visit(detailsUrl);
    };

    return (
        <section
            className={`wn-banner${tone === "band" ? " wn-banner--band" : ""}`}
            aria-label={t("whats_new.banner.label")}
        >
            <span className="wn-banner__icon" aria-hidden="true">
                <Icon name="spark" size={16} />
            </span>
            <div className="wn-banner__body">
                <span className="wn-banner__chip">{t("whats_new.banner.new")}</span>
                <p className="wn-banner__text">
                    <strong>{t(`whats_new.entries.${slug}.title`)}</strong>
                    <span className="wn-banner__summary">
                        <span className="wn-banner__sep">{" · "}</span>
                        {t(`whats_new.entries.${slug}.summary`)}
                    </span>
                </p>
                {banner.moreCount > 0 ? (
                    <span className="wn-banner__more">
                        {t("whats_new.banner.more", { count: banner.moreCount })}
                    </span>
                ) : null}
            </div>
            <a className="wn-banner__cta" href={detailsUrl} onClick={open}>
                {t("whats_new.banner.cta")}
                <Icon name="arrow-right" size={14} />
            </a>
            <button
                type="button"
                className="wn-banner__close"
                onClick={dismiss}
                aria-label={t("whats_new.banner.dismiss")}
            >
                <Icon name="x" size={16} />
            </button>
        </section>
    );
}
