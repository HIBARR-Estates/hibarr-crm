/**
 * What the call-to-action beside a lead's contact clock does. The company picks one action per
 * recommended method (Settings > Leads); the server sends the saved mapping with the list.
 */
import type { ContactMethod } from "@/Pages/Leads/Redesign/adapters/contactSla";

export type ContactCtaAction =
    | "call"
    | "open_whatsapp"
    | "compose_email"
    | "log_action"
    | "open_lead";

export type ContactCtaActions = Record<ContactMethod, ContactCtaAction>;

export const DEFAULT_CONTACT_CTA_ACTIONS: ContactCtaActions = {
    call: "call",
    whatsapp: "open_whatsapp",
    email: "compose_email",
};

/** English labels for the settings picker (translated at the render site with `td`). */
export const CONTACT_CTA_ACTION_LABELS: Record<ContactCtaAction, string> = {
    call: "Place the call (softphone / click-to-call)",
    open_whatsapp: "Open a WhatsApp chat",
    compose_email: "Open the lead with the email composer",
    log_action: "Open the lead with the log-an-action form",
    open_lead: "Open the lead",
};

export const CONTACT_METHOD_LABELS: Record<ContactMethod, string> = {
    call: "Call",
    whatsapp: "WhatsApp",
    email: "Email",
};

/** The action to run for a method, falling back to the default when the mapping lacks it. */
export function ctaActionFor(
    method: ContactMethod,
    actions: Partial<ContactCtaActions> | null | undefined,
): ContactCtaAction {
    return actions?.[method] ?? DEFAULT_CONTACT_CTA_ACTIONS[method];
}

/** `https://wa.me/<digits>` for a phone number, or null when it has too few digits to be one. */
export function whatsappUrl(phone: string | null | undefined): string | null {
    const digits = (phone ?? "").replace(/\D/g, "");
    return digits.length >= 5 ? `https://wa.me/${digits}` : null;
}

/**
 * The lead page address for an action that continues there. The page reads `?action=` once, runs
 * it and removes it from the address.
 */
export function leadActionHref(
    leadHref: string,
    action: ContactCtaAction,
): string {
    if (action !== "log_action" && action !== "compose_email") return leadHref;
    const url = new URL(leadHref, "http://x");
    url.searchParams.set("action", action === "log_action" ? "log" : "email");
    return `${url.pathname}${url.search}`;
}
