/** Remembers, per browser, whether the agent last had the live call minimised to the bar. */
const STORAGE_KEY = "softphone.dock.minimized";

/** The last choice while storage refuses writes, so the next call still follows it. */
let unsavedChoice: boolean | null = null;

export function readCallMinimized(): boolean {
    if (unsavedChoice !== null) return unsavedChoice;
    try {
        return window.localStorage.getItem(STORAGE_KEY) === "true";
    } catch {
        return false;
    }
}

export function saveCallMinimized(minimized: boolean): void {
    try {
        window.localStorage.setItem(STORAGE_KEY, String(minimized));
        unsavedChoice = null;
    } catch {
        // Storage can be blocked or full; the choice then lasts until the page reloads.
        unsavedChoice = minimized;
    }
}
