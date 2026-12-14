import React, { useCallback, useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import {
    AlertTriangle,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    Download,
    Headphones,
    Mic,
    PhoneCall,
    Radio,
    RefreshCw,
    Square,
    Volume2,
} from "lucide-react";
import { softphone, type OutboundAudioDiagnostics } from "@/lib/softphone/SoftphoneClient";
import {
    applyCodecOrderAndOpusFmtp,
    buildExplicitMicConstraints,
    captureSettingsFor,
    createBoostedMicStream,
    ensureAudioSenderBitrateUncapped,
    gainToDb,
    inspectAndLogRawTrackSettings,
    isBluetoothOrHandsFreeDevice,
    MIC_PROFILES,
    readStoredInputDeviceId,
    storeInputDeviceId,
    type AudioBufferVerificationReport,
    type BoostedMicProcessor,
    type LiveLevelSnapshot,
    type MicProfileName,
    type RawTrackSettingsReport,
} from "@/lib/softphone/micAudioProcessor";
import {
    formatBytes,
    formatTimer,
    rmsDbfsToMeterPercent,
    startRecorder,
    toStandardAudioBlobWithMetrics,
    type StreamRecorder,
} from "./micDiagnosticsUtils";
import { useAudioTestRecording } from "@/Hooks/useAudioTestRecording";
import { useTd } from "@/Hooks/useDynamicTranslation";

interface SoftphoneMicDiagnosticsProps {
    inCall: boolean;
    activeCallId?: string | null;
    isCallConnected?: boolean;
}

type AudioPipelineMode = "webrtc_loopback" | "pstn_simulation" | "direct_mic";

export default function SoftphoneMicDiagnostics({
    inCall,
    activeCallId,
    isCallConnected = false,
}: SoftphoneMicDiagnosticsProps) {
    const { td } = useTd();
    const { t } = useTranslation();

    const [isExpanded, setIsExpanded] = useState<boolean>(() => {
        try {
            return window.localStorage.getItem("softphone.mic_test.expanded") === "true";
        } catch {
            return false;
        }
    });

    // Test Audio Pipeline: WebRTC local loopback (default, 0-cost), PSTN telephone filter, or direct
    const [pipelineMode, setPipelineMode] = useState<AudioPipelineMode>("webrtc_loopback");

    // Call audio is set by admins and fixed for every call: shown here read-only.
    const audioConfig = softphone.getAudioConfig();
    const {
        mic_profile: profile,
        mic_gain: micGain,
        rnnoise: rnnoiseEnabled,
        echo_cancellation: echoCancellation,
        noise_suppression: noiseSuppression,
        auto_gain_control: autoGainControl,
    } = audioConfig;

    // Step 2: Audio Input Devices + Bluetooth/Hands-Free detection
    const [audioDevices, setAudioDevices] = useState<MediaDeviceInfo[]>([]);
    const [selectedDeviceId, setSelectedDeviceId] = useState<string>(() => readStoredInputDeviceId());
    const [rawTrackReport, setRawTrackReport] = useState<RawTrackSettingsReport | null>(null);

    // Live Monitor in headphones
    const [liveMonitor, setLiveMonitor] = useState<boolean>(false);

    // Auto-record preference for real calls
    const [autoRecordCallMic, setAutoRecordCallMic] = useState<boolean>(() => {
        try {
            return window.localStorage.getItem("softphone.auto_record_call_mic") === "true";
        } catch {
            return false;
        }
    });

    // Diagnostics stats (real call or WebRTC loopback)
    const [diagnostics, setDiagnostics] = useState<OutboundAudioDiagnostics | null>(null);

    // Step 5: Live audio level meter (RMS dBFS, Peak dBFS, 3s speech avg, hint)
    const [audioLevelPct, setAudioLevelPct] = useState<number>(0);
    const [liveSnapshot, setLiveSnapshot] = useState<LiveLevelSnapshot | null>(null);

    // Recording states
    const [isRecording, setIsRecording] = useState<boolean>(false);
    const [recordDuration, setRecordDuration] = useState<number>(0);
    const [recordedUrl, setRecordedUrl] = useState<string | null>(null);
    const [recordedBlobSize, setRecordedBlobSize] = useState<number | null>(null);
    const [recordedExt, setRecordedExt] = useState<string>("wav");
    const [recordedSummary, setRecordedSummary] = useState<string | null>(null);
    const [recordedMetrics, setRecordedMetrics] = useState<AudioBufferVerificationReport | null>(null);

    // Step 7: Per-profile verification reports
    const [profileReports, setProfileReports] = useState<
        Partial<Record<MicProfileName, AudioBufferVerificationReport>>
    >({});

    // References for cleanup and media nodes
    const localStreamRef = useRef<MediaStream | null>(null);
    const remoteStreamRef = useRef<MediaStream | null>(null);
    const pc1Ref = useRef<RTCPeerConnection | null>(null);
    const pc2Ref = useRef<RTCPeerConnection | null>(null);
    const animFrameRef = useRef<number | null>(null);
    const recorderRef = useRef<StreamRecorder | null>(null);
    const recordTimerRef = useRef<ReturnType<typeof setInterval> | null>(null);
    const autoStopTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null);
    const statsTimerRef = useRef<ReturnType<typeof setInterval> | null>(null);
    const monitorAudioElRef = useRef<HTMLAudioElement | null>(null);
    const prevUrlRef = useRef<string | null>(null);
    const autoStartedCallRef = useRef<string | null>(null);
    const testMicProcessorRef = useRef<BoostedMicProcessor | null>(null);
    const tap = useAudioTestRecording();

    const handleDeviceChange = (deviceId: string) => {
        setSelectedDeviceId(deviceId);
        storeInputDeviceId(deviceId);
    };

    const toggleExpanded = () => {
        setIsExpanded((prev) => {
            const next = !prev;
            try {
                window.localStorage.setItem("softphone.mic_test.expanded", String(next));
            } catch {
                // ignore
            }
            return next;
        });
    };

    const handleAutoRecordToggle = (checked: boolean) => {
        setAutoRecordCallMic(checked);
        try {
            window.localStorage.setItem("softphone.auto_record_call_mic", String(checked));
        } catch {
            // ignore
        }
    };

    // Load available audio input devices
    const refreshAudioDevices = useCallback(async () => {
        if (!navigator.mediaDevices?.enumerateDevices) return;
        try {
            const devices = await navigator.mediaDevices.enumerateDevices();
            const inputs = devices.filter((d) => d.kind === "audioinput");
            setAudioDevices(inputs);
            if (!selectedDeviceId && inputs.length > 0) {
                setSelectedDeviceId(inputs[0].deviceId);
            }
        } catch {
            // ignore listing error
        }
    }, [selectedDeviceId]);

    useEffect(() => {
        if (isExpanded) {
            void refreshAudioDevices();
        }
    }, [isExpanded, refreshAudioDevices]);

    const selectedDeviceLabel =
        audioDevices.find((d) => d.deviceId === selectedDeviceId)?.label ||
        rawTrackReport?.label ||
        diagnostics?.trackLabel ||
        "";
    const showBluetoothWarning =
        isBluetoothOrHandsFreeDevice(selectedDeviceLabel) ||
        Boolean(rawTrackReport?.isBluetoothOrHandsFree);

    // Live level meter driven by BoostedMicProcessor.getLiveLevelSnapshot()
    const stopAudioMeter = useCallback(() => {
        if (animFrameRef.current) {
            cancelAnimationFrame(animFrameRef.current);
            animFrameRef.current = null;
        }
        setAudioLevelPct(0);
        setLiveSnapshot(null);
    }, []);

    const startProcessorMeter = useCallback(
        (processor: BoostedMicProcessor) => {
            stopAudioMeter();
            let lastConsoleLog = 0;
            const updateMeter = () => {
                const snap = processor.getLiveLevelSnapshot();
                setLiveSnapshot(snap);
                setAudioLevelPct(rmsDbfsToMeterPercent(snap.rmsDbfs));

                const now = Date.now();
                if (now - lastConsoleLog >= 1000) {
                    lastConsoleLog = now;
                    console.info("[softphone][mic-diag] Live Processed Level:", {
                        rmsDbfs: Number(snap.rmsDbfs.toFixed(1)),
                        peakDbfs: Number(snap.peakDbfs.toFixed(1)),
                        rolling3sSpeechRmsDbfs: Number(snap.rolling3sSpeechRmsDbfs.toFixed(1)),
                        exactZeroFraction: Number(snap.exactZeroFraction.toFixed(4)),
                        audioContextState: snap.audioContextState,
                    });
                }

                animFrameRef.current = requestAnimationFrame(updateMeter);
            };
            animFrameRef.current = requestAnimationFrame(updateMeter);
        },
        [stopAudioMeter],
    );

    // Cleanup all media, WebRTC peers, and timers on unmount
    useEffect(() => {
        return () => {
            // A take still running would keep its audio context and captured audio alive.
            recorderRef.current?.discard();
            recorderRef.current = null;
            if (prevUrlRef.current) {
                URL.revokeObjectURL(prevUrlRef.current);
            }
            stopAudioMeter();
            if (testMicProcessorRef.current) {
                testMicProcessorRef.current.dispose();
                testMicProcessorRef.current = null;
            }
            if (localStreamRef.current) {
                localStreamRef.current.getTracks().forEach((t) => t.stop());
                localStreamRef.current = null;
            }
            if (remoteStreamRef.current) {
                remoteStreamRef.current.getTracks().forEach((t) => t.stop());
                remoteStreamRef.current = null;
            }
            if (pc1Ref.current) {
                pc1Ref.current.close();
                pc1Ref.current = null;
            }
            if (pc2Ref.current) {
                pc2Ref.current.close();
                pc2Ref.current = null;
            }
            if (recordTimerRef.current) {
                clearInterval(recordTimerRef.current);
                recordTimerRef.current = null;
            }
            if (autoStopTimeoutRef.current) {
                clearTimeout(autoStopTimeoutRef.current);
                autoStopTimeoutRef.current = null;
            }
            if (statsTimerRef.current) {
                clearInterval(statsTimerRef.current);
                statsTimerRef.current = null;
            }
        };
    }, [stopAudioMeter]);

    // Live diagnostics polling during real inCall
    useEffect(() => {
        if (!inCall) {
            if (!isRecording) {
                setDiagnostics(null);
            }
            return;
        }

        let cancelled = false;
        const pollDiagnostics = async () => {
            const diag = await softphone.getOutboundAudioDiagnostics();
            if (!cancelled && diag) {
                setDiagnostics(diag);
            }
            const activeProc = softphone.getActiveMicProcessor();
            if (!cancelled && activeProc && !animFrameRef.current && isExpanded) {
                startProcessorMeter(activeProc);
            }
        };

        void pollDiagnostics();
        const interval = setInterval(pollDiagnostics, 1000);
        return () => {
            cancelled = true;
            clearInterval(interval);
        };
    }, [inCall, isRecording, isExpanded, startProcessorMeter]);

    // Stop recording and teardown active test/call recorder
    const stopRecording = useCallback(() => {
        if (recordTimerRef.current) {
            clearInterval(recordTimerRef.current);
            recordTimerRef.current = null;
        }
        if (autoStopTimeoutRef.current) {
            clearTimeout(autoStopTimeoutRef.current);
            autoStopTimeoutRef.current = null;
        }
        if (statsTimerRef.current) {
            clearInterval(statsTimerRef.current);
            statsTimerRef.current = null;
        }
        recorderRef.current?.stop();
        setIsRecording(false);
        stopAudioMeter();

        if (monitorAudioElRef.current) {
            monitorAudioElRef.current.pause();
            monitorAudioElRef.current.srcObject = null;
        }

        if (pc1Ref.current) {
            pc1Ref.current.close();
            pc1Ref.current = null;
        }
        if (pc2Ref.current) {
            pc2Ref.current.close();
            pc2Ref.current = null;
        }

        if (testMicProcessorRef.current) {
            testMicProcessorRef.current.dispose();
            testMicProcessorRef.current = null;
        }

        if (!inCall && localStreamRef.current) {
            localStreamRef.current.getTracks().forEach((t) => t.stop());
            localStreamRef.current = null;
        }
        if (remoteStreamRef.current) {
            remoteStreamRef.current.getTracks().forEach((t) => t.stop());
            remoteStreamRef.current = null;
        }
    }, [inCall, stopAudioMeter]);

    // Turn a finished recording into the playback card and the per-profile report.
    const publishRecording = useCallback(
        async (blob: Blob, profileKey: MicProfileName, summary?: string) => {
            const { blob: finalBlob, ext, metrics } = await toStandardAudioBlobWithMetrics(blob);
            if (prevUrlRef.current) {
                URL.revokeObjectURL(prevUrlRef.current);
            }
            const url = URL.createObjectURL(finalBlob);
            prevUrlRef.current = url;
            setRecordedUrl(url);
            setRecordedBlobSize(finalBlob.size);
            setRecordedExt(ext);
            setRecordedMetrics(metrics);
            if (summary) {
                setRecordedSummary(summary);
            }
            if (metrics) {
                setProfileReports((prev) => ({ ...prev, [profileKey]: metrics }));
                console.info(`[softphone][mic-diag] Profile "${profileKey}" Verification Metrics:`, metrics);
            }
        },
        [],
    );

    const startRecordingTimer = () => {
        setRecordDuration(0);
        recordTimerRef.current = setInterval(() => {
            setRecordDuration((prev) => prev + 1);
        }, 1000);
    };

    // Start In-Call Mic Stream Recording (real call)
    const startCallMicRecording = useCallback(() => {
        if (isRecording) return;
        const stream = softphone.getLocalSendStream();
        if (!stream) {
            console.warn("[softphone] No active outbound audio track to record.");
            return;
        }

        localStreamRef.current = stream;
        const activeProc = softphone.getActiveMicProcessor();
        if (activeProc) {
            void activeProc.ensureRunning();
            startProcessorMeter(activeProc);
        }

        const { mic_profile: activeProfile, mic_gain: activeGain } = softphone.getAudioConfig();

        try {
            const recorder = startRecorder(stream);
            recorderRef.current = recorder;
            void recorder.blob.then(async (blob) => {
                await publishRecording(
                    blob,
                    activeProfile,
                    `Live Call Outbound Mic · Profile: ${MIC_PROFILES[activeProfile].label} · Gain: ${activeGain.toFixed(1)}x (${gainToDb(activeGain)})`,
                );
                stream.getTracks().forEach((t) => t.stop());
            });
            setIsRecording(true);
            startRecordingTimer();
        } catch (err) {
            console.error("[softphone] Failed to initialize outbound mic recorder:", err);
            stream.getTracks().forEach((t) => t.stop());
        }
    }, [isRecording, publishRecording, startProcessorMeter]);

    // Auto-record trigger when activeCall connects
    useEffect(() => {
        if (inCall && isCallConnected && autoRecordCallMic && !isRecording) {
            if (activeCallId && autoStartedCallRef.current !== activeCallId) {
                autoStartedCallRef.current = activeCallId;
                startCallMicRecording();
            }
        }
        if (!inCall && isRecording && autoStartedCallRef.current) {
            stopRecording();
            autoStartedCallRef.current = null;
        }
    }, [inCall, isCallConnected, autoRecordCallMic, isRecording, activeCallId, startCallMicRecording, stopRecording]);

    /** Step 1 & Step 7: record the raw and the processed mic for 10 seconds at once. */
    const runDiagnosticTap10s = async () => {
        if (isRecording) return;
        stopAudioMeter();
        await tap.start(audioConfig, { deviceId: selectedDeviceId || undefined });
        void refreshAudioDevices();
    };

    // Start Standalone Simulated Call (0-cost WebRTC loopback or PSTN filter)
    const startSimulatedTestCall = async (autoStopSec?: number) => {
        if (isRecording) return;
        stopAudioMeter();
        if (localStreamRef.current) {
            localStreamRef.current.getTracks().forEach((t) => t.stop());
            localStreamRef.current = null;
        }

        try {
            // Step 2: Explicit capture constraints
            const explicitAudio = buildExplicitMicConstraints(audioConfig, selectedDeviceId || undefined);

            const rawMicStream = await navigator.mediaDevices.getUserMedia({
                audio: explicitAudio,
                video: false,
            });
            localStreamRef.current = rawMicStream;
            void refreshAudioDevices();

            const rawMicTrack = rawMicStream.getAudioTracks()[0];

            // Step 3 & 4: Create profile-driven Web Audio processor & await resume inside click gesture
            const boostedProcessor = createBoostedMicStream(rawMicStream, audioConfig);
            testMicProcessorRef.current = boostedProcessor;
            const ctxState = await boostedProcessor.ensureRunning();

            const settingsReport = rawMicTrack
                ? inspectAndLogRawTrackSettings(
                      rawMicTrack,
                      captureSettingsFor(audioConfig),
                      ctxState,
                  )
                : null;
            setRawTrackReport(settingsReport);

            const micStream = boostedProcessor.stream;
            const micSettings = rawMicTrack ? rawMicTrack.getSettings() : null;

            let captureStream: MediaStream = micStream;

            if (pipelineMode === "webrtc_loopback") {
                const pc1 = new RTCPeerConnection();
                const pc2 = new RTCPeerConnection();

                pc1Ref.current = pc1;
                pc2Ref.current = pc2;

                pc1.onicecandidate = (e) => {
                    if (e.candidate) void pc2.addIceCandidate(e.candidate).catch(() => undefined);
                };
                pc2.onicecandidate = (e) => {
                    if (e.candidate) void pc1.addIceCandidate(e.candidate).catch(() => undefined);
                };

                const remotePromise = new Promise<MediaStream>((resolve) => {
                    pc2.ontrack = (event) => {
                        const rStream = event.streams[0] || new MediaStream([event.track]);
                        resolve(rStream);
                    };
                });

                micStream.getTracks().forEach((track) => {
                    const sender = pc1.addTrack(track, micStream);
                    void ensureAudioSenderBitrateUncapped(sender);
                });

                // Step 6: Offer Opus first, then G.722, then PCMA/PCMU, and apply Opus fmtp
                const rawOffer = await pc1.createOffer();
                const modifiedOffer: RTCSessionDescriptionInit = {
                    type: rawOffer.type,
                    sdp: applyCodecOrderAndOpusFmtp(rawOffer.sdp ?? "", audioConfig.codec_order),
                };
                await pc1.setLocalDescription(modifiedOffer);
                await pc2.setRemoteDescription(modifiedOffer);

                const rawAnswer = await pc2.createAnswer();
                const modifiedAnswer: RTCSessionDescriptionInit = {
                    type: rawAnswer.type,
                    sdp: applyCodecOrderAndOpusFmtp(rawAnswer.sdp ?? "", audioConfig.codec_order),
                };
                await pc2.setLocalDescription(modifiedAnswer);
                await pc1.setRemoteDescription(modifiedAnswer);

                const loopbackRemoteStream = await remotePromise;
                remoteStreamRef.current = loopbackRemoteStream;
                captureStream = loopbackRemoteStream;

                statsTimerRef.current = setInterval(async () => {
                    if (!pc1Ref.current) return;
                    try {
                        const stats = await pc1Ref.current.getStats();
                        let bytesSent = 0;
                        let packetsSent = 0;
                        let audioLevel: number | null = null;
                        let codecName: string | null = null;

                        stats.forEach((r: Record<string, unknown>) => {
                            if (r.type === "outbound-rtp" && (r.kind === "audio" || r.mediaType === "audio")) {
                                bytesSent = Number(r.bytesSent || 0);
                                packetsSent = Number(r.packetsSent || 0);
                            }
                            if (r.type === "media-source" && typeof r.audioLevel === "number") {
                                audioLevel = r.audioLevel;
                            }
                            if (r.type === "codec" && typeof r.mimeType === "string" && r.mimeType.toLowerCase().includes("audio")) {
                                codecName = r.mimeType;
                            }
                        });

                        // Step 2: Update processor's negotiated codec from getStats()
                        boostedProcessor.setNegotiatedCodec(codecName);

                        setDiagnostics({
                            trackSettings: micSettings,
                            trackLabel: rawMicTrack?.label || "Local Mic",
                            enabled: rawMicTrack?.enabled ?? true,
                            muted: rawMicTrack?.muted ?? false,
                            bytesSent,
                            packetsSent,
                            audioLevel,
                            codec: codecName || "audio/opus (48kbps FEC, DTX=0)",
                        });
                    } catch {
                        // ignore stats error
                    }
                }, 1000);
            } else if (pipelineMode === "pstn_simulation") {
                // Step 2: When PCMU/PCMA is negotiated, set lowpass to 3600 Hz
                boostedProcessor.setNegotiatedCodec("audio/PCMU");

                const AudioCtx =
                    window.AudioContext ||
                    (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
                const ctx = new AudioCtx();
                if (ctx.state === "suspended") {
                    await ctx.resume().catch(() => undefined);
                }
                const source = ctx.createMediaStreamSource(micStream);
                const highpass = ctx.createBiquadFilter();
                highpass.type = "highpass";
                highpass.frequency.setValueAtTime(300, ctx.currentTime);

                const lowpass = ctx.createBiquadFilter();
                lowpass.type = "lowpass";
                lowpass.frequency.setValueAtTime(3600, ctx.currentTime);

                const dest = ctx.createMediaStreamDestination();
                source.connect(highpass).connect(lowpass).connect(dest);

                captureStream = dest.stream;
                remoteStreamRef.current = dest.stream;

                setDiagnostics({
                    trackSettings: micSettings,
                    trackLabel: `${rawMicTrack?.label || "Mic"} (PSTN G.711)`,
                    enabled: true,
                    muted: false,
                    bytesSent: 0,
                    packetsSent: 0,
                    audioLevel: null,
                    codec: "audio/PCMU (3600 Hz LowPass)",
                });
            } else {
                boostedProcessor.setNegotiatedCodec(profile === "pstn_call" ? "audio/PCMU" : "audio/opus");
                setDiagnostics({
                    trackSettings: micSettings,
                    trackLabel: rawMicTrack?.label || "Direct Mic",
                    enabled: true,
                    muted: false,
                    bytesSent: 0,
                    packetsSent: 0,
                    audioLevel: null,
                    codec: "PCM Linear (Processed Chain)",
                });
            }

            // Start Live Level Meter on the BoostedMicProcessor's AnalyserNode
            startProcessorMeter(boostedProcessor);

            if (liveMonitor && monitorAudioElRef.current) {
                monitorAudioElRef.current.srcObject = captureStream;
                void monitorAudioElRef.current.play().catch(() => undefined);
            }

            const activeProfileSnapshot = profile;
            const pipelineName =
                pipelineMode === "webrtc_loopback"
                    ? "WebRTC Opus Loopback"
                    : pipelineMode === "pstn_simulation"
                      ? "PSTN G.711 (3600Hz LP)"
                      : "Direct Processed";
            const summary = `${pipelineName} · Profile: ${MIC_PROFILES[activeProfileSnapshot].label} · RNNoise: ${rnnoiseEnabled ? "ON" : "OFF"} · Gain: ${micGain.toFixed(1)}x (${gainToDb(micGain)}) · ${micSettings?.sampleRate || 48000}Hz (AEC:${micSettings?.echoCancellation ? "ON" : "OFF"}, NS:${micSettings?.noiseSuppression ? "ON" : "OFF"}, AGC:${micSettings?.autoGainControl ? "ON" : "OFF"})`;
            setRecordedSummary(summary);

            const recorder = startRecorder(captureStream);
            recorderRef.current = recorder;
            void recorder.blob.then((blob) => publishRecording(blob, activeProfileSnapshot));
            setIsRecording(true);
            startRecordingTimer();

            if (autoStopSec && autoStopSec > 0) {
                autoStopTimeoutRef.current = setTimeout(() => {
                    stopRecording();
                }, autoStopSec * 1000);
            }
        } catch (err) {
            console.error("[softphone] Standalone simulated call failed:", err);
            stopRecording();
        }
    };

    // One recording at a time: either a simulated call / live call recording or a dual-tap take.
    const tapActive = tap.status !== "idle";
    const recording = isRecording || tap.isRecording;
    const timerSeconds = tap.isRecording ? tap.elapsed : recordDuration;
    const meter = tapActive ? tap.level : liveSnapshot;
    const meterPercent = tapActive ? tap.levelPercent : audioLevelPct;
    const rawReport = tap.result?.rawSettings ?? rawTrackReport;
    const tapMetrics = tap.result?.processed.metrics;
    const reports =
        tap.result && tapMetrics
            ? { ...profileReports, [tap.result.config.mic_profile]: tapMetrics }
            : profileReports;

    const renderMetricsBadge = (m: AudioBufferVerificationReport) => (
        <div style={{ fontSize: 10.5, marginTop: 6, padding: "6px 8px", borderRadius: 6, background: "#f8fafc", border: "1px solid #e2e8f0" }}>
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginBottom: 4, fontWeight: 600 }}>
                <span>Signal Verification ({m.durationSec.toFixed(1)}s)</span>
                <span style={{ color: m.passed ? "#16a34a" : "#d97706" }}>
                    {m.passed ? "PASS (All Criteria Met)" : "CHECK METRICS"}
                </span>
            </div>
            <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: "3px 8px", color: "#334155" }}>
                <span>
                    {td("Speech RMS:", { source: "en" })}{" "}
                    <strong style={{ color: m.criteria.speechRmsOk ? "#16a34a" : "#dc2626" }}>
                        {m.speechRmsDbfs.toFixed(1)} dBFS
                    </strong>{" "}
                    <small>(-24..-16)</small>
                </span>
                <span>
                    {td("Peak:", { source: "en" })}{" "}
                    <strong style={{ color: m.criteria.peakOk ? "#16a34a" : "#dc2626" }}>
                        {m.peakDbfs.toFixed(1)} dBFS
                    </strong>{" "}
                    <small>(&lt;-3)</small>
                </span>
                <span>
                    {td("Noise floor:", { source: "en" })}{" "}
                    <strong style={{ color: m.criteria.noiseFloorOk ? "#16a34a" : "#d97706" }}>
                        {m.noiseFloorDbfs.toFixed(1)} dBFS
                    </strong>{" "}
                    <small>(&lt;-50)</small>
                </span>
                <span>
                    {td("Speech Zeros:", { source: "en" })}{" "}
                    <strong style={{ color: m.criteria.noZeroGapsInSpeech ? "#16a34a" : "#dc2626" }}>
                        {(m.speechExactZeroFraction * 100).toFixed(3)}%
                    </strong>{" "}
                    <small>(0%)</small>
                </span>
                <span style={{ gridColumn: "1 / span 2" }}>
                    &gt;6 kHz vs Speech:{" "}
                    <strong style={{ color: m.criteria.above6kOk ? "#16a34a" : "#dc2626" }}>
                        {m.above6kRelativeDb.toFixed(1)} dB
                    </strong>{" "}
                    <small>(&le;-25 dB · abs {m.above6kDbfs.toFixed(1)} dBFS)</small>
                </span>
            </div>
        </div>
    );

    const activeLowPassHz =
        profile === "raw"
            ? "Bypass"
            : profile === "pstn_call" ||
                pipelineMode === "pstn_simulation" ||
                (diagnostics?.codec &&
                    (diagnostics.codec.toLowerCase().includes("pcmu") ||
                        diagnostics.codec.toLowerCase().includes("pcma")))
              ? "3600 Hz"
              : "7500 Hz";

    return (
        <div className="sp__mic-diag">
            <audio ref={monitorAudioElRef} className="hidden" />

            {/* Header Accordion Toggle */}
            <button
                type="button"
                className="sp__mic-diag-toggle"
                onClick={toggleExpanded}
                aria-expanded={isExpanded}
            >
                <span className="sp__mic-diag-title">
                    <Mic size={14} className="sp__mic-icon" />
                    <span>{t("pages.softphone.mic_test")}</span>
                    {inCall ? (
                        <span className="sp__badge sp__badge--live">{t("pages.softphone.call_mic")}</span>
                    ) : (
                        <span className="sp__badge">{t("pages.softphone.idle_test")}</span>
                    )}
                </span>
                {isExpanded ? <ChevronUp size={16} /> : <ChevronDown size={16} />}
            </button>

            {isExpanded && (
                <div className="sp__mic-diag-body">
                    {/* Step 2: Bluetooth / Hands-Free Warning */}
                    {showBluetoothWarning && (
                        <div
                            style={{
                                display: "flex",
                                alignItems: "flex-start",
                                gap: 6,
                                padding: "6px 8px",
                                marginBottom: 8,
                                borderRadius: 6,
                                background: "#fffbeb",
                                border: "1px solid #f59e0b",
                                color: "#92400e",
                                fontSize: 11,
                                lineHeight: 1.35,
                            }}
                        >
                            <AlertTriangle size={14} style={{ flexShrink: 0, marginTop: 1, color: "#d97706" }} />
                            <div>
                                <strong>{td("Bluetooth / Hands-Free Mic Detected:", { source: "en" })}</strong>{" "}
                                <span>
                                    "{selectedDeviceLabel}" uses narrowband Bluetooth HFP (8–16 kHz) with hardware gating. Switch to a wired/USB or built-in mic for full wideband clarity.
                                </span>
                            </div>
                        </div>
                    )}

                    {/* Step 5: Live Audio Level Meter & Target Hint */}
                    <div className="sp__mic-meter-box">
                        <div className="sp__mic-meter-labels">
                            <span className="sp__mic-meter-name">
                                <Volume2 size={12} style={{ display: "inline", marginRight: 4, verticalAlign: "-1px" }} />
                                {t("pages.softphone.mic_level")}
                            </span>
                            <span className="sp__mic-meter-db">
                                {meter && meter.rmsDbfs > -80
                                    ? `RMS ${meter.rmsDbfs.toFixed(1)} dB · Peak ${meter.peakDbfs.toFixed(1)} dB`
                                    : "-∞ dBFS"}
                            </span>
                        </div>
                        <div className="sp__mic-meter-bar-track">
                            <div
                                className={`sp__mic-meter-bar-fill ${
                                    meterPercent > 85
                                        ? "sp__mic-meter-bar-fill--peak"
                                        : meterPercent > 55
                                          ? "sp__mic-meter-bar-fill--mid"
                                          : ""
                                }`}
                                style={{ width: `${meterPercent}%` }}
                            />
                        </div>
                        {meter && (
                            <div
                                style={{
                                    marginTop: 5,
                                    fontSize: 10.5,
                                    fontWeight: 500,
                                    color:
                                        meter.hint === "too_low"
                                            ? "#dc2626"
                                            : meter.hint === "too_high"
                                              ? "#d97706"
                                              : meter.hint === "ok"
                                                ? "#16a34a"
                                                : "#64748b",
                                }}
                            >
                                {meter.hintMessage}
                            </div>
                        )}
                    </div>

                    {/* Call audio is set by an administrator and applied to every call: read-only here. */}
                    <div className="sp__mic-gain-box">
                        <div className="sp__mic-field-label" style={{ marginBottom: 6 }}>
                            {t("pages.softphone.audio_set_by_admin")}
                        </div>
                        <div className="sp__diag-grid">
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{t("pages.softphone.audio_profile")}</span>
                                <span className="sp__diag-val">{MIC_PROFILES[profile].label}</span>
                            </div>
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{t("pages.softphone.mic_gain_boost")}</span>
                                <span className="sp__diag-val">
                                    {micGain.toFixed(1)}x ({gainToDb(micGain)})
                                </span>
                            </div>
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{t("pages.softphone.audio_rnnoise")}</span>
                                <span className="sp__diag-val">
                                    {rnnoiseEnabled ? t("pages.softphone.audio_on") : t("pages.softphone.audio_off")}
                                </span>
                            </div>
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{td("LowPass:", { source: "en" })}</span>
                                <span className="sp__diag-val">{activeLowPassHz}</span>
                            </div>
                        </div>
                        <div style={{ fontSize: 10.5, color: "#64748b", marginTop: 6 }}>
                            {MIC_PROFILES[profile].description}
                        </div>
                    </div>

                    {/* Step 1 & 3: Live RTP & Raw Track.getSettings() + AudioContext.state Grid */}
                    {(diagnostics || rawReport || meter) && (
                        <div className="sp__diag-grid">
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{t("pages.softphone.microphone")}</span>
                                <span className="sp__diag-val" title={rawReport?.label ?? diagnostics?.trackLabel ?? ""}>
                                    {rawReport?.label || diagnostics?.trackLabel || "Mic"}
                                </span>
                            </div>
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{td("AudioContext", { source: "en" })}</span>
                                <span
                                    className={`sp__diag-val ${
                                        (meter?.audioContextState ?? "running") === "running"
                                            ? "sp__diag-val--ok"
                                            : "sp__diag-val--off"
                                    }`}
                                >
                                    {meter?.audioContextState ?? "running"}
                                </span>
                            </div>
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{t("pages.softphone.sample_rate")}</span>
                                <span className="sp__diag-val">
                                    {rawReport?.sampleRate ?? diagnostics?.trackSettings?.sampleRate ?? 48000} Hz ·{" "}
                                    {rawReport?.channelCount ?? diagnostics?.trackSettings?.channelCount ?? 1}ch
                                </span>
                            </div>
                            <div className="sp__diag-item">
                                <span className="sp__diag-key">{td("AEC / NS / AGC", { source: "en" })}</span>
                                <span className="sp__diag-val">
                                    {String(rawReport?.echoCancellation ?? diagnostics?.trackSettings?.echoCancellation ?? echoCancellation)} /{" "}
                                    {String(rawReport?.noiseSuppression ?? diagnostics?.trackSettings?.noiseSuppression ?? noiseSuppression)} /{" "}
                                    {String(rawReport?.autoGainControl ?? diagnostics?.trackSettings?.autoGainControl ?? autoGainControl)}
                                </span>
                            </div>
                            {diagnostics?.codec && (
                                <div className="sp__diag-item">
                                    <span className="sp__diag-key">{t("pages.softphone.codec")}</span>
                                    <span className="sp__diag-val">{diagnostics.codec}</span>
                                </div>
                            )}
                            {diagnostics && diagnostics.packetsSent > 0 && (
                                <div className="sp__diag-item">
                                    <span className="sp__diag-key">{td("RTP Sent", { source: "en" })}</span>
                                    <span className="sp__diag-val">
                                        {diagnostics.packetsSent.toLocaleString()} pkts ({formatBytes(diagnostics.bytesSent)})
                                    </span>
                                </div>
                            )}
                        </div>
                    )}

                    {/* Mode 1: During an Active Call */}
                    {inCall ? (
                        <div className="sp__mic-call-section">
                            <label className="sp__mic-checkbox-row">
                                <input
                                    type="checkbox"
                                    checked={autoRecordCallMic}
                                    onChange={(e) => handleAutoRecordToggle(e.target.checked)}
                                />
                                <span>{t("pages.softphone.auto_record_call_mic")}</span>
                            </label>

                            <div className="sp__mic-actions">
                                {recording ? (
                                    <button
                                        type="button"
                                        className="sp__btn-mic-rec sp__btn-mic-rec--recording"
                                        onClick={tap.isRecording ? tap.stop : stopRecording}
                                    >
                                        <Square size={13} fill="currentColor" />
                                        <span>
                                            {t("pages.softphone.stop_recording_mic")} ({formatTimer(timerSeconds)})
                                        </span>
                                    </button>
                                ) : (
                                    <button
                                        type="button"
                                        className="sp__btn-mic-rec"
                                        onClick={startCallMicRecording}
                                    >
                                        <Radio size={13} />
                                        <span>{t("pages.softphone.record_call_mic")}</span>
                                    </button>
                                )}
                            </div>
                        </div>
                    ) : (
                        /* Mode 2: Idle Standalone Simulated Call & Step 1 Dual-Tap Environment */
                        <div className="sp__mic-idle-section">
                            {/* Pipeline Mode Selector */}
                            <div className="sp__mic-field">
                                <label className="sp__mic-field-label">{t("pages.softphone.audio_pipeline")}</label>
                                <select
                                    value={pipelineMode}
                                    onChange={(e) => setPipelineMode(e.target.value as AudioPipelineMode)}
                                    disabled={recording}
                                    className="sp__select"
                                    style={{ width: "100%", fontSize: 11.5 }}
                                >
                                    <option value="webrtc_loopback">
                                        {t("pages.softphone.webrtc_loopback")}
                                    </option>
                                    <option value="pstn_simulation">
                                        {t("pages.softphone.pstn_simulation")}
                                    </option>
                                    <option value="direct_mic">
                                        {t("pages.softphone.direct_mic")}
                                    </option>
                                </select>
                            </div>

                            {/* Step 2: Device Picker */}
                            {audioDevices.length > 0 && (
                                <div className="sp__mic-field">
                                    <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
                                        <label className="sp__mic-field-label">{t("pages.softphone.select_microphone")}</label>
                                        <button
                                            type="button"
                                            className="sp__mic-refresh-btn"
                                            onClick={() => void refreshAudioDevices()}
                                            title={td("Refresh device list", { source: "en" })}
                                        >
                                            <RefreshCw size={11} />
                                        </button>
                                    </div>
                                    <select
                                        value={selectedDeviceId}
                                        onChange={(e) => handleDeviceChange(e.target.value)}
                                        disabled={recording}
                                        className="sp__select"
                                        style={{ width: "100%", fontSize: 11.5 }}
                                    >
                                        {audioDevices.map((d) => (
                                            <option key={d.deviceId} value={d.deviceId}>
                                                {d.label || `Microphone (${d.deviceId.slice(0, 5)}...)`}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            <div className="sp__mic-constraints">
                                <label className="sp__mic-checkbox-row">
                                    <input
                                        type="checkbox"
                                        checked={liveMonitor}
                                        onChange={(e) => setLiveMonitor(e.target.checked)}
                                        disabled={recording}
                                    />
                                    <span style={{ display: "inline-flex", alignItems: "center", gap: 4 }}>
                                        <Headphones size={11} />
                                        {t("pages.softphone.live_monitor")}
                                    </span>
                                </label>
                            </div>

                            {/* Action Buttons: Simulated Call + Step 1 10s Dual-Track Diagnostic Tap */}
                            <div className="sp__mic-actions" style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                                {recording ? (
                                    <button
                                        type="button"
                                        className="sp__btn-mic-rec sp__btn-mic-rec--recording"
                                        onClick={tap.isRecording ? tap.stop : stopRecording}
                                    >
                                        <Square size={13} fill="currentColor" />
                                        <span>
                                            {tap.isRecording
                                                ? `Recording 10s Dual Tap (${timerSeconds}/10s)… Click to stop`
                                                : `${t("pages.softphone.stop_test_call")} (${formatTimer(timerSeconds)})`}
                                        </span>
                                    </button>
                                ) : (
                                    <>
                                        <button
                                            type="button"
                                            className="sp__btn-mic-rec"
                                            onClick={() => void startSimulatedTestCall(10)}
                                        >
                                            <PhoneCall size={13} />
                                            <span>{t("pages.softphone.start_test_call")} (10s Profile Verify)</span>
                                        </button>
                                        <button
                                            type="button"
                                            className="sp__btn-mic-rec"
                                            style={{ background: "#0f172a", color: "#fff" }}
                                            onClick={() => void runDiagnosticTap10s()}
                                        >
                                            <Radio size={13} />
                                            <span>{td("Step 1: Record 10s Dual Tap (Raw vs Processed)", { source: "en" })}</span>
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>
                    )}

                    {/* Step 1: Dual-Tap Comparison Card (Raw vs Processed) */}
                    {tap.result && (
                        <div className="sp__mic-playback-card" style={{ marginTop: 10, borderColor: "#6366f1" }}>
                            <div className="sp__mic-playback-header">
                                <span className="sp__mic-playback-title">
                                    {td("Step 1: 10s Diagnostic Tap (Raw vs Processed)", { source: "en" })}
                                </span>
                                <span className="sp__mic-playback-meta">
                                    Profile: {MIC_PROFILES[tap.result.config.mic_profile].label}
                                </span>
                            </div>

                            {/* 1. Raw Track */}
                            <div style={{ marginTop: 6, padding: 6, borderRadius: 6, background: "#fff", border: "1px solid #e2e8f0" }}>
                                <div style={{ display: "flex", justifyContent: "space-between", fontSize: 11, fontWeight: 600 }}>
                                    <span>{td("1. Raw getUserMedia Track", { source: "en" })}</span>
                                    <span>{formatBytes(tap.result.raw.size)}</span>
                                </div>
                                {tap.result.raw.metrics && renderMetricsBadge(tap.result.raw.metrics)}
                                <audio
                                    controls
                                    preload="metadata"
                                    src={tap.result.raw.url}
                                    className="sp__mic-audio-el"
                                    style={{ marginTop: 6 }}
                                />
                                <a
                                    href={tap.result.raw.url}
                                    download={`hibarr-tap-raw-${tap.result.timestamp}.${tap.result.raw.ext}`}
                                    className="sp__btn-download"
                                    style={{ marginTop: 4 }}
                                >
                                    <Download size={12} />
                                    <span>Download Raw Track (.{tap.result.raw.ext})</span>
                                </a>
                            </div>

                            {/* 2. Processed Track */}
                            <div style={{ marginTop: 8, padding: 6, borderRadius: 6, background: "#fff", border: "1px solid #e2e8f0" }}>
                                <div style={{ display: "flex", justifyContent: "space-between", fontSize: 11, fontWeight: 600 }}>
                                    <span>{td("2. Processed Track (createBoostedMicStream)", { source: "en" })}</span>
                                    <span>{formatBytes(tap.result.processed.size)}</span>
                                </div>
                                {tap.result.processed.metrics && renderMetricsBadge(tap.result.processed.metrics)}
                                <audio
                                    controls
                                    preload="metadata"
                                    src={tap.result.processed.url}
                                    className="sp__mic-audio-el"
                                    style={{ marginTop: 6 }}
                                />
                                <a
                                    href={tap.result.processed.url}
                                    download={`hibarr-tap-processed-${tap.result.timestamp}.${tap.result.processed.ext}`}
                                    className="sp__btn-download"
                                    style={{ marginTop: 4 }}
                                >
                                    <Download size={12} />
                                    <span>Download Processed Track (.{tap.result.processed.ext})</span>
                                </a>
                            </div>
                        </div>
                    )}

                    {/* Single Test Playback & Download Card */}
                    {recordedUrl && (
                        <div className="sp__mic-playback-card">
                            <div className="sp__mic-playback-header">
                                <span className="sp__mic-playback-title">{t("pages.softphone.recorded_clip")}</span>
                                {recordedBlobSize !== null && (
                                    <span className="sp__mic-playback-meta">
                                        {formatBytes(recordedBlobSize)}
                                    </span>
                                )}
                            </div>
                            {recordedSummary && (
                                <p className="sp__mic-playback-settings">{recordedSummary}</p>
                            )}
                            {recordedMetrics && renderMetricsBadge(recordedMetrics)}
                            <audio
                                controls
                                preload="metadata"
                                src={recordedUrl}
                                className="sp__mic-audio-el"
                            />
                            <div className="sp__mic-playback-actions">
                                <a
                                    href={recordedUrl}
                                    download={`hibarr-call-mic-${Date.now()}.${recordedExt}`}
                                    className="sp__btn-download"
                                >
                                    <Download size={13} />
                                    <span>{t("pages.softphone.download_mic_recording")} (.{recordedExt})</span>
                                </a>
                                <button
                                    type="button"
                                    className="sp__btn-clear"
                                    onClick={() => {
                                        if (recordedUrl) {
                                            URL.revokeObjectURL(recordedUrl);
                                        }
                                        setRecordedUrl(null);
                                        setRecordedBlobSize(null);
                                        setRecordedSummary(null);
                                        setRecordedMetrics(null);
                                    }}
                                >
                                    {t("pages.softphone.dismiss")}
                                </button>
                            </div>
                        </div>
                    )}

                    {/* Step 7: Profile Verification Matrix */}
                    {Object.keys(reports).length > 0 && (
                        <div style={{ marginTop: 10, padding: 8, borderRadius: 6, background: "#f8fafc", border: "1px solid #cbd5e1", fontSize: 10.5 }}>
                            <div style={{ fontWeight: 700, marginBottom: 4, display: "flex", alignItems: "center", gap: 4 }}>
                                <CheckCircle2 size={12} color="#16a34a" />
                                <span>{td("Step 7: Profile Verification Summary", { source: "en" })}</span>
                            </div>
                            <table style={{ width: "100%", borderCollapse: "collapse", textAlign: "left" }}>
                                <thead>
                                    <tr style={{ borderBottom: "1px solid #cbd5e1", color: "#475569" }}>
                                        <th style={{ padding: "2px 3px" }}>{td("Profile", { source: "en" })}</th>
                                        <th style={{ padding: "2px 3px" }}>{td("RMS", { source: "en" })}</th>
                                        <th style={{ padding: "2px 3px" }}>{td("Peak", { source: "en" })}</th>
                                        <th style={{ padding: "2px 3px" }}>{td("Floor", { source: "en" })}</th>
                                        <th style={{ padding: "2px 3px" }}>{td("Zeros", { source: "en" })}</th>
                                        <th style={{ padding: "2px 3px" }}>&gt;6kHz</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {(Object.keys(reports) as MicProfileName[]).map((pKey) => {
                                        const r = reports[pKey];
                                        if (!r) return null;
                                        return (
                                            <tr key={pKey} style={{ borderBottom: "1px solid #e2e8f0" }}>
                                                <td style={{ padding: "3px 3px", fontWeight: 600 }}>{pKey}</td>
                                                <td style={{ padding: "3px 3px", color: r.criteria.speechRmsOk ? "#16a34a" : "#dc2626" }}>
                                                    {r.speechRmsDbfs.toFixed(1)}
                                                </td>
                                                <td style={{ padding: "3px 3px", color: r.criteria.peakOk ? "#16a34a" : "#dc2626" }}>
                                                    {r.peakDbfs.toFixed(1)}
                                                </td>
                                                <td style={{ padding: "3px 3px", color: r.criteria.noiseFloorOk ? "#16a34a" : "#d97706" }}>
                                                    {r.noiseFloorDbfs.toFixed(1)}
                                                </td>
                                                <td style={{ padding: "3px 3px", color: r.criteria.noZeroGapsInSpeech ? "#16a34a" : "#dc2626" }}>
                                                    {(r.speechExactZeroFraction * 100).toFixed(2)}%
                                                </td>
                                                <td style={{ padding: "3px 3px", color: r.criteria.above6kOk ? "#16a34a" : "#dc2626" }}>
                                                    {r.above6kRelativeDb.toFixed(1)}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
