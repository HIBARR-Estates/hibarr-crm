import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { AutomationScreen } from "../types";

/**
 * Every screen of the Automation settings has a URL of its own, under the
 * settings page's base path (`/account/settings/automation`):
 *
 *   /                          overview
 *   /automations               the automations table (page 1)
 *   /automations/page/2        the automations table, page 2
 *   /automations/new           new automation
 *   /automations/12            automation detail
 *   /automations/12/edit       automation builder
 *   /templates                 email templates
 *   /templates/new             new template
 *   /templates/5/edit          template editor
 *   /meta-events               Meta events
 *   /pools                     assignment pools
 *   /run-history               run history
 *
 * The server renders the same page for all of them (AutomationSettingController
 * ignores the path); the client reads the path to pick the screen, so a refresh
 * or a shared link lands exactly where it was. Switching screens stays
 * client-side — `history.replaceState`, no request — like the Deal page's
 * useDealViewNavigation.
 *
 * The old `?screen=&id=&tpl=` links are still understood and are rewritten to
 * the path form on load.
 */

interface NavState {
    screen: AutomationScreen;
    autoId: number | null;
    tplId: number | null;
    /** 1-based page of the automations table (only meaningful on the "automations" screen). */
    page: number;
}

const VALID_SCREENS: AutomationScreen[] = [
    "overview",
    "automations",
    "builder",
    "detail",
    "templates",
    "editor",
    "metaEvents",
    "pools",
    "logs",
];

const OVERVIEW: NavState = { screen: "overview", autoId: null, tplId: null, page: 1 };

function basePath(): string {
    if (typeof window === "undefined") return "";
    return new URL(route("settings-automation.index"), window.location.origin).pathname.replace(/\/+$/, "");
}

function toId(raw: string | null | undefined): number | null {
    const n = raw ? Number(raw) : NaN;
    return Number.isInteger(n) && n > 0 ? n : null;
}

function toPage(raw: string | null | undefined): number {
    return toId(raw) ?? 1;
}

/** Path segments below the base path, e.g. ["automations", "12", "edit"]. */
function segmentsOf(pathname: string): string[] {
    const rest = pathname.slice(basePath().length).replace(/^\/+|\/+$/g, "");
    return rest ? rest.split("/").map(decodeURIComponent) : [];
}

export function parseAutomationPath(pathname: string): NavState {
    const [first, second, third] = segmentsOf(pathname);

    switch (first) {
        case "automations":
            if (second === undefined) return { ...OVERVIEW, screen: "automations" };
            if (second === "page") return { ...OVERVIEW, screen: "automations", page: toPage(third) };
            if (second === "new") return { ...OVERVIEW, screen: "builder" };
            if (toId(second)) {
                return { ...OVERVIEW, screen: third === "edit" ? "builder" : "detail", autoId: toId(second) };
            }
            return { ...OVERVIEW, screen: "automations" };
        case "templates":
            if (second === undefined) return { ...OVERVIEW, screen: "templates" };
            if (second === "new") return { ...OVERVIEW, screen: "editor" };
            if (toId(second)) return { ...OVERVIEW, screen: "editor", tplId: toId(second) };
            return { ...OVERVIEW, screen: "templates" };
        case "meta-events":
            return { ...OVERVIEW, screen: "metaEvents" };
        case "pools":
            return { ...OVERVIEW, screen: "pools" };
        case "run-history":
            return { ...OVERVIEW, screen: "logs" };
        default:
            return OVERVIEW;
    }
}

export function buildAutomationPath(state: NavState): string {
    const base = basePath();

    switch (state.screen) {
        case "automations":
            return state.page > 1 ? `${base}/automations/page/${state.page}` : `${base}/automations`;
        case "builder":
            return state.autoId ? `${base}/automations/${state.autoId}/edit` : `${base}/automations/new`;
        case "detail":
            return state.autoId ? `${base}/automations/${state.autoId}` : `${base}/automations`;
        case "templates":
            return `${base}/templates`;
        case "editor":
            return state.tplId ? `${base}/templates/${state.tplId}/edit` : `${base}/templates/new`;
        case "metaEvents":
            return `${base}/meta-events`;
        case "pools":
            return `${base}/pools`;
        case "logs":
            return `${base}/run-history`;
        default:
            return base;
    }
}

function readLocation(): NavState {
    if (typeof window === "undefined") return OVERVIEW;

    // Legacy `?screen=builder&id=3` / `?screen=editor&tpl=5` links.
    const params = new URLSearchParams(window.location.search);
    const legacy = params.get("screen");
    if (legacy) {
        return {
            screen: VALID_SCREENS.includes(legacy as AutomationScreen) ? (legacy as AutomationScreen) : "overview",
            autoId: toId(params.get("id")),
            tplId: toId(params.get("tpl")),
            page: 1,
        };
    }

    return parseAutomationPath(window.location.pathname);
}

function syncUrl(state: NavState) {
    if (typeof window === "undefined") return;
    // Keep Inertia's own history state; only the address changes.
    window.history.replaceState(window.history.state, "", buildAutomationPath(state));
}

export default function useAutomationNavigation() {
    const [state, setState] = useState<NavState>(() => readLocation());

    const stateRef = useRef(state);
    stateRef.current = state;

    // Normalise a legacy `?screen=` link (or a path we don't know) to its path form on load.
    useEffect(() => {
        syncUrl(stateRef.current);
    }, []);

    useEffect(() => {
        // automations/templates/catalog arrive as deferred props requested
        // right after mount; Inertia rewrites the address bar to whatever URL
        // was current when that background request finishes, which can
        // clobber a navigation that happened in the meantime — re-stamp our
        // own state after every request settles, same guard as
        // useDealViewNavigation.
        return router.on("finish", () => syncUrl(stateRef.current));
    }, []);

    const setAll = useCallback((next: NavState) => {
        setState(next);
        syncUrl(next);
    }, []);

    const goOverview = useCallback(() => setAll(OVERVIEW), [setAll]);
    const goAutomations = useCallback(() => setAll({ ...OVERVIEW, screen: "automations" }), [setAll]);
    const goAutomationsPage = useCallback(
        (page: number) => setAll({ ...OVERVIEW, screen: "automations", page: Math.max(1, Math.floor(page)) }),
        [setAll],
    );
    const goBuilder = useCallback((id: number | null) => setAll({ ...OVERVIEW, screen: "builder", autoId: id }), [setAll]);
    const goDetail = useCallback((id: number) => setAll({ ...OVERVIEW, screen: "detail", autoId: id }), [setAll]);
    const goTemplates = useCallback(() => setAll({ ...OVERVIEW, screen: "templates" }), [setAll]);
    const goEditor = useCallback((id: number | null) => setAll({ ...OVERVIEW, screen: "editor", tplId: id }), [setAll]);
    const goMetaEvents = useCallback(() => setAll({ ...OVERVIEW, screen: "metaEvents" }), [setAll]);
    const goPools = useCallback(() => setAll({ ...OVERVIEW, screen: "pools" }), [setAll]);
    const goLogs = useCallback(() => setAll({ ...OVERVIEW, screen: "logs" }), [setAll]);

    return useMemo(
        () => ({
            screen: state.screen,
            autoId: state.autoId,
            tplId: state.tplId,
            page: state.page,
            goOverview,
            goAutomations,
            goAutomationsPage,
            goBuilder,
            goDetail,
            goTemplates,
            goEditor,
            goMetaEvents,
            goPools,
            goLogs,
        }),
        [state, goOverview, goAutomations, goAutomationsPage, goBuilder, goDetail, goTemplates, goEditor, goMetaEvents, goPools, goLogs],
    );
}
