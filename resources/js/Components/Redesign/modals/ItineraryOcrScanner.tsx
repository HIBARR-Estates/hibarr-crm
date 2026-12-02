import { useEffect, useRef, useState } from "react";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import { IFlightItineraryEntry } from "@/Types/api/ocr";
import { formatDateWithTime } from "@/Components/Redesign/adapters/dateFormat";
import useFlightItineraryOcr from "@/Components/Redesign/hooks/useFlightItineraryOcr";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import {
    REDESIGN_RADIUS as R,
    REDESIGN_TOKENS as T,
    REDESIGN_TYPE as TY,
} from "@/Components/Redesign/tokens";

interface ItineraryOcrScannerProps {
    disabled?: boolean;
    /** Called with the flight the user picked (or the sole detected flight). */
    onApply: (entry: IFlightItineraryEntry, fileUrl: string | null) => void;
    /** Keeps the parent form's ticket image in sync with the scanner file URL. */
    onFileUrlChange?: (fileUrl: string | null) => void;
}

function flightSummaryLabel(
    entry: IFlightItineraryEntry,
    fallback: string,
): string {
    const parts: string[] = [];
    if (entry.flightNumber) parts.push(entry.flightNumber.toUpperCase());
    if (entry.flightType) parts.push(entry.flightType);
    if (entry.flightDateTime) parts.push(formatDateWithTime(entry.flightDateTime));
    return parts.length > 0 ? parts.join(" · ") : fallback;
}

/**
 * Upload-a-ticket-image entry for ItineraryModal. Sends the image to the OL
 * flight-itinerary OCR endpoint, polls until the job resolves, and lets the
 * user apply a detected flight onto the itinerary form.
 */
export default function ItineraryOcrScanner({
    disabled = false,
    onApply,
    onFileUrlChange,
}: ItineraryOcrScannerProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    const inputRef = useRef<HTMLInputElement>(null);
    const [isDragging, setIsDragging] = useState(false);
    const [appliedIndex, setAppliedIndex] = useState<number | null>(null);
    const { scanState, flights, fileUrl, errorMessage, scanTicketImage, reset } =
        useFlightItineraryOcr();

    const busy = scanState === "uploading" || scanState === "processing";

    // Sync uploaded ticket URL to the parent form independently of onApply
    // (covers scans that return zero flights).
    useEffect(() => {
        onFileUrlChange?.(fileUrl);
    }, [fileUrl, onFileUrlChange]);

    // Single detected flight — apply it automatically instead of making the
    // user click a chip for the one option available.
    useEffect(() => {
        if (scanState === "completed" && flights.length === 1 && appliedIndex === null) {
            setAppliedIndex(0);
            onApply(flights[0], fileUrl);
        }
    }, [scanState, flights, appliedIndex, fileUrl, onApply]);

    const handleFile = (file: File | null | undefined) => {
        if (!file || disabled || busy) return;
        setAppliedIndex(null);
        void scanTicketImage(file);
    };

    const handleApply = (entry: IFlightItineraryEntry, index: number) => {
        setAppliedIndex(index);
        onApply(entry, fileUrl);
    };

    const handleReset = () => {
        setAppliedIndex(null);
        reset();
        onFileUrlChange?.(null);
    };

    if (scanState === "idle") {
        return (
            <div
                role="button"
                tabIndex={disabled ? -1 : 0}
                onClick={() => !disabled && inputRef.current?.click()}
                onKeyDown={(event) => {
                    if (disabled) return;
                    if (event.key === "Enter" || event.key === " ") {
                        event.preventDefault();
                        inputRef.current?.click();
                    }
                }}
                onDragOver={(event) => {
                    if (disabled) return;
                    event.preventDefault();
                    setIsDragging(true);
                }}
                onDragLeave={() => setIsDragging(false)}
                onDrop={(event) => {
                    event.preventDefault();
                    setIsDragging(false);
                    if (disabled) return;
                    handleFile(event.dataTransfer.files?.[0]);
                }}
                className="mb-4 cursor-pointer text-center transition-colors"
                style={{
                    borderRadius: R.MD,
                    border: `2px dashed ${isDragging ? T.BLUE : T.BORDER}`,
                    background: isDragging ? T.BLUE_LIGHT : T.SURFACE_2,
                    padding: "16px 14px",
                    cursor: disabled ? "default" : "pointer",
                    opacity: disabled ? 0.6 : 1,
                }}
            >
                <input
                    ref={inputRef}
                    type="file"
                    accept="image/*"
                    className="hidden"
                    disabled={disabled}
                    onChange={(event) => {
                        handleFile(event.target.files?.[0]);
                        event.target.value = "";
                    }}
                />
                <Icon
                    name="image"
                    size={20}
                    color={T.TEXT_HINT}
                    className="mx-auto mb-1.5 opacity-70"
                />
                <div
                    className="font-medium"
                    style={{ fontSize: TY.BODY, color: T.TEXT }}
                >
                    {t("pages.redesign_ui.ocr.title")}
                </div>
                <div style={{ fontSize: TY.CAPTION, color: T.TEXT_HINT, marginTop: 2 }}>
                    {t("pages.redesign_ui.ocr.subtitle")}
                </div>
            </div>
        );
    }

    return (
        <div
            className="mb-4"
            style={{
                borderRadius: R.MD,
                border: `1px solid ${T.BORDER}`,
                background: T.SURFACE_2,
                padding: "12px 14px",
            }}
        >
            {busy && (
                <div className="flex items-center gap-2.5">
                    <span
                        className="inline-flex shrink-0 items-center justify-center"
                        style={{ width: 16, height: 16 }}
                    >
                        <span
                            className="animate-spin rounded-full border-2 border-solid"
                            style={{
                                width: "100%",
                                height: "100%",
                                borderColor: T.BLUE,
                                borderTopColor: "transparent",
                            }}
                        />
                    </span>
                    <span style={{ fontSize: TY.BODY, color: T.TEXT }}>
                        {scanState === "uploading"
                            ? t("pages.redesign_ui.ocr.uploading")
                            : t("pages.redesign_ui.ocr.scanning")}
                    </span>
                </div>
            )}

            {scanState === "failed" && (
                <div className="flex items-start justify-between gap-3">
                    <div className="flex items-start gap-2.5">
                        <Icon
                            name="info"
                            size={16}
                            color={T.RED}
                            className="mt-0.5 shrink-0"
                        />
                        <div>
                            <div
                                className="font-medium"
                                style={{ fontSize: TY.BODY, color: T.TEXT }}
                            >
                                {t("pages.redesign_ui.ocr.failed_title")}
                            </div>
                            <div style={{ fontSize: TY.CAPTION, color: T.TEXT_MUTED }}>
                                {errorMessage
                                    ? td(errorMessage, { source: "en" })
                                    : t("pages.redesign_ui.ocr.failed_hint")}
                            </div>
                        </div>
                    </div>
                    <Button variant="ghost" size="sm" onClick={handleReset}>
                        <Icon name="refresh" size={12} />
                        {t("pages.redesign_ui.ocr.try_again")}
                    </Button>
                </div>
            )}

            {scanState === "completed" && (
                <div>
                    <div className="mb-2 flex items-center justify-between gap-3">
                        <div className="flex items-center gap-2">
                            <Icon
                                name="check"
                                size={14}
                                color={flights.length === 0 ? T.RED : T.GREEN}
                            />
                            <span
                                className="font-medium"
                                style={{
                                    fontSize: TY.BODY,
                                    color: flights.length === 0 ? T.RED : T.TEXT,
                                }}
                            >
                                {flights.length === 0
                                    ? t("pages.redesign_ui.ocr.none_found")
                                    : flights.length === 1
                                      ? t("pages.redesign_ui.ocr.filled")
                                      : t("pages.redesign_ui.ocr.multiple")}
                            </span>
                        </div>
                        <Button variant="ghost" size="sm" onClick={handleReset}>
                            <Icon name="refresh" size={12} />
                            {t("pages.redesign_ui.ocr.scan_another")}
                        </Button>
                    </div>

                    {flights.length > 1 && (
                        <div className="flex flex-wrap gap-1.5">
                            {flights.map((entry, index) => {
                                const selected = appliedIndex === index;
                                return (
                                    <button
                                        key={`${entry.flightNumber ?? "flight"}-${index}`}
                                        type="button"
                                        aria-pressed={selected}
                                        onClick={() => handleApply(entry, index)}
                                        className="font-medium"
                                        style={{
                                            fontSize: TY.CAPTION,
                                            padding: "6px 10px",
                                            borderRadius: R.FULL,
                                            border: `1px solid ${
                                                selected ? T.BLUE_MID : T.BORDER
                                            }`,
                                            background: selected
                                                ? T.BLUE_LIGHT
                                                : T.SURFACE,
                                            color: selected ? T.BLUE_DARK : T.TEXT,
                                            cursor: "pointer",
                                        }}
                                    >
                                        {flightSummaryLabel(entry, t("pages.redesign_ui.ocr.flight"))}
                                    </button>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
