import type { ReactNode } from "react";
import { UndoOutlined } from "@ant-design/icons";
import Button from "@/Components/Redesign/primitives/Button";
import MenuSelect from "@/Components/Redesign/primitives/MenuSelect";
import SectionLabel from "@/Components/Redesign/primitives/SectionLabel";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import ToggleField from "@/Components/Redesign/primitives/ToggleField";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import {
    MAX_MIC_GAIN,
    MIN_MIC_GAIN,
    type AudioCodec,
    type AudioConfig,
} from "@/lib/softphone/audioConfig";
import type {
    SoftphoneAudioOverrides,
    SoftphoneAudioSettingKey,
} from "@/Types/api/softphone";
import {
    CODEC_ORDER_PRESETS,
    MIC_PROFILE_OPTIONS,
    TOGGLE_SETTINGS,
    codecOrderLabel,
    formatGain,
    formatSettingValue,
    type ToggleSettingKey,
} from "../config/softphoneAudio";

interface SoftphoneAudioSettingsFormProps {
    /** Only the keys set at this level; the rest inherit. */
    overrides: SoftphoneAudioOverrides;
    /** What an unset key falls back to, shown until it is overridden. */
    inherited: AudioConfig;
    /** Which level the fallback comes from, for the reset label ("default" or "All lines"). */
    inheritedFrom: "default" | "all_lines";
    onChange: (next: SoftphoneAudioOverrides) => void;
    disabled?: boolean;
}

const codecOrderKey = (order: readonly AudioCodec[]): string => order.join(",");

/** Toggles grouped under the section they belong to. */
const PROCESSING_TOGGLES: readonly ToggleSettingKey[] = ["rnnoise"];
const CAPTURE_TOGGLES: readonly ToggleSettingKey[] = ["echo_cancellation", "noise_suppression", "auto_gain_control"];

/** The audio fields shared by the "All lines" card and the per-line override dialog. */
export default function SoftphoneAudioSettingsForm({
    overrides,
    inherited,
    inheritedFrom,
    onChange,
    disabled = false,
}: SoftphoneAudioSettingsFormProps) {
    const { t } = useTranslation();
    const effective: AudioConfig = { ...inherited, ...overrides };

    const set = <K extends SoftphoneAudioSettingKey>(key: K, value: AudioConfig[K]) =>
        onChange({ ...overrides, [key]: value });
    const reset = (key: SoftphoneAudioSettingKey) => {
        const { [key]: _removed, ...rest } = overrides;
        onChange(rest);
    };

    /** Shown only on a changed field: one click back to the value it inherits. */
    const resetButton = (key: SoftphoneAudioSettingKey) =>
        key in overrides ? (
            <span className="shrink-0 whitespace-nowrap">
                <Button
                    variant="ghost"
                    size="sm"
                    icon={<UndoOutlined />}
                    disabled={disabled}
                    title={t(`pages.call_bridge.audio.reset_title_${inheritedFrom}`, {
                        value: formatSettingValue(key, inherited, t),
                    })}
                    onClick={() => reset(key)}
                >
                    {t(`pages.call_bridge.audio.reset_to_${inheritedFrom}`)}
                </Button>
            </span>
        ) : null;

    const toggle = (key: ToggleSettingKey) => {
        const lang = TOGGLE_SETTINGS.find((setting) => setting.key === key)?.lang ?? key;
        return (
            <div key={key} className="flex items-start justify-between gap-3">
                <ToggleField
                    checked={effective[key]}
                    disabled={disabled}
                    onChange={() => set(key, !effective[key])}
                    title={t(`pages.call_bridge.audio.field_${lang}`)}
                    description={t(`pages.call_bridge.audio.field_${lang}_desc`)}
                />
                {resetButton(key)}
            </div>
        );
    };

    const codecPresets = CODEC_ORDER_PRESETS.some(
        (preset) => codecOrderKey(preset) === codecOrderKey(effective.codec_order),
    )
        ? CODEC_ORDER_PRESETS
        : [effective.codec_order, ...CODEC_ORDER_PRESETS];

    return (
        <div className="flex flex-col gap-6">
            <FormSection label={t("pages.call_bridge.audio.section_processing")}>
                <AudioField
                    label={t("pages.call_bridge.audio.field_profile")}
                    description={t(`pages.call_bridge.audio.profile_${effective.mic_profile}_desc`)}
                    action={resetButton("mic_profile")}
                >
                    <Segmented
                        value={effective.mic_profile}
                        ariaLabel={t("pages.call_bridge.audio.field_profile")}
                        options={MIC_PROFILE_OPTIONS.map((profile) => ({
                            value: profile,
                            label: t(`pages.call_bridge.audio.profile_${profile}`),
                        }))}
                        onChange={(profile) => !disabled && set("mic_profile", profile)}
                    />
                </AudioField>

                <AudioField
                    label={t("pages.call_bridge.audio.field_gain")}
                    description={t("pages.call_bridge.audio.field_gain_desc")}
                    action={resetButton("mic_gain")}
                >
                    <div className="flex items-center gap-3">
                        <input
                            type="range"
                            min={MIN_MIC_GAIN}
                            max={MAX_MIC_GAIN}
                            step={0.1}
                            value={effective.mic_gain}
                            disabled={disabled}
                            aria-label={t("pages.call_bridge.audio.field_gain")}
                            onChange={(event) => set("mic_gain", Number(event.target.value))}
                            className="min-w-0 flex-1"
                            style={{ accentColor: T.BLUE }}
                        />
                        <span
                            className="shrink-0 whitespace-nowrap text-right text-sm font-semibold tabular-nums"
                            style={{ color: T.TEXT, minWidth: 112 }}
                        >
                            {formatGain(effective.mic_gain)}
                        </span>
                    </div>
                </AudioField>

                {PROCESSING_TOGGLES.map(toggle)}
            </FormSection>

            <FormSection label={t("pages.call_bridge.audio.section_capture")}>
                {CAPTURE_TOGGLES.map(toggle)}
            </FormSection>

            <FormSection label={t("pages.call_bridge.audio.section_network")}>
                <AudioField
                    label={t("pages.call_bridge.audio.field_codec")}
                    description={t("pages.call_bridge.audio.field_codec_desc")}
                    action={resetButton("codec_order")}
                >
                    <MenuSelect
                        value={codecOrderKey(effective.codec_order)}
                        disabled={disabled}
                        fullWidth
                        options={codecPresets.map((order) => ({
                            value: codecOrderKey(order),
                            label: codecOrderLabel(order),
                        }))}
                        onChange={(value) => set("codec_order", String(value).split(",") as AudioCodec[])}
                    />
                </AudioField>
            </FormSection>
        </div>
    );
}

function FormSection({ label, children }: { label: string; children: ReactNode }) {
    return (
        <section>
            <SectionLabel>{label}</SectionLabel>
            <div className="flex flex-col gap-4">{children}</div>
        </section>
    );
}

function AudioField({
    label,
    description,
    action,
    children,
}: {
    label: string;
    description?: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-2">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <div className="text-sm font-semibold" style={{ color: T.TEXT }}>
                        {label}
                    </div>
                    {description && (
                        <div className="mt-px text-xs" style={{ color: T.TEXT_MUTED }}>
                            {description}
                        </div>
                    )}
                </div>
                {action}
            </div>
            {children}
        </div>
    );
}
