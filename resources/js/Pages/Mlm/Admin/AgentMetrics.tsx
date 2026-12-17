import React, { useState } from "react";
import {
    Card,
    Tag,
    Input,
    Select,
    Progress,
    Button,
    Modal,
    message,
} from "antd";
import { motion } from "framer-motion";
import { BarChart3, Search, ShieldCheck } from "lucide-react";
import { router } from "@inertiajs/react";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import {
    useAgentMetrics,
    useAssignAgentLevel,
    useMlmLevels,
} from "@/Features/Mlm/api";
import { LevelBadge, ProgressToNextLevel } from "@/Features/Mlm/Components";
import type {
    AgentMetricWithProgress,
    MlmLevel,
    PaginatedResponse,
} from "@/Features/Mlm/types";
import { usePage } from "@inertiajs/react";
import { formatNumber } from "@/lib/utils";
import { DataTable } from "@/Components/DataTable";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props extends PageProps {
    metrics: PaginatedResponse<AgentMetricWithProgress>;
}

const MlmAgentMetrics: React.FC<Props> = ({ metrics: initialMetrics }) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState("");
    const [levelFilter, setLevelFilter] = useState<string | undefined>();
    const [assignModalOpen, setAssignModalOpen] = useState(false);
    const [selectedLevelId, setSelectedLevelId] = useState<
        number | undefined
    >();
    const [selectedAgent, setSelectedAgent] =
        useState<AgentMetricWithProgress | null>(null);

    const { data, isLoading, refetch } = useAgentMetrics({
        page,
        per_page: 20,
        ...(search ? { search } : {}),
        ...(levelFilter ? { level: levelFilter } : {}),
    });

    const { data: levelsData } = useMlmLevels();

    const levels: MlmLevel[] =
        (levelsData as any)?.data?.data ?? (levelsData as any)?.data ?? [];

    const assignLevel = useAssignAgentLevel(
        selectedAgent?.agent_id ?? 0,
        () => {
            setAssignModalOpen(false);
            setSelectedAgent(null);
            setSelectedLevelId(undefined);
            refetch();
        },
    );

    const metrics: PaginatedResponse<AgentMetricWithProgress> =
        (data as any) ?? initialMetrics;

    const openAssignModal = (record: AgentMetricWithProgress) => {
        setSelectedAgent(record);
        setSelectedLevelId(record.current_level?.id);
        setAssignModalOpen(true);
    };

    const handleAssignLevel = () => {
        if (!selectedAgent || !selectedLevelId) {
            message.warning(td("Please select a level first.", { source: "en" }));
            return;
        }

        assignLevel.mutate({ level_id: selectedLevelId });
    };

    const legacyColumns = [
        {
            title: td("Agent", { source: "en" }),
            key: "agent",
            render: (_: any, record: AgentMetricWithProgress) => (
                <div className="flex items-center gap-2">
                    <div className="w-8 h-8 rounded-full bg-blue-100 flex items-center justify-center text-blue-600 text-xs font-semibold">
                        {record.agent?.user?.name?.charAt(0) ?? "?"}
                    </div>
                    <div>
                        <button
                            type="button"
                            className="font-medium text-sm text-indigo-600 hover:text-indigo-800 hover:underline cursor-pointer bg-transparent border-0 p-0 text-left"
                            onClick={() =>
                                router.visit(
                                    `/account/mlm/agents/${record.agent_id}/dashboard`,
                                )
                            }
                        >
                            {record.agent?.user?.name ?? "Unknown"}
                        </button>
                        <div className="text-xs text-gray-500">
                            {record.agent?.user?.email}
                        </div>
                    </div>
                </div>
            ),
        },
        {
            title: td("Current Level", { source: "en" }),
            key: "level",
            render: (_: any, record: AgentMetricWithProgress) =>
                record.current_level ? (
                    <LevelBadge level={record.current_level} />
                ) : (
                    <Tag>{td("Unranked", { source: "en" })}</Tag>
                ),
        },
        {
            title: td("Individual Sales", { source: "en" }),
            dataIndex: "nsa",
            key: "nsa",
            align: "right" as const,
            render: (val: number) => formatNumber(val ?? 0),
        },
        {
            title: td("Team Sales", { source: "en" }),
            dataIndex: "nsd",
            key: "nsd",
            align: "right" as const,
            render: (val: number) => formatNumber(val ?? 0),
        },
        {
            title: td("Individual Revenue", { source: "en" }),
            dataIndex: "vsa",
            key: "vsa",
            align: "right" as const,
            render: (val: number) => `${currencySymbol}${formatNumber(val ?? 0)}`,
        },
        {
            title: td("Team Revenue", { source: "en" }),
            dataIndex: "vsd",
            key: "vsd",
            align: "right" as const,
            render: (val: number) => `${currencySymbol}${formatNumber(val ?? 0)}`,
        },
        {
            title: td("Progress to Next", { source: "en" }),
            key: "progress",
            width: 200,
            render: (_: any, record: AgentMetricWithProgress) =>
                record.next_level ? (
                    <div>
                        <div className="flex items-center justify-between mb-1">
                            <span className="text-xs text-gray-500">
                                → {td(record.next_level.name, { source: "en" })}
                            </span>
                            <span className="text-xs font-medium">
                                {record.progress_percentage ?? 0}%
                            </span>
                        </div>
                        <Progress
                            percent={record.progress_percentage ?? 0}
                            showInfo={false}
                            size="small"
                            strokeColor={
                                (record.progress_percentage ?? 0) >= 100
                                    ? "#16a34a"
                                    : "#6366f1"
                            }
                        />
                    </div>
                ) : (
                    <Tag color="gold">{td("Max Level", { source: "en" })}</Tag>
                ),
        },
        {
            title: td("Actions", { source: "en" }),
            key: "actions",
            width: 140,
            render: (_: any, record: AgentMetricWithProgress) => (
                <Button
                    type="default"
                    size="small"
                    icon={<ShieldCheck size={14} />}
                    onClick={() => openAssignModal(record)}
                >
                    {td("Assign Level", { source: "en" })}
                </Button>
            ),
        },
    ];

    // Four columns that fit without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const columnsV2 = [
        {
            title: `${td("Agent", { source: "en" })} · ${td("Current Level", { source: "en" })}`,
            key: "agent",
            width: "30%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: AgentMetricWithProgress) => (
                <div className="min-w-0">
                    <button
                        type="button"
                        className="block max-w-full truncate font-semibold bg-transparent border-0 p-0 text-left cursor-pointer hover:underline"
                        style={{ fontSize: 14, color: T.NAVY }}
                        onClick={() =>
                            router.visit(`/account/mlm/agents/${record.agent_id}/dashboard`)
                        }
                    >
                        {record.agent?.user?.name ?? "Unknown"}
                    </button>
                    <div className="mt-0.5">
                        {record.current_level ? (
                            <LevelBadge level={record.current_level} />
                        ) : (
                            <Tag className="!mr-0">{td("Unranked", { source: "en" })}</Tag>
                        )}
                    </div>
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{`${td("Sales", { source: "en" })} · ${td("Team", { source: "en" })}`}</span>,
            key: "sales",
            width: "16%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, record: AgentMetricWithProgress) => (
                <div className="tabular-nums">
                    <div className="font-semibold" style={{ fontSize: 14, color: T.TEXT }}>
                        {formatNumber(record.nsa ?? 0)}
                    </div>
                    <div style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {formatNumber(record.nsd ?? 0)} {td("team", { source: "en" })}
                    </div>
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{`${td("Revenue", { source: "en" })} · ${td("Team", { source: "en" })}`}</span>,
            key: "revenue",
            width: "20%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, record: AgentMetricWithProgress) => (
                <div className="tabular-nums min-w-0">
                    <div className="font-semibold truncate" style={{ fontSize: 14, color: T.TEXT }}>
                        {currencySymbol}
                        {formatNumber(record.vsa ?? 0)}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {currencySymbol}
                        {formatNumber(record.vsd ?? 0)} {td("team", { source: "en" })}
                    </div>
                </div>
            ),
        },
        {
            ...(legacyColumns[6] as any),
            title: td("Progress to Next", { source: "en" }),
            width: "20%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
        },
        {
            ...(legacyColumns[7] as any),
            title: <span className="sr-only">{td("Actions", { source: "en" })}</span>,
            width: 140,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "right" }),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    const expandedRowRender = (record: AgentMetricWithProgress) =>
        record.criteria_progress?.length ? (
            <div className="px-4 py-2">
                <ProgressToNextLevel
                    currentLevel={record.current_level ?? null}
                    nextLevel={record.next_level ?? null}
                    overallProgress={record.progress_percentage ?? 0}
                    criteriaProgress={record.criteria_progress ?? []}
                    compact
                />
            </div>
        ) : (
            <div className="px-4 py-2 text-sm text-gray-500">
                {td("No criteria progress data", { source: "en" })}
            </div>
        );

    return (
        <DashboardLayout>
            <PageLayout
                title={t("app.mlm.admin.agent_metrics")}
                breadcrumbs={[
                    { name: t("app.mlm.title"), url: "/account/mlm/dashboard" },
                    { name: t("app.mlm.admin.agent_metrics") },
                ]}
            >
                <div className="max-w-7xl mx-auto space-y-6">
                    <motion.div
                        initial={{ opacity: 0, y: 20 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.4 }}
                    >
                        <Card
                            title={
                                <div className="flex items-center gap-2">
                                    <BarChart3
                                        size={18}
                                        className="text-indigo-500"
                                    />
                                    <span className="font-semibold">
                                        {td("Agent Performance Metrics", { source: "en" })}
                                    </span>
                                </div>
                            }
                            className="shadow-sm"
                        >
                            {/* Search / Filters */}
                            <div className="flex flex-wrap gap-3 mb-4">
                                <Input
                                    prefix={<Search size={14} />}
                                    placeholder={td("Search agent...", { source: "en" })}
                                    className="w-64"
                                    allowClear
                                    value={search}
                                    onChange={(e) => {
                                        setSearch(e.target.value);
                                        setPage(1);
                                    }}
                                />
                            </div>

                            <DataTable
                                columns={columns}
                                dataSource={metrics?.data ?? []}
                                containerClassName={tableV2 ? "dr-table-v2" : undefined}
                                tableLayout={tableV2 ? "fixed" : undefined}
                                stickyActionsColumn={!tableV2}
                                rowKey="id"
                                loading={isLoading}
                                size="middle"
                                expandable={{
                                    expandedRowRender,
                                    rowExpandable: (record) =>
                                        !!record.criteria_progress?.length,
                                }}
                                paginationData={{
                                    current_page: metrics?.current_page ?? 1,
                                    last_page: Math.ceil((metrics?.total ?? 0) / (metrics?.per_page ?? 20)),
                                    per_page: metrics?.per_page ?? 20,
                                    total: metrics?.total ?? 0,
                                    from: null,
                                    to: null,
                                }}
                                onPageChange={(p) => setPage(p)}
                                emptyState={{ description: "No agent metrics found" }}
                                scroll={{ y: "calc(100vh - 420px)" }}
                            />
                        </Card>
                    </motion.div>
                </div>

                <Modal
                    title={td("Manual Agent Level Assignment", { source: "en" })}
                    open={assignModalOpen}
                    onCancel={() => {
                        setAssignModalOpen(false);
                        setSelectedAgent(null);
                        setSelectedLevelId(undefined);
                    }}
                    onOk={handleAssignLevel}
                    okText={td("Assign", { source: "en" })}
                    okButtonProps={{
                        loading: assignLevel.isPending,
                        disabled: !selectedLevelId,
                    }}
                    destroyOnClose
                >
                    <div className="space-y-3">
                        <div className="text-sm text-gray-600">
                            {td("Agent:", { source: "en" })}{" "}
                            <strong>
                                {selectedAgent?.agent?.user?.name ?? "Unknown"}
                            </strong>
                        </div>
                        <div className="text-sm text-gray-600">
                            {td("Current Level:", { source: "en" })}{" "}
                            <strong>
                                {td(selectedAgent?.current_level?.name ??
                                    "Unranked", { source: "en" })}
                            </strong>
                        </div>

                        <Select
                            className="w-full"
                            placeholder={td("Select a level", { source: "en" })}
                            value={selectedLevelId}
                            onChange={(val) => setSelectedLevelId(val)}
                            options={levels.map((level) => ({
                                value: level.id,
                                label: `${level.name} (Rank #${level.rank})${level.is_hidden ? " (Hidden)" : ""}`,
                            }))}
                        />

                        <div className="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded p-2">
                            {td("This creates a manual level history entry immediately and will affect future commission distribution.", { source: "en" })}
                        </div>
                    </div>
                </Modal>
            </PageLayout>
        </DashboardLayout>
    );
};

export default MlmAgentMetrics;
