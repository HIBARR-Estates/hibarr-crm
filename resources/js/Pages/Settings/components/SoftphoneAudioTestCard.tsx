import { useRef, useState } from "react";
import Button from "@/Components/Redesign/primitives/Button";
import MenuSelect from "@/Components/Redesign/primitives/MenuSelect";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { TEST_RECORDING_SECONDS, useAudioTestRecording, type RecordedClip } from "@/Hooks/useAudioTestRecording";
import type { AudioConfig } from "@/lib/softphone/audioConfig";
import type { AudioConfigScope } from "../hooks/useSoftphoneAudioConfigs";

export interface AudioTestScope {
    value: AudioConfigScope;
    label: string;
    /** The values currently on screen for this scope, saved or not. */
    config: AudioConfig;
}

const METER_BARS = 24;

/** Record the microphone with the on-screen audio values and compare it to the raw mic. */
export default function SoftphoneAudioTestCard({ scopes }: { scopes: AudioTestScope[] }) {
    const { t } = useTranslation();
    const test = useAudioTestRecording();
    const [scope, setScope] = useState<AudioConfigScope>("all");
    const audioRef = useRef<HTMLAudioElement>(null);

    const selected = scopes.find((item) => item.value === scope) ?? scopes[0];
    const busy = test.status !== "idle";

    const play = (clip: RecordedClip) => {
        const audio = audioRef.current;
        if (!audio) return;
        audio.src = clip.url;
        void audio.play();
    };

    return (
        <div className="cb-card" style={{ padding: 20 }}>
            <h3 className="m-0 text-base font-semibold" style={{ color: T.TEXT }}>
                {t("pages.call_bridge.audio.test_title")}
            </h3>
            <p className="mb-0 mt-1 text-sm" style={{ color: T.TEXT_MUTED }}>
                {t("pages.call_bridge.audio.test_desc", { seconds: TEST_RECORDING_SECONDS })}
            </p>

            <div className="mt-3 flex flex-wrap items-center gap-3">
                <span className="text-sm" style={{ color: T.TEXT_MUTED }}>
                    {t("pages.call_bridge.audio.test_as")}
                </span>
                <MenuSelect
                    value={selected.value}
                    disabled={busy}
                    width={220}
                    options={scopes.map(({ value, label }) => ({ value, label }))}
                    onChange={(value) => setScope(value as AudioConfigScope)}
                />
                {test.isRecording ? (
                    <Button variant="danger" onClick={test.stop}>
                        {t("pages.call_bridge.audio.test_stop", { seconds: test.elapsed })}
                    </Button>
                ) : (
                    <Button
                        variant="primary"
                        loading={test.status === "processing"}
                        onClick={() => void test.start(selected.config)}
                    >
                        {t("pages.call_bridge.audio.test_record", { seconds: TEST_RECORDING_SECONDS })}
                    </Button>
                )}
            </div>

            {test.isRecording && <LevelBars percent={test.levelPercent} />}

            {test.error && (
                <p className="mt-2 text-sm" style={{ color: T.RED }}>
                    {t("pages.call_bridge.audio.test_failed")}
                </p>
            )}

            {test.result && (
                <div className="mt-3 flex flex-col gap-2">
                    <ClipRow
                        label={t("pages.call_bridge.audio.test_play_settings")}
                        clip={test.result.processed}
                        onPlay={play}
                    />
                    <ClipRow
                        label={t("pages.call_bridge.audio.test_play_raw")}
                        clip={test.result.raw}
                        onPlay={play}
                    />
                </div>
            )}

            <audio ref={audioRef} className="hidden" />
            <p className="mb-0 mt-3 text-xs" style={{ color: T.TEXT_MUTED }}>
                {t("pages.call_bridge.audio.test_note")}
            </p>
        </div>
    );
}

function ClipRow({
    label,
    clip,
    onPlay,
}: {
    label: string;
    clip: RecordedClip;
    onPlay: (clip: RecordedClip) => void;
}) {
    const { t } = useTranslation();
    const { metrics } = clip;
    return (
        <div className="flex flex-wrap items-center gap-3">
            <Button size="sm" onClick={() => onPlay(clip)}>
                {label}
            </Button>
            {metrics && (
                <span className="text-xs" style={{ color: T.TEXT_MUTED }}>
                    {t("pages.call_bridge.audio.test_peak")} {metrics.peakDbfs.toFixed(1)} dBFS ·{" "}
                    {t("pages.call_bridge.audio.test_noise_floor")} {metrics.noiseFloorDbfs.toFixed(1)} dBFS
                </span>
            )}
        </div>
    );
}

function LevelBars({ percent }: { percent: number }) {
    const lit = Math.round((percent / 100) * METER_BARS);
    return (
        <div className="mt-3 flex h-6 items-end gap-0.5" aria-hidden="true">
            {Array.from({ length: METER_BARS }, (_, index) => (
                <span
                    key={index}
                    className="flex-1 rounded-sm"
                    style={{
                        height: `${40 + (index / METER_BARS) * 60}%`,
                        background: index < lit ? T.GREEN : T.BORDER,
                    }}
                />
            ))}
        </div>
    );
}
