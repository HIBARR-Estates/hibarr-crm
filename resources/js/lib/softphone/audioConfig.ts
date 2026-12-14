import axios from "axios";
import type {
    SoftphoneAudioCodec,
    SoftphoneAudioConfigResponse,
    SoftphoneAudioOverrides,
    SoftphoneAudioSettings,
    SoftphoneMicProfile,
} from "@/Types/api/softphone";

/** The call audio applied to one call; set by admins, never by agents. */
export type AudioConfig = SoftphoneAudioSettings;
export type MicProfileName = SoftphoneMicProfile;
export type AudioCodec = SoftphoneAudioCodec;

export const MIN_MIC_GAIN = 0.5; // -6.0 dB
export const MAX_MIC_GAIN = 20.0; // +26.0 dB

export const MIC_PROFILE_NAMES: readonly MicProfileName[] = [
    "clear",
    "multi_speaker_room",
    "pstn_call",
    "raw",
];

export const AUDIO_CODECS: readonly AudioCodec[] = ["opus", "g722", "pcmu", "pcma"];

/**
 * What a call uses when an admin set nothing, or when the config cannot be
 * fetched. Mirrors SoftphoneAudioSettings::DEFAULTS on the server: change both.
 */
export const DEFAULT_AUDIO_CONFIG: AudioConfig = {
    mic_profile: "clear",
    mic_gain: 1.5, // +3.5 dB: browser AGC already levels speech to about -22 dBFS
    rnnoise: true,
    echo_cancellation: true,
    noise_suppression: false,
    auto_gain_control: true,
    codec_order: ["opus", "g722", "pcmu", "pcma"],
};

const AUDIO_CONFIG_TIMEOUT_MS = 2500;

export const clampMicGain =(gain: number): number =>
    Math.min(MAX_MIC_GAIN, Math.max(MIN_MIC_GAIN, gain));

/**
 * The audio config for the line a call is about to use. A plain GET on every
 * call, never memoized: an admin's change must reach the next call. A failed
 * fetch falls back to the defaults so the call is still placed.
 */
export async function fetchAudioConfig(deviceId: number | null): Promise<AudioConfig> {
    if (deviceId === null) {
        return DEFAULT_AUDIO_CONFIG;
    }
    try {
        const response = await axios.get<SoftphoneAudioConfigResponse>(
            route("telephony.softphone.devices.audio-config", deviceId),
            // Answering or dialling waits on this: a stalled request must not
            // hold the call, so give up quickly and use the defaults.
            { headers: { "Cache-Control": "no-cache" }, timeout: AUDIO_CONFIG_TIMEOUT_MS },
        );
        return { ...DEFAULT_AUDIO_CONFIG, ...response.data.data.settings };
    } catch (error) {
        console.warn("[softphone] audio config unavailable, using defaults:", error);
        return DEFAULT_AUDIO_CONFIG;
    }
}

/** Lay override layers over the defaults, as the server does (SoftphoneAudioSettings::merge). */
export const mergeAudioSettings = (
    ...layers: Array<SoftphoneAudioOverrides | null | undefined>
): AudioConfig =>
    layers.reduce<AudioConfig>((merged, layer) => ({ ...merged, ...layer }), DEFAULT_AUDIO_CONFIG);
