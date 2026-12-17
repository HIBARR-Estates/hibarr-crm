import { Button, Dropdown, MenuProps, Switch, Tag } from "antd";
import type { ColumnsType } from "antd/lib/table";
import { DeleteOutlined, EditOutlined, EyeOutlined, MoreOutlined } from "@ant-design/icons";
import type { Offer } from "@/Types/api/offers";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface OfferColumnsV2Options {
    onAction: (action: "view" | "edit" | "delete", record: Offer) => void;
    onToggleActive: (record: Offer) => void;
    togglingId: number | null;
    td?: TdFn;
}

const TYPE_COLOR: Record<string, string> = {
    percentage: "blue",
    perks: "purple",
    fixed: "green",
};

/**
 * Offers list in the v2 table style (flag crm.offers-table-v2). Nine columns become five plus the menu:
 * the developer joins the offer name, the value and cap join the type, and the unit types and
 * applications share one usage column. View, edit and delete move into the ⋮ menu.
 *
 *   Offer (+ developer) · Type (+ value, cap) · Usage · Date range · Active · ⋮
 */
export const OFFER_TABLE_COLUMNS_V2 = ({
    onAction,
    onToggleActive,
    togglingId,
    td = identityTd,
}: OfferColumnsV2Options): ColumnsType<Offer> => {
    const label = (text: string) => td(text, { source: "en" });
    const dash = <span style={{ color: T.TEXT_HINT }}>—</span>;

    const valueText = (record: Offer): string | null => {
        if (record.type === "perks" || record.value === null) return null;
        return record.type === "percentage"
            ? `${record.value}%`
            : Number(record.value).toLocaleString("en-GB");
    };

    return [
        {
            title: label("Offer"),
            key: "name",
            width: "30%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <a
                        className="block font-semibold line-clamp-2"
                        style={{ fontSize: 14, color: T.NAVY }}
                        title={record.name}
                        onClick={() => onAction("view", record)}
                    >
                        {record.name}
                    </a>
                    <div
                        className="truncate"
                        style={{ fontSize: 12, color: T.TEXT_MUTED }}
                        title={record.developer?.name}
                    >
                        {record.developer?.name ?? "—"}
                    </div>
                </div>
            ),
        },
        {
            title: label("Type"),
            key: "type",
            width: "18%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const value = valueText(record);
                const cap =
                    record.max_discount_amount !== null &&
                    record.max_discount_amount !== undefined
                        ? Number(record.max_discount_amount).toLocaleString("en-GB")
                        : null;
                return (
                    <div className="min-w-0">
                        <Tag color={TYPE_COLOR[record.type] ?? "default"} className="!mr-0">
                            {record.type === "percentage"
                                ? label("Percentage")
                                : record.type === "perks"
                                  ? label("Perks")
                                  : label("Fixed")}
                        </Tag>
                        {(value || cap) && (
                            <div
                                className="tabular-nums truncate"
                                style={{ fontSize: 12, color: T.TEXT_MUTED }}
                            >
                                {value}
                                {cap && (
                                    <>
                                        {value ? " · " : ""}
                                        {label("Cap")} {cap}
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: label("Usage"),
            key: "usage",
            width: "14%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="tabular-nums" style={{ fontSize: 13, color: T.TEXT }}>
                    <div>
                        <span
                            className="font-semibold"
                            style={{ color: record.unit_types_count ? T.BLUE : T.TEXT_HINT }}
                        >
                            {record.unit_types_count ?? 0}
                        </span>{" "}
                        <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {label("unit types")}
                        </span>
                    </div>
                    <div>
                        <span className="font-semibold">
                            {record.deal_applications_count ?? 0}
                        </span>{" "}
                        <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {label("applied")}
                        </span>
                    </div>
                </div>
            ),
        },
        {
            title: label("Date range"),
            key: "date_range",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                if (!record.starts_at && !record.ends_at) return dash;
                return (
                    <div style={{ fontSize: 13, color: T.TEXT }}>
                        <div>
                            {record.starts_at
                                ? formatCompanyDate(record.starts_at)
                                : label("No start")}
                        </div>
                        <div style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            → {record.ends_at ? formatCompanyDate(record.ends_at) : label("No end")}
                        </div>
                    </div>
                );
            },
        },
        {
            title: label("Active"),
            key: "is_active",
            width: "10%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <Switch
                    size="small"
                    checked={record.is_active}
                    loading={togglingId === record.id}
                    onChange={() => onToggleActive(record)}
                    aria-label={label("Active")}
                />
            ),
        },
        {
            title: <span className="sr-only">{label("Actions")}</span>,
            key: "actions",
            width: 56,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
            render: (_, record) => {
                const items: MenuProps["items"] = [
                    {
                        key: "view",
                        icon: <EyeOutlined />,
                        label: label("View"),
                        onClick: () => onAction("view", record),
                    },
                    {
                        key: "edit",
                        icon: <EditOutlined />,
                        label: label("Edit"),
                        onClick: () => onAction("edit", record),
                    },
                ];
                if (!record.is_active) {
                    items.push({
                        key: "delete",
                        icon: <DeleteOutlined />,
                        label: label("Delete"),
                        danger: true,
                        onClick: () => onAction("delete", record),
                    });
                }
                return (
                    <Dropdown menu={{ items }} trigger={["click"]} placement="bottomRight">
                        <Button
                            type="text"
                            aria-label={label("Actions")}
                            icon={<MoreOutlined style={{ color: T.TEXT_MUTED }} />}
                        />
                    </Dropdown>
                );
            },
        },
    ];
};

interface DeveloperOfferColumnsV2Options {
    onView: (record: Offer) => void;
    onEdit: (record: Offer) => void;
    td?: TdFn;
}

/**
 * Offers table on a developer's page (flag crm.developers-table-v2). Five columns become three plus the menu:
 * the type and value share a cell and the project count sits under the status.
 *
 *   Offer · Type (with value) · Status (with project count) · ⋮
 */
export const DEVELOPER_OFFER_COLUMNS_V2 = ({
    onView,
    onEdit,
    td = identityTd,
}: DeveloperOfferColumnsV2Options): ColumnsType<Offer> => {
    const label = (text: string) => td(text, { source: "en" });

    return [
        {
            title: label("Offer"),
            key: "name",
            width: "42%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <a
                    className="block font-semibold line-clamp-2"
                    style={{ fontSize: 14, color: T.NAVY }}
                    title={record.name}
                    onClick={() => onView(record)}
                >
                    {record.name}
                </a>
            ),
        },
        {
            title: label("Type"),
            key: "type",
            width: "26%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <Tag color={TYPE_COLOR[record.type] ?? "default"} className="!mr-0">
                        {record.type === "percentage"
                            ? label("Percentage")
                            : record.type === "perks"
                              ? label("Perks")
                              : label("Fixed")}
                    </Tag>
                    {record.type !== "perks" && record.value !== null && (
                        <div className="tabular-nums" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {record.type === "percentage"
                                ? `${record.value}%`
                                : Number(record.value).toLocaleString("en-GB")}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: label("Status"),
            key: "status",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <Tag color={record.is_active ? "green" : "default"} className="!mr-0">
                        {record.is_active ? label("Active") : label("Inactive")}
                    </Tag>
                    <div className="tabular-nums" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {record.developer_projects_count ?? 0} {label("projects")}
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
            render: (_, record) => (
                <Dropdown
                    menu={{
                        items: [
                            { key: "view", icon: <EyeOutlined />, label: label("View"), onClick: () => onView(record) },
                            { key: "edit", icon: <EditOutlined />, label: label("Edit"), onClick: () => onEdit(record) },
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
