import { useState, useMemo } from "react";
import { Deal } from "@/Types/api/deals";
import { Empty } from "antd";
import { ClockCircleOutlined } from "@ant-design/icons";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import dayjs from "dayjs";
import { formatCompanyDate, formatCompanyTime } from "@/lib/companyDateTime";
import UserIndicator from "@/Components/UserIndicator";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { usePage } from "@inertiajs/react";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props {
    deal: Deal;
    histories: any[];
}

const HISTORY_PAGE_SIZE = 15;

export default function HistoryTab({ deal, histories }: Props) {
    const { td } = useTd();
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.tab-tables-v2"] === true;
    const [page, setPage] = useState(1);

    const pagedHistories = useMemo(
        () => histories.slice((page - 1) * HISTORY_PAGE_SIZE, page * HISTORY_PAGE_SIZE),
        [histories, page],
    );

    const paginationMeta: LaravelPaginationMeta | null = histories.length > HISTORY_PAGE_SIZE ? {
        current_page: page,
        last_page: Math.ceil(histories.length / HISTORY_PAGE_SIZE),
        per_page: HISTORY_PAGE_SIZE,
        total: histories.length,
        from: (page - 1) * HISTORY_PAGE_SIZE + 1,
        to: Math.min(page * HISTORY_PAGE_SIZE, histories.length),
    } : null;

    const legacyColumns = [
        {
            title: td("Activity", { source: "en" }),
            dataIndex: "event_type",
            key: "event_type",
            width: "50%",
            render: (event_type: string) => (
                <div className="text-sm text-gray-900 capitalize">
                    {event_type.split("-").join(" ")}
                </div>
            ),
        },
        {
            title: td("User", { source: "en" }),
            dataIndex: "added_by",
            key: "added_by",
            width: "25%",
            render: (addedBy: any) => (
                <UserIndicator
                    data={{
                        image_url: addedBy?.image,
                        name: addedBy?.name || "System",
                    }}
                    size="xs"
                />
            ),
        },
        {
            title: td("Date & Time", { source: "en" }),
            dataIndex: "created_at",
            key: "created_at",
            width: "25%",
            render: (date: string) => (
                <div className="flex items-center space-x-2 text-sm text-gray-600">
                    <ClockCircleOutlined className="text-gray-400" />
                    <div>
                        <div>{formatCompanyDate(date)}</div>
                        <div className="text-xs">
                            {formatCompanyTime(date)}
                        </div>
                    </div>
                </div>
            ),
        },
    ];

    // Two columns that fit without sideways scrolling (crm.tab-tables-v2).
    const columnsV2 = [
        {
            title: td("Activity", { source: "en" }),
            dataIndex: "event_type",
            key: "event_type",
            width: "55%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (event_type: string) => (
                <div className="capitalize line-clamp-2" style={{ fontSize: 14, color: T.NAVY }}>
                    {event_type.split("-").join(" ")}
                </div>
            ),
        },
        {
            title: `${td("User", { source: "en" })} · ${td("Date & Time", { source: "en" })}`,
            dataIndex: "created_at",
            key: "created_at",
            width: "45%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (date: string, record: any) => (
                <div className="min-w-0">
                    <UserIndicator
                        data={{
                            image_url: record.added_by?.image,
                            name: record.added_by?.name || "System",
                        }}
                        size="xs"
                    />
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {formatCompanyDate(date)} · {formatCompanyTime(date)}
                    </div>
                </div>
            ),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    if (histories.length === 0) {
        return (
            <div className="p-8">
                <Empty description={td("No history found", { source: "en" })} />
            </div>
        );
    }

    return (
        <div className="p-6">
            <DataTable
                columns={columns}
                dataSource={pagedHistories}
                containerClassName={tableV2 ? "dr-table-v2" : undefined}
                tableLayout={tableV2 ? "fixed" : undefined}
                rowKey="id"
                size="small"
                scroll={tableV2 ? undefined : { x: "max-content" }}
                paginationData={paginationMeta}
                onPageChange={setPage}
            />
        </div>
    );
}
