import { Link } from "@inertiajs/react";
import { Button, Dropdown, MenuProps, Tag, Tooltip } from "antd";
import { ColumnsType } from "antd/lib/table";
import { BlockOutlined, MoreOutlined } from "@ant-design/icons";
import { Property } from "@/Types";
import { generatePropertySubtitle, getStatusColor } from "@/lib/utils";
import PageDataSorter from "@/Components/PageDataSorter";
import UnitSoldOutBadge from "@/Components/UnitSoldOutBadge";
import CompletionDot from "@/Components/Redesign/primitives/CompletionDot";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { formatPropertyPrice, isUnitType } from "./index";

interface PropertyColumnOptionsV2 {
    actionItems?: (item: Property) => MenuProps["items"];
    currencies?: any[];
    defaultCurrencyCode?: string | null;
    defaultCurrencySymbol?: string | null;
    t: (key: string) => string;
    showCompleteness?: boolean;
}

/**
 * Properties list in the v2 table style (flag crm.properties-table-v2). Ten columns become six plus the
 * menu, so the list fits the usable width (1132 px on a 1440 laptop with the menu open) with no sideways
 * scroll. The grid view is unchanged.
 *
 *   Property (title, reference, project) · Type with Sale type · Location · Price ·
 *   Status with Visibility · Created · ⋮
 */
export const PROPERTY_TABLE_COLUMNS_V2 = ({
    actionItems,
    currencies = [],
    defaultCurrencyCode = "TRY",
    defaultCurrencySymbol = "",
    t,
    showCompleteness = false,
}: PropertyColumnOptionsV2): ColumnsType<Property> => [
    {
        title: (
            <span className="flex items-center">
                {t("pages.properties.table.columns.title")}
                <PageDataSorter field="title" routeName="properties.index" />
            </span>
        ),
        key: "title",
        width: "27%",
        onHeaderCell: () => v2HeaderCell(),
        onCell: () => v2BodyCell(),
        render: (_, record) => {
            const title = generatePropertySubtitle(record);
            const referenceCode =
                record?.reference_code ||
                record.display_title ||
                `${t("pages.properties.table.property_reference_prefix")} #${record.id}`;
            const href = isUnitType(record)
                ? route("properties.unit-type.show", record._unit_type_id!)
                : route("properties.show", record.id);
            const completeness = record.completeness;
            const showDot =
                showCompleteness && completeness != null && completeness.total > 0;

            return (
                <div className="flex items-start gap-2 min-w-0">
                    {showDot && (
                        <Tooltip
                            title={t("pages.properties.completeness.tooltip")
                                .replace(":filled", String(completeness!.filled))
                                .replace(":total", String(completeness!.total))}
                        >
                            <span className="mt-1.5 inline-flex shrink-0">
                                <CompletionDot
                                    filled={completeness!.filled}
                                    total={completeness!.total}
                                />
                            </span>
                        </Tooltip>
                    )}
                    <div className="min-w-0">
                        <Link href={href} className="block hover:underline">
                            {title && (
                                <span
                                    className="line-clamp-2 font-semibold capitalize"
                                    title={title}
                                    style={{ fontSize: 14, color: T.NAVY, lineHeight: 1.3 }}
                                >
                                    {title}
                                </span>
                            )}
                        </Link>
                        <div
                            className="truncate"
                            style={{ fontSize: 12, color: T.TEXT_MUTED }}
                        >
                            {referenceCode}
                        </div>
                        {isUnitType(record) ? (
                            <div className="mt-0.5 flex flex-wrap items-center gap-1">
                                <Tooltip title={t("pages.properties.table.unit_type_tooltip")}>
                                    <Tag
                                        color="purple"
                                        icon={<BlockOutlined />}
                                        className="!mr-0 text-[10px] leading-tight"
                                    >
                                        {t("pages.properties.table.unit_type_badge")}
                                    </Tag>
                                </Tooltip>
                                <UnitSoldOutBadge
                                    soldOut={record.is_sold_out}
                                    className="text-[10px] leading-tight"
                                />
                            </div>
                        ) : (
                            record.developer_project && (
                                <div
                                    className="truncate"
                                    style={{ fontSize: 12, color: T.TEXT_MUTED }}
                                    title={record.developer_project.name}
                                >
                                    {record.developer_project.name}
                                </div>
                            )
                        )}
                    </div>
                </div>
            );
        },
    },
    {
        title: (
            <span className="flex items-center flex-wrap">
                {t("pages.properties.table.columns.type")}
                <span className="mx-1">·</span>
                {t("pages.properties.table.columns.sale_type")}
            </span>
        ),
        key: "type_sale",
        width: "14%",
        onHeaderCell: () => v2HeaderCell(),
        onCell: () => v2BodyCell(),
        render: (_, record) => (
            <div className="min-w-0">
                <div
                    className="truncate font-semibold capitalize"
                    style={{ fontSize: 13, color: T.TEXT }}
                >
                    {(record.property_type ?? "").replace(/_/g, " ")}
                </div>
                <div
                    className="truncate"
                    style={{ fontSize: 12, color: T.TEXT_MUTED }}
                >
                    {record.sale_type}
                </div>
            </div>
        ),
    },
    {
        title: t("pages.properties.table.columns.location"),
        key: "location",
        width: "14%",
        onHeaderCell: () => v2HeaderCell(),
        onCell: () => v2BodyCell(),
        render: (_, record) => {
            const city = record.city ?? record.effective_location?.city ?? "--";
            const area = record?.area ?? record.effective_location?.area ?? "--";
            return (
                <div className="min-w-0 capitalize">
                    <div
                        className="truncate font-semibold"
                        style={{ fontSize: 13, color: T.TEXT }}
                    >
                        {city}
                    </div>
                    <div
                        className="truncate"
                        style={{ fontSize: 12, color: T.TEXT_MUTED }}
                    >
                        {area}
                    </div>
                </div>
            );
        },
    },
    {
        title: (
            <span className="flex items-center justify-end">
                {t("pages.properties.table.columns.price")}
                <PageDataSorter field="price" routeName="properties.index" />
            </span>
        ),
        key: "price",
        width: "13%",
        onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
        onCell: () => v2BodyCell({ textAlign: "right" }),
        render: (_, record) => (
            <span
                className="font-semibold whitespace-nowrap"
                style={{ fontSize: 14, color: T.TEXT }}
            >
                {formatPropertyPrice(
                    record,
                    record.price,
                    currencies,
                    defaultCurrencyCode,
                    defaultCurrencySymbol,
                )}
                {record.sale_type === "rent" && (
                    <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {t("pages.properties.table.per_month")}
                    </span>
                )}
            </span>
        ),
    },
    {
        title: (
            <span className="flex items-center flex-wrap">
                {t("pages.properties.table.columns.status")}
                <span className="mx-1">·</span>
                {t("pages.properties.table.columns.visibility")}
            </span>
        ),
        key: "status_visibility",
        width: "17%",
        onHeaderCell: () => v2HeaderCell(),
        onCell: () => v2BodyCell(),
        render: (_, record) => (
            <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-1">
                    <Tag color={getStatusColor(record.status)} className="!mr-0">
                        {record.status}
                    </Tag>
                    {isUnitType(record) && (record._sold_count ?? 0) > 0 && (
                        <Link
                            href={route("properties.show", record._sold_property_ids![0])}
                            className="text-[11px] text-blue-600 hover:underline"
                        >
                            {(record._sold_count ?? 0) === 1
                                ? t("pages.properties.table.view_property")
                                : `${record._sold_count} ${t("pages.properties.table.sold_short")}`}
                        </Link>
                    )}
                </div>
                {!isUnitType(record) && (
                    <div
                        className="truncate mt-0.5"
                        style={{
                            fontSize: 12,
                            color: record.is_published ? T.GREEN : T.TEXT_MUTED,
                        }}
                    >
                        {record.is_published
                            ? t("pages.properties.table.published")
                            : t("pages.properties.table.draft")}
                    </div>
                )}
            </div>
        ),
    },
    {
        title: (
            <span className="flex items-center">
                {t("pages.properties.table.columns.created")}
                <PageDataSorter field="created_at" routeName="properties.index" />
            </span>
        ),
        key: "created_at",
        width: "11%",
        onHeaderCell: () => v2HeaderCell(),
        onCell: () => v2BodyCell(),
        render: (_, record) => (
            <span style={{ fontSize: 13, color: T.TEXT }}>
                {formatCompanyDate(record.created_at)}
            </span>
        ),
    },
    {
        title: <span className="sr-only">{t("pages.properties.table.columns.actions")}</span>,
        key: "actions",
        width: 56,
        fixed: false,
        onHeaderCell: () => v2HeaderCell(),
        onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
        render: (_, record) => {
            // Unit type rows only get a "View" link — no edit/delete.
            if (isUnitType(record)) {
                return (
                    <Link
                        href={route("properties.unit-type.show", record._unit_type_id!)}
                        className="text-blue-600 hover:text-blue-800 text-sm"
                    >
                        {t("app.view")}
                    </Link>
                );
            }
            return (
                <Dropdown
                    menu={{ items: actionItems?.(record) }}
                    trigger={["click"]}
                    placement="bottomRight"
                >
                    <Button
                        type="text"
                        aria-label={t("pages.properties.table.columns.actions")}
                        icon={<MoreOutlined style={{ color: T.TEXT_MUTED }} />}
                    />
                </Dropdown>
            );
        },
    },
];
