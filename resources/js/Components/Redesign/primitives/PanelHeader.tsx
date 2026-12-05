import { ReactNode } from "react";
import useTranslation from "@/Hooks/useTranslation";
import Icon from "./Icon";
import { REDESIGN_TOKENS as T } from "../tokens";

interface PanelHeaderProps {
    title: string;
    /** Second line under the title, e.g. what the dialog is acting on. */
    subtitle?: ReactNode;
    /** Wired to the dialog's aria-labelledby when used as a modal header. */
    titleId?: string;
    rightSlot?: ReactNode;
    onClose?: () => void;
    /** Accessible label for the close button. Defaults to "Close". */
    closeAriaLabel?: string;
    /** "sunken" tints the header and turns the title navy. */
    tone?: "plain" | "sunken";
}

/** Modal/panel header with optional close control. */
export default function PanelHeader({
    title,
    subtitle,
    titleId,
    rightSlot,
    onClose,
    closeAriaLabel: closeAriaLabelProp,
    tone = "plain",
}: PanelHeaderProps) {
    const { t } = useTranslation();
    const closeAriaLabel = closeAriaLabelProp ?? t("pages.redesign_ui.close");
    const sunken = tone === "sunken";

    return (
        <div
            style={{
                padding: sunken ? "16px 22px" : "16px 18px",
                borderBottom: `1px solid ${T.BORDER}`,
                display: "flex",
                alignItems: subtitle ? "flex-start" : "center",
                justifyContent: "space-between",
                gap: subtitle ? 12 : 10,
                // Sticky when modal-panel body scrolls so close stays top-right.
                position: "sticky",
                top: 0,
                zIndex: 1,
                background: sunken ? T.SURFACE_2 : T.WHITE,
            }}
        >
            <div style={{ minWidth: 0, flex: 1 }}>
                <div
                    id={titleId}
                    style={{
                        fontSize: 16,
                        fontWeight: 700,
                        color: sunken ? T.NAVY : T.TEXT,
                        whiteSpace: "nowrap",
                        overflow: "hidden",
                        textOverflow: "ellipsis",
                        minWidth: 0,
                        // `overflow: hidden` (needed for the ellipsis) plus no
                        // explicit line-height left too tight a box for this
                        // weight/size — descenders (the "g" in "Meeting") were
                        // getting clipped at the bottom.
                        lineHeight: 1.4,
                        paddingBottom: 2,
                    }}
                >
                    {title}
                </div>
                {subtitle ? (
                    <div
                        style={{
                            marginTop: 6,
                            // No overflow/ellipsis here — a subtitle is often
                            // a row of pills (status, platform, …), and
                            // `overflow: hidden` on that clipped their
                            // rounded bottom edge instead of ever actually
                            // truncating text. A subtitle that's plain text
                            // wraps instead of an ellipsis, which is fine.
                            fontSize: 12,
                            color: T.TEXT_MUTED,
                            lineHeight: 1.5,
                            overflow: "visible",
                        }}
                    >
                        {subtitle}
                    </div>
                ) : null}
            </div>
            <div
                style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 10,
                    flexShrink: 0,
                    marginLeft: "auto",
                }}
            >
                {rightSlot}
                {onClose && (
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label={closeAriaLabel}
                        className="dr-btn dr-btn-sm"
                        style={{
                            background: T.WHITE,
                            color: T.TEXT_MUTED,
                            border: "none",
                        }}
                    >
                        <Icon name="x" size={16} />
                    </button>
                )}
            </div>
        </div>
    );
}
