import React, { useState, useCallback } from "react";
import {
    Card,
    Button,
    Select,
    DatePicker,
    Space,
    Tag,
    Modal,
    Input,
    message,
    Row,
    Col,
    Statistic,
} from "antd";
import { usePage } from "@inertiajs/react";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import { motion } from "framer-motion";
import {
    Download,
    DollarSign,
    CheckCircle,
    RotateCcw,
    Filter,
    CalendarDays,
} from "lucide-react";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import {
    useMlmCommissions,
    useBulkMarkCommissionsPaid,
    useRevertCommission,
    useActiveCycle,
} from "@/Features/Mlm/api";
import {
    CommissionStatusBadge,
    LevelBadge,
    MarkCommissionPaid,
} from "@/Features/Mlm/Components";
import type {
    MlmCommission,
    PaginatedResponse,
    MlmCommissionStatus,
    MlmCommissionType,
} from "@/Features/Mlm/types";
import {
    COMMISSION_STATUS_LABELS,
    COMMISSION_TYPE_LABELS,
} from "@/Features/Mlm/types";
import { formatNumber } from "@/lib/utils";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

const { RangePicker } = DatePicker;

interface Props extends PageProps {
    commissions: PaginatedResponse<MlmCommission>;
    summaryStats: {
        total_amount: number;
        pending_amount: number;
        paid_amount: number;
    };
}

const MlmCommissionLedger: React.FC<Props> = ({
    commissions: initialCommissions,
    summaryStats,
}) => {
    const { td } = useTd();
    const { t } = useTranslation();
    // Commissions are denominated in the app's currency (deal, falling back to
    // company) — never a hardcoded symbol, never the package's price currency.
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as { default_currency_symbol?: string };
    const [page, setPage] = useState(1);
    const [filters, setFilters] = useState<Record<string, any>>({});
    const [selectedRows, setSelectedRows] = useState<number[]>([]);
    const [revertModalOpen, setRevertModalOpen] = useState(false);
    const [revertId, setRevertId] = useState<number>(0);
    const [revertReason, setRevertReason] = useState("");
    const [markPaidCommission, setMarkPaidCommission] =
        useState<MlmCommission | null>(null);

    const queryParams: Record<string, any> = { page, per_page: 20, ...filters };

    const { data, isLoading, refetch } = useMlmCommissions(queryParams);
    const commissions: PaginatedResponse<MlmCommission> =
        (data as any) ?? initialCommissions;

    const { data: activeCycleData } = useActiveCycle();
    const activeCycle = (activeCycleData as any)?.data?.cycle ?? null;

    const bulkMarkPaid = useBulkMarkCommissionsPaid(() => {
        message.success(`${selectedRows.length} commissions marked as paid`);
        setSelectedRows([]);
        refetch();
    });

    const revertCommission = useRevertCommission(revertId, () => {
        message.success(td("Commission reverted", { source: "en" }));
        setRevertModalOpen(false);
        setRevertReason("");
        setRevertId(0);
        refetch();
    });

    const handleExport = () => {
        const params = new URLSearchParams(
            Object.entries(filters).reduce(
                (acc, [k, v]) => {
                    if (v != null && v !== "") acc[k] = String(v);
                    return acc;
                },
                {} as Record<string, string>,
            ),
        );
        window.open(
            `/account/mlm/api/commissions/export?${params.toString()}`,
            "_blank",
        );
    };

    const legacyColumns = [
        {
            title: td("Deal", { source: "en" }),
            key: "deal",
            render: (_: any, record: MlmCommission) => (
                <div>
                    <div className="font-medium text-sm">
                        {record.deal?.name ?? `Deal #${record.deal_id}`}
                    </div>
                    {record.deal?.total_value && (
                        <div className="text-xs text-gray-500">
                            Value: {currencySymbol}
                            {record.deal.total_value.toLocaleString()}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: td("Recipient", { source: "en" }),
            key: "agent",
            render: (_: any, record: MlmCommission) => (
                <span className="font-medium">
                    {record?.type === "system"
                        ? "Organization"
                        : (record.agent?.user?.name ?? "—")}
                </span>
            ),
        },
        {
            title: td("Source", { source: "en" }),
            key: "source",
            render: (_: any, record: MlmCommission) => (
                <span className="text-sm text-gray-600">
                    {record.source_agent?.user?.name ?? "—"}
                </span>
            ),
        },
        {
            title: td("Type", { source: "en" }),
            dataIndex: "type",
            key: "type",
            render: (t: MlmCommissionType) => (
                <Tag
                    color={
                        t === "agent"
                            ? "blue"
                            : t === "upline"
                              ? "purple"
                              : "default"
                    }
                >
                    {COMMISSION_TYPE_LABELS[t] ?? t}
                </Tag>
            ),
        },
        {
            title: td("Level", { source: "en" }),
            key: "level",
            render: (_: any, record: MlmCommission) =>
                record.level ? <LevelBadge level={record.level} /> : "—",
        },
        {
            title: td("Amount", { source: "en" }),
            key: "amount",
            align: "right" as const,
            sorter: true,
            render: (_: any, record: MlmCommission) => (
                <div className="text-right">
                    <div className="font-semibold text-green-600">
                        {currencySymbol}
                        {formatNumber(record.amount)}
                    </div>
                    {record.percentage !== null &&
                    record.percentage !== undefined ? (
                        <div className="text-xs text-gray-500">
                            {record.percentage}%
                        </div>
                    ) : (
                        // Fixed-fee package leg: show the money, not a fake 0%.
                        <div className="text-xs text-gray-500">
                            {currencySymbol}
                            {formatNumber(record.amount)}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            render: (s: MlmCommissionStatus) => (
                <CommissionStatusBadge status={s} />
            ),
        },
        {
            title: td("Paid At", { source: "en" }),
            dataIndex: "paid_at",
            key: "paid_at",
            render: (d: string) => formatCompanyDate(d, "—"),
        },
        {
            title: td("Actions", { source: "en" }),
            key: "actions",
            width: 120,
            render: (_: any, record: MlmCommission) => (
                <Space size="small">
                    {record.status === "pending" && (
                        <Button
                            type="text"
                            size="small"
                            icon={
                                <CheckCircle
                                    size={14}
                                    className="text-green-500"
                                />
                            }
                            onClick={() => setMarkPaidCommission(record)}
                        />
                    )}
                    {record.status === "paid" && (
                        <Button
                            type="text"
                            danger
                            size="small"
                            icon={<RotateCcw size={14} />}
                            onClick={() => {
                                setRevertId(record.id);
                                setRevertModalOpen(true);
                            }}
                        />
                    )}
                </Space>
            ),
        },
    ];

    // Five columns that fit without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const columnsV2 = [
        {
            title: td("Deal", { source: "en" }),
            key: "deal",
            width: "24%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: MlmCommission) => (
                <div className="min-w-0">
                    <div className="font-semibold line-clamp-2" style={{ fontSize: 14, color: T.NAVY }}>
                        {record.deal?.name ?? `Deal #${record.deal_id}`}
                    </div>
                    {record.deal?.total_value && (
                        <div className="truncate tabular-nums" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {td("Value", { source: "en" })}: {currencySymbol}
                            {record.deal.total_value.toLocaleString()}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: `${td("Recipient", { source: "en" })} · ${td("Source", { source: "en" })}`,
            key: "agent",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: MlmCommission) => (
                <div className="min-w-0">
                    <div className="truncate font-semibold" style={{ fontSize: 13, color: T.TEXT }}>
                        {record?.type === "system"
                            ? td("Organization", { source: "en" })
                            : (record.agent?.user?.name ?? "—")}
                    </div>
                    {record.source_agent?.user?.name && (
                        <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {td("from", { source: "en" })} {record.source_agent.user.name}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: `${td("Type", { source: "en" })} · ${td("Level", { source: "en" })}`,
            key: "type",
            width: "16%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: MlmCommission) => (
                <div className="flex flex-col items-start gap-1">
                    <Tag
                        className="!mr-0"
                        color={
                            record.type === "agent"
                                ? "blue"
                                : record.type === "upline"
                                  ? "purple"
                                  : "default"
                        }
                    >
                        {COMMISSION_TYPE_LABELS[record.type as MlmCommissionType] ?? record.type}
                    </Tag>
                    {record.level ? <LevelBadge level={record.level} /> : null}
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{td("Amount", { source: "en" })}</span>,
            key: "amount",
            width: "16%",
            sorter: true,
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, record: MlmCommission) => (
                <div className="min-w-0">
                    <div className="font-semibold tabular-nums truncate" style={{ fontSize: 14, color: T.GREEN }}>
                        {currencySymbol}
                        {formatNumber(record.amount)}
                    </div>
                    {record.percentage !== null && record.percentage !== undefined && (
                        <div style={{ fontSize: 12, color: T.TEXT_MUTED }}>{record.percentage}%</div>
                    )}
                </div>
            ),
        },
        {
            title: `${td("Status", { source: "en" })} · ${td("Paid At", { source: "en" })}`,
            key: "status",
            width: "14%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: MlmCommission) => (
                <div className="flex flex-col items-start gap-1">
                    <CommissionStatusBadge status={record.status} />
                    <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {record.paid_at ? formatCompanyDate(record.paid_at, "—") : td("Not paid", { source: "en" })}
                    </span>
                </div>
            ),
        },
        {
            ...(legacyColumns[legacyColumns.length - 1] as any),
            title: <span className="sr-only">{td("Actions", { source: "en" })}</span>,
            width: 80,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "right", padding: "10px 4px" }),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    return (
        <DashboardLayout>
            <PageLayout
                title={t("app.mlm.admin.commission_ledger")}
                breadcrumbs={[
                    { name: t("app.mlm.title"), url: "/account/mlm/dashboard" },
                    { name: t("app.mlm.admin.commission_ledger") },
                ]}
            >
                <div className="max-w-7xl mx-auto space-y-6">
                    {/* Summary Cards */}
                    <Row gutter={[16, 16]} className="mb-6">
                        <Col xs={12} sm={8}>
                            <Card size="small" className="shadow-sm">
                                <Statistic
                                    title={td("Total", { source: "en" })}
                                    value={summaryStats.total_amount}
                                    prefix={currencySymbol}
                                    precision={2}
                                    valueStyle={{ color: "#16a34a" }}
                                />
                            </Card>
                        </Col>
                        <Col xs={12} sm={8}>
                            <Card size="small" className="shadow-sm">
                                <Statistic
                                    title={td("Pending", { source: "en" })}
                                    value={summaryStats.pending_amount}
                                    prefix={currencySymbol}
                                    precision={2}
                                    valueStyle={{ color: "#ea580c" }}
                                />
                            </Card>
                        </Col>
                        <Col xs={12} sm={8}>
                            <Card size="small" className="shadow-sm">
                                <Statistic
                                    title={td("Paid", { source: "en" })}
                                    value={summaryStats.paid_amount}
                                    prefix={currencySymbol}
                                    precision={2}
                                    valueStyle={{ color: "#16a34a" }}
                                />
                            </Card>
                        </Col>
                    </Row>

                    {/* Filters */}
                    <motion.div
                        initial={{ opacity: 0, y: 20 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.3 }}
                        className="mb-4"
                    >
                        <Card size="small" className="shadow-sm">
                            <div className="flex flex-wrap gap-3 items-center">
                                <Filter size={16} className="text-gray-400" />
                                <Select
                                    placeholder={td("Status", { source: "en" })}
                                    allowClear
                                    className="w-36"
                                    options={Object.entries(
                                        COMMISSION_STATUS_LABELS,
                                    ).map(([v, l]) => ({ value: v, label: l }))}
                                    onChange={(v) =>
                                        setFilters((f) => ({
                                            ...f,
                                            status: v,
                                        }))
                                    }
                                />
                                <Select
                                    placeholder={td("Type", { source: "en" })}
                                    allowClear
                                    className="w-36"
                                    options={Object.entries(
                                        COMMISSION_TYPE_LABELS,
                                    ).map(([v, l]) => ({ value: v, label: l }))}
                                    onChange={(v) =>
                                        setFilters((f) => ({
                                            ...f,
                                            type: v,
                                        }))
                                    }
                                />
                                <RangePicker
                                    onChange={(dates) => {
                                        if (dates && dates[0] && dates[1]) {
                                            setFilters((f) => ({
                                                ...f,
                                                date_from:
                                                    dates[0]!.format(
                                                        "YYYY-MM-DD",
                                                    ),
                                                date_to:
                                                    dates[1]!.format(
                                                        "YYYY-MM-DD",
                                                    ),
                                            }));
                                        } else {
                                            setFilters((f) => {
                                                const {
                                                    date_from,
                                                    date_to,
                                                    ...rest
                                                } = f;
                                                return rest;
                                            });
                                        }
                                    }}
                                />
                                {/* {activeCycle && (
                                    <Button
                                        size="small"
                                        icon={<CalendarDays size={14} />}
                                        type={
                                            filters.date_from ===
                                                activeCycle.start_date &&
                                            filters.date_to ===
                                                activeCycle.end_date
                                                ? "primary"
                                                : "default"
                                        }
                                        onClick={() => {
                                            setFilters((f) => ({
                                                ...f,
                                                date_from:
                                                    activeCycle.start_date,
                                                date_to: activeCycle.end_date,
                                            }));
                                            setPage(1);
                                        }}
                                    >
                                        Cycle #{activeCycle.cycle_number}
                                    </Button>
                                )} */}
                                <div className="flex-1" />

                                {selectedRows.length > 0 && (
                                    <Button
                                        type="primary"
                                        icon={<CheckCircle size={14} />}
                                        onClick={() =>
                                            bulkMarkPaid.mutate({
                                                ids: selectedRows,
                                            })
                                        }
                                        loading={bulkMarkPaid.isPending}
                                    >
                                        Mark {selectedRows.length} Paid
                                    </Button>
                                )}

                                <Button
                                    icon={<Download size={14} />}
                                    onClick={handleExport}
                                >
                                    {td("Export CSV", { source: "en" })}
                                </Button>
                            </div>
                        </Card>
                    </motion.div>

                    {/* Table */}
                    <motion.div
                        initial={{ opacity: 0, y: 20 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.4, delay: 0.1 }}
                    >
                        <Card className="shadow-sm">
                            <DataTable
                                columns={columns}
                                dataSource={commissions?.data ?? []}
                                containerClassName={tableV2 ? "dr-table-v2" : undefined}
                                tableLayout={tableV2 ? "fixed" : undefined}
                                stickyActionsColumn={!tableV2}
                                rowKey="id"
                                loading={isLoading}
                                size="middle"
                                rowSelection={{
                                    selectedRowKeys: selectedRows,
                                    onChange: (keys) =>
                                        setSelectedRows(keys as number[]),
                                    getCheckboxProps: (record) => ({
                                        disabled: record.status !== "pending",
                                    }),
                                }}
                                paginationData={{
                                    current_page: commissions?.current_page ?? 1,
                                    last_page: Math.ceil((commissions?.total ?? 0) / (commissions?.per_page ?? 20)),
                                    per_page: commissions?.per_page ?? 20,
                                    total: commissions?.total ?? 0,
                                    from: null,
                                    to: null,
                                }}
                                onPageChange={(p) => setPage(p)}
                                scroll={{ y: "calc(100vh - 420px)" }}
                            />
                        </Card>
                    </motion.div>

                    {/* Mark Paid Modal */}
                    <MarkCommissionPaid
                        open={!!markPaidCommission}
                        onClose={() => setMarkPaidCommission(null)}
                        commission={markPaidCommission}
                        handleSuccessCallback={() => {
                            message.success(td("Commission marked as paid", { source: "en" }));
                            refetch();
                        }}
                    />

                    {/* Revert Modal */}
                    <Modal
                        title={td("Revert Commission", { source: "en" })}
                        open={revertModalOpen}
                        onOk={() =>
                            revertCommission.mutate({ reason: revertReason })
                        }
                        onCancel={() => {
                            setRevertModalOpen(false);
                            setRevertReason("");
                            setRevertId(0);
                        }}
                        confirmLoading={revertCommission.isPending}
                        okText={td("Revert", { source: "en" })}
                        okType="danger"
                    >
                        <div className="mt-4">
                            <label className="block text-sm font-medium text-gray-700 mb-2">
                                {td("Reason for reversal", { source: "en" })}
                            </label>
                            <Input.TextArea
                                rows={3}
                                value={revertReason}
                                onChange={(e) =>
                                    setRevertReason(e.target.value)
                                }
                                placeholder={td("e.g. Deal was cancelled, duplicate commission...", { source: "en" })}
                            />
                        </div>
                    </Modal>
                </div>
            </PageLayout>
        </DashboardLayout>
    );
};

export default MlmCommissionLedger;
