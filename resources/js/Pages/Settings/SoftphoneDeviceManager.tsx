import React, { useMemo, useRef, useState, useEffect } from "react";
import axios from "axios";
import {
    DeleteOutlined,
    EditOutlined,
    PlusOutlined,
    SettingOutlined,
    StarFilled,
    StarOutlined,
    ThunderboltOutlined,
} from "@ant-design/icons";
import { App } from "antd";
import { Tooltip } from "antd";
import SoftphoneAdvancedModal, {
    EMPTY_ADVANCED_VALUE,
    type AdvancedLineValue,
} from "./SoftphoneAdvancedModal";
import {
    GENERIC_PROVIDER_PROFILE,
    applyAdvancedToProfile,
} from "@/lib/softphone/providerProfile";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import EmptyState from "@/Components/Redesign/primitives/EmptyState";
import Switch from "@/Components/Redesign/primitives/Switch";
import { Modal } from "@/Components/Redesign/primitives/Modal";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useApiQuery } from "@/lib/api/client/useApiQuery";
import { useApiMutate } from "@/lib/api/client/useApiMutate";
import { refreshSoftphoneDevices } from "@/Hooks/useSoftphone";
import useSoftphoneLineTest, { type LineTestState } from "@/Hooks/useSoftphoneLineTest";
import useTranslation from "@/Hooks/useTranslation";
import { ApiSuccessResponse } from "@/lib/api/types";
import type {
    SipProviderProfile,
    SoftphoneAdvancedSettings,
    SoftphoneConfig,
    SoftphoneDeviceDetails,
    SoftphoneDeviceSummary,
} from "@/Types/api/softphone";

import "@/Components/Redesign/redesign.css";
import { useTd } from "@/Hooks/useDynamicTranslation";

const NESTED_MODAL_Z_INDEX = 1400;

interface DeviceDevicesResponse {
    status: string;
    data: {
        devices: SoftphoneDeviceSummary[];
        /** Platforms this CRM can create lines for (local fallback list). */
        providers?: string[];
        /** Connection defaults + client profile per platform (same shape as the integrations API). */
        platforms?: Record<string, PlatformDefaults>;
    };
}

interface DevicePayload {
    label: string;
    /** SIP platform the line belongs to (e.g. sipgate). Required on create. */
    provider: string;
    authorization_username?: string | null;
    authorization_password: string;
    /**
     * Required for platforms whose defaults are account-specific (3CX);
     * otherwise an override, where null = let the server resolve the
     * provider's.
     */
    wss_url?: string | null;
    uri?: string | null;
    display_name?: string | null;
    is_default?: boolean;
    max_concurrent_calls?: number;
    /** Advanced overrides; an empty object clears them. */
    advanced_settings?: SoftphoneAdvancedSettings;
}

interface ProviderOption {
    value: string;
    label: string;
}

interface ProvidersResponse {
    status: "success" | "fail";
    message?: string | null;
    data?: {
        providers: string[];
    };
}

/** SIP connection defaults for one provider platform. */
interface PlatformDefaults {
    wss: string;
    sipUriFormat: string;
    /** How the softphone behaves for this platform (wording, Digest, ICE). */
    profile?: SipProviderProfile;
}

interface PlatformResponse {
    status: "success" | "fail";
    message?: string | null;
    data?: PlatformDefaults;
}

/**
 * True when a default still carries a placeholder other than `{username}`
 * (3CX's `{fqdn}`, Voximplant's `{host}`): the platform has no shared endpoint
 * or address, so the admin enters this line's own.
 */
const hasAccountPlaceholder = (value: string | undefined): boolean =>
    !!value && /\{(?!username\})[^}]*\}/.test(value);

const ROW_GRID =
    "grid grid-cols-[minmax(0,1fr)_70px_90px_minmax(0,1.1fr)_110px] items-center gap-x-3 px-3.5 py-3 border-b border-[#e2e5ea] last:border-b-0";

const fieldLabel: React.CSSProperties = {
    display: "block",
    marginBottom: 6,
    fontSize: 12,
    fontWeight: 600,
    color: T.TEXT_MUTED,
};

/**
 * CRUD for the browser softphone's device lines (one per sipgate Neo channel,
 * e.g. German + Swedish). Embedded inline in Settings like TaskCategoryManager.
 * Writes are admin-only (enforced server-side).
 */
export default function SoftphoneDeviceManager() {
    const { td } = useTd();
    const { message } = App.useApp();
    const { t } = useTranslation();
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState<SoftphoneDeviceSummary | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<SoftphoneDeviceSummary | null>(null);
    const [deletingId, setDeletingId] = useState<number | null>(null);

    const [label, setLabel] = useState("");
    const [provider, setProvider] = useState<string | undefined>(undefined);
    // Providers returned by the OL-backed integrations API. Null until that
    // request succeeds; the device list's local list is the fallback.
    const [integrationProviders, setIntegrationProviders] = useState<string[] | null>(null);
    const [providerLoading, setProviderLoading] = useState(false);
    // Connection defaults for the selected provider platform. The platform
    // owns the WSS endpoint + SIP URI; the form only submits the platform and
    // credentials, and these defaults are used to build the draft test config.
    const [platformDefaults, setPlatformDefaults] = useState<PlatformDefaults | null>(null);
    const [platformLoading, setPlatformLoading] = useState(false);
    const [username, setUsername] = useState("");
    // Entered only for platforms without a shared endpoint (see
    // needsOwnConnection); otherwise the server resolves both.
    const [wssUrl, setWssUrl] = useState("");
    const [sipUri, setSipUri] = useState("");
    const [password, setPassword] = useState("");
    const [displayName, setDisplayName] = useState("");
    const [isDefault, setIsDefault] = useState(false);
    const [hasPassword, setHasPassword] = useState(false);
    const [maxConcurrentCalls, setMaxConcurrentCalls] = useState(2);
    // Per-line overrides edited in the Advanced modal (saved with the line).
    const [advancedOpen, setAdvancedOpen] = useState(false);
    const [advancedValue, setAdvancedValue] = useState<AdvancedLineValue>(EMPTY_ADVANCED_VALUE);
    // True while the edit form is waiting for the line's stored settings.
    const [detailsLoading, setDetailsLoading] = useState(false);
    // Only a test run since the modal opened is shown in it; older results stay
    // in the table but would be stale next to a form that may have changed.
    const [openedAt, setOpenedAt] = useState(0);
    // Guards against a slow response for line A landing in line B's form.
    const detailsRequest = useRef(0);
    // Username the edited line was loaded with: its stored URI follows it.
    const storedUsername = useRef("");

    const lineTest = useSoftphoneLineTest();

    const { data, isLoading, refetch } = useApiQuery<DeviceDevicesResponse>({
        path: route("telephony.softphone.devices.index"),
    });

    const devices = data?.data?.devices ?? [];

    // The CRM's own platform defaults, for when the integrations API is off.
    const localPlatforms = useRef<Record<string, PlatformDefaults> | undefined>(undefined);
    localPlatforms.current = data?.data?.platforms;

    // Provider options: OL's list when the integrations API answers, the
    // locally supported list otherwise (the settings form's own endpoint is
    // gated by crm.softphone, not callbridge.integrations), always including
    // the selected/stored platform so an edit can show it.
    const providerOptions = useMemo<ProviderOption[]>(() => {
        const names =
            integrationProviders && integrationProviders.length > 0
                ? integrationProviders
                : (data?.data?.providers ?? []);
        const unique = new Set(names);

        if (provider) {
            unique.add(provider);
        }

        return Array.from(unique).map((name) => ({ value: name, label: name }));
    }, [integrationProviders, data, provider]);

    // Fetch the supported SIP providers from the CallBridge integrations API.
    // Authentication is the normal browser session (the route is in the
    // `api.token.or.session` group), so no key belongs in client code.
    useEffect(() => {
        let cancelled = false;

        const loadProviders = async () => {
            setProviderLoading(true);
            try {
                const response = await axios.get<ProvidersResponse>(
                    route("api.call-bridge.integrations.providers.v1"),
                    { headers: { Accept: "application/json" } },
                );
                if (cancelled) return;

                const providers =
                    response.data?.status === "success"
                        ? (response.data.data?.providers ?? [])
                        : [];

                setIntegrationProviders(providers);
            } catch {
                // Endpoint unavailable / flag off: fall back to the locally
                // supported providers from the device list rather than
                // leaving the required field empty.
                if (!cancelled) setIntegrationProviders(null);
            } finally {
                if (!cancelled) setProviderLoading(false);
            }
        };

        loadProviders();

        return () => {
            cancelled = true;
        };
    }, []);

    // Selecting a platform pulls its connection defaults (`wss` +
    // `sipUriFormat`) from the integrations API. The endpoint and SIP URI are
    // never part of the form: the server resolves them from the platform, and
    // here they let the admin test the draft before saving.
    useEffect(() => {
        if (!provider) {
            setPlatformDefaults(null);
            setPlatformLoading(false);
            return;
        }

        let cancelled = false;
        setPlatformLoading(true);

        axios
            .get<PlatformResponse>(
                route("api.call-bridge.integrations.platform.v1", provider),
                { headers: { Accept: "application/json" } },
            )
            .then((response) => {
                if (cancelled) return;

                const defaults =
                    response.data?.status === "success"
                        ? (response.data.data ?? null)
                        : null;

                // The integrations endpoint is off (flag) or unreachable: use
                // the CRM's own registry so Advanced settings and Test
                // connection still work.
                setPlatformDefaults(defaults ?? localPlatforms.current?.[provider] ?? null);
            })
            .catch(() => {
                if (!cancelled) {
                    setPlatformDefaults(localPlatforms.current?.[provider] ?? null);
                }
            })
            .finally(() => {
                if (!cancelled) setPlatformLoading(false);
            });

        return () => {
            cancelled = true;
        };
    }, [provider]);

    // The integrations request can settle before the devices query delivers
    // the CRM's own platforms; apply that fallback as soon as it arrives.
    const localPlatformsData = data?.data?.platforms;
    useEffect(() => {
        if (!provider || platformLoading || platformDefaults) return;
        const fallback = localPlatformsData?.[provider];
        if (fallback) setPlatformDefaults(fallback);
    }, [localPlatformsData, provider, platformLoading, platformDefaults]);

    const resetForm = () => {
        setEditing(null);
        setLabel("");
        setProvider(undefined);
        setPlatformDefaults(null);
        setPlatformLoading(false);
        setUsername("");
        setWssUrl("");
        setSipUri("");
        setPassword("");
        setDisplayName("");
        setIsDefault(false);
        setHasPassword(false);
        setMaxConcurrentCalls(2);
        setAdvancedValue(EMPTY_ADVANCED_VALUE);
        setAdvancedOpen(false);
        setDetailsLoading(false);
        detailsRequest.current += 1;
        lineTest.clear("draft");
    };

    const closeModal = () => {
        setModalOpen(false);
        resetForm();
    };

    const createMutation = useApiMutate<DevicePayload, string, ApiSuccessResponse<string>>(
        route("telephony.softphone.devices.store"),
        "POST",
        (response) => {
            refetch();
            void refreshSoftphoneDevices();
            closeModal();
            // Health check on the new line's resolved connection so a bad
            // username or password shows up now rather than on the first call.
            const newId = (response as unknown as { data?: { id?: number } }).data?.id;
            if (newId) {
                void lineTest.testSaved(newId).then((result) => {
                    if (result.ok) {
                        message.success(td("Line connected — it registered successfully.", { source: "en" }));
                    } else {
                        message.warning(`Line saved, but the connection test failed: ${result.message}`);
                    }
                });
            }
        },
    );

    const updateMutation = useApiMutate<DevicePayload, string, ApiSuccessResponse<string>>(
        editing ? route("telephony.softphone.devices.update", editing.id) : "",
        "PUT",
        () => {
            refetch();
            void refreshSoftphoneDevices();
            closeModal();
        },
    );

    // Disabling a line stops it calling and ringing: the server stops handing
    // out its credentials, and the dock drops it from its line list.
    const [togglingId, setTogglingId] = useState<number | null>(null);
    const handleToggleActive = async (device: SoftphoneDeviceSummary) => {
        const next = device.is_active === false;
        setTogglingId(device.id);
        try {
            await axios.patch(
                route("telephony.softphone.devices.active", device.id),
                { active: next },
                { headers: { Accept: "application/json" } },
            );
            await refetch();
            void refreshSoftphoneDevices();
            message.success(
                next
                    ? t("pages.calls.line_enabled", { line: device.label })
                    : t("pages.calls.line_disabled", { line: device.label }),
            );
        } catch {
            message.error(t("pages.calls.line_toggle_failed"));
        } finally {
            setTogglingId(null);
        }
    };

    const handleDelete = async () => {
        if (!deleteTarget) return;
        setDeletingId(deleteTarget.id);
        try {
            await axios.delete(
                route("telephony.softphone.devices.destroy", deleteTarget.id),
                { headers: { Accept: "application/json" } },
            );
            await refetch();
            void refreshSoftphoneDevices();
            setDeleteTarget(null);
        } catch {
            message.error(td("Could not remove the device.", { source: "en" }));
        } finally {
            setDeletingId(null);
        }
    };

    // The draft's connection comes from the selected platform, never from
    // form fields — the same thing the server resolves on save. Null while the
    // defaults are missing or the platform still needs a username to build
    // its SIP URI, so a half-configured line cannot be "tested".
    const needsOwnConnection =
        hasAccountPlaceholder(platformDefaults?.wss) ||
        hasAccountPlaceholder(platformDefaults?.sipUriFormat);

    const defaultUriFor = (name: string): string =>
        platformDefaults ? platformDefaults.sipUriFormat.replace("{username}", name.trim()) : "";

    // Overrides that merely repeat a default are dropped, so the line keeps
    // following the provider (and a changed username rebuilds its URI).
    const effectiveAdvanced = useMemo<AdvancedLineValue>(
        () => ({
            ...advancedValue,
            wss_url: advancedValue.wss_url === platformDefaults?.wss ? "" : advancedValue.wss_url,
            uri:
                advancedValue.uri === defaultUriFor(storedUsername.current) ||
                advancedValue.uri === defaultUriFor(username)
                    ? ""
                    : advancedValue.uri,
        }),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [advancedValue, platformDefaults, username],
    );
    // Without the provider's defaults there is nothing to compare the stored
    // endpoint with, so it does not count as a customisation.
    const hasAdvancedOverrides =
        (!!platformDefaults && (!!effectiveAdvanced.wss_url || !!effectiveAdvanced.uri)) ||
        Object.keys(effectiveAdvanced.advanced).length > 0;

    const draftConfig = useMemo<SoftphoneConfig | null>(() => {
        if (!platformDefaults) return null;

        const trimmedUsername = username.trim();

        if (needsOwnConnection) {
            if (!wssUrl.trim() || !sipUri.trim()) return null;

            return {
                wss_url: wssUrl.trim(),
                uri: sipUri.trim(),
                authorization_username: trimmedUsername || null,
                authorization_password: password,
                display_name: displayName.trim() || null,
                provider: provider ?? null,
                provider_profile: applyAdvancedToProfile(
                    platformDefaults.profile ?? GENERIC_PROVIDER_PROFILE,
                    effectiveAdvanced.advanced,
                ),
            };
        }

        if (platformDefaults.sipUriFormat.includes("{username}") && !trimmedUsername) {
            return null;
        }

        const baseProfile = platformDefaults.profile ?? GENERIC_PROVIDER_PROFILE;

        return {
            wss_url: effectiveAdvanced.wss_url || platformDefaults.wss,
            uri:
                effectiveAdvanced.uri ||
                platformDefaults.sipUriFormat.replace("{username}", trimmedUsername),
            authorization_username: trimmedUsername || null,
            authorization_password: password,
            display_name: displayName.trim() || null,
            provider: provider ?? null,
            provider_profile: applyAdvancedToProfile(baseProfile, effectiveAdvanced.advanced),
        };
    }, [platformDefaults, needsOwnConnection, wssUrl, sipUri, provider, username, password, displayName, effectiveAdvanced]);

    const draftTestKey = editing ? String(editing.id) : "draft";
    const draftTest = lineTest.states[draftTestKey];
    const canTestDraft =
        !detailsLoading && !!draftConfig && (!!password.trim() || !!editing);

    const openCreate = () => {
        resetForm();
        setOpenedAt(Date.now());
        setModalOpen(true);
    };

    const openEdit = (device: SoftphoneDeviceSummary) => {
        resetForm();
        setOpenedAt(Date.now());
        setEditing(device);
        // The list only carries label + default, so those show immediately and
        // the connection settings are fetched. The password is never returned:
        // blank means "keep the stored one".
        setLabel(device.label);
        setIsDefault(device.is_default);
        setDetailsLoading(true);
        setModalOpen(true);

        const requestId = detailsRequest.current;
        axios
            .get<{ data: SoftphoneDeviceDetails }>(
                route("telephony.softphone.devices.show", device.id),
                { headers: { Accept: "application/json" } },
            )
            .then((response) => {
                if (detailsRequest.current !== requestId) return;
                const details = response.data.data;
                setLabel(details.label);
                setProvider(details.provider ?? undefined);
                setUsername(details.authorization_username ?? "");
                setWssUrl(details.wss_url ?? "");
                setSipUri(details.uri ?? "");
                setDisplayName(details.display_name ?? "");
                setIsDefault(details.is_default);
                setHasPassword(details.has_password);
                setMaxConcurrentCalls(details.max_concurrent_calls ?? 2);
                storedUsername.current = details.authorization_username ?? "";
                setAdvancedValue({
                    wss_url: details.wss_url ?? "",
                    uri: details.uri ?? "",
                    advanced: details.advanced_settings ?? {},
                });
                setDetailsLoading(false);
            })
            .catch(() => {
                if (detailsRequest.current !== requestId) return;
                message.error(td("Could not load this phone line.", { source: "en" }));
                closeModal();
            });
    };

    const handleSubmit = () => {
        // A provider is required: it is what decides the WebSocket endpoint
        // and SIP URI the line registers with. The form never sends those two;
        // the server resolves them from the provider.
        if (!label.trim() || !provider) return;
        if (needsOwnConnection && (!wssUrl.trim() || !sipUri.trim())) return;
        if (editing ? detailsLoading : !password.trim()) return;

        // The edit form is prefilled with the stored values, so it sends them
        // all back — which also lets an admin clear the optional fields. A
        // blank password means "keep the stored one" server-side.
        const payload: DevicePayload = {
            label: label.trim(),
            provider,
            authorization_password: password,
            is_default: isDefault,
            max_concurrent_calls: maxConcurrentCalls,
        };

        if (needsOwnConnection) {
            payload.wss_url = wssUrl.trim();
            payload.uri = sipUri.trim();
        }

        if (editing) {
            payload.authorization_username = username.trim() || null;
            payload.display_name = displayName.trim() || null;
            // Empty = "the provider's": the server resolves it again, which
            // is also how an override is cleared. An empty object clears the
            // stored advanced settings.
            // (Account-specific platforms keep their own WSS / SIP URI fields.)
            if (!needsOwnConnection) {
                payload.wss_url = effectiveAdvanced.wss_url || null;
                if (effectiveAdvanced.uri || username.trim() || !platformDefaults?.sipUriFormat.includes("{username}")) {
                    payload.uri = effectiveAdvanced.uri || null;
                }
            }
            payload.advanced_settings = effectiveAdvanced.advanced;
        } else {
            if (username.trim()) payload.authorization_username = username.trim();
            if (displayName.trim()) payload.display_name = displayName.trim();
            if (!needsOwnConnection) {
                if (effectiveAdvanced.wss_url) payload.wss_url = effectiveAdvanced.wss_url;
                if (effectiveAdvanced.uri) payload.uri = effectiveAdvanced.uri;
            }
            if (hasAdvancedOverrides) payload.advanced_settings = effectiveAdvanced.advanced;
        }

        if (editing) {
            updateMutation.mutate(payload);
        } else {
            createMutation.mutate(payload);
        }
    };

    const saving = createMutation.isPending || updateMutation.isPending;
    // A platform whose SIP URI format carries a `{username}` placeholder
    // (sipgate) cannot register without one. On create the username is
    // mandatory; on edit the stored line already has a URI, so clearing the
    // field keeps it. The label then shows as required with a hint.
    const usernameNeeded =
        !needsOwnConnection &&
        !!platformDefaults?.sipUriFormat.includes("{username}") &&
        !username.trim() &&
        !editing;
    const canSubmit =
        !detailsLoading &&
        !!label.trim() &&
        !!provider &&
        (!needsOwnConnection || (!!wssUrl.trim() && !!sipUri.trim())) &&
        (editing ? true : !!password.trim());

    return (
        <div className="flex flex-col gap-4">
            <div className="flex shrink-0 justify-end">
                <Button
                    variant="primary"
                    size="sm"
                    icon={<PlusOutlined />}
                    onClick={openCreate}
                >
                    {td("Add phone line", { source: "en" })}
                </Button>
            </div>

            <div
                className="overflow-hidden rounded-[10px] border"
                style={{ borderColor: T.BORDER }}
            >
                <div
                    className={`${ROW_GRID} shrink-0`}
                    style={{
                        background: T.SURFACE_2,
                        fontSize: 11,
                        fontWeight: 700,
                        letterSpacing: "0.05em",
                        textTransform: "uppercase",
                        color: T.TEXT_MUTED,
                    }}
                >
                    <span>{td("Label", { source: "en" })}</span>
                    <span>{td("Default", { source: "en" })}</span>
                    <span>{t("pages.calls.line_active")}</span>
                    <span>{td("Connection", { source: "en" })}</span>
                    <span className="text-right" aria-hidden="true" />
                </div>

                {isLoading ? (
                    <div className="px-3.5 py-6 text-center text-sm" style={{ color: T.TEXT_MUTED }}>
                        {td("Loading…", { source: "en" })}
                    </div>
                ) : devices.length === 0 ? (
                    <div className="p-4">
                        <EmptyState
                            title={td("No phone lines yet", { source: "en" })}
                            description={td("Add a phone line to use as an outbound caller ID.", { source: "en" })}
                        />
                    </div>
                ) : (
                    <div className="flex flex-col">
                        {devices.map((device) => (
                            <div key={device.id} className={ROW_GRID}>
                                <div className="flex flex-col min-w-0">
                                    <span
                                        className="min-w-0 truncate text-sm font-medium"
                                        style={{ color: T.TEXT }}
                                        title={device.label}
                                    >
                                        {device.label}
                                    </span>
                                    <span className="text-xs" style={{ color: T.TEXT_MUTED }}>
                                        {t("pages.calls.max_concurrent_calls")}: {device.max_concurrent_calls ?? 2}
                                    </span>
                                </div>
                                <span className="text-sm" style={{ color: T.TEXT_MUTED }}>
                                    {device.is_default ? (
                                        <StarFilled style={{ color: T.AMBER_TEXT ?? T.ORANGE }} />
                                    ) : (
                                        <StarOutlined style={{ color: T.TEXT_HINT }} />
                                    )}
                                </span>
                                <span className="flex items-center">
                                    <Switch
                                        checked={device.is_active !== false}
                                        loading={togglingId === device.id}
                                        onChange={() => void handleToggleActive(device)}
                                        aria-label={
                                            device.is_active !== false
                                                ? t("pages.calls.line_disable", { line: device.label })
                                                : t("pages.calls.line_enable", { line: device.label })
                                        }
                                    />
                                </span>
                                <span className="min-w-0">
                                    {device.is_active === false ? (
                                        <span className="text-xs" style={{ color: T.TEXT_MUTED }}>
                                            {t("pages.calls.line_disabled_hint")}
                                        </span>
                                    ) : (
                                        <ConnectionBadge state={lineTest.states[String(device.id)]} />
                                    )}
                                </span>
                                <span className="flex items-center justify-end gap-1">
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        icon={<ThunderboltOutlined />}
                                        aria-label={td("Test connection", { source: "en" })}
                                        title={td("Test connection", { source: "en" })}
                                        loading={lineTest.states[String(device.id)]?.status === "testing"}
                                        // A disabled line hands out no credentials, so there is nothing to test.
                                        disabled={device.is_active === false}
                                        onClick={() => void lineTest.testSaved(device.id)}
                                    />
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        icon={<EditOutlined />}
                                        aria-label={td("Edit", { source: "en" })}
                                        onClick={() => openEdit(device)}
                                    />
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        icon={<DeleteOutlined />}
                                        aria-label={td("Delete", { source: "en" })}
                                        loading={deletingId === device.id}
                                        onClick={() => setDeleteTarget(device)}
                                        style={{ color: T.RED }}
                                    />
                                </span>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            <Modal
                open={modalOpen}
                zIndex={NESTED_MODAL_Z_INDEX}
                title={editing ? "Edit phone line" : "Add phone line"}
                onClose={closeModal}
                footer={
                    <>
                        <Button
                            variant="ghost"
                            className="cb-dialog-btn"
                            icon={<ThunderboltOutlined />}
                            loading={draftTest?.status === "testing"}
                            disabled={!canTestDraft || saving}
                            onClick={() => {
                                if (draftConfig) {
                                    void lineTest.testDraft(draftConfig, editing?.id ?? null);
                                }
                            }}
                            style={{ marginRight: "auto" }}
                        >
                            {td("Test connection", { source: "en" })}
                        </Button>
                        <Button
                            variant="ghost"
                            className="cb-dialog-btn"
                            onClick={closeModal}
                            disabled={saving}
                        >
                            {td("Cancel", { source: "en" })}
                        </Button>
                        <Button
                            variant="primary"
                            className="cb-dialog-btn"
                            onClick={handleSubmit}
                            loading={saving}
                            disabled={!canSubmit || platformLoading}
                        >
                            {td("Save", { source: "en" })}
                        </Button>
                    </>
                }
            >
                <FieldLabel
                    first
                    htmlFor="sp-provider"
                    text={t("pages.call_bridge.softphone_device.provider")}
                    tooltip={t("pages.call_bridge.softphone_device.provider_tooltip")}
                    required
                />
                <select
                    id="sp-provider"
                    className="dr-input"
                    value={provider ?? ""}
                    onChange={(e) => setProvider(e.target.value || undefined)}
                    disabled={detailsLoading || providerLoading}
                >
                    <option value="">
                        {providerLoading
                            ? t("pages.call_bridge.softphone_device.provider_loading")
                            : t("pages.call_bridge.softphone_device.provider_placeholder")}
                    </option>
                    {providerOptions.map((option) => (
                        <option key={option.value} value={option.value}>
                            {td(option.label, { source: "en" })}
                        </option>
                    ))}
                </select>

                <FieldLabel
                    htmlFor="sp-label"
                    text={t("pages.call_bridge.softphone_device.label")}
                    tooltip={t("pages.call_bridge.softphone_device.label_tooltip")}
                    required
                />
                <input
                    id="sp-label"
                    disabled={detailsLoading}
                    className="dr-input"
                    value={label}
                    onChange={(e) => setLabel(e.target.value)}
                    autoFocus
                />

                <FieldLabel
                    htmlFor="sp-user"
                    text={t("pages.call_bridge.softphone_device.username")}
                    tooltip={t("pages.call_bridge.softphone_device.username_tooltip")}
                    required={usernameNeeded}
                />
                <input
                    id="sp-user"
                    disabled={detailsLoading}
                    className="dr-input"
                    value={username}
                    onChange={(e) => setUsername(e.target.value)}
                    aria-describedby={usernameNeeded ? "sp-user-hint" : undefined}
                />
                {usernameNeeded && (
                    <p
                        id="sp-user-hint"
                        className="text-xs"
                        style={{ marginTop: 4, color: T.TEXT_MUTED }}
                    >
                        {t("pages.call_bridge.softphone_device.username_required")}
                    </p>
                )}

                {needsOwnConnection && (
                    <>
                        <FieldLabel
                            htmlFor="sp-wss"
                            text={t("pages.call_bridge.softphone_device.wss_url")}
                            tooltip={t("pages.call_bridge.softphone_device.wss_url_hint")}
                            required
                        />
                        <input
                            id="sp-wss"
                            disabled={detailsLoading}
                            className="dr-input"
                            value={wssUrl}
                            placeholder="wss://acme.3cx.eu"
                            onChange={(e) => setWssUrl(e.target.value)}
                        />

                        <FieldLabel
                            htmlFor="sp-uri"
                            text={t("pages.call_bridge.softphone_device.sip_uri")}
                            tooltip={t("pages.call_bridge.softphone_device.sip_uri_hint")}
                            required
                        />
                        <input
                            id="sp-uri"
                            disabled={detailsLoading}
                            className="dr-input"
                            value={sipUri}
                            placeholder="sip:100@acme.3cx.eu"
                            onChange={(e) => setSipUri(e.target.value)}
                        />
                    </>
                )}

                <FieldLabel
                    htmlFor="sp-pass"
                    text={
                        editing
                            ? t("pages.call_bridge.softphone_device.password_keep")
                            : t("pages.call_bridge.softphone_device.password")
                    }
                    tooltip={t("pages.call_bridge.softphone_device.password_tooltip")}
                    required={!editing}
                />
                <input
                    id="sp-pass"
                    disabled={detailsLoading}
                    type="password"
                    className="dr-input"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    autoComplete="new-password"
                    placeholder={editing && hasPassword ? "•••••••• (saved)" : undefined}
                />

                <FieldLabel
                    htmlFor="sp-display"
                    text={t("pages.call_bridge.softphone_device.display_name")}
                    tooltip={t("pages.call_bridge.softphone_device.display_name_tooltip")}
                />
                <input
                    id="sp-display"
                    disabled={detailsLoading}
                    className="dr-input"
                    value={displayName}
                    onChange={(e) => setDisplayName(e.target.value)}
                />

                <FieldLabel
                    htmlFor="sp-concurrent"
                    text={t("pages.calls.max_concurrent_calls")}
                    tooltip={t("pages.calls.max_concurrent_calls_tooltip")}
                />
                <input
                    id="sp-concurrent"
                    type="number"
                    min={1}
                    max={100}
                    disabled={detailsLoading}
                    className="dr-input"
                    value={maxConcurrentCalls}
                    onChange={(e) => setMaxConcurrentCalls(Math.max(1, parseInt(e.target.value, 10) || 1))}
                />

                <div className="flex items-center gap-2" style={{ marginTop: 16 }}>
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={<SettingOutlined />}
                        disabled={detailsLoading || !provider}
                        onClick={() => setAdvancedOpen(true)}
                    >
                        {t("pages.call_bridge.softphone_advanced.open")}
                    </Button>
                    {hasAdvancedOverrides && (
                        <Badge variant="blue">{t("pages.call_bridge.softphone_advanced.customised")}</Badge>
                    )}
                </div>

                {draftTest?.status === "done" && draftTest.testedAt >= openedAt && (
                    <div
                        role="status"
                        style={{
                            marginTop: 16,
                            padding: "8px 12px",
                            borderRadius: 8,
                            fontSize: 13,
                            background: draftTest.result.ok ? T.GREEN_LIGHT : T.RED_SOFT,
                            color: draftTest.result.ok ? T.GREEN : T.RED,
                            border: `1px solid ${draftTest.result.ok ? T.GREEN_MID : T.RED_MID}`,
                        }}
                    >
                        {draftTest.result.message}
                        {draftTest.result.ok && draftTest.result.latencyMs != null
                            ? ` (${draftTest.result.latencyMs} ms)`
                            : ""}
                    </div>
                )}

                <label
                    style={{ display: "flex", alignItems: "center", gap: 8, marginTop: 16, fontSize: 13, color: T.TEXT }}
                >
                    <input
                        type="checkbox"
                        checked={isDefault}
                        disabled={detailsLoading}
                        onChange={(e) => setIsDefault(e.target.checked)}
                    />
                    {t("pages.call_bridge.softphone_device.default_line")}
                    <Tooltip title={t("pages.call_bridge.softphone_device.default_line_tooltip")}>
                        <i
                            className="antd-icon antd-icon_question_circle"
                            style={{ fontSize: 12, color: T.TEXT_HINT }}
                            aria-hidden="true"
                        />
                    </Tooltip>
                </label>
            </Modal>

            <SoftphoneAdvancedModal
                open={advancedOpen}
                providerLabel={platformDefaults?.profile?.label ?? provider ?? ""}
                ownEndpoint={needsOwnConnection}
                defaults={
                    platformDefaults
                        ? {
                              wss: platformDefaults.wss,
                              uri: defaultUriFor(username),
                              profile: platformDefaults.profile ?? GENERIC_PROVIDER_PROFILE,
                          }
                        : // The provider's defaults did not load: still let the
                          // admin edit, starting from what the line stores.
                          {
                              wss: "",
                              uri: "",
                              profile: GENERIC_PROVIDER_PROFILE,
                          }
                }
                value={effectiveAdvanced}
                onApply={setAdvancedValue}
                onClose={() => setAdvancedOpen(false)}
            />

            <ConfirmDialog
                open={deleteTarget !== null}
                zIndex={NESTED_MODAL_Z_INDEX}
                title={td("Remove phone line", { source: "en" })}
                message={`Remove "${deleteTarget?.label ?? ""}"? Calls will no longer use this line.`}
                confirmLabel={td("Remove", { source: "en" })}
                cancelLabel={td("Cancel", { source: "en" })}
                danger
                confirmLoading={deletingId !== null}
                onConfirm={() => void handleDelete()}
                onCancel={() => setDeleteTarget(null)}
            />
        </div>
    );
}


/**
 * Form label with a help tooltip, an optional required marker ("*") and,
 * through `first`, no top margin for the modal's first field.
 */
function FieldLabel({
    htmlFor,
    text,
    tooltip,
    required = false,
    first = false,
}: {
    htmlFor: string;
    text: string;
    tooltip: string;
    required?: boolean;
    first?: boolean;
}) {
    return (
        <label htmlFor={htmlFor} style={first ? fieldLabel : { ...fieldLabel, marginTop: 16 }}>
            {text}
            {required && (
                <span style={{ color: T.RED, marginLeft: 3 }} aria-hidden="true">
                    *
                </span>
            )}
            <Tooltip title={tooltip}>
                <i
                    className="antd-icon antd-icon_question_circle"
                    style={{ fontSize: 12, marginLeft: 2, color: T.TEXT_HINT }}
                    aria-hidden="true"
                />
            </Tooltip>
        </label>
    );
}


/** Last health-check outcome for a line, or "Not tested" before the first run. */
function ConnectionBadge({ state }: { state?: LineTestState }) {
    const { td } = useTd();
    if (!state) {
        return (
            <span className="text-xs" style={{ color: T.TEXT_HINT }}>
                {td("Not tested", { source: "en" })}
            </span>
        );
    }
    if (state.status === "testing") {
        return (
            <span className="text-xs" style={{ color: T.TEXT_MUTED }}>
                {td("Testing…", { source: "en" })}
            </span>
        );
    }
    const { result } = state;
    return (
        <span title={result.message} className="flex min-w-0 flex-col items-start gap-0.5">
            <Badge variant={result.ok ? "green" : "red"}>
                {result.ok ? "Connected" : "Failed"}
            </Badge>
            {!result.ok && (
                <span className="w-full truncate text-xs" style={{ color: T.TEXT_MUTED }}>
                    {result.message}
                </span>
            )}
        </span>
    );
}
