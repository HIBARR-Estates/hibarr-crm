import React from "react";
import { Table, Tag, Button, Popconfirm, Empty, Space, Typography } from "antd";
import { DataTable } from "@/Components/DataTable";
import type { TableColumnsType } from "antd";
import { DeleteOutlined, GiftOutlined } from "@ant-design/icons";
import { useApiMutate, useApiQuery } from "@/lib/api/client";
import type { Deal } from "@/Types/api/deals";
import type { DealOfferApplication, DealOffersResponse } from "@/Types/api/offers";
import type { ApiResponse } from "@/lib/api/types";
import { getDealValueInsight } from "@/Features/Deals/utils/valueInsights";
import { generatePropertySubtitle } from "@/lib/utils";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { useCompanyCurrency } from "@/Pages/Leads/Redesign/adapters/currencyAdapter";
import { usePage } from "@inertiajs/react";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

const { Text } = Typography;

interface DealOffersTabProps {
    deal: Deal;
}

const DealOffersTab: React.FC<DealOffersTabProps> = ({ deal }) => {
    const { td } = useTd();
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.tab-tables-v2"] === true;
    const insight = getDealValueInsight(deal);
    const companyCurrency = useCompanyCurrency();
    const currencySymbol =
        deal.currency?.currency_symbol ||
        companyCurrency.symbol ||
        companyCurrency.code ||
        "";

    const formatMoney = (value: number | null) => {
        if (value === null || value === undefined) {
            return "--";
        }
        return `${currencySymbol}${Number(value).toLocaleString("en-GB")}`;
    };

    const { data, isLoading, isError, refetch } =
        useApiQuery<DealOffersResponse>({
            path: route("deals.offers.index", deal.id),
        });

    const { mutate: removeAllOffers, isPending: isRemovingAllOffers } =
        useApiMutate<undefined, unknown, ApiResponse<unknown>>(
            route("deals.offers.remove", deal.id),
            "DELETE",
            () => {
                refetch();
            },
        );

    const applications = data?.applications ?? [];
    const totalDiscount = data?.total_discount ?? 0;

    const handleRemoveAll = () => {
        removeAllOffers(undefined);
    };

    const legacyColumns: TableColumnsType<DealOfferApplication> = [
        {
            title: td("Offer", { source: "en" }),
            key: "offer",
            render: (_, record) => (
                <Space>
                    <GiftOutlined className="text-green-600" />
                    {record.offer?.name || `Offer #${record.offer_id}`}
                </Space>
            ),
        },
        {
            title: td("Property", { source: "en" }),
            key: "product",
            render: (_, record) =>
                generatePropertySubtitle((record.product as any)?.property) ||
                record.product?.name ||
                `Product #${record.product_id}`,
        },

        {
            title: td("Type", { source: "en" }),
            key: "type",
            width: 100,
            render: (_, record) => (
                <Tag
                    color={
                        record.offer_type === "percentage" ? "blue" : "green"
                    }
                    className="capitalize"
                >
                    {record.offer_type}
                </Tag>
            ),
        },
        // {
        //     title: "Original",
        //     dataIndex: "original_amount",
        //     key: "original_amount",
        //     width: 120,
        //     align: "right",
        //     render: (v: number) => formatMoney(v),
        // },
        {
            title: td("Discount", { source: "en" }),
            dataIndex: "discount_amount",
            key: "discount_amount",
            width: 120,
            align: "right",
            render: (v: number) => (
                <Text type="success">-{formatMoney(v)}</Text>
            ),
        },
    ];

    // Two columns that fit without sideways scrolling (crm.tab-tables-v2).
    const columnsV2: TableColumnsType<DealOfferApplication> = [
        {
            title: td("Offer", { source: "en" }),
            key: "offer",
            width: "62%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <div className="font-semibold line-clamp-2" style={{ fontSize: 14, color: T.NAVY }}>
                        <GiftOutlined className="mr-2" style={{ color: T.TEXT_MUTED }} />
                        {record.offer?.name || `Offer #${record.offer_id}`}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {generatePropertySubtitle((record.product as any)?.property) ||
                            record.product?.name ||
                            `Product #${record.product_id}`}
                    </div>
                </div>
            ),
        },
        {
            title: `${td("Type", { source: "en" })} · ${td("Discount", { source: "en" })}`,
            key: "discount_amount",
            width: "38%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="flex flex-col items-start gap-1">
                    <Tag
                        color={record.offer_type === "percentage" ? "blue" : "green"}
                        className="capitalize !mr-0"
                    >
                        {record.offer_type}
                    </Tag>
                    <span className="font-semibold tabular-nums" style={{ fontSize: 13, color: T.GREEN }}>
                        -{formatMoney(record.discount_amount)}
                    </span>
                </div>
            ),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    // A failed fetch must not read as "no offers applied" — show a retry
    // action instead of the empty state.
    if (isError && applications.length === 0 && !isLoading) {
        return (
            <div className="p-6">
                <Empty
                    description={td("Failed to load offers", { source: "en" })}
                    image={Empty.PRESENTED_IMAGE_SIMPLE}
                >
                    <Button size="small" onClick={() => refetch()}>
                        {td("Retry", { source: "en" })}
                    </Button>
                </Empty>
            </div>
        );
    }

    if (applications.length === 0 && !isLoading) {
        return (
            <div className="p-6">
                <Empty
                    description={td("No offers applied to this deal", { source: "en" })}
                    image={Empty.PRESENTED_IMAGE_SIMPLE}
                >
                    <Text type="secondary" className="text-xs">
                        {td("Offers are applied when attaching a property from a project. Use the Properties section to attach properties with offers.", { source: "en" })}
                    </Text>
                </Empty>
            </div>
        );
    }

    return (
        <div className="p-6 space-y-4">
            <div className="rounded-md border border-gray-200 p-3 bg-gray-50">
                <Space size={24} wrap>
                    <div>
                        <Text type="secondary">{td("Final", { source: "en" })}</Text>
                        <div>
                            <Text strong>
                                {formatMoney(insight.finalValue)}
                            </Text>
                        </div>
                    </div>
                    <div>
                        <Text type="secondary">{td("Base", { source: "en" })}</Text>
                        <div>
                            <Text>{formatMoney(insight.baseTotal)}</Text>
                        </div>
                    </div>
                    <div>
                        <Text type="secondary">{td("Discount", { source: "en" })}</Text>
                        <div>
                            <Text type="success">
                                -{formatMoney(insight.discountTotal)}
                            </Text>
                        </div>
                    </div>
                    <div>
                        <Text type="secondary">{td("Calculated", { source: "en" })}</Text>
                        <div>
                            <Text>{formatMoney(insight.calculatedValue)}</Text>
                        </div>
                    </div>
                </Space>
            </div>

            <div className="flex items-center justify-between">
                <Text strong>{td("Applied Offers", { source: "en" })}</Text>
                <Space>
                    <Popconfirm
                        title={td("Remove all applied offers from this deal? You can re-apply offers by re-attaching properties.", { source: "en" })}
                        onConfirm={handleRemoveAll}
                        okText={td("Remove", { source: "en" })}
                        okType="danger"
                        disabled={deal.is_locked}
                    >
                        <Button
                            size="small"
                            danger
                            icon={<DeleteOutlined />}
                            disabled={deal.is_locked}
                            loading={isRemovingAllOffers}
                        >
                            {td("Clear All Offers", { source: "en" })}
                        </Button>
                    </Popconfirm>
                </Space>
            </div>

            <DataTable
                columns={columns}
                dataSource={applications}
                rowKey="id"
                loading={isLoading}
                size="small"
                containerClassName={tableV2 ? "dr-table-v2" : undefined}
                tableLayout={tableV2 ? "fixed" : undefined}
                scroll={tableV2 ? undefined : { x: "max-content" }}
                summary={() => (
                    <Table.Summary.Row>
                        <Table.Summary.Cell index={0} colSpan={tableV2 ? 1 : 4} align="right">
                            <Text strong>{td("Total Discount", { source: "en" })}</Text>
                        </Table.Summary.Cell>
                        <Table.Summary.Cell index={tableV2 ? 1 : 4} align={tableV2 ? "left" : "right"}>
                            <Text strong type="success">
                                -{formatMoney(totalDiscount)}
                            </Text>
                        </Table.Summary.Cell>
                    </Table.Summary.Row>
                )}
            />
        </div>
    );
};

export default DealOffersTab;
