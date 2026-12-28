/** Remembers, per browser, whether the agent last had the live call minimised to the bar. */
const STORAGE_KEY = "softphone.dock.minimized";

export function readCallMinimized(): boolean {
    try {
        return window.localStorage.getItem(STORAGE_KEY) === "true";
    } catch {
        return false;
    }
}

export function saveCallMinimized(minimized: boolean): void {
    try {
        window.localStorage.setItem(STORAGE_KEY, String(minimized));
    } catch {
        // Storage can be blocked; the choice then lasts until the page reloads.
    }
}
