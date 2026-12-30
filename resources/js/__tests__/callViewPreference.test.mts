// Run with: node --experimental-strip-types --test resources/js/__tests__/callViewPreference.test.mts
import { test } from "node:test";
import assert from "node:assert/strict";
// Node's type stripping needs the explicit .ts extension; the project compiler rejects it.
// @ts-expect-error TS5097
import { readCallMinimized, saveCallMinimized } from "../Components/Softphone/dock/callViewPreference.ts";

/** One browser's storage; every read goes back to it, as a new call or a reload does. */
function useStorage(): Map<string, string> {
    const items = new Map<string, string>();
    (globalThis as { window?: unknown }).window = {
        localStorage: {
            getItem: (key: string) => items.get(key) ?? null,
            setItem: (key: string, value: string) => void items.set(key, value),
        },
    };
    return items;
}

/** Storage that refuses writes, and reads too unless a reader is given. */
function blockStorage(getItem?: (key: string) => string | null): void {
    const blocked = () => {
        throw new Error("QuotaExceededError");
    };
    (globalThis as { window?: unknown }).window = { localStorage: { getItem: getItem ?? blocked, setItem: blocked } };
}

test("a call opens in full until the agent minimises one", () => {
    useStorage();
    assert.equal(readCallMinimized(), false);
});

test("the last-used view is kept, in both directions", () => {
    useStorage();
    saveCallMinimized(true);
    assert.equal(readCallMinimized(), true);
    saveCallMinimized(false);
    assert.equal(readCallMinimized(), false);
});

test("an unknown stored value opens the full popup", () => {
    useStorage().set("softphone.dock.minimized", "maybe");
    assert.equal(readCallMinimized(), false);
});

test("blocked storage opens the full popup", () => {
    blockStorage();
    assert.equal(readCallMinimized(), false);
});

test("a choice that cannot be saved still applies to the next call", () => {
    const items = useStorage();
    saveCallMinimized(false);
    blockStorage(() => items.get("softphone.dock.minimized") ?? null);
    assert.doesNotThrow(() => saveCallMinimized(true));
    assert.equal(readCallMinimized(), true);

    // Storage works again: the saved value counts from the next choice on.
    const restored = useStorage();
    saveCallMinimized(false);
    assert.equal(readCallMinimized(), false);
    restored.set("softphone.dock.minimized", "true");
    assert.equal(readCallMinimized(), true);
});
