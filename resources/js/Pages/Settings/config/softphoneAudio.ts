import { gainToDb } from "@/lib/softphone/micAudioProcessor";
import {
    MIC_PROFILE_NAMES,
    type AudioCodec,
    type AudioConfig,
} from "@/lib/softphone/audioConfig";
import type { SoftphoneAudioSettingKey } from "@/Types/api/softphone";

export const MIC_PROFILE_OPTIONS = MIC_PROFILE_NAMES;

const CODEC_LABELS: Record<AudioCodec, string> = {
    opus: "Opus",
    g722: "G.722",
    pcmu: "PCMU",
    pcma: "PCMA",
};

export const codecOrderLabel = (order: readonly AudioCodec[]): string =>
    order.map((codec) => CODEC_LABELS[codec]).join(" > ");

/** The codec orders worth offering; any other stored order shows as its own entry. */
export const CODEC_ORDER_PRESETS: readonly AudioCodec[][] = [
    ["opus", "g722", "pcmu", "pcma"],
    ["g722", "opus", "pcmu", "pcma"],
    ["opus", "pcmu", "pcma", "g722"],
    ["pcmu", "pcma", "opus", "g722"],
];

export const formatGain = (gain: number): string => `${gain.toFixed(1)}x (${gainToDb(gain)})`;

/** Keys shown as an on/off switch, with the lang key stem of their label and description. */
export const TOGGLE_SETTINGS = [
    { key: "rnnoise", lang: "rnnoise" },
    { key: "echo_cancellation", lang: "echo_cancellation" },
    { key: "noise_suppression", lang: "noise_suppression" },
    { key: "auto_gain_control", lang: "auto_gain_control" },
] as const satisfies ReadonlyArray<{ key: SoftphoneAudioSettingKey; lang: string }>;

export type ToggleSettingKey = (typeof TOGGLE_SETTINGS)[number]["key"];

/** Human text of one setting's value, shared by the table, hints and previews. */
export function formatSettingValue(
    key: SoftphoneAudioSettingKey,
    config: AudioConfig,
    t: (key: string) => string,
): string {
    switch (key) {
        case "mic_profile":
            return t(`pages.call_bridge.audio.profile_${config.mic_profile}`);
        case "mic_gain":
            return formatGain(config.mic_gain);
        case "codec_order":
            return codecOrderLabel(config.codec_order);
        default:
            return t(config[key] ? "pages.call_bridge.audio.on" : "pages.call_bridge.audio.off");
    }
}
