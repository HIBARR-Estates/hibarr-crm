import React, { useState, useMemo } from "react";
import useTranslation from "@/Hooks/useTranslation";
import { Lead } from "@/Types/api/leads";
import { Deal, PaginatedDealResponse } from "@/Types/api/deals";
import { Link, usePage } from "@inertiajs/react";
import {
    Button,
    Dropdown,
    MenuProps,
    Tag,
    Avatar,
    Tooltip,
    Empty,
} from "antd";
import type { TableColumnsType } from "antd";
import {
    MoreOutlined,
    UserOutlined,
    EyeOutlined,
    EditOutlined,
    DeleteOutlined,
    PlusOutlined,
} from "@ant-design/icons";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import { useGenericEntityAction } from "@/Hooks/useGenericEntityAction";
import DealInformationGatheringForm from "@/Features/Deals/DealInformationGathering/DealInformationGatheringForm";
import DeleteDeal from "@/Features/Deals/DeleteDeal";
import dayjs from "dayjs";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { useCompanyCurrency } from "@/Pages/Leads/Redesign/adapters/currencyAdapter";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props {
    lead: Lead;
    deals: Deal[];
    permissions: Record<string, string>;
}

const DEALS_PAGE_SIZE = 10;

export default function LeadDealsTab({
    lead,
    deals = [],
    permissions = {},
}: Props) {
    const { td } = useTd();
    const { t } = useTranslation();
    const { props } = usePage();
    const companyCurrency = useCompanyCurrency();
    const user = props.auth.user;
    const [dealsPage, setDealsPage] = useState(1);

    const pagedDeals = useMemo(
        () => deals.slice((dealsPage - 1) * DEALS_PAGE_SIZE, dealsPage * DEALS_PAGE_SIZE),
        [deals, dealsPage],
    );

    const dealsPaginationMeta: LaravelPaginationMeta | null = deals.length > DEALS_PAGE_SIZE ? {
        current_page: dealsPage,
        last_page: Math.ceil(deals.length / DEALS_PAGE_SIZE),
        per_page: DEALS_PAGE_SIZE,
        total: deals.length,
        from: (dealsPage - 1) * DEALS_PAGE_SIZE + 1,
        to: Math.min(dealsPage * DEALS_PAGE_SIZE, deals.length),
    } : null;

    const {
        action,
        handleAction,
        handleClose,
        selected: deal,
    } = useGenericEntityAction<Deal>();

    const legacyColumns: TableColumnsType<Deal> = [
        {
            title: t("pages.leads.deals.column_name"),
            dataIndex: "name",
            key: "name",
            width: "25%",
            render: (_, record) => (
                <div className="space-y-1">
                    <Tooltip title={record.name}>
                        <Link
                            href={route("deals.show", record.id)}
                            className="block text-gray-900 hover:text-blue-600 hover:underline transition-colors duration-200 truncate font-medium"
                        >
                            {record.name}
                        </Link>
                    </Tooltip>
                    {record.category?.category_name && (
                        <Tag color="blue" className="text-xs">
                            {td(record.category.category_name, { source: "en" })}
                        </Tag>
                    )}
                </div>
            ),
        },
        {
            title: t("pages.leads.deals.column_value"),
            dataIndex: "value",
            key: "value",
            width: "15%",
            render: (_, record) => {
                if (!record.value)
                    return <span className="text-gray-400">--</span>;

                const currencySymbol = record.currency?.currency_symbol || "£";
                const value = record.value;

                return (
                    <div className="font-medium text-gray-900">
                        {currencySymbol}
                        {value.toLocaleString()}
                    </div>
                );
            },
        },
        {
            title: t("pages.leads.deals.column_stage"),
            dataIndex: "stage",
            key: "stage",
            width: "20%",
            render: (_, record) => {
                if (!record.lead_stage)
                    return <span className="text-gray-400">--</span>;

                return (
                    <div className="flex items-center space-x-2">
                        <div
                            className="w-2 h-2 rounded-full flex-shrink-0"
                            style={{
                                backgroundColor:
                                    record.lead_stage.label_color || "#007bff",
                            }}
                        ></div>
                        <Tooltip title={record.lead_stage.name}>
                            <span className="text-sm text-gray-900 truncate">
                                {td(record.lead_stage.name, { source: "en" })}
                            </span>
                        </Tooltip>
                    </div>
                );
            },
        },
        {
            title: t("pages.leads.deals.column_agent"),
            dataIndex: "agent_name",
            key: "agent_name",
            width: "20%",
            render: (_, record) => {
                if (!record.lead_agent?.user)
                    return <span className="text-gray-400">--</span>;

                return (
                    <div className="flex items-center space-x-2">
                        <Avatar
                            size="small"
                            src={record.lead_agent.user.image_url}
                            icon={<UserOutlined />}
                            className="flex-shrink-0"
                        />
                        <Tooltip title={record.lead_agent.user.name}>
                            <span className="text-sm text-gray-900 truncate">
                                {record.lead_agent.user.name}
                            </span>
                        </Tooltip>
                    </div>
                );
            },
        },
        {
            title: t("pages.leads.deals.column_close_date"),
            dataIndex: "close_date",
            key: "close_date",
            width: "15%",
            render: (_, record) => {
                if (!record.close_date)
                    return <span className="text-gray-400">--</span>;

                return (
                    <span className="text-sm text-gray-900">
                        {formatCompanyDate(record.close_date)}
                    </span>
                );
            },
        },
        {
            title: t("pages.leads.deals.column_actions"),
            key: "actions",
            width: "10%",
            render: (_, record) => {
                const canView =
                    permissions.view_deals === "all" ||
                    (permissions.view_deals === "added" &&
                        record.added_by === user?.id) ||
                    (permissions.view_deals === "owned" &&
                        record.lead_agent?.user?.id === user?.id) ||
                    (permissions.view_deals === "both" &&
                        (record.added_by === user?.id ||
                            record.lead_agent?.user?.id === user?.id));

                const canEdit =
                    permissions.edit_deals === "all" ||
                    (permissions.edit_deals === "added" &&
                        record.added_by === user?.id) ||
                    (permissions.edit_deals === "owned" &&
                        record.lead_agent?.user?.id === user?.id) ||
                    (permissions.edit_deals === "both" &&
                        (record.added_by === user?.id ||
                            record.lead_agent?.user?.id === user?.id));

                const canDelete =
                    permissions.delete_deals === "all" ||
                    (permissions.delete_deals === "added" &&
                        record.added_by === user?.id) ||
                    (permissions.delete_deals === "owned" &&
                        record.lead_agent?.user?.id === user?.id) ||
                    (permissions.delete_deals === "both" &&
                        (record.added_by === user?.id ||
                            record.lead_agent?.user?.id === user?.id));

                const menuItems: MenuProps["items"] = [
                    ...(canView
                        ? [
                              {
                                  key: "view",
                                  label: (
                                      <Link
                                          href={route("deals.show", record.id)}
                                      >
                                          <EyeOutlined className="mr-2" />
                                          {t("app.view")}
                                      </Link>
                                  ),
                              },
                          ]
                        : []),
                    ...(canEdit
                        ? [
                              {
                                  key: "edit",
                                  label: (
                                      <span>
                                          <EditOutlined className="mr-2" />
                                          {t("app.edit")}
                                      </span>
                                  ),
                                  onClick: () => handleAction("edit", record),
                              },
                          ]
                        : []),
                    ...(canDelete
                        ? [
                              {
                                  key: "delete",
                                  onClick: () => handleAction("delete", record),
                                  label: (
                                      <span className="text-red-600">
                                          <DeleteOutlined className="mr-2" />
                                          {t("app.delete")}
                                      </span>
                                  ),
                                  danger: true,
                              },
                          ]
                        : []),
                ];

                return menuItems.length > 0 ? (
                    <Dropdown menu={{ items: menuItems }} trigger={["click"]}>
                        <Button
                            type="text"
                            icon={<MoreOutlined />}
                            size="small"
                        />
                    </Dropdown>
                ) : null;
            },
        },
    ];

    // Four columns that fit without sideways scrolling (crm.tab-tables-v2).
    const tableV2 =
        (props as any).featureFlags?.["crm.tab-tables-v2"] === true;

    const columnsV2: TableColumnsType<Deal> = [
        {
            title: t("pages.leads.deals.column_name"),
            key: "name",
            width: "32%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <Link
                        href={route("deals.show", record.id)}
                        className="block font-semibold line-clamp-2"
                        style={{ fontSize: 14, color: T.NAVY }}
                        title={record.name}
                    >
                        {record.name}
                    </Link>
                    {record.category?.category_name && (
                        <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {td(record.category.category_name, { source: "en" })}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{t("pages.leads.deals.column_value")}</span>,
            key: "value",
            width: "17%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_, record) =>
                record.value ? (
                    <span className="font-semibold tabular-nums" style={{ fontSize: 14, color: T.TEXT }}>
                        {record.currency?.currency_symbol || companyCurrency.symbol || "£"}
                        {record.value.toLocaleString()}
                    </span>
                ) : (
                    <span style={{ color: T.TEXT_HINT }}>—</span>
                ),
        },
        {
            title: `${t("pages.leads.deals.column_stage")} · ${t("pages.leads.deals.column_agent")}`,
            key: "stage",
            width: "30%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    {record.lead_stage ? (
                        <div className="flex items-center gap-2 min-w-0">
                            <span
                                className="w-2 h-2 rounded-full flex-shrink-0"
                                style={{ backgroundColor: record.lead_stage.label_color || T.BLUE }}
                            />
                            <span className="truncate" style={{ fontSize: 13, color: T.TEXT }}>
                                {td(record.lead_stage.name, { source: "en" })}
                            </span>
                        </div>
                    ) : (
                        <span style={{ color: T.TEXT_HINT }}>—</span>
                    )}
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {record.lead_agent?.user?.name ?? "—"}
                    </div>
                </div>
            ),
        },
        {
            title: t("pages.leads.deals.column_close_date"),
            key: "close_date",
            width: "15%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                record.close_date ? (
                    <span style={{ fontSize: 13, color: T.TEXT }}>{formatCompanyDate(record.close_date)}</span>
                ) : (
                    <span style={{ color: T.TEXT_HINT }}>—</span>
                ),
        },
        {
            ...(legacyColumns[legacyColumns.length - 1] as any),
            title: <span className="sr-only">{t("pages.leads.deals.column_actions")}</span>,
            width: 56,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    console.log(deals, "----------");

    return (
        <>
            {deals.length === 0 && (
                <div className="p-8">
                    <Empty
                        description={
                            <div className="text-center">
                                <p className="text-gray-500 mb-2">
                                    {t("pages.leads.deals.empty_message")}
                                </p>
                                {(permissions.add_deals === "all" ||
                                    permissions.add_deals === "added" ||
                                    permissions.add_deals === "both") && (
                                    <Button
                                        type="primary"
                                        icon={<PlusOutlined />}
                                        onClick={() => handleAction("add")}
                                    >
                                        {t("pages.leads.deals.create_first")}
                                    </Button>
                                )}
                            </div>
                        }
                    />
                </div>
            )}

            {deals.length > 0 && (
                <div className="p-6">
                    <div className="flex justify-between items-center mb-4">
                        <h3 className="text-lg font-medium text-gray-900">
                            {t("pages.leads.deals.header")} ({deals.length})
                        </h3>
                        {(permissions.add_deals === "all" ||
                            permissions.add_deals === "added" ||
                            permissions.add_deals === "both") && (
                            <Button
                                type="primary"
                                icon={<PlusOutlined />}
                                onClick={() => handleAction("add")}
                            >
                                {t("pages.leads.deals.add_deal")}
                            </Button>
                        )}
                    </div>

                    <DataTable
                        columns={columns}
                        dataSource={pagedDeals}
                        containerClassName={tableV2 ? "dr-table-v2" : undefined}
                        tableLayout={tableV2 ? "fixed" : undefined}
                        stickyActionsColumn={!tableV2}
                        rowKey="id"
                        scroll={tableV2 ? undefined : { x: 800 }}
                        paginationData={dealsPaginationMeta}
                        onPageChange={setDealsPage}
                    />
                </div>
            )}

            {/* Add/Edit Deal Modal */}
            <DealInformationGatheringForm
                open={action === "add" || action === "edit"}
                onClose={handleClose}
                deal={action === "edit" ? deal : null}
                lead={lead}
            />

            {/* Delete Deal Modal */}
            <DeleteDeal
                open={action === "delete"}
                onClose={() => handleClose()}
                deal={deal}
            />
        </>
    );
}
