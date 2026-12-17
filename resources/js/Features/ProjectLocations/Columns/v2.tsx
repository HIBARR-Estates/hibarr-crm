import { Avatar, Button, Dropdown, Popconfirm, Tooltip } from "antd";
import type { TableColumnsType } from "antd";
import {
    DeleteOutlined,
    EditOutlined,
    EnvironmentOutlined,
    MoreOutlined,
} from "@ant-design/icons";
import type { ProjectLocation } from "@/Types/developerProject";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import { formatLocationNameForDisplay } from "@/lib/utils";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface LocationColumnsV2Options {
    onEdit: (location: ProjectLocation) => void;
    onDelete: (location: ProjectLocation) => void;
    td?: TdFn;
}

const plainText = (value?: string | null): string =>
    value
        ? value
              .replace(/<[^>]*>/g, " ")
              .replace(/&nbsp;/gi, " ")
              .replace(/\s+/g, " ")
              .trim()
        : "";

/**
 * Project locations in the v2 table style (flag crm.reports-table-v2). Seven columns become three plus the menu.
 * The country keeps its own column because it is a field people scan and sort on; the attraction, infrastructure
 * and airport counts fold under the location name, and the updated date sits in its own column.
 *
 *   Location (+ description, counts) · Country · Updated · ⋮
 */
export const PROJECT_LOCATION_COLUMNS_V2 = ({
    onEdit,
    onDelete,
    td = identityTd,
}: LocationColumnsV2Options): TableColumnsType<ProjectLocation> => {
    const label = (text: string) => td(text, { source: "en" });

    return [
        {
            title: label("Location"),
            key: "name",
            width: "56%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const description = plainText(record.description);
                const counts = [
                    `${record.attractions?.length || 0} ${label("attractions")}`,
                    `${record.infrastructure?.length || 0} ${label("infrastructure")}`,
                    `${record.airports?.length || 0} ${label("airports")}`,
                ].join(" · ");
                return (
                    <div className="flex items-center gap-3 min-w-0">
                        <Avatar
                            shape="square"
                            size={40}
                            src={record.image_url || undefined}
                            icon={<EnvironmentOutlined />}
                            className="flex-shrink-0"
                            style={record.image_url ? undefined : { background: T.NAVY }}
                        />
                        <div className="min-w-0">
                            <div
                                className="font-semibold truncate"
                                style={{ fontSize: 14, color: T.NAVY }}
                            >
                                {formatLocationNameForDisplay(record.name)}
                            </div>
                            {description && (
                                <Tooltip title={description}>
                                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                        {description}
                                    </div>
                                </Tooltip>
                            )}
                            <div className="truncate tabular-nums" style={{ fontSize: 12, color: T.TEXT_HINT }}>
                                {counts}
                            </div>
                        </div>
                    </div>
                );
            },
        },
        {
            title: label("Country"),
            key: "country",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                record.address?.country ? (
                    <span className="truncate block" style={{ fontSize: 13, color: T.TEXT }}>
                        {record.address.country}
                    </span>
                ) : (
                    <span style={{ fontSize: 13, color: T.TEXT_HINT }}>{label("Not set")}</span>
                ),
        },
        {
            title: label("Updated"),
            key: "updated_at",
            width: "16%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <span style={{ fontSize: 13, color: T.TEXT }}>
                    {record.updated_at ? formatCompanyDate(record.updated_at) : "—"}
                </span>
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
                <div onClick={(e) => e.stopPropagation()}>
                    <Dropdown
                        menu={{
                            items: [
                                {
                                    key: "edit",
                                    icon: <EditOutlined />,
                                    label: label("Edit"),
                                    onClick: () => onEdit(record),
                                },
                                { type: "divider" },
                                {
                                    key: "delete",
                                    icon: <DeleteOutlined />,
                                    danger: true,
                                    label: (
                                        <Popconfirm
                                            title={label("Delete Location")}
                                            description={
                                                <span>
                                                    {label("Are you sure you want to delete")}{" "}
                                                    <strong>{formatLocationNameForDisplay(record.name)}</strong>?{" "}
                                                    {label("This cannot be undone.")}
                                                </span>
                                            }
                                            onConfirm={() => onDelete(record)}
                                            okText={label("Delete")}
                                            cancelText={label("Cancel")}
                                            okButtonProps={{ danger: true }}
                                            placement="left"
                                        >
                                            <span className="text-red-600 w-full inline-block">
                                                {label("Delete")}
                                            </span>
                                        </Popconfirm>
                                    ),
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
};
