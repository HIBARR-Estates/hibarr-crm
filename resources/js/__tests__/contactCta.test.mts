// Run with: node --experimental-strip-types --test resources/js/__tests__/contactCta.test.mts
import { test, describe } from "node:test";
import assert from "node:assert/strict";
import {
    ctaActionFor,
    leadActionHref,
    whatsappUrl,
    DEFAULT_CONTACT_CTA_ACTIONS,
} from "../Features/Leads/ContactSla/contactCta.ts";

describe("ctaActionFor", () => {
    test("uses the saved action for the method", () => {
        assert.equal(
            ctaActionFor("call", { call: "log_action" }),
            "log_action",
        );
    });

    test("falls back to the default when the mapping lacks the method or is missing", () => {
        assert.equal(
            ctaActionFor("email", { call: "log_action" }),
            DEFAULT_CONTACT_CTA_ACTIONS.email,
        );
        assert.equal(ctaActionFor("whatsapp", null), "open_whatsapp");
        assert.equal(ctaActionFor("call", undefined), "call");
    });
});

describe("whatsappUrl", () => {
    test("keeps only the digits", () => {
        assert.equal(
            whatsappUrl("+49 (151) 234-5678"),
            "https://wa.me/491512345678",
        );
    });

    test("is null for a missing or too-short number", () => {
        assert.equal(whatsappUrl(""), null);
        assert.equal(whatsappUrl(null), null);
        assert.equal(whatsappUrl("12"), null);
    });
});

describe("leadActionHref", () => {
    test("adds the action the lead page reads", () => {
        assert.equal(
            leadActionHref("/account/lead-contact/5", "log_action"),
            "/account/lead-contact/5?action=log",
        );
        assert.equal(
            leadActionHref("/account/lead-contact/5", "compose_email"),
            "/account/lead-contact/5?action=email",
        );
    });

    test("keeps an existing query", () => {
        assert.equal(
            leadActionHref("/x/5?tab=overview", "log_action"),
            "/x/5?tab=overview&action=log",
        );
    });

    test("leaves the plain address for the other actions", () => {
        assert.equal(
            leadActionHref("/account/lead-contact/5", "open_lead"),
            "/account/lead-contact/5",
        );
        assert.equal(
            leadActionHref("/account/lead-contact/5", "call"),
            "/account/lead-contact/5",
        );
    });
});
