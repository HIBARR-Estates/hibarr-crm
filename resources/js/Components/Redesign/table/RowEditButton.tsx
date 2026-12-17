import { EditOutlined } from "@ant-design/icons";
import type { MouseEvent } from "react";
import { REDESIGN_TOKENS as T } from "../tokens";

interface RowEditButtonProps {
    label: string;
    onClick?: (event: MouseEvent<HTMLButtonElement>) => void;
}

/**
 * Small pencil beside a value that can be changed from the row (agent on Deals,
 * assignees on Tasks). Quiet until the row is hovered or focused, always visible on touch
 * screens (see `.dr-row-edit` in redesign.css). Only render it for people who may edit.
 */
export default function RowEditButton({ label, onClick }: RowEditButtonProps) {
    return (
        <button
            type="button"
            aria-label={label}
            title={label}
            onClick={(event) => {
                event.stopPropagation();
                onClick?.(event);
            }}
            className="dr-row-edit inline-flex items-center justify-center flex-none cursor-pointer"
            style={{
                width: 24,
                height: 24,
                borderRadius: 6,
                color: T.TEXT_MUTED,
                background: "none",
                border: "1px solid transparent",
            }}
        >
            <EditOutlined style={{ fontSize: 13 }} />
        </button>
    );
}
