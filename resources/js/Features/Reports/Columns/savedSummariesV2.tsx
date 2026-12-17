import { Button, Dropdown, Tag } from "antd";
import type { TableColumnsType } from "antd";
import { DeleteOutlined, EyeOutlined, MoreOutlined } from "@ant-design/icons";
import type { AgentReportSummary } from "@/Types/api";
import { formatCompanyDate, formatCompanyDateTime } from "@/lib/companyDateTime";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface SavedSummaryColumnsV2Options {
    onView: (row: AgentReportSummary) => void;
    onDelete: (row: AgentReportSummary) => void;
    td?: TdFn;
    /** The logged-in user: their own summaries say "You". */
    currentUserId?: number | null;
}

/**
 * Saved AI summaries in the v2 table style (flag crm.reports-table-v2). Five columns become three plus the menu:
 * created by and created at share a cell, and View and Delete move into the ⋮ menu.
 *
 *   Title (+ description) · Created by (+ date) · Filters · ⋮
 */
export const SAVED_SUMMARY_COLUMNS_V2 = ({
    onView,
    onDelete,
    td = identityTd,
    currentUserId,
}: SavedSummaryColumnsV2Options): TableColumnsType<AgentReportSummary> => {
    const label = (text: string) => td(text, { source: "en" });

    return [
        {
            title: label("Title"),
            key: "title",
            width: "40%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, row) => (
                <div className="min-w-0">
                    <a
                        className="block font-semibold line-clamp-2"
                        style={{ fontSize: 14, color: T.NAVY }}
                        onClick={() => onView(row)}
                    >
                        {row.title || label("Untitled summary")}
                    </a>
                    {row.description && (
                        <div className="line-clamp-2" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {row.description}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: `${label("Created By")} · ${label("Created At")}`,
            key: "created_by",
            width: "24%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, row) => (
                <div className="min-w-0">
                    <div className="truncate" style={{ fontSize: 13, color: T.TEXT }}>
                        {currentUserId != null && row.added_by?.id === currentUserId
                            ? label("You")
                            : row.added_by?.name || label("Unknown")}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {formatCompanyDateTime(row.created_at, { fallback: "-" })}
                    </div>
                </div>
            ),
        },
        {
            title: label("Filters"),
            key: "filters",
            width: "30%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, row) => (
                <div className="min-w-0">
                    <div className="truncate" style={{ fontSize: 13, color: T.TEXT }}>
                        {formatCompanyDate(row.filter_start_date)} → {formatCompanyDate(row.filter_end_date)}
                    </div>
                    <div className="flex items-center gap-1 min-w-0">
                        <Tag className="!mr-0" color="blue">
                            {row.filter_view_type === "department" ? label("Department") : label("Agent")}
                        </Tag>
                        <span className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {row.context_label}
                        </span>
                    </div>
                </div>
            ),
        },
        {
            title: <span className="sr-only">{label("Actions")}</span>,
            key: "actions",
            width: 56,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
            render: (_, row) => (
                <Dropdown
                    menu={{
                        items: [
                            { key: "view", icon: <EyeOutlined />, label: label("View"), onClick: () => onView(row) },
                            {
                                key: "delete",
                                icon: <DeleteOutlined />,
                                label: label("Delete"),
                                danger: true,
                                onClick: () => onDelete(row),
                            },
                        ],
                    }}
                    trigger={["click"]}
                    placement="bottomRight"
                >
                    <Button
                        type="text"
                        aria-label={label("Actions")}
                        icon={<MoreOutlined style={{ color: T.TEXT_MUTED }} />}
                    />
                </Dropdown>
            ),
        },
    ];
};
