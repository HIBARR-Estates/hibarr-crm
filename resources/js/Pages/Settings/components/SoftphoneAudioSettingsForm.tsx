import type { ReactNode } from "react";
import Button from "@/Components/Redesign/primitives/Button";
import MenuSelect from "@/Components/Redesign/primitives/MenuSelect";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import Switch from "@/Components/Redesign/primitives/Switch";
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
} from "../config/softphoneAudio";

interface SoftphoneAudioSettingsFormProps {
    /** Only the keys set at this level; the rest inherit. */
    overrides: SoftphoneAudioOverrides;
    /** What an unset key falls back to, shown until it is overridden. */
    inherited: AudioConfig;
    /** Which level the fallback comes from, for the hint ("Default" or "All lines"). */
    inheritedFrom: "default" | "all_lines";
    onChange: (next: SoftphoneAudioOverrides) => void;
    disabled?: boolean;
}

const codecOrderKey = (order: readonly AudioCodec[]): string => order.join(",");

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

    const field = (key: SoftphoneAudioSettingKey, label: string, control: ReactNode) => (
        <AudioField
            label={label}
            hint={`${t(`pages.call_bridge.audio.hint_${inheritedFrom}`)}: ${formatSettingValue(key, inherited, t)}`}
            overridden={key in overrides}
            resetLabel={t("pages.call_bridge.audio.reset_field")}
            onReset={() => reset(key)}
            disabled={disabled}
        >
            {control}
        </AudioField>
    );

    const codecPresets = CODEC_ORDER_PRESETS.some(
        (preset) => codecOrderKey(preset) === codecOrderKey(effective.codec_order),
    )
        ? CODEC_ORDER_PRESETS
        : [effective.codec_order, ...CODEC_ORDER_PRESETS];

    return (
        <div className="flex flex-col gap-4">
            {field(
                "mic_profile",
                t("pages.call_bridge.audio.field_profile"),
                <Segmented
                    value={effective.mic_profile}
                    ariaLabel={t("pages.call_bridge.audio.field_profile")}
                    options={MIC_PROFILE_OPTIONS.map((profile) => ({
                        value: profile,
                        label: t(`pages.call_bridge.audio.profile_${profile}`),
                    }))}
                    onChange={(profile) => !disabled && set("mic_profile", profile)}
                />,
            )}

            {field(
                "mic_gain",
                t("pages.call_bridge.audio.field_gain"),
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
                    />
                    <span className="w-32 shrink-0 text-right text-sm font-semibold" style={{ color: T.TEXT }}>
                        {formatGain(effective.mic_gain)}
                    </span>
                </div>,
            )}

            {TOGGLE_SETTINGS.map(({ key, lang }) => (
                <div key={key}>
                    {field(
                        key,
                        t(`pages.call_bridge.audio.field_${lang}`),
                        <div className="flex items-start gap-3">
                            <Switch
                                checked={effective[key]}
                                disabled={disabled}
                                aria-label={t(`pages.call_bridge.audio.field_${lang}`)}
                                onChange={() => set(key, !effective[key])}
                            />
                            <span className="text-xs" style={{ color: T.TEXT_MUTED }}>
                                {t(`pages.call_bridge.audio.field_${lang}_desc`)}
                            </span>
                        </div>,
                    )}
                </div>
            ))}

            {field(
                "codec_order",
                t("pages.call_bridge.audio.field_codec"),
                <MenuSelect
                    value={codecOrderKey(effective.codec_order)}
                    disabled={disabled}
                    fullWidth
                    options={codecPresets.map((order) => ({
                        value: codecOrderKey(order),
                        label: codecOrderLabel(order),
                    }))}
                    onChange={(value) => set("codec_order", String(value).split(",") as AudioCodec[])}
                />,
            )}
        </div>
    );
}

function AudioField({
    label,
    hint,
    overridden,
    resetLabel,
    onReset,
    disabled,
    children,
}: {
    label: string;
    hint: string;
    overridden: boolean;
    resetLabel: string;
    onReset: () => void;
    disabled: boolean;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-1.5">
            <div className="flex items-center justify-between gap-2">
                <span className="text-sm font-semibold" style={{ color: T.TEXT }}>
                    {label}
                </span>
                <span className="flex items-center gap-1 text-xs" style={{ color: T.TEXT_MUTED }}>
                    {hint}
                    {overridden && (
                        <Button variant="ghost" size="sm" disabled={disabled} onClick={onReset}>
                            {resetLabel}
                        </Button>
                    )}
                </span>
            </div>
            {children}
        </div>
    );
}
