import React from "react";
import {
    Card,
    Col,
    Row,
    Tag,
    Empty,
    Spin,
    Descriptions,
    Divider,
    Progress,
    Skeleton,
} from "antd";
import { usePage } from "@inertiajs/react";
import { DataTable } from "@/Components/DataTable";
import { motion } from "framer-motion";
import { Award, TrendingUp, History } from "lucide-react";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import { useMyLevel } from "@/Features/Mlm/api";
import {
    LevelBadge,
    ProgressToNextLevel,
    EnrollmentStatusCard,
    CycleMetricsDisplay,
} from "@/Features/Mlm/Components";
import { MLM_METRIC_LABELS } from "@/Features/Mlm/types";
import type {
    MlmLevel,
    MlmLevelCriterion,
    AgentLevelHistory,
    CriterionProgress,
    EnrollmentStatus,
    LevelData,
} from "@/Features/Mlm/types";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props extends PageProps {
    levelData: LevelData;
}

const MyLevel: React.FC<Props> = ({ levelData: initialData }) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const { data, isLoading } = useMyLevel();
    const levelData: LevelData = (data as any)?.data ?? initialData;

    const legacyColumns = [
        {
            title: td("Level", { source: "en" }),
            key: "level",
            render: (_: any, r: AgentLevelHistory) =>
                r.level ? <LevelBadge level={r.level} /> : "—",
        },
        {
            title: td("Method", { source: "en" }),
            key: "method",
            render: (_: any, r: AgentLevelHistory) => (
                <Tag color={r.system_assigned ? "blue" : "gold"}>
                    {r.system_assigned ? "Automatic" : "Manual"}
                </Tag>
            ),
        },
        {
            title: td("Trigger Deal", { source: "en" }),
            key: "deal",
            render: (_: any, r: AgentLevelHistory) =>
                r.trigger_deal ? (
                    <span className="text-sm">
                        {r.trigger_deal.name} ({currencySymbol}
                        {r.trigger_deal.value?.toLocaleString()})
                    </span>
                ) : (
                    "—"
                ),
        },
        {
            title: td("Date", { source: "en" }),
            dataIndex: "assigned_at",
            key: "assigned_at",
            render: (d: string) => formatCompanyDate(d, "—"),
        },
    ];

    // Three columns without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const columnsV2 = [
        {
            title: td("Level", { source: "en" }),
            key: "level",
            width: "28%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, r: AgentLevelHistory) =>
                r.level ? <LevelBadge level={r.level} /> : "—",
        },
        {
            title: `${td("Method", { source: "en" })} · ${td("Trigger Deal", { source: "en" })}`,
            key: "method",
            width: "44%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, r: AgentLevelHistory) => (
                <div className="flex flex-col items-start gap-1 min-w-0">
                    <Tag className="!mr-0" color={r.system_assigned ? "blue" : "gold"}>
                        {td(r.system_assigned ? "Automatic" : "Manual", { source: "en" })}
                    </Tag>
                    {r.trigger_deal && (
                        <span className="line-clamp-2" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {r.trigger_deal.name} ({currencySymbol}
                            {r.trigger_deal.value?.toLocaleString()})
                        </span>
                    )}
                </div>
            ),
        },
        {
            title: td("Date", { source: "en" }),
            dataIndex: "assigned_at",
            key: "assigned_at",
            width: "28%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (d: string) => (
                <span style={{ fontSize: 13, color: T.TEXT_MUTED }}>{formatCompanyDate(d, "—")}</span>
            ),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    return (
        <DashboardLayout>
            <PageLayout
                title={t("app.mlm.agent.level")}
                breadcrumbs={[
                    { name: t("app.mlm.title"), url: "/account/mlm/agent/dashboard" },
                    { name: t("app.mlm.agent.level") },
                ]}
            >
                <div className="max-w-7xl mx-auto space-y-6">
                    <Skeleton
                        loading={isLoading && !levelData}
                        active
                        paragraph={{ rows: 6 }}
                    >
                        {/* Enrollment Status */}
                        {(levelData?.enrollment || levelData?.active_cycle) && (
                            <motion.div
                                initial={{ opacity: 0, y: 10 }}
                                animate={{ opacity: 1, y: 0 }}
                                transition={{ duration: 0.3 }}
                                className="mb-4"
                            >
                                <EnrollmentStatusCard
                                    enrollment={levelData?.enrollment ?? null}
                                    activeCycle={
                                        levelData?.active_cycle ?? null
                                    }
                                />
                            </motion.div>
                        )}

                        <Row gutter={[16, 16]}>
                            {/* Current Level Card */}
                            <Col xs={24} lg={10}>
                                <motion.div
                                    initial={{ opacity: 0, y: 20 }}
                                    animate={{ opacity: 1, y: 0 }}
                                    transition={{ duration: 0.4 }}
                                >
                                    <Card className="shadow-sm h-full">
                                        <div className="text-center mb-6">
                                            <div className="w-20 h-20 mx-auto rounded-2xl bg-gradient-to-br from-indigo-500 to-purple-600 flex items-center justify-center text-white mb-4">
                                                <Award size={36} />
                                            </div>
                                            <div className="text-sm text-gray-500 mb-2">
                                                {td("Current Level", { source: "en" })}
                                            </div>
                                            {levelData?.current_level ? (
                                                <LevelBadge
                                                    level={
                                                        levelData.current_level
                                                    }
                                                    showPercentage
                                                />
                                            ) : (
                                                <Tag className="text-lg">
                                                    {td("Unranked", { source: "en" })}
                                                </Tag>
                                            )}
                                        </div>

                                        <Divider />

                                        <CycleMetricsDisplay
                                            cycleMetrics={
                                                levelData?.cycle_metrics ?? null
                                            }
                                            allTimeMetrics={
                                                levelData?.all_time_metrics ??
                                                null
                                            }
                                            showToggle
                                            compact
                                        />
                                    </Card>
                                </motion.div>
                            </Col>

                            {/* Progress to Next Level */}
                            <Col xs={24} lg={14}>
                                <motion.div
                                    initial={{ opacity: 0, y: 20 }}
                                    animate={{ opacity: 1, y: 0 }}
                                    transition={{ duration: 0.4, delay: 0.1 }}
                                >
                                    <Card
                                        title={
                                            <div className="flex items-center gap-2">
                                                <TrendingUp
                                                    size={18}
                                                    className="text-green-500"
                                                />
                                                <span className="font-semibold">
                                                    {td("Progress to Next Level", { source: "en" })}
                                                </span>
                                                {levelData?.cycle_metrics && (
                                                    <Tag
                                                        color="blue"
                                                        className="ml-2 text-xs"
                                                    >
                                                        {td("Current Cycle", { source: "en" })}
                                                    </Tag>
                                                )}
                                            </div>
                                        }
                                        className="shadow-sm h-full"
                                    >
                                        {levelData?.next_level &&
                                        levelData?.criteria_progress?.length ? (
                                            <div>
                                                <div className="mb-4 flex items-center justify-between">
                                                    <span className="text-sm text-gray-500">
                                                        {td("Next:", { source: "en" })}{" "}
                                                        <strong>
                                                            {
                                                                td(levelData
                                                                    .next_level
                                                                    .name, { source: "en" })
                                                            }
                                                        </strong>
                                                    </span>
                                                    <Tag color="blue">
                                                        {
                                                            levelData.next_level
                                                                .commission_percentage
                                                        }
                                                        % commission
                                                    </Tag>
                                                </div>
                                                <ProgressToNextLevel
                                                    currentLevel={
                                                        levelData.current_level
                                                    }
                                                    nextLevel={
                                                        levelData.next_level
                                                    }
                                                    overallProgress={
                                                        (levelData.criteria_progress?.reduce(
                                                            (sum, c) =>
                                                                sum +
                                                                (c.percentage ??
                                                                    0),
                                                            0,
                                                        ) ?? 0) /
                                                        (levelData
                                                            .criteria_progress
                                                            ?.length || 1)
                                                    }
                                                    criteriaProgress={
                                                        levelData.criteria_progress
                                                    }
                                                />
                                            </div>
                                        ) : (
                                            <Empty
                                                description={
                                                    levelData?.current_level
                                                        ? "You've reached the highest level! Congratulations!"
                                                        : "Complete criteria to earn your first level."
                                                }
                                            />
                                        )}
                                    </Card>
                                </motion.div>
                            </Col>
                        </Row>

                        {/* Level History */}
                        <motion.div
                            initial={{ opacity: 0, y: 20 }}
                            animate={{ opacity: 1, y: 0 }}
                            transition={{ duration: 0.4, delay: 0.2 }}
                            className="mt-6"
                        >
                            <Card
                                title={
                                    <div className="flex items-center gap-2">
                                        <History
                                            size={18}
                                            className="text-indigo-500"
                                        />
                                        <span className="font-semibold">
                                            {td("My Level History", { source: "en" })}
                                        </span>
                                    </div>
                                }
                                className="shadow-sm"
                            >
                                <DataTable
                                    columns={columns}
                                    dataSource={levelData?.level_history ?? []}
                                    containerClassName={tableV2 ? "dr-table-v2" : undefined}
                                    tableLayout={tableV2 ? "fixed" : undefined}
                                    rowKey="id"
                                    size="small"
                                    scroll={tableV2 ? undefined : { y: "calc(100vh - 520px)" }}
                                    emptyState={{ description: "No level changes yet" }}
                                />
                            </Card>
                        </motion.div>
                    </Skeleton>
                </div>
            </PageLayout>
        </DashboardLayout>
    );
};

export default MyLevel;
