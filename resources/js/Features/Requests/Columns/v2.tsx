import { Button, Dropdown, Tag } from "antd";
import type { TableColumnsType } from "antd";
import { EyeOutlined, MoreOutlined } from "@ant-design/icons";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import { formatCompanyDateTime } from "@/lib/companyDateTime";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

/** The fields the three request queues (availability, edit access, publish) have in common. */
export interface RequestRowBase {
    id: number;
    status: string;
    message: string | null;
    created_at: string;
    property?: { id: number; reference_code?: string | null } | null;
    requesting_agent?: { name: string } | null;
    responsible_agent?: { name: string } | null;
    reviewer?: { name: string } | null;
}

interface RequestColumnsV2Options<R extends RequestRowBase> {
    /** Which queue: availability and edit access show requesting → responsible; publish shows the reviewer. */
    kind: "availability" | "edit" | "publish";
    statusColors: Record<string, string>;
    /** Title shown for the property (queues build it differently). */
    getPropertyTitle: (record: R) => string;
    /** Whether the row shows the Approve / second-action buttons. */
    canRespond: (record: R) => boolean;
    /** Label and key of the negative action: Deny (availability, edit access) or Reject (publish). */
    negativeAction: { key: "deny" | "reject"; label: string };
    onRespond: (record: R, action: "approve" | "deny" | "reject") => void;
    onView: (record: R) => void;
    /** Header of the date column: Requested or Submitted. */
    dateLabel: string;
    td?: TdFn;
}

/**
 * Request queues in the v2 table style (flag crm.requests-table-v2). Seven columns become four plus the actions:
 * the agents share one cell, status and date share one, and Approve and the negative action are real buttons on
 * rows that can be answered. View details moves into the ⋮ menu.
 *
 *   Property · Agents · Message · Status (with date) · Approve / Deny · ⋮
 */
export function REQUEST_TABLE_COLUMNS_V2<R extends RequestRowBase>({
    kind,
    statusColors,
    getPropertyTitle,
    canRespond,
    negativeAction,
    onRespond,
    onView,
    dateLabel,
    td = identityTd,
}: RequestColumnsV2Options<R>): TableColumnsType<R> {
    const label = (text: string) => td(text, { source: "en" });

    return [
        {
            title: label("Property"),
            key: "property",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    {record.property?.id ? (
                        <a
                            href={`/account/properties/${record.property.id}`}
                            className="block font-semibold line-clamp-2"
                            style={{ fontSize: 14, color: T.NAVY }}
                            title={getPropertyTitle(record)}
                        >
                            {getPropertyTitle(record)}
                        </a>
                    ) : (
                        <span
                            className="block font-semibold line-clamp-2"
                            style={{ fontSize: 14, color: T.TEXT_MUTED }}
                        >
                            {getPropertyTitle(record)}
                        </span>
                    )}
                    {record.property?.reference_code && (
                        <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {record.property.reference_code}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: kind === "publish" ? label("Agent · Reviewer") : label("Agents"),
            key: "agents",
            width: "20%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <div className="truncate" style={{ fontSize: 13, color: T.TEXT }}>
                        {record.requesting_agent?.name || label("Unknown")}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {kind === "publish"
                            ? `${label("Reviewer")} · ${record.reviewer?.name || label("not yet assigned")}`
                            : `→ ${record.responsible_agent?.name || label("Hidden")}`}
                    </div>
                </div>
            ),
        },
        {
            title: label("Message"),
            key: "message",
            width: "20%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                record.message ? (
                    <span
                        className="line-clamp-2"
                        style={{ fontSize: 13, color: T.TEXT_MUTED }}
                        title={record.message}
                    >
                        {record.message}
                    </span>
                ) : (
                    <span style={{ fontSize: 13, color: T.TEXT_HINT }}>{label("No message")}</span>
                ),
        },
        {
            title: `${label("Status")} · ${dateLabel}`,
            key: "status",
            width: "16%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <Tag color={statusColors[record.status]} className="!mr-0">
                        {label(record.status.charAt(0).toUpperCase() + record.status.slice(1))}
                    </Tag>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {formatCompanyDateTime(record.created_at)}
                    </div>
                </div>
            ),
        },
        {
            title: <span className="sr-only">{label("Actions")}</span>,
            key: "actions",
            width: 240,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_, record) => (
                <div className="flex items-center justify-end gap-2">
                    {canRespond(record) && (
                        <>
                            <Button size="small" type="primary" onClick={() => onRespond(record, "approve")}>
                                {label("Approve")}
                            </Button>
                            <Button
                                size="small"
                                danger
                                onClick={() => onRespond(record, negativeAction.key)}
                            >
                                {negativeAction.label}
                            </Button>
                        </>
                    )}
                    <Dropdown
                        menu={{
                            items: [
                                {
                                    key: "view",
                                    icon: <EyeOutlined />,
                                    label: label("View details"),
                                    onClick: () => onView(record),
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
                </div>
            ),
        },
    ];
}
