import React, { useEffect, useState } from "react";
import { DeleteOutlined, PlusOutlined, UndoOutlined } from "@ant-design/icons";
import Button from "@/Components/Redesign/primitives/Button";
import { Modal } from "@/Components/Redesign/primitives/Modal";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { headerNameProblem } from "@/lib/softphone/providerProfile";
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

const MIN_EXPIRES = 30;
const MAX_EXPIRES = 3600;

const K = "pages.call_bridge.softphone_advanced.";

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
        .map((h) => ({
            ...h,
            name: h.name.trim(),
            // A value must never be able to start a second header.
            value: h.value.replace(/[\r\n\0]+/g, " ").trim(),
        }))
        .filter((h) => h.name);
    if (headers.length > 0) advanced.extra_headers = headers;

    return {
        wss_url: text(d.wss) === defaults.wss ? "" : text(d.wss),
        uri: text(d.uri) === defaults.uri ? "" : text(d.uri),
        advanced,
    };
}

/** Out-of-range expiry (empty is fine: it keeps the default). */
function expiresInvalid(expires: string): boolean {
    if (!expires.trim()) return false;
    const n = Number(expires);
    return !Number.isInteger(n) || n < MIN_EXPIRES || n > MAX_EXPIRES;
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
 * phone line modal), not by this dialog. Values the server would refuse
 * (expiry range, reserved or malformed header names) block Apply here.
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
    const { t } = useTranslation();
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

    const set = <K2 extends keyof Draft>(key: K2, next: Draft[K2]) =>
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

    const headerProblems = draft.headers.map((h) =>
        h.name.trim() ? headerNameProblem(h.name) : null,
    );
    const usernameHeaderProblem = draft.usernameHeader.trim()
        ? headerNameProblem(draft.usernameHeader)
        : null;
    const expiresError = expiresInvalid(draft.expires);
    const hasErrors =
        expiresError ||
        usernameHeaderProblem !== null ||
        headerProblems.some((p) => p !== null);

    const problemText = (problem: "invalid" | "reserved" | null) =>
        problem === "reserved"
            ? t(`${K}header_reserved`)
            : problem === "invalid"
              ? t(`${K}header_invalid`)
              : undefined;

    const apply = () => {
        if (hasErrors) return;
        onApply(draftToValue(defaults, draft));
        onClose();
    };

    const reset = () => setDraft(buildDraft(defaults, EMPTY_ADVANCED_VALUE));

    const text = (
        id: string,
        label: string,
        key: keyof Draft,
        opts: { placeholder?: string; hint?: string; type?: string; error?: string } = {},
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
                aria-invalid={opts.error ? true : undefined}
            />
            {opts.error ? (
                <Hint error>{opts.error}</Hint>
            ) : (
                opts.hint && <Hint>{opts.hint}</Hint>
            )}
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
            title={t(`${K}title`)}
            subtitle={`${providerLabel} — ${t(`${K}subtitle`)}`}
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
                        {t(`${K}reset`)}
                    </Button>
                    <Button variant="ghost" className="cb-dialog-btn" onClick={onClose}>
                        {t(`${K}cancel`)}
                    </Button>
                    <Button variant="primary" className="cb-dialog-btn" onClick={apply} disabled={hasErrors}>
                        {t(`${K}apply`)}
                    </Button>
                </>
            }
        >
            <h4 style={{ ...sectionTitle, marginTop: 0 }}>{t(`${K}section_connection`)}</h4>
            {!ownEndpoint &&
                text("sp-adv-wss", t(`${K}wss_url`), "wss", {
                    placeholder: defaults.wss,
                    hint: t(`${K}wss_url_hint`),
                })}
            {!ownEndpoint &&
                text("sp-adv-uri", t(`${K}sip_uri`), "uri", {
                    placeholder: "sip:username@sip.example.com",
                    hint: t(`${K}sip_uri_hint`),
                })}
            {text("sp-adv-domain", t(`${K}sip_domain`), "sipDomain", {
                placeholder: "sip.example.com",
                hint: t(`${K}sip_domain_hint`),
            })}
            {text("sp-adv-expires", t(`${K}expires`), "expires", {
                type: "number",
                placeholder: "600",
                hint: t(`${K}expires_hint`),
                error: expiresError ? t(`${K}expires_error`) : undefined,
            })}
            {text("sp-adv-ua", t(`${K}user_agent`), "userAgent", {
                placeholder: t(`${K}user_agent_placeholder`),
            })}

            <h4 style={sectionTitle}>{t(`${K}section_identity`)}</h4>
            {check(
                "sp-adv-contact",
                t(`${K}username_in_contact`),
                "usernameInContact",
                t(`${K}username_in_contact_hint`),
            )}
            {text("sp-adv-userheader", t(`${K}username_header`), "usernameHeader", {
                placeholder: "X-Telnyx-Username",
                hint: t(`${K}username_header_hint`),
                error: problemText(usernameHeaderProblem),
            })}
            <div style={{ marginTop: 14 }}>
                <label htmlFor="sp-adv-identity" style={fieldLabel}>
                    {t(`${K}identity_header`)}
                </label>
                <select
                    id="sp-adv-identity"
                    className="dr-input"
                    value={draft.identityHeader}
                    onChange={(e) => set("identityHeader", e.target.value)}
                >
                    {IDENTITY_HEADERS.map((header) => (
                        <option key={header} value={header}>
                            {header === "none" ? t(`${K}identity_none`) : header}
                        </option>
                    ))}
                </select>
            </div>
            {text("sp-adv-callerid", t(`${K}caller_id`), "callerId", {
                placeholder: "+4930123456",
                hint: t(`${K}caller_id_hint`),
            })}

            <h4 style={sectionTitle}>{t(`${K}section_headers`)}</h4>
            <Hint>{t(`${K}headers_hint`)}</Hint>
            {draft.headers.map((header, index) => (
                <div key={index} style={{ marginTop: 8 }}>
                    <div style={{ display: "grid", gridTemplateColumns: "1fr 1.2fr 110px 32px", gap: 8 }}>
                        <input
                            className="dr-input"
                            aria-label={t(`${K}header_name`)}
                            aria-invalid={headerProblems[index] ? true : undefined}
                            placeholder="X-Header-Name"
                            value={header.name}
                            onChange={(e) => setHeader(index, { name: e.target.value })}
                            spellCheck={false}
                        />
                        <input
                            className="dr-input"
                            aria-label={t(`${K}header_value`)}
                            placeholder={t(`${K}header_value_placeholder`)}
                            value={header.value}
                            onChange={(e) => setHeader(index, { value: e.target.value })}
                            spellCheck={false}
                        />
                        <select
                            className="dr-input"
                            aria-label={t(`${K}header_send_on`)}
                            value={header.on}
                            onChange={(e) => setHeader(index, { on: e.target.value as SipExtraHeader["on"] })}
                        >
                            <option value="invite">INVITE</option>
                            <option value="register">REGISTER</option>
                            <option value="both">{t(`${K}header_both`)}</option>
                        </select>
                        <Button
                            variant="ghost"
                            size="sm"
                            icon={<DeleteOutlined />}
                            aria-label={t(`${K}header_remove`)}
                            onClick={() => set("headers", draft.headers.filter((_, i) => i !== index))}
                            style={{ color: T.RED }}
                        />
                    </div>
                    {headerProblems[index] && <Hint error>{problemText(headerProblems[index])}</Hint>}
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
                    {t(`${K}header_add`)}
                </Button>
            </div>

            <h4 style={sectionTitle}>{t(`${K}section_auth`)}</h4>
            <div style={{ marginTop: 14 }}>
                <span style={fieldLabel}>{t(`${K}digest_algorithms`)}</span>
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
            {text("sp-adv-realm", t(`${K}digest_realm`), "digestRealm", {
                placeholder: "sip.example.com",
                hint: t(`${K}digest_realm_hint`),
            })}

            <h4 style={sectionTitle}>{t(`${K}section_media`)}</h4>
            <div style={{ marginTop: 14 }}>
                <label htmlFor="sp-adv-stun" style={fieldLabel}>
                    {t(`${K}stun`)}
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
            {text("sp-adv-prefix", t(`${K}dial_prefix`), "dialPrefix", {
                placeholder: "00",
                hint: t(`${K}dial_prefix_hint`),
            })}
            {check("sp-adv-strip", t(`${K}strip_plus`), "stripPlus")}
        </Modal>
    );
}

function Hint({ children, error = false }: { children: React.ReactNode; error?: boolean }) {
    return (
        <p
            className="text-xs"
            role={error ? "alert" : undefined}
            style={{ marginTop: 4, color: error ? T.RED : T.TEXT_MUTED }}
        >
            {children}
        </p>
    );
}
