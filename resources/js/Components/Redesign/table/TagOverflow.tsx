import { Popover } from "antd";
import type { ReactNode } from "react";
import { REDESIGN_TOKENS as T } from "../tokens";

interface TagOverflowProps {
    /** Already-translated labels. The first one is shown; the rest sit behind "+N". */
    labels: string[];
    /** Heading of the popover that lists every tag. */
    popoverTitle?: ReactNode;
    maxLabelWidth?: number;
}

/**
 * First tag plus a "+N" button. The button opens a popover listing every tag, so a row
 * with several categories stays one line tall. Used wherever a cell holds a list of tags.
 */
export default function TagOverflow({
    labels,
    popoverTitle,
    maxLabelWidth = 130,
}: TagOverflowProps) {
    if (labels.length === 0) return <span style={{ color: T.TEXT_HINT }}>—</span>;

    const [first, ...rest] = labels;

    return (
        <span className="inline-flex items-center gap-1.5 min-w-0 max-w-full">
            <span
                className="truncate rounded-full"
                title={first}
                style={{
                    maxWidth: maxLabelWidth,
                    padding: "1px 9px",
                    fontSize: 12,
                    fontWeight: 600,
                    background: T.NAVY_SOFT,
                    color: T.NAVY,
                    border: `1px solid ${T.NAVY_MID}`,
                }}
            >
                {first}
            </span>
            {rest.length > 0 && (
                <Popover
                    trigger="click"
                    placement="bottomLeft"
                    title={popoverTitle}
                    content={
                        <div className="flex flex-wrap gap-1.5" style={{ maxWidth: 260 }}>
                            {labels.map((label, index) => (
                                <span
                                    key={`${index}-${label}`}
                                    className="rounded-full"
                                    style={{
                                        padding: "1px 9px",
                                        fontSize: 12,
                                        fontWeight: 600,
                                        background: T.NAVY_SOFT,
                                        color: T.NAVY,
                                        border: `1px solid ${T.NAVY_MID}`,
                                    }}
                                >
                                    {label}
                                </span>
                            ))}
                        </div>
                    }
                >
                    <button
                        type="button"
                        onClick={(event) => event.stopPropagation()}
                        aria-label={`+${rest.length}`}
                        className="rounded-full cursor-pointer"
                        style={{
                            padding: "1px 8px",
                            fontSize: 12,
                            fontWeight: 600,
                            background: T.WHITE,
                            color: T.BLUE_DARK,
                            border: `1px solid ${T.BLUE_MID}`,
                        }}
                    >
                        +{rest.length}
                    </button>
                </Popover>
            )}
        </span>
    );
}
