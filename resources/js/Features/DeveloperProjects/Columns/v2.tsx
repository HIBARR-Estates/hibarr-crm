import { Button, Dropdown, Popconfirm, Tag } from "antd";
import type { MenuProps, TableColumnsType } from "antd";
import {
    DeleteOutlined,
    EditOutlined,
    EyeOutlined,
    MoreOutlined,
    SettingOutlined,
} from "@ant-design/icons";
import { Link } from "@inertiajs/react";
import type { ReactNode } from "react";
import type { DeveloperProject } from "@/Types/developerProject";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import { currencySymbolForCode, formatLocationNameForDisplay } from "@/lib/utils";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

const statusLabel = (status: string | null): string => {
    if (!status) return "—";
    return status.replace(/_/g, " ").replace(/\b\w/g, (c) => c.toUpperCase());
};

const statusColor = (status: string | null): string => {
    switch (status) {
        case "off_plan":
            return "blue";
        case "under_construction":
            return "gold";
        case "ready_to_move":
        case "completed":
            return "green";
        default:
            return "default";
    }
};

const formatPrice = (
    price: number | null | undefined,
    currency: string | null | undefined,
): string | null => {
    if (price === null || price === undefined) return null;
    return `${currencySymbolForCode(currency || "GBP")}${Number(price).toLocaleString("en-GB", {
        minimumFractionDigits: 0,
        maximumFractionDigits: 0,
    })}`;
};

const actionsColumn = (
    label: (text: string) => string,
    getItems: (record: DeveloperProject) => MenuProps["items"],
): TableColumnsType<DeveloperProject>[number] => ({
    title: <span className="sr-only">{label("Actions")}</span>,
    key: "actions",
    width: 56,
    fixed: false,
    onHeaderCell: () => v2HeaderCell(),
    onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
    render: (_, record) => (
        <div onClick={(e) => e.stopPropagation()}>
            <Dropdown menu={{ items: getItems(record) }} trigger={["click"]} placement="bottomRight">
                <Button
                    type="text"
                    aria-label={label("Actions")}
                    icon={<MoreOutlined style={{ color: T.TEXT_MUTED }} />}
                />
            </Dropdown>
        </div>
    ),
});

interface ConstructionProjectColumnsV2Options {
    onEdit: (project: DeveloperProject) => void;
    onDelete: (project: DeveloperProject) => void;
    td?: TdFn;
}

/**
 * Construction projects list on Properties (flag crm.developers-table-v2). Eight columns become four plus the menu:
 *
 *   Project (name, reference, developer) · Location · Status (with starting price) · Inventory · ⋮
 */
export const CONSTRUCTION_PROJECT_COLUMNS_V2 = ({
    onEdit,
    onDelete,
    td = identityTd,
}: ConstructionProjectColumnsV2Options): TableColumnsType<DeveloperProject> => {
    const label = (text: string) => td(text, { source: "en" });

    return [
        {
            title: label("Project"),
            key: "name",
            width: "34%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <div
                        className="font-semibold line-clamp-2"
                        style={{ fontSize: 14, color: T.NAVY }}
                        title={record.name}
                    >
                        {record.name}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {[record.reference_code, record.developer?.name].filter(Boolean).join(" · ") || "—"}
                    </div>
                </div>
            ),
        },
        {
            title: label("Location"),
            key: "location",
            width: "20%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                record.location ? (
                    <span className="line-clamp-2" style={{ fontSize: 13, color: T.TEXT }}>
                        {formatLocationNameForDisplay(record.location.name)}
                    </span>
                ) : (
                    <span style={{ fontSize: 13, color: T.TEXT_HINT }}>{label("Not assigned")}</span>
                ),
        },
        {
            title: label("Status"),
            key: "construction_status",
            width: "24%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const price = formatPrice(record.starting_price, record.currency);
                return (
                    <div className="min-w-0">
                        <Tag color={statusColor(record.construction_status)} className="!mr-0">
                            {statusLabel(record.construction_status)}
                        </Tag>
                        {price && (
                            <div className="tabular-nums truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                {label("From")} {price}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: label("Inventory"),
            key: "inventory",
            width: "14%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="tabular-nums" style={{ fontSize: 13, color: T.TEXT }}>
                    <div>
                        <span className="font-semibold">{record.properties_count ?? 0}</span>{" "}
                        <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>{label("properties")}</span>
                    </div>
                    <div>
                        <span className="font-semibold">{record.unit_types_count ?? 0}</span>{" "}
                        <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>{label("unit types")}</span>
                    </div>
                </div>
            ),
        },
        actionsColumn(label, (record) => [
            {
                key: "view",
                label: (
                    <Link href={route("developer-projects.show", record.id)}>
                        <EyeOutlined className="mr-2" />
                        {label("View")}
                    </Link>
                ),
            },
            {
                key: "edit",
                label: (
                    <span onClick={() => onEdit(record)}>
                        <EditOutlined className="mr-2" />
                        {label("Edit")}
                    </span>
                ),
            },
            {
                key: "expose",
                label: (
                    <Link href={route("developer-projects.expose-config.show", record.id)}>
                        <SettingOutlined className="mr-2" />
                        {label("Expose Config")}
                    </Link>
                ),
            },
            { type: "divider" },
            {
                key: "delete",
                label: (
                    <Popconfirm
                        title={label("Delete Project")}
                        description={label("Are you sure? Properties will be unassigned.")}
                        onConfirm={() => onDelete(record)}
                        okText={label("Delete")}
                        cancelText={label("Cancel")}
                        okButtonProps={{ danger: true }}
                    >
                        <span className="text-red-600">
                            <DeleteOutlined className="mr-2" />
                            {label("Delete")}
                        </span>
                    </Popconfirm>
                ),
            },
        ]),
    ];
};

interface DeveloperProjectColumnsV2Options {
    onEdit: (project: DeveloperProject) => void;
    /** Hidden-badge node for a row, when the viewer may see hidden flags. */
    renderHiddenBadge?: (record: DeveloperProject) => ReactNode;
    td?: TdFn;
}

/**
 * Projects table on a developer's page (flag crm.developers-table-v2). Five columns become four plus the menu:
 * the location sits under the project name.
 *
 *   Project (name, location) · Properties · Links · Expose · ⋮
 */
export const DEVELOPER_PROJECT_COLUMNS_V2 = ({
    onEdit,
    renderHiddenBadge,
    td = identityTd,
}: DeveloperProjectColumnsV2Options): TableColumnsType<DeveloperProject> => {
    const label = (text: string) => td(text, { source: "en" });
    const dash = <span style={{ color: T.TEXT_HINT }}>—</span>;

    return [
        {
            title: label("Project"),
            key: "name",
            width: "38%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <Link
                        href={route("developer-projects.show", record.id)}
                        className="font-semibold line-clamp-2"
                        style={{ fontSize: 14, color: T.NAVY }}
                        title={record.name}
                    >
                        {record.name}
                        {renderHiddenBadge && <span className="ml-2">{renderHiddenBadge(record)}</span>}
                    </Link>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {record.location
                            ? formatLocationNameForDisplay(record.location.name)
                            : label("No location")}
                    </div>
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{label("Properties")}</span>,
            key: "properties_count",
            width: "12%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_, record) => (
                <span className="font-semibold tabular-nums" style={{ fontSize: 14, color: T.TEXT }}>
                    {record.properties_count ?? 0}
                </span>
            ),
        },
        {
            title: label("Links"),
            key: "links",
            width: "24%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                record.google_drive_link || record.availability_link ? (
                    <div className="flex flex-wrap gap-1">
                        {record.google_drive_link && (
                            <a href={record.google_drive_link} target="_blank" rel="noopener noreferrer">
                                <Tag color="blue" className="cursor-pointer !mr-0">
                                    {label("Drive")}
                                </Tag>
                            </a>
                        )}
                        {record.availability_link && (
                            <a href={record.availability_link} target="_blank" rel="noopener noreferrer">
                                <Tag color="purple" className="cursor-pointer !mr-0">
                                    {label("Availability")}
                                </Tag>
                            </a>
                        )}
                    </div>
                ) : (
                    dash
                ),
        },
        {
            title: label("Expose"),
            key: "expose_config",
            width: "18%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                (record as any).expose_config ? (
                    <Tag color="green" className="!mr-0">
                        {label("Configured")}
                    </Tag>
                ) : (
                    <Link href={route("developer-projects.expose-config.show", record.id)}>
                        <Button type="link" size="small" icon={<SettingOutlined />} className="!px-0">
                            {label("Set up")}
                        </Button>
                    </Link>
                ),
        },
        actionsColumn(label, (record) => [
            {
                key: "edit",
                icon: <EditOutlined />,
                label: label("Edit Project"),
                onClick: () => onEdit(record),
            },
            {
                key: "view",
                icon: <EyeOutlined />,
                label: <Link href={route("developer-projects.show", record.id)}>{label("View")}</Link>,
            },
            {
                key: "expose",
                icon: <SettingOutlined />,
                label: (
                    <Link href={route("developer-projects.expose-config.show", record.id)}>
                        {label("Expose Config")}
                    </Link>
                ),
            },
        ]),
    ];
};
