/** Pure date helpers for the What's New page (no hooks). */

function toLocale(locale: string | undefined): string | undefined {
    if (!locale) return undefined;
    return locale === "en" ? "en-GB" : locale;
}

export function formatReleaseDate(iso: string, locale?: string): string {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return "";
    return new Intl.DateTimeFormat(toLocale(locale), { day: "numeric", month: "short", year: "numeric" }).format(date);
}

/** "2026-09" — sortable key for grouping Earlier entries by month. */
export function monthKey(iso: string): string {
    const date = new Date(iso);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}`;
}

export function monthLabel(iso: string, locale?: string): string {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return "";
    return new Intl.DateTimeFormat(toLocale(locale), { month: "long", year: "numeric" }).format(date);
}
