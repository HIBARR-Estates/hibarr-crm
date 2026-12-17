import { EditOutlined } from "@ant-design/icons";
import { forwardRef, type ButtonHTMLAttributes } from "react";
import { REDESIGN_TOKENS as T } from "../tokens";

interface RowEditButtonProps
    extends Omit<ButtonHTMLAttributes<HTMLButtonElement>, "aria-label" | "title"> {
    label: string;
}

/**
 * Small pencil beside a value that can be changed from the row (agent on Deals,
 * assignees on Tasks). Quiet until the row is hovered or focused, always visible on touch
 * screens (see `.dr-row-edit` in redesign.css). Only render it for people who may edit.
 *
 * It is the direct child of an antd `Popover`, so it forwards its ref and every prop the Popover
 * injects (`onClick`, `aria-expanded`, mouse handlers). It must not stop click propagation: the
 * Popover opens from the click that bubbles up to its own handler.
 */
const RowEditButton = forwardRef<HTMLButtonElement, RowEditButtonProps>(
    function RowEditButton({ label, style, className, ...rest }, ref) {
        return (
            <button
                {...rest}
                ref={ref}
                type="button"
                aria-label={label}
                title={label}
                className={`dr-row-edit inline-flex items-center justify-center flex-none cursor-pointer ${className ?? ""}`}
                style={{
                    width: 24,
                    height: 24,
                    borderRadius: 6,
                    color: T.TEXT_MUTED,
                    background: "none",
                    border: "1px solid transparent",
                    ...style,
                }}
            >
                <EditOutlined style={{ fontSize: 13 }} />
            </button>
        );
    },
);

export default RowEditButton;
