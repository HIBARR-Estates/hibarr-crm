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

test("blocked storage neither breaks the call nor hides the popup", () => {
    const blocked = () => {
        throw new Error("SecurityError");
    };
    (globalThis as { window?: unknown }).window = { localStorage: { getItem: blocked, setItem: blocked } };
    assert.doesNotThrow(() => saveCallMinimized(true));
    assert.equal(readCallMinimized(), false);
});
