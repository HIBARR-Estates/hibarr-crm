import type { ProductTourLabels, TourStep } from "@/Components/ProductTour/types";

/** How many entries each section renders before "Show more". Filters and search still cover every entry. */
export const NEW_PAGE_SIZE = 6;
export const EARLIER_PAGE_SIZE = 10;

/** The What's New page's own walkthrough. Registered in tour-registry.json. */
export const WHATS_NEW_TOUR_ID = "whats-new-v1";

export const WHATS_NEW_TOUR_LABELS: ProductTourLabels = {
    next: "whats_new.tour.next",
    back: "whats_new.tour.back",
    done: "whats_new.tour.done",
    skip: "whats_new.tour.skip",
};

const STEP = (step: string, field: "title" | "body") => `whats_new.tour.steps.${step}.${field}`;

export const WHATS_NEW_TOUR_STEPS: TourStep[] = [
    { target: '[data-tour="whats-new-header"]', title: STEP("header", "title"), body: STEP("header", "body") },
    { target: '[data-tour="whats-new-filters"]', title: STEP("filters", "title"), body: STEP("filters", "body") },
    { target: '[data-tour="whats-new-new-for-you"]', title: STEP("new_for_you", "title"), body: STEP("new_for_you", "body") },
    { target: '[data-tour="whats-new-earlier"]', title: STEP("earlier", "title"), body: STEP("earlier", "body") },
    { target: '[data-tour="whats-new-guided-tours"]', title: STEP("guided_tours", "title"), body: STEP("guided_tours", "body") },
    { title: STEP("closing", "title"), body: STEP("closing", "body") },
];

/** Icon (Redesign Icon primitive) per category; keep in step with config/whats-new.php categories. */
export const CATEGORY_ICONS: Record<string, string> = {
    general: "spark",
    dashboard: "home",
    leads: "user",
    deals: "briefcase",
    tasks: "check-square",
    meetings: "calendar",
    calls: "phone",
    properties: "building",
    projects: "layers",
    partners: "users",
    reports: "activity",
    settings: "sliders",
    "agent-workspace": "target",
};

export const categoryIcon = (category: string): string => CATEGORY_ICONS[category] ?? "spark";

/** Query param holding the open entry, so a feature's details can be linked to. */
export const ENTRY_QUERY_PARAM = "entry";

export const entryKey = (slug: string, field: string) => `whats_new.entries.${slug}.${field}`;
export const tourKey = (tourId: string, field: "title" | "description") => `whats_new.tours.${tourId}.${field}`;
