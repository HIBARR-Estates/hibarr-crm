import React from "react";
import {
    Card,
    Col,
    Row,
    Tag,
    Statistic,
    Empty,
    Spin,
    Skeleton,
} from "antd";
import { DataTable } from "@/Components/DataTable";
import { motion } from "framer-motion";
import {
    Users,
    DollarSign,
    TrendingUp,
    Award,
    ArrowUpRight,
    Clock,
    CalendarDays,
} from "lucide-react";
import {
    AreaChart,
    Area,
    XAxis,
    YAxis,
    CartesianGrid,
    Tooltip,
    ResponsiveContainer,
} from "recharts";
import { usePage } from "@inertiajs/react";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import { useMlmAdminDashboard, useActiveCycle } from "@/Features/Mlm/api";
import { LevelBadge, CycleStatusBadge } from "@/Features/Mlm/Components";
import type {
    MlmAdminDashboardStats,
    ActiveCycleSummary,
} from "@/Features/Mlm/types";
import { formatNumber } from "@/lib/utils";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props extends PageProps {
    stats: MlmAdminDashboardStats;
}

const statCards = (stats: MlmAdminDashboardStats, currencySymbol: string) => [
    {
        title: "Total Agents",
        value: stats.total_agents,
        icon: <Users size={22} />,
        color: "from-blue-500 to-blue-600",
        iconBg: "bg-blue-100 text-blue-600",
    },
    {
        title: "Deals Won",
        value: stats.total_deals_won,
        icon: <TrendingUp size={22} />,
        color: "from-green-500 to-green-600",
        iconBg: "bg-green-100 text-green-600",
    },
    {
        title: "Commissions Paid",
        value: stats.total_commissions_paid,
        prefix: currencySymbol,
        icon: <DollarSign size={22} />,
        color: "from-purple-500 to-purple-600",
        iconBg: "bg-purple-100 text-purple-600",
    },
    {
        title: "Pending Payouts",
        value: stats.pending_commissions,
        prefix: currencySymbol,
        icon: <Clock size={22} />,
        color: "from-orange-500 to-orange-600",
        iconBg: "bg-orange-100 text-orange-600",
    },
];

const MlmAdminDashboard: React.FC<Props> = ({ stats: initialStats }) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const { data, isLoading } = useMlmAdminDashboard();
    const stats: MlmAdminDashboardStats = (data as any) ?? initialStats;

    const { data: activeCycleData } = useActiveCycle();
    const cycleSummary: ActiveCycleSummary | null =
        (activeCycleData as any)?.data ?? null;

    const cards = statCards(stats, currencySymbol);

    const legacyTopAgentColumns = [
        {
            title: td("Agent", { source: "en" }),
            dataIndex: ["user", "name"],
            key: "name",

            render: (_: any, record: any) => (
                <span className="font-medium">
                    {record.agent?.user?.name ?? "—"}
                </span>
            ),
        },
        {
            title: td("Level", { source: "en" }),
            key: "level",
            render: (_: any, record: any) =>
                record?.agent?.current_level_history?.level ? (
                    <LevelBadge
                        level={record.agent.current_level_history.level}
                    />
                ) : (
                    <Tag>{td("Unranked", { source: "en" })}</Tag>
                ),
        },
        {
            title: td("Deals", { source: "en" }),
            dataIndex: "deals_count",
            key: "deals_count",
            align: "right" as const,
            render: (val: number) => <span>{formatNumber(+val)}</span>,
        },
        {
            title: td("Total Earned", { source: "en" }),
            dataIndex: "total_earned",
            key: "total_earned",
            align: "right" as const,
            render: (val: number) => (
                <span className="font-semibold text-green-600">
                    {currencySymbol}
                    {formatNumber(+val)}
                </span>
            ),
        },
    ];

    // Three columns that fit without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const topAgentColumnsV2 = [
        {
            title: `${td("Agent", { source: "en" })} · ${td("Level", { source: "en" })}`,
            key: "name",
            width: "46%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: any) => (
                <div className="min-w-0">
                    <div className="truncate font-semibold" style={{ fontSize: 14, color: T.NAVY }}>
                        {record.agent?.user?.name ?? "—"}
                    </div>
                    <div className="mt-0.5">
                        {record?.agent?.current_level_history?.level ? (
                            <LevelBadge level={record.agent.current_level_history.level} />
                        ) : (
                            <Tag className="!mr-0">{td("Unranked", { source: "en" })}</Tag>
                        )}
                    </div>
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{td("Deals", { source: "en" })}</span>,
            key: "deals_count",
            width: "22%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, record: any) => (
                <span className="tabular-nums" style={{ fontSize: 14, color: T.TEXT }}>
                    {formatNumber(+record.deals_count)}
                </span>
            ),
        },
        {
            title: <span className="flex justify-end">{td("Total Earned", { source: "en" })}</span>,
            key: "total_earned",
            width: "32%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, record: any) => (
                <span className="font-semibold tabular-nums" style={{ fontSize: 14, color: T.GREEN }}>
                    {currencySymbol}
                    {formatNumber(+record.total_earned)}
                </span>
            ),
        },
    ];

    const topAgentColumns = tableV2 ? topAgentColumnsV2 : legacyTopAgentColumns;

    const promotionColumns = [
        {
            title: td("Agent", { source: "en" }),
            key: "agent",
            render: (_: any, record: any) => (
                <span className="font-medium">
                    {record.agent?.user?.name ?? "—"}
                </span>
            ),
        },
        {
            title: td("New Level", { source: "en" }),
            key: "level",
            render: (_: any, record: any) =>
                record.level ? <LevelBadge level={record.level} /> : "—",
        },
        {
            title: td("Date", { source: "en" }),
            dataIndex: "assigned_at",
            key: "assigned_at",
            render: (d: string) => formatCompanyDate(d, "—"),
        },
        {
            title: td("Method", { source: "en" }),
            key: "method",
            render: (_: any, record: any) => (
                <Tag color={record.system_assigned ? "blue" : "gold"}>
                    {record.system_assigned ? "Automatic" : "Manual"}
                </Tag>
            ),
        },
    ];

    return (
        <DashboardLayout>
            <PageLayout
                title={t("app.mlm.admin.dashboard")}
                breadcrumbs={[
                    { name: t("app.mlm.title"), url: "/account/mlm/dashboard" },
                    { name: t("app.menu.dashboard") },
                ]}
            >
                <div className="max-w-7xl mx-auto space-y-6">
                    <Skeleton
                        loading={isLoading && !stats}
                        active
                        paragraph={{ rows: 4 }}
                    >
                        {/* Stat Cards */}
                        <Row gutter={[16, 16]} className="mb-6">
                            {cards.map((card, idx) => (
                                <Col xs={24} sm={12} lg={6} key={card.title}>
                                    <motion.div
                                        initial={{ opacity: 0, y: 20 }}
                                        animate={{ opacity: 1, y: 0 }}
                                        transition={{
                                            duration: 0.4,
                                            delay: idx * 0.1,
                                        }}
                                    >
                                        <Card
                                            className="shadow-sm hover:shadow-md transition-shadow border-0"
                                            bodyStyle={{ padding: "20px 24px" }}
                                        >
                                            <div className="flex items-center justify-between">
                                                <div>
                                                    <div className="text-xs text-gray-500 uppercase tracking-wider mb-1">
                                                        {card.title}
                                                    </div>
                                                    <div className="text-2xl font-bold text-gray-900">
                                                        {card.prefix}
                                                        {typeof card.value ===
                                                        "number"
                                                            ? formatNumber(
                                                                  card.value,
                                                              )
                                                            : card.value}
                                                    </div>
                                                </div>
                                                <div
                                                    className={`w-12 h-12 rounded-xl flex items-center justify-center ${card.iconBg}`}
                                                >
                                                    {card.icon}
                                                </div>
                                            </div>
                                        </Card>
                                    </motion.div>
                                </Col>
                            ))}
                        </Row>

                        {/* Active Cycle Summary Bar */}
                        {cycleSummary?.cycle && (
                            <motion.div
                                initial={{ opacity: 0, y: 10 }}
                                animate={{ opacity: 1, y: 0 }}
                                transition={{ duration: 0.3, delay: 0.35 }}
                                className="mb-6"
                            >
                                <Card
                                    size="small"
                                    className="shadow-sm bg-gradient-to-r from-indigo-50 to-white border-l-4 border-l-indigo-500"
                                    bodyStyle={{ padding: "12px 20px" }}
                                >
                                    <div className="flex items-center justify-between flex-wrap gap-2">
                                        <div className="flex items-center gap-3">
                                            <CalendarDays
                                                size={16}
                                                className="text-indigo-500"
                                            />
                                            <span className="font-semibold text-sm">
                                                {cycleSummary.cycle.name}
                                            </span>
                                            <CycleStatusBadge
                                                status={
                                                    cycleSummary.cycle
                                                        .status as any
                                                }
                                            />
                                            <span className="text-xs text-gray-500">
                                                {cycleSummary.cycle.start_date}{" "}
                                                → {cycleSummary.cycle.end_date}
                                            </span>
                                        </div>
                                        <div className="flex items-center gap-4 text-sm">
                                            <span>
                                                <strong>
                                                    {
                                                        cycleSummary.days_remaining
                                                    }
                                                </strong>{" "}
                                                {td("days remaining", { source: "en" })}
                                            </span>
                                            <span>
                                                <strong>
                                                    {
                                                        cycleSummary.enrollment_count
                                                    }
                                                </strong>{" "}
                                                {td("enrolled agents", { source: "en" })}
                                            </span>
                                            <a
                                                href="/account/mlm/cycle-management"
                                                className="text-indigo-600 hover:underline text-xs"
                                            >
                                                {td("Manage →", { source: "en" })}
                                            </a>
                                        </div>
                                    </div>
                                </Card>
                            </motion.div>
                        )}

                        {/* Commission Trend Chart */}
                        <motion.div
                            initial={{ opacity: 0, y: 20 }}
                            animate={{ opacity: 1, y: 0 }}
                            transition={{ duration: 0.5, delay: 0.4 }}
                            className="mb-6"
                        >
                            <Card
                                title={
                                    <span className="font-semibold">
                                        {td("Monthly Commission Trend", { source: "en" })}
                                    </span>
                                }
                                className="shadow-sm"
                            >
                                {stats.monthly_commissions?.length ? (
                                    <ResponsiveContainer
                                        width="100%"
                                        height={300}
                                    >
                                        <AreaChart
                                            data={stats.monthly_commissions}
                                        >
                                            <defs>
                                                <linearGradient
                                                    id="commGrad"
                                                    x1="0"
                                                    y1="0"
                                                    x2="0"
                                                    y2="1"
                                                >
                                                    <stop
                                                        offset="5%"
                                                        stopColor="#6366f1"
                                                        stopOpacity={0.3}
                                                    />
                                                    <stop
                                                        offset="95%"
                                                        stopColor="#6366f1"
                                                        stopOpacity={0}
                                                    />
                                                </linearGradient>
                                            </defs>
                                            <CartesianGrid
                                                strokeDasharray="3 3"
                                                stroke="#f0f0f0"
                                            />
                                            <XAxis
                                                dataKey="month"
                                                tick={{ fontSize: 12 }}
                                            />
                                            <YAxis tick={{ fontSize: 12 }} />
                                            <Tooltip
                                                formatter={(value: any) => [
                                                    `${currencySymbol}${Number(value).toLocaleString()}`,
                                                    "Commission",
                                                ]}
                                            />
                                            <Area
                                                type="monotone"
                                                dataKey="amount"
                                                stroke="#6366f1"
                                                strokeWidth={2}
                                                fill="url(#commGrad)"
                                            />
                                        </AreaChart>
                                    </ResponsiveContainer>
                                ) : (
                                    <Empty description={td("No commission data yet", { source: "en" })} />
                                )}
                            </Card>
                        </motion.div>

                        {/* Top Agents & Recent Promotions */}
                        <Row gutter={[16, 16]}>
                            <Col xs={24} lg={14}>
                                <motion.div
                                    initial={{ opacity: 0, x: -20 }}
                                    animate={{ opacity: 1, x: 0 }}
                                    transition={{ duration: 0.5, delay: 0.5 }}
                                >
                                    <Card
                                        title={
                                            <div className="flex items-center gap-2">
                                                <Award
                                                    size={18}
                                                    className="text-yellow-500"
                                                />
                                                <span className="font-semibold">
                                                    {td("Top Agents", { source: "en" })}
                                                </span>
                                            </div>
                                        }
                                        className="shadow-sm"
                                    >
                                        <DataTable
                                            columns={topAgentColumns}
                                            dataSource={stats.top_agents ?? []}
                                            containerClassName={tableV2 ? "dr-table-v2" : undefined}
                                            tableLayout={tableV2 ? "fixed" : undefined}
                                            rowKey="id"
                                            size="small"
                                            scroll={tableV2 ? undefined : { x: "max-content" }}
                                            emptyState={{ description: "No agents yet" }}
                                        />
                                    </Card>
                                </motion.div>
                            </Col>

                            <Col xs={24} lg={10}>
                                <motion.div
                                    initial={{ opacity: 0, x: 20 }}
                                    animate={{ opacity: 1, x: 0 }}
                                    transition={{ duration: 0.5, delay: 0.6 }}
                                >
                                    <Card
                                        title={
                                            <div className="flex items-center gap-2">
                                                <ArrowUpRight
                                                    size={18}
                                                    className="text-green-500"
                                                />
                                                <span className="font-semibold">
                                                    {td("Recent Promotions", { source: "en" })}
                                                </span>
                                            </div>
                                        }
                                        className="shadow-sm"
                                    >
                                        <DataTable
                                            columns={promotionColumns}
                                            dataSource={
                                                stats.recent_promotions ?? []
                                            }
                                            rowKey="id"
                                            size="small"
                                            scroll={{ x: "max-content" }}
                                            emptyState={{ description: "No promotions yet" }}
                                        />
                                    </Card>
                                </motion.div>
                            </Col>
                        </Row>
                    </Skeleton>
                </div>
            </PageLayout>
        </DashboardLayout>
    );
};

export default MlmAdminDashboard;
