import {
    analyzeAudioBufferMetrics,
    type AudioBufferVerificationReport,
} from "@/lib/softphone/micAudioProcessor";

export const AUDIO_MIME_CANDIDATES = [
    "audio/mp4",
    "audio/mp4;codecs=mp4a.40.2",
    "audio/ogg;codecs=opus",
    "audio/ogg",
    "audio/webm;codecs=opus",
    "audio/webm",
];

export function getSupportedMimeType(): string | undefined {
    if (typeof MediaRecorder === "undefined") return undefined;
    return AUDIO_MIME_CANDIDATES.find((type) => MediaRecorder.isTypeSupported(type));
}

/**
 * Encode Web Audio API AudioBuffer into a standard 16-bit PCM WAV Blob.
 */
export function encodeAudioBufferToWav(audioBuffer: AudioBuffer): Blob {
    const numChannels = audioBuffer.numberOfChannels;
    const sampleRate = audioBuffer.sampleRate;
    const format = 1; // PCM
    const bitDepth = 16;
    const bytesPerSample = bitDepth / 8;
    const blockAlign = numChannels * bytesPerSample;
    const numFrames = audioBuffer.length;
    const dataSize = numFrames * blockAlign;
    const buffer = new ArrayBuffer(44 + dataSize);
    const view = new DataView(buffer);

    const writeString = (offset: number, str: string) => {
        for (let i = 0; i < str.length; i++) {
            view.setUint8(offset + i, str.charCodeAt(i));
        }
    };

    writeString(0, "RIFF");
    view.setUint32(4, 36 + dataSize, true);
    writeString(8, "WAVE");
    writeString(12, "fmt ");
    view.setUint32(16, 16, true);
    view.setUint16(20, format, true);
    view.setUint16(22, numChannels, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * blockAlign, true);
    view.setUint16(32, blockAlign, true);
    view.setUint16(34, bitDepth, true);
    writeString(36, "data");
    view.setUint32(40, dataSize, true);

    const channels: Float32Array[] = [];
    for (let ch = 0; ch < numChannels; ch++) {
        channels.push(audioBuffer.getChannelData(ch));
    }

    let offset = 44;
    for (let i = 0; i < numFrames; i++) {
        for (let ch = 0; ch < numChannels; ch++) {
            const sample = Math.max(-1, Math.min(1, channels[ch][i]));
            const int16 = sample < 0 ? sample * 0x8000 : sample * 0x7fff;
            view.setInt16(offset, int16, true);
            offset += 2;
        }
    }

    return new Blob([buffer], { type: "audio/wav" });
}

export async function toStandardAudioBlobWithMetrics(rawBlob: Blob): Promise<{
    blob: Blob;
    ext: string;
    metrics: AudioBufferVerificationReport | null;
}> {
    try {
        const AudioCtx =
            window.AudioContext ||
            (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
        const ctx = new AudioCtx();
        try {
            const arrayBuffer = await rawBlob.arrayBuffer();
            const decoded = await ctx.decodeAudioData(arrayBuffer);
            const metrics = analyzeAudioBufferMetrics(decoded);
            const wavBlob = encodeAudioBufferToWav(decoded);
            return { blob: wavBlob, ext: "wav", metrics };
        } finally {
            void ctx.close().catch(() => undefined);
        }
    } catch {
        const mime = (rawBlob.type || "").toLowerCase();
        if (mime.includes("mp4") || mime.includes("m4a") || mime.includes("aac")) {
            return { blob: rawBlob, ext: "m4a", metrics: null };
        }
        if (mime.includes("ogg")) {
            return { blob: rawBlob, ext: "ogg", metrics: null };
        }
        return { blob: rawBlob, ext: "wav", metrics: null };
    }
}

export function formatBytes(bytes: number): string {
    if (bytes <= 0) return "0 B";
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

export function formatTimer(seconds: number): string {
    const mins = Math.floor(seconds / 60);
    const secs = seconds % 60;
    return `${String(mins).padStart(2, "0")}:${String(secs).padStart(2, "0")}`;
}

/** Scale -55 dBFS ... 0 dBFS to 0% ... 100% for the level meters. */
export function rmsDbfsToMeterPercent(rmsDbfs: number): number {
    return Math.min(100, Math.max(0, ((rmsDbfs + 55) / 55) * 100));
}

export interface StreamRecorder {
    /** Stop recording; `blob` resolves once the last chunk is in. */
    stop(): void;
    /**
     * Stop and release everything (audio context, captured audio) without
     * producing a recording: for unmount, when no one will read `blob`.
     */
    discard(): void;
    blob: Promise<Blob>;
}

/**
 * Collects the first channel of its input as Float32 chunks. On "flush" it
 * posts what it still holds, answers "flushed" and stops.
 */
const PCM_TAP_WORKLET_SOURCE = `
class PcmTapProcessor extends AudioWorkletProcessor {
    constructor() {
        super();
        this.buf = new Float32Array(4096);
        this.n = 0;
        this.done = false;
        this.port.onmessage = (event) => {
            if (event.data === "flush") {
                this.flush();
                this.done = true;
                this.port.postMessage("flushed");
            }
        };
    }

    flush() {
        if (this.n > 0) {
            this.port.postMessage(this.buf.slice(0, this.n));
            this.n = 0;
        }
    }

    process(inputs) {
        if (this.done) return false;
        const ch = inputs[0] && inputs[0][0];
        if (ch) {
            for (let i = 0; i < ch.length; i++) {
                this.buf[this.n++] = ch[i];
                if (this.n === this.buf.length) this.flush();
            }
        }
        return true;
    }
}
registerProcessor("pcm-tap-processor", PcmTapProcessor);
`;

let pcmTapWorkletUrl: string | null = null;
function getPcmTapWorkletUrl(): string {
    if (!pcmTapWorkletUrl) {
        pcmTapWorkletUrl = URL.createObjectURL(
            new Blob([PCM_TAP_WORKLET_SOURCE], { type: "application/javascript" }),
        );
    }
    return pcmTapWorkletUrl;
}

/**
 * Record a stream as lossless mono PCM (a 16-bit WAV blob), so the test
 * measures the signal itself: an Opus/AAC round trip through MediaRecorder
 * moves peaks and the noise floor. Falls back to MediaRecorder where
 * AudioWorklet is missing. The caller owns the stream's tracks.
 */
export function startRecorder(stream: MediaStream): StreamRecorder {
    const AudioCtx =
        typeof window !== "undefined"
            ? window.AudioContext ||
              (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
            : undefined;
    if (!AudioCtx || typeof AudioWorkletNode === "undefined") {
        return startMediaRecorder(stream);
    }

    const ctx = new AudioCtx();
    const chunks: Float32Array[] = [];
    // Chrome feeds a remote WebRTC stream (the loopback test) into Web Audio
    // only while a media element plays it; a muted one is enough.
    const keepAlive = new Audio();
    keepAlive.muted = true;
    keepAlive.srcObject = stream;
    void keepAlive.play().catch(() => undefined);
    let source: MediaStreamAudioSourceNode | null = null;
    let tap: AudioWorkletNode | null = null;
    let fallback: StreamRecorder | null = null;
    let stopRequested = false;
    let discarded = false;
    let resolveBlob: (blob: Blob) => void = () => undefined;
    const blob = new Promise<Blob>((resolve) => {
        resolveBlob = resolve;
    });

    let released = false;
    const release = () => {
        if (released) return;
        released = true;
        source?.disconnect();
        tap?.disconnect();
        if (tap) tap.port.onmessage = null;
        keepAlive.srcObject = null;
        void ctx.close().catch(() => undefined);
    };

    const finish = () => {
        const length = chunks.reduce((sum, chunk) => sum + chunk.length, 0);
        const buffer = new AudioBuffer({ length: Math.max(1, length), numberOfChannels: 1, sampleRate: ctx.sampleRate });
        const data = buffer.getChannelData(0);
        let offset = 0;
        for (const chunk of chunks) {
            data.set(chunk, offset);
            offset += chunk.length;
        }
        release();
        resolveBlob(encodeAudioBufferToWav(buffer));
    };

    const ready = (async () => {
        try {
            await ctx.audioWorklet.addModule(getPcmTapWorkletUrl());
            if (discarded) return;
            // Not awaited: under an autoplay block resume() can stay pending,
            // and setup (and stop/discard behind it) must not wait on it.
            if (ctx.state !== "running") {
                void ctx.resume().catch(() => undefined);
            }
            source = ctx.createMediaStreamSource(stream);
            tap = new AudioWorkletNode(ctx, "pcm-tap-processor", {
                channelCount: 1,
                channelCountMode: "explicit",
                channelInterpretation: "speakers",
                outputChannelCount: [1],
            });
            tap.port.onmessage = (event: MessageEvent<Float32Array | string>) => {
                if (event.data === "flushed") {
                    finish();
                } else if (event.data instanceof Float32Array) {
                    chunks.push(event.data);
                }
            };
            source.connect(tap);
            // Pulls the tap through the graph; it writes no output, so this is silent.
            tap.connect(ctx.destination);
        } catch (err) {
            release();
            if (discarded) return;
            console.warn("[softphone][mic-diag] PCM tap unavailable, recording with MediaRecorder:", err);
            fallback = startMediaRecorder(stream);
            void fallback.blob.then(resolveBlob);
            if (stopRequested) {
                fallback.stop();
            }
        }
    })();

    return {
        stop: () => {
            if (stopRequested) return;
            stopRequested = true;
            void ready.then(() => {
                if (tap) {
                    tap.port.postMessage("flush");
                } else {
                    fallback?.stop();
                }
            });
        },
        discard: () => {
            if (discarded) return;
            discarded = true;
            stopRequested = true;
            chunks.length = 0;
            // Release now, even while setup is still pending; setup checks
            // `discarded` and never starts a fallback afterwards.
            release();
            fallback?.discard();
        },
        blob,
    };
}

/** Record a stream with the best supported compressed container. */
function startMediaRecorder(stream: MediaStream): StreamRecorder {
    const mimeType = getSupportedMimeType();
    const recorder = new MediaRecorder(
        stream,
        mimeType ? { mimeType, audioBitsPerSecond: 128000 } : { audioBitsPerSecond: 128000 },
    );
    const chunks: Blob[] = [];
    recorder.ondataavailable = (event) => {
        if (event.data && event.data.size > 0) {
            chunks.push(event.data);
        }
    };
    const blob = new Promise<Blob>((resolve) => {
        recorder.onstop = () =>
            resolve(new Blob(chunks, { type: recorder.mimeType || mimeType || "audio/mp4" }));
    });
    recorder.start(250);

    return {
        stop: () => {
            if (recorder.state !== "inactive") {
                recorder.stop();
            }
        },
        discard: () => {
            recorder.ondataavailable = null;
            recorder.onstop = null;
            chunks.length = 0;
            if (recorder.state !== "inactive") {
                recorder.stop();
            }
        },
        blob,
    };
}
