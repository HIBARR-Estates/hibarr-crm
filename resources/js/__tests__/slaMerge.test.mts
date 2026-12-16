// Run with: node --experimental-strip-types --test resources/js/__tests__/slaMerge.test.mts
import { test, describe } from "node:test";
import assert from "node:assert/strict";
import {
    batchIds,
    mergeInitial,
    replaceRows,
} from "../Features/Leads/ContactSla/slaMerge.ts";

describe("batchIds", () => {
    test("cuts ids into batches of the endpoint's size", () => {
        assert.deepEqual(batchIds([1, 2, 3, 4, 5], 2), [[1, 2], [3, 4], [5]]);
    });
    test("no ids, no batches", () => {
        assert.deepEqual(batchIds([], 200), []);
    });
});

describe("mergeInitial", () => {
    test("fills rows from the first-load snapshot", () => {
        assert.deepEqual(mergeInitial(null, { 1: "a", 2: "b" }, new Set()), { 1: "a", 2: "b" });
    });
    test("a late snapshot never replaces a clock fetched since", () => {
        const held = { 1: "fresh", 3: "other" };
        assert.deepEqual(mergeInitial(held, { 1: "stale", 2: "b" }, new Set([1])), {
            1: "fresh",
            2: "b",
            3: "other",
        });
    });
    test("does not change the map it was given", () => {
        const held = { 1: "x" };
        mergeInitial(held, { 1: "y" }, new Set());
        assert.deepEqual(held, { 1: "x" });
    });
});

describe("replaceRows", () => {
    test("replaces the fetched rows and keeps the rest", () => {
        assert.deepEqual(replaceRows({ 1: "old", 9: "keep" }, [1, 2], { 1: "new", 2: "n2" }), {
            1: "new",
            2: "n2",
            9: "keep",
        });
    });
    test("drops a fetched row the answer left out (its clock stopped)", () => {
        assert.deepEqual(replaceRows({ 1: "old", 2: "old" }, [1, 2], { 2: "new" }), { 2: "new" });
    });
    test("starts from nothing", () => {
        assert.deepEqual(replaceRows(null, [1], { 1: "a" }), { 1: "a" });
    });
});
