/**
 * Custom `datetime` values are stored as "YYYY-MM-DD HH:mm:ss" (the shape
 * formatCompanyDateTime reads), while <input type="datetime-local"> speaks
 * "YYYY-MM-DDTHH:mm[:ss]". These two helpers are the only conversion between
 * them, shared by the shared form renderer and the deal analysis form.
 */

/** Stored value → datetime-local value. ":00" seconds are dropped, as browsers do, so an untouched field compares equal to what the input reports. */
export function storedDatetimeToInput(raw: unknown): string {
    if (raw === null || raw === undefined || raw === "") return "";
    const value = String(raw).trim().replace(" ", "T").slice(0, 19);
    return value.length === 19 && value.endsWith(":00") ? value.slice(0, 16) : value;
}

/** datetime-local value → stored value. Non-zero seconds are kept, so saving never rewrites a value the user did not edit. */
export function inputDatetimeToStored(input: unknown): string | null {
    const value = typeof input === "string" ? input.trim() : "";
    if (!value) return null;
    const spaced = value.replace("T", " ");
    return spaced.length === 16 ? `${spaced}:00` : spaced.slice(0, 19);
}
