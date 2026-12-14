import { useCallback, useEffect, useRef, useState } from "react";
import type { AudioConfig } from "@/lib/softphone/audioConfig";
import {
    buildExplicitMicConstraints,
    captureSettingsFor,
    createBoostedMicStream,
    inspectAndLogRawTrackSettings,
    type AudioBufferVerificationReport,
    type BoostedMicProcessor,
    type LiveLevelSnapshot,
    type RawTrackSettingsReport,
} from "@/lib/softphone/micAudioProcessor";
import {
    rmsDbfsToMeterPercent,
    startRecorder,
    toStandardAudioBlobWithMetrics,
    type StreamRecorder,
} from "@/Components/Softphone/micDiagnosticsUtils";

export const TEST_RECORDING_SECONDS = 10;

export interface RecordedClip {
    url: string;
    size: number;
    ext: string;
    metrics: AudioBufferVerificationReport | null;
}

/** One test take: the raw microphone and the same audio after the config's chain. */
export interface AudioTestResult {
    timestamp: number;
    config: AudioConfig;
    rawSettings: RawTrackSettingsReport | null;
    audioContextState: AudioContextState;
    raw: RecordedClip;
    processed: RecordedClip;
}

export interface AudioTestOptions {
    deviceId?: string;
    durationSec?: number;
}

export type AudioTestStatus = "idle" | "recording" | "processing";

interface LiveSession {
    processor: BoostedMicProcessor;
    recorders: StreamRecorder[];
    clones: MediaStream[];
    animationFrame: number | null;
    ticker: ReturnType<typeof setInterval>;
    autoStop: ReturnType<typeof setTimeout>;
}

async function toClip(blob: Blob): Promise<RecordedClip> {
    const { blob: wav, ext, metrics } = await toStandardAudioBlobWithMetrics(blob);
    return { url: URL.createObjectURL(wav), size: wav.size, ext, metrics };
}

const revokeResult = (result: AudioTestResult | null) => {
    if (result) {
        URL.revokeObjectURL(result.raw.url);
        URL.revokeObjectURL(result.processed.url);
    }
};

/**
 * Records the microphone for a few seconds twice at the same instant, raw and
 * through the processing chain of `config`, with a live level meter. Nothing
 * leaves the browser. The caller passes the config to test, saved or not.
 */
export function useAudioTestRecording() {
    const [status, setStatus] = useState<AudioTestStatus>("idle");
    const [elapsed, setElapsed] = useState(0);
    const [level, setLevel] = useState<LiveLevelSnapshot | null>(null);
    const [result, setResult] = useState<AudioTestResult | null>(null);
    const [error, setError] = useState<string | null>(null);

    const sessionRef = useRef<LiveSession | null>(null);
    const resultRef = useRef<AudioTestResult | null>(null);

    /** Stop the meter, timers, cloned tracks and microphone of the running take. */
    const releaseSession = useCallback(() => {
        const session = sessionRef.current;
        if (!session) return;
        sessionRef.current = null;

        if (session.animationFrame !== null) cancelAnimationFrame(session.animationFrame);
        clearInterval(session.ticker);
        clearTimeout(session.autoStop);
        session.clones.forEach((stream) => stream.getTracks().forEach((track) => track.stop()));
        session.processor.dispose();
        setLevel(null);
    }, []);

    const stop = useCallback(() => {
        sessionRef.current?.recorders.forEach((recorder) => recorder.stop());
    }, []);

    useEffect(
        () => () => {
            // Unmounting mid-take: release the recorders' audio contexts and
            // captured audio too, not just the tracks.
            sessionRef.current?.recorders.forEach((recorder) => recorder.discard());
            releaseSession();
            revokeResult(resultRef.current);
        },
        [releaseSession],
    );

    const start = useCallback(
        async (config: AudioConfig, options: AudioTestOptions = {}) => {
            if (sessionRef.current || status !== "idle") return;

            const durationSec = options.durationSec ?? TEST_RECORDING_SECONDS;
            revokeResult(resultRef.current);
            resultRef.current = null;
            setResult(null);
            setError(null);
            setElapsed(0);
            setStatus("recording");

            try {
                const rawStream = await navigator.mediaDevices.getUserMedia({
                    audio: buildExplicitMicConstraints(config, options.deviceId),
                    video: false,
                });
                const processor = createBoostedMicStream(rawStream, config);
                const audioContextState = await processor.ensureRunning();
                const rawTrack = rawStream.getAudioTracks()[0];
                const rawSettings = inspectAndLogRawTrackSettings(
                    rawTrack,
                    captureSettingsFor(config),
                    audioContextState,
                );

                // Each recorder gets its own clone so stopping one never cuts the other.
                const clones = [rawTrack, processor.track].map((track) => new MediaStream([track.clone()]));
                const recorders = clones.map(startRecorder);

                const updateMeter = () => {
                    const snapshot = processor.getLiveLevelSnapshot();
                    setLevel(snapshot);
                    if (sessionRef.current) {
                        sessionRef.current.animationFrame = requestAnimationFrame(updateMeter);
                    }
                };

                sessionRef.current = {
                    processor,
                    recorders,
                    clones,
                    animationFrame: null,
                    ticker: setInterval(() => setElapsed((seconds) => seconds + 1), 1000),
                    autoStop: setTimeout(stop, durationSec * 1000),
                };
                sessionRef.current.animationFrame = requestAnimationFrame(updateMeter);

                const timestamp = Date.now();
                const [rawBlob, processedBlob] = await Promise.all(recorders.map((recorder) => recorder.blob));
                releaseSession();
                setStatus("processing");

                const [raw, processed] = await Promise.all([toClip(rawBlob), toClip(processedBlob)]);
                const take: AudioTestResult = { timestamp, config, rawSettings, audioContextState, raw, processed };
                resultRef.current = take;
                setResult(take);
            } catch (err) {
                console.error("[softphone] audio test recording failed:", err);
                releaseSession();
                setError(err instanceof Error ? err.message : String(err));
            } finally {
                setStatus("idle");
            }
        },
        [releaseSession, status, stop],
    );

    return {
        status,
        isRecording: status === "recording",
        elapsed,
        level,
        levelPercent: level ? rmsDbfsToMeterPercent(level.rmsDbfs) : 0,
        result,
        error,
        start,
        stop,
    };
}
