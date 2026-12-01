import React, { useEffect, useState } from "react";
import { DeleteOutlined, PlusOutlined, UndoOutlined } from "@ant-design/icons";
import Button from "@/Components/Redesign/primitives/Button";
import { Modal } from "@/Components/Redesign/primitives/Modal";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useTd } from "@/Hooks/useDynamicTranslation";
import type {
    SipExtraHeader,
    SipProviderProfile,
    SoftphoneAdvancedSettings,
} from "@/Types/api/softphone";

import "@/Components/Redesign/redesign.css";

/** Sits above the phone line modal (1400). */
const ADVANCED_MODAL_Z_INDEX = 1500;

const IDENTITY_HEADERS = [
    "P-Preferred-Identity",
    "P-Asserted-Identity",
    "Remote-Party-ID",
    "none",
] as const;

const DIGEST_ALGORITHMS = ["MD5", "SHA-256"] as const;

const MAX_HEADERS = 10;

/** What the Advanced modal edits: the connection overrides + the settings. */
export interface AdvancedLineValue {
    /** Empty = the provider's WebSocket endpoint. */
    wss_url: string;
    /** Empty = the SIP URI built from the provider and username. */
    uri: string;
    advanced: SoftphoneAdvancedSettings;
}

export const EMPTY_ADVANCED_VALUE: AdvancedLineValue = {
    wss_url: "",
    uri: "",
    advanced: {},
};

/** The provider's own values — what every field starts from. */
export interface AdvancedDefaults {
    wss: string;
    /** SIP URI resolved for the current username (may be empty). */
    uri: string;
    profile: SipProviderProfile;
}

interface Props {
    open: boolean;
    providerLabel: string;
    /** Account-specific platform: its WSS URL / SIP URI live in the main form. */
    ownEndpoint?: boolean;
    defaults: AdvancedDefaults | null;
    value: AdvancedLineValue;
    onApply: (value: AdvancedLineValue) => void;
    onClose: () => void;
}

interface Draft {
    wss: string;
    uri: string;
    sipDomain: string;
    digestRealm: string;
    expires: string;
    userAgent: string;
    usernameInContact: boolean;
    usernameHeader: string;
    identityHeader: string;
    callerId: string;
    headers: SipExtraHeader[];
    digestAlgorithms: string[];
    stun: string;
    dialPrefix: string;
    stripPlus: boolean;
}

/** Every field starts at the provider default, then the line's overrides. */
function buildDraft(defaults: AdvancedDefaults, value: AdvancedLineValue): Draft {
    const p = defaults.profile;
    const a = value.advanced;
    return {
        wss: value.wss_url || defaults.wss,
        uri: value.uri || defaults.uri,
        sipDomain: a.sip_domain ?? p.sip_domain ?? "",
        digestRealm: a.digest_realm ?? "",
        expires: a.register_expires ? String(a.register_expires) : "",
        userAgent: a.user_agent ?? "",
        usernameInContact: a.username_in_contact ?? p.username_in_contact,
        usernameHeader: a.username_header ?? p.username_header ?? "",
        identityHeader: a.identity_header ?? p.identity_header ?? "none",
        callerId: a.caller_id ?? "",
        headers: a.extra_headers ?? [],
        digestAlgorithms: a.digest_algorithms ?? p.digest_algorithms,
        stun: (a.stun_servers ?? []).join("\n"),
        dialPrefix: a.dial_prefix ?? "",
        stripPlus: a.strip_plus ?? false,
    };
}

/** Keep only what differs from the provider, so a line keeps following it. */
function draftToValue(defaults: AdvancedDefaults, d: Draft): AdvancedLineValue {
    const p = defaults.profile;
    const advanced: SoftphoneAdvancedSettings = {};

    const text = (v: string) => v.trim();
    if (text(d.sipDomain) && text(d.sipDomain) !== (p.sip_domain ?? "")) {
        advanced.sip_domain = text(d.sipDomain);
    }
    if (text(d.digestRealm)) advanced.digest_realm = text(d.digestRealm);
    if (text(d.userAgent)) advanced.user_agent = text(d.userAgent);
    if (text(d.callerId)) advanced.caller_id = text(d.callerId);
    if (text(d.dialPrefix)) advanced.dial_prefix = text(d.dialPrefix);
    if (d.stripPlus) advanced.strip_plus = true;

    const expires = parseInt(d.expires, 10);
    if (expires > 0) advanced.register_expires = expires;

    if (d.usernameInContact !== p.username_in_contact) {
        advanced.username_in_contact = d.usernameInContact;
    }
    if (text(d.usernameHeader) && text(d.usernameHeader) !== (p.username_header ?? "")) {
        advanced.username_header = text(d.usernameHeader);
    }
    if (d.identityHeader !== (p.identity_header ?? "none")) {
        advanced.identity_header = d.identityHeader;
    }

    const algorithms = [...d.digestAlgorithms].sort().join(",");
    if (d.digestAlgorithms.length > 0 && algorithms !== [...p.digest_algorithms].sort().join(",")) {
        advanced.digest_algorithms = d.digestAlgorithms;
    }

    const stun = d.stun.split("\n").map((s) => s.trim()).filter(Boolean);
    if (stun.length > 0) advanced.stun_servers = stun;

    const headers = d.headers
        .map((h) => ({ ...h, name: h.name.trim(), value: h.value.trim() }))
        .filter((h) => h.name);
    if (headers.length > 0) advanced.extra_headers = headers;

    return {
        wss_url: text(d.wss) === defaults.wss ? "" : text(d.wss),
        uri: text(d.uri) === defaults.uri ? "" : text(d.uri),
        advanced,
    };
}

const fieldLabel: React.CSSProperties = {
    display: "block",
    marginBottom: 6,
    fontSize: 12,
    fontWeight: 600,
    color: T.TEXT_MUTED,
};

const sectionTitle: React.CSSProperties = {
    margin: "20px 0 0",
    paddingBottom: 6,
    borderBottom: `1px solid ${T.BORDER}`,
    fontSize: 11,
    fontWeight: 700,
    letterSpacing: "0.05em",
    textTransform: "uppercase",
    color: T.TEXT_MUTED,
};

/**
 * Advanced phone line settings: everything a SIP provider may need beyond the
 * basics — connection endpoints, identity, custom SIP headers, Digest, ICE and
 * dial rules. Every field starts at the provider's default; Apply stores only
 * what the admin changed. The values are saved with the line (Save in the
 * phone line modal), not by this dialog.
 */
export default function SoftphoneAdvancedModal({
    open,
    providerLabel,
    ownEndpoint = false,
    defaults,
    value,
    onApply,
    onClose,
}: Props) {
    const { td } = useTd();
    const [draft, setDraft] = useState<Draft | null>(null);

    // Re-seed only when the dialog opens, so a provider's late-loading
    // defaults do not wipe what the admin is typing.
    useEffect(() => {
        if (open && defaults) {
            setDraft(buildDraft(defaults, value));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, defaults === null]);

    if (!defaults || !draft) {
        return null;
    }

    const set = <K extends keyof Draft>(key: K, next: Draft[K]) =>
        setDraft((current) => (current ? { ...current, [key]: next } : current));

    const setHeader = (index: number, patch: Partial<SipExtraHeader>) =>
        set(
            "headers",
            draft.headers.map((h, i) => (i === index ? { ...h, ...patch } : h)),
        );

    const toggleAlgorithm = (algorithm: string) =>
        set(
            "digestAlgorithms",
            draft.digestAlgorithms.includes(algorithm)
                ? draft.digestAlgorithms.filter((a) => a !== algorithm)
                : [...draft.digestAlgorithms, algorithm],
        );

    const apply = () => {
        onApply(draftToValue(defaults, draft));
        onClose();
    };

    const reset = () => setDraft(buildDraft(defaults, EMPTY_ADVANCED_VALUE));

    const text = (
        id: string,
        label: string,
        key: keyof Draft,
        opts: { placeholder?: string; hint?: string; type?: string } = {},
    ) => (
        <div style={{ marginTop: 14 }}>
            <label htmlFor={id} style={fieldLabel}>
                {label}
            </label>
            <input
                id={id}
                type={opts.type ?? "text"}
                className="dr-input"
                value={String(draft[key] ?? "")}
                placeholder={opts.placeholder}
                onChange={(e) => set(key, e.target.value as never)}
                autoComplete="off"
                spellCheck={false}
            />
            {opts.hint && <Hint>{opts.hint}</Hint>}
        </div>
    );

    const check = (id: string, label: string, key: "usernameInContact" | "stripPlus", hint?: string) => (
        <div style={{ marginTop: 14 }}>
            <label style={{ display: "flex", alignItems: "center", gap: 8, fontSize: 13, color: T.TEXT }}>
                <input
                    id={id}
                    type="checkbox"
                    checked={draft[key]}
                    onChange={(e) => set(key, e.target.checked)}
                />
                {label}
            </label>
            {hint && <Hint>{hint}</Hint>}
        </div>
    );

    return (
        <Modal
            open={open}
            zIndex={ADVANCED_MODAL_Z_INDEX}
            maxWidth={640}
            title={td("Advanced line settings", { source: "en" })}
            subtitle={`${providerLabel} — ${td(
                "pre-filled with the provider defaults. Only what you change is saved with the line.",
                { source: "en" },
            )}`}
            onClose={onClose}
            footer={
                <>
                    <Button
                        variant="ghost"
                        className="cb-dialog-btn"
                        icon={<UndoOutlined />}
                        onClick={reset}
                        style={{ marginRight: "auto" }}
                    >
                        {td("Reset to defaults", { source: "en" })}
                    </Button>
                    <Button variant="ghost" className="cb-dialog-btn" onClick={onClose}>
                        {td("Cancel", { source: "en" })}
                    </Button>
                    <Button variant="primary" className="cb-dialog-btn" onClick={apply}>
                        {td("Apply", { source: "en" })}
                    </Button>
                </>
            }
        >
            <h4 style={{ ...sectionTitle, marginTop: 0 }}>{td("Connection", { source: "en" })}</h4>
            {!ownEndpoint && text("sp-adv-wss", td("WebSocket (WSS) URL", { source: "en" }), "wss", {
                placeholder: defaults.wss,
                hint: td("Where the browser registers. Must start with wss://.", { source: "en" }),
            })}
            {!ownEndpoint && text("sp-adv-uri", td("SIP URI (address of record)", { source: "en" }), "uri", {
                placeholder: "sip:username@sip.example.com",
                hint: td("Leave as is to build it from the provider and the username.", { source: "en" }),
            })}
            {text("sp-adv-domain", td("SIP domain", { source: "en" }), "sipDomain", {
                placeholder: "sip.example.com",
                hint: td("Domain put after dialled numbers (sip:number@domain).", { source: "en" }),
            })}
            {text("sp-adv-expires", td("Registration expiry (seconds)", { source: "en" }), "expires", {
                type: "number",
                placeholder: "600",
                hint: td("30 – 3600. Empty keeps the default.", { source: "en" }),
            })}
            {text("sp-adv-ua", td("User-Agent", { source: "en" }), "userAgent", {
                placeholder: td("Default SIP.js user agent", { source: "en" }),
            })}

            <h4 style={sectionTitle}>{td("Identity & username", { source: "en" })}</h4>
            {check(
                "sp-adv-contact",
                td("Send the SIP username as the Contact user part", { source: "en" }),
                "usernameInContact",
                td(
                    "Identifies the connection from the very first INVITE (required for Telnyx credential connections: correct authentication and AnchorSite routing).",
                    { source: "en" },
                ),
            )}
            {text("sp-adv-userheader", td("Username header", { source: "en" }), "usernameHeader", {
                placeholder: "X-Telnyx-Username",
                hint: td(
                    "Also sends the SIP username in this header on every INVITE. Use when the Contact user part cannot be set.",
                    { source: "en" },
                ),
            })}
            <div style={{ marginTop: 14 }}>
                <label htmlFor="sp-adv-identity" style={fieldLabel}>
                    {td("Caller identity header", { source: "en" })}
                </label>
                <select
                    id="sp-adv-identity"
                    className="dr-input"
                    value={draft.identityHeader}
                    onChange={(e) => set("identityHeader", e.target.value)}
                >
                    {IDENTITY_HEADERS.map((header) => (
                        <option key={header} value={header}>
                            {header === "none" ? td("None (send no identity header)", { source: "en" }) : header}
                        </option>
                    ))}
                </select>
            </div>
            {text("sp-adv-callerid", td("Caller ID override", { source: "en" }), "callerId", {
                placeholder: "+4930123456",
                hint: td("User part of the identity header instead of the SIP username.", { source: "en" }),
            })}

            <h4 style={sectionTitle}>{td("Custom SIP headers", { source: "en" })}</h4>
            <Hint>
                {td("Added to the requests you choose. Headers the softphone manages itself (Via, From, To, Contact, Authorization…) are refused.", { source: "en" })}
            </Hint>
            {draft.headers.map((header, index) => (
                <div
                    key={index}
                    style={{ display: "grid", gridTemplateColumns: "1fr 1.2fr 110px 32px", gap: 8, marginTop: 8 }}
                >
                    <input
                        className="dr-input"
                        aria-label={td("Header name", { source: "en" })}
                        placeholder="X-Header-Name"
                        value={header.name}
                        onChange={(e) => setHeader(index, { name: e.target.value })}
                        spellCheck={false}
                    />
                    <input
                        className="dr-input"
                        aria-label={td("Header value", { source: "en" })}
                        placeholder={td("value", { source: "en" })}
                        value={header.value}
                        onChange={(e) => setHeader(index, { value: e.target.value })}
                        spellCheck={false}
                    />
                    <select
                        className="dr-input"
                        aria-label={td("Send on", { source: "en" })}
                        value={header.on}
                        onChange={(e) => setHeader(index, { on: e.target.value as SipExtraHeader["on"] })}
                    >
                        <option value="invite">INVITE</option>
                        <option value="register">REGISTER</option>
                        <option value="both">{td("Both", { source: "en" })}</option>
                    </select>
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={<DeleteOutlined />}
                        aria-label={td("Remove header", { source: "en" })}
                        onClick={() => set("headers", draft.headers.filter((_, i) => i !== index))}
                        style={{ color: T.RED }}
                    />
                </div>
            ))}
            <div style={{ marginTop: 10 }}>
                <Button
                    variant="ghost"
                    size="sm"
                    icon={<PlusOutlined />}
                    disabled={draft.headers.length >= MAX_HEADERS}
                    onClick={() =>
                        set("headers", [...draft.headers, { name: "", value: "", on: "invite" }])
                    }
                >
                    {td("Add header", { source: "en" })}
                </Button>
            </div>

            <h4 style={sectionTitle}>{td("Authentication", { source: "en" })}</h4>
            <div style={{ marginTop: 14 }}>
                <span style={fieldLabel}>{td("Digest algorithms", { source: "en" })}</span>
                <div style={{ display: "flex", gap: 16 }}>
                    {DIGEST_ALGORITHMS.map((algorithm) => (
                        <label key={algorithm} style={{ display: "flex", alignItems: "center", gap: 6, fontSize: 13, color: T.TEXT }}>
                            <input
                                type="checkbox"
                                checked={draft.digestAlgorithms.includes(algorithm)}
                                onChange={() => toggleAlgorithm(algorithm)}
                            />
                            {algorithm}
                        </label>
                    ))}
                </div>
            </div>
            {text("sp-adv-realm", td("Extra digest realm", { source: "en" }), "digestRealm", {
                placeholder: "sip.example.com",
                hint: td("Only needed when the provider challenges with a realm other than its domain.", { source: "en" }),
            })}

            <h4 style={sectionTitle}>{td("Media & dialling", { source: "en" })}</h4>
            <div style={{ marginTop: 14 }}>
                <label htmlFor="sp-adv-stun" style={fieldLabel}>
                    {td("Extra STUN servers (one per line)", { source: "en" })}
                </label>
                <textarea
                    id="sp-adv-stun"
                    className="dr-input"
                    rows={2}
                    placeholder="stun:stun.example.com:3478"
                    value={draft.stun}
                    onChange={(e) => set("stun", e.target.value)}
                    spellCheck={false}
                />
            </div>
            {text("sp-adv-prefix", td("Dial prefix", { source: "en" }), "dialPrefix", {
                placeholder: "00",
                hint: td("Digits put in front of every dialled number.", { source: "en" }),
            })}
            {check(
                "sp-adv-strip",
                td("Remove the leading + from dialled numbers", { source: "en" }),
                "stripPlus",
            )}
        </Modal>
    );
}

function Hint({ children }: { children: React.ReactNode }) {
    return (
        <p className="text-xs" style={{ marginTop: 4, color: T.TEXT_MUTED }}>
            {children}
        </p>
    );
}
