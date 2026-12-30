import type { ReactNode, Ref } from "react";
import { ChevronUp, Mic, MicOff, Phone } from "lucide-react";
import useTranslation from "@/Hooks/useTranslation";
import { useTd } from "@/Hooks/useDynamicTranslation";
import type { SoftphoneCall } from "@/Types/api/softphone";
import { STAGE_LABEL } from "../types";
import { initialsOf } from "../utils";

interface MinimizedCallBarProps {
    call: SoftphoneCall;
    /** Lead name, or empty when the number has no single match. */
    name: string;
    elapsed: string | null;
    /** Why the call is stuck connecting, when known. */
    error: string | null;
    /** A second call ringing: shown above the bar so it can still be answered. */
    callWaiting: ReactNode;
    expandRef: Ref<HTMLButtonElement>;
    onExpand: () => void;
    onToggleMute: () => void;
    onEnd: () => void;
}

/**
 * The live call as a slim bar: who, call state or running time, mute and end.
 * Clicking the caller opens the full popup again.
 */
export default function MinimizedCallBar({
    call,
    name,
    elapsed,
    error,
    callWaiting,
    expandRef,
    onExpand,
    onToggleMute,
    onEnd,
}: MinimizedCallBarProps) {
    const { t } = useTranslation();
    const { td } = useTd();
    const title = name.trim();
    const connected = call.stage === "connected";
    const muteLabel = call.muted ? t("pages.softphone.unmute") : t("pages.softphone.mute");

    return (
        <section className="sp sp--mini" aria-label={t("pages.softphone.call_bar")}>
            {callWaiting}
            <div className="sp-bar" data-stage={call.stage}>
                <button
                    ref={expandRef}
                    type="button"
                    className="sp-bar__open"
                    onClick={onExpand}
                    title={t("pages.softphone.open_call")}
                >
                    <span className="sp-bar__avatar" aria-hidden="true">
                        {title ? initialsOf(title, call.peer) : <Phone size={16} />}
                    </span>
                    <span className="sp-bar__text">
                        <span className="sp-bar__name">{title || call.peer}</span>
                        {connected && elapsed !== null ? (
                            <span className="sp-bar__status" role="timer">{elapsed}</span>
                        ) : (
                            <span
                                className={`sp-bar__status${error ? " sp-bar__status--error" : ""}`}
                                role="status"
                                title={error ?? undefined}
                            >
                                {error ?? td(STAGE_LABEL[call.stage], { source: "en" })}
                            </span>
                        )}
                    </span>
                    <ChevronUp size={18} aria-hidden="true" />
                    <span className="sr-only">{t("pages.softphone.open_call")}</span>
                </button>
                <button
                    type="button"
                    className="sp-bar__btn"
                    aria-pressed={call.muted}
                    aria-label={muteLabel}
                    title={muteLabel}
                    onClick={onToggleMute}
                >
                    {call.muted ? <MicOff size={18} aria-hidden="true" /> : <Mic size={18} aria-hidden="true" />}
                </button>
                <button
                    type="button"
                    className="sp-bar__btn sp-bar__btn--end"
                    aria-label={t("pages.softphone.end_call")}
                    title={t("pages.softphone.end_call")}
                    onClick={onEnd}
                >
                    <Phone size={18} aria-hidden="true" />
                </button>
            </div>
        </section>
    );
}
