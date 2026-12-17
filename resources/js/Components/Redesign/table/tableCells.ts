import type { CSSProperties } from "react";
import { REDESIGN_TOKENS as T } from "../tokens";

/**
 * The v2 table style (design: "Leads table without horizontal scroll"). Every
 * list table that moves to the new style builds its antd columns from these
 * two recipes, so headers, padding and borders match across the app.
 *
 * Rules every v2 table follows (see CLAUDE.md "Tables"):
 *  - No sideways scroll: columns are fixed-layout percentages that fit the
 *    usable width (1132 px on a 1440 laptop with the menu open).
 *  - Related facts share one column (name + contact, stage + source, due + created).
 *  - Several tags show the first tag plus a "+N" button (`TagOverflow`).
 *  - A row's one main job is a real button; everything else is in the ⋮ menu.
 *  - Numbers are right-aligned; pure figure tables keep their columns.
 *  - A field that can be changed from the row gets a small edit icon (`RowEditButton`).
 */
export function v2HeaderCell(
    overrides?: CSSProperties,
    className?: string,
): { style: CSSProperties; className?: string } {
    return {
        className,
        style: {
            padding: "0 14px",
            height: 44,
            background: T.SURFACE_2,
            borderBottom: `1px solid ${T.BORDER}`,
            fontSize: 12,
            fontWeight: 700,
            letterSpacing: "0.05em",
            textTransform: "uppercase",
            color: T.TEXT_MUTED,
            textAlign: "left",
            ...overrides,
        },
    };
}

export function v2BodyCell(overrides?: CSSProperties): { style: CSSProperties } {
    return {
        style: {
            padding: "10px 14px",
            borderBottom: `1px solid ${T.BORDER_SOFT}`,
            verticalAlign: "middle",
            ...overrides,
        },
    };
}
