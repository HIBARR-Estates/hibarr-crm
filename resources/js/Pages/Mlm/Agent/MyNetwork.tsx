import React, { useState } from "react";
import {
    Card,
    Drawer,
    Descriptions,
    Tag,
    Empty,
    Spin,
    Button,
    Space,
    Tabs,
    Input,
    Form,
    message,
    Divider,
    Modal,
    Select,
    Tooltip,
    Segmented,
    Timeline,
    Popconfirm,
} from "antd";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import { motion } from "framer-motion";
import {
    GitBranch,
    RefreshCw,
    Maximize2,
    Mail,
    Send,
    Briefcase,
    Search,
    List,
    Network,
    Users,
    BarChart3,
    History,
    ExternalLink,
} from "lucide-react";
import { Link, usePage } from "@inertiajs/react";
import dayjs from "dayjs";
import { formatCompanyDate, formatCompanyDateTime } from "@/lib/companyDateTime";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import UserIndicator from "@/Components/UserIndicator";
import {
    useMyNetwork,
    useDownlineDeals,
    useAgentDeals,
    useDownlineList,
    useLevelHistory,
} from "@/Features/Mlm/api";
import { useAgentInvitation } from "@/Hooks/useAgentInvitation";
import { AgentTreeView, AgentListView } from "@/Features/Mlm/Components";
import type {
    AgentHierarchyNode,
    AgentLevelHistory,
    DownlineDealContribution,
    DownlineListItem,
    MlmCommissionType,
} from "@/Features/Mlm/types";
import { COMMISSION_TYPE_LABELS } from "@/Features/Mlm/types";
import type { IInvitation, InvitationStatus } from "@/Types/invitations";
import type { Deal } from "@/Types/api/deals";
import { OrderedListOutlined, PartitionOutlined } from "@ant-design/icons";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props extends PageProps {
    network: AgentHierarchyNode | null;
}

// ── Downline Deals Table (used inside the Drawer) ────────────────
const DownlineDealsSection: React.FC<{ agentId: number }> = ({ agentId }) => {
    const { td } = useTd();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const [page, setPage] = useState(1);

    const { data, isLoading } = useDownlineDeals(agentId, {
        page,
        per_page: 8,
    });

    const records = (data as any)?.data ?? [];
    const total = (data as any)?.total ?? 0;

    const legacyColumns = [
        {
            title: td("Deal", { source: "en" }),
            key: "deal",
            render: (_: any, r: DownlineDealContribution) => (
                <div>
                    <div className="font-medium text-sm">{r.deal_name}</div>
                    <div className="text-xs text-gray-500">#{r.deal_id}</div>
                </div>
            ),
        },
        {
            title: td("Value", { source: "en" }),
            dataIndex: "deal_value",
            key: "deal_value",
            align: "right" as const,
            render: (val: number) => (
                <span className="font-medium">
                    {currencySymbol}
                    {val?.toLocaleString(undefined, {
                        minimumFractionDigits: 2,
                    })}
                </span>
            ),
        },
        {
            title: td("Commission", { source: "en" }),
            dataIndex: "commission_amount",
            key: "commission_amount",
            align: "right" as const,
            render: (val: number) => (
                <span className="font-semibold text-green-600">
                    {currencySymbol}
                    {val?.toLocaleString(undefined, {
                        minimumFractionDigits: 2,
                    })}
                </span>
            ),
        },
        {
            title: td("Type", { source: "en" }),
            dataIndex: "commission_type",
            key: "commission_type",
            render: (t: string) => (
                <Tag
                    color={
                        t === "agent"
                            ? "blue"
                            : t === "upline"
                              ? "purple"
                              : "default"
                    }
                >
                    {t}
                </Tag>
            ),
        },
        {
            title: td("Date", { source: "en" }),
            dataIndex: "date",
            key: "date",
            render: (d: string) => formatCompanyDate(d, "—"),
        },
    ];

    // Four columns that fit the drawer without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const columnsV2 = [
        {
            title: td("Deal", { source: "en" }),
            key: "deal",
            width: "38%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, r: DownlineDealContribution) => (
                <div className="min-w-0">
                    <div className="font-semibold line-clamp-2" style={{ fontSize: 14, color: T.NAVY }}>
                        {r.deal_name}
                    </div>
                    <div style={{ fontSize: 12, color: T.TEXT_MUTED }}>#{r.deal_id}</div>
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{td("Value", { source: "en" })}</span>,
            dataIndex: "deal_value",
            key: "deal_value",
            width: "22%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (val: number) => (
                <span className="tabular-nums" style={{ fontSize: 14, color: T.TEXT }}>
                    {currencySymbol}
                    {val?.toLocaleString(undefined, { minimumFractionDigits: 2 })}
                </span>
            ),
        },
        {
            title: <span className="flex justify-end">{td("Commission", { source: "en" })}</span>,
            key: "commission_amount",
            width: "22%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, r: DownlineDealContribution) => (
                <div className="flex flex-col items-end gap-1">
                    <span className="font-semibold tabular-nums" style={{ fontSize: 14, color: T.GREEN }}>
                        {currencySymbol}
                        {r.commission_amount?.toLocaleString(undefined, { minimumFractionDigits: 2 })}
                    </span>
                    <Tag
                        className="!mr-0"
                        color={
                            r.commission_type === "agent"
                                ? "blue"
                                : r.commission_type === "upline"
                                  ? "purple"
                                  : "default"
                        }
                    >
                        {COMMISSION_TYPE_LABELS[r.commission_type as MlmCommissionType]
                            ? td(COMMISSION_TYPE_LABELS[r.commission_type as MlmCommissionType], { source: "en" })
                            : r.commission_type}
                    </Tag>
                </div>
            ),
        },
        {
            title: td("Date", { source: "en" }),
            dataIndex: "date",
            key: "date",
            width: "18%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (d: string) => (
                <span style={{ fontSize: 13, color: T.TEXT_MUTED }}>{formatCompanyDate(d, "—")}</span>
            ),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    return (
        <DataTable
            dataSource={records}
            columns={columns}
            containerClassName={tableV2 ? "dr-table-v2" : undefined}
            tableLayout={tableV2 ? "fixed" : undefined}
            rowKey="deal_id"
            size="small"
            loading={isLoading}
            emptyState={{ description: "No deals found" }}
            paginationData={{
                current_page: page,
                last_page: Math.ceil(total / 8),
                per_page: 8,
                total,
                from: null,
                to: null,
            }}
            onPageChange={(p) => setPage(p)}
            scroll={tableV2 ? undefined : { y: "calc(100vh - 480px)" }}
        />
    );
};

// ── Invitations Tab ──────────────────────────────────────────────
const InvitationsTab: React.FC = () => {
    const { td } = useTd();
    const [form] = Form.useForm();

    const {
        invitations,
        totalCount,
        isLoading: invitesLoading,
        isSending: sending,
        sendInvitation,
        refetch: refetchInvites,
        page: invitePage,
        setPage: setInvitePage,
    } = useAgentInvitation({
        pageSize: 10,
        onCreateSuccess: () => {
            form.resetFields();
        },
    });

    const handleSendInvite = (values: { email: string }) => {
        sendInvitation(values.email);
    };

    const statusColor: Record<string, string> = {
        pending_registration: "orange",
        pending_review: "blue",
        approved: "green",
        rejected: "red",
        expired: "default",
    };

    const formatStatus = (s: string) =>
        s.replace(/_/g, " ").replace(/\b\w/g, (c) => c.toUpperCase());

    const legacyInviteColumns = [
        {
            title: td("Email", { source: "en" }),
            dataIndex: "email",
            key: "email",
            render: (email: string) => (
                <span className="text-sm font-medium">{email}</span>
            ),
        },
        {
            title: td("Name", { source: "en" }),
            key: "name",
            render: (_: any, r: IInvitation) => {
                const name = [r.firstName, r.lastName]
                    .filter(Boolean)
                    .join(" ");
                return <span className="text-sm">{name || "—"}</span>;
            },
        },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            render: (s: InvitationStatus) => (
                <Tag color={statusColor[s] ?? "default"}>{formatStatus(s)}</Tag>
            ),
        },
        {
            title: td("Expires", { source: "en" }),
            dataIndex: "tokenExpiresAt",
            key: "tokenExpiresAt",
            render: (d: string | null) =>
                d ? formatCompanyDate(d) : "—",
        },
        {
            title: td("Sent", { source: "en" }),
            dataIndex: "createdAt",
            key: "createdAt",
            render: (d: string) => (d ? formatCompanyDate(d) : "—"),
        },
    ];

    // Three columns without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const columnsV2 = [
        {
            title: td("Email", { source: "en" }),
            key: "email",
            width: "44%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, r: IInvitation) => {
                const name = [r.firstName, r.lastName].filter(Boolean).join(" ");
                return (
                    <div className="min-w-0">
                        <div className="font-semibold truncate" style={{ fontSize: 14, color: T.NAVY }}>
                            {r.email}
                        </div>
                        <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {name || "—"}
                        </div>
                    </div>
                );
            },
        },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            width: "26%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (s: InvitationStatus) => (
                <Tag className="!mr-0" color={statusColor[s] ?? "default"}>
                    {formatStatus(s)}
                </Tag>
            ),
        },
        {
            title: `${td("Sent", { source: "en" })} · ${td("Expires", { source: "en" })}`,
            key: "sent",
            width: "30%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, r: IInvitation) => (
                <div>
                    <div style={{ fontSize: 13, color: T.TEXT }}>
                        {r.createdAt ? formatCompanyDate(r.createdAt) : "—"}
                    </div>
                    <div style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {td("Expires", { source: "en" })}:{" "}
                        {r.tokenExpiresAt ? formatCompanyDate(r.tokenExpiresAt) : "—"}
                    </div>
                </div>
            ),
        },
    ];

    const inviteColumns = tableV2 ? columnsV2 : legacyInviteColumns;

    return (
        <div className="flex flex-col gap-y-6">
            {/* Invite Form */}
            <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ duration: 0.3 }}
            >
                <Card
                    size="small"
                    className="shadow-sm"
                    title={
                        <div className="flex items-center gap-2">
                            <Mail size={16} className="text-indigo-500" />
                            <span>{td("Invite Agent", { source: "en" })}</span>
                        </div>
                    }
                >
                    <Form
                        form={form}
                        layout="inline"
                        onFinish={handleSendInvite}
                        className="flex flex-wrap gap-2"
                    >
                        <Form.Item
                            name="email"
                            rules={[
                                {
                                    required: true,
                                    message: "Email is required",
                                },
                                {
                                    type: "email",
                                    message: "Enter a valid email",
                                },
                            ]}
                            className="flex-1 min-w-[250px]"
                        >
                            <Input
                                placeholder={td("agent@example.com", { source: "en" })}
                                size="middle"
                            />
                        </Form.Item>
                        <Form.Item>
                            <Button
                                type="primary"
                                htmlType="submit"
                                loading={sending}
                                icon={<Send size={14} />}
                            >
                                {td("Send Invite", { source: "en" })}
                            </Button>
                        </Form.Item>
                    </Form>
                </Card>
            </motion.div>

            {/* Invitations List */}
            <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ duration: 0.4, delay: 0.1 }}
            >
                <Card
                    size="small"
                    className="shadow-sm"
                    title={td("Sent Invitations", { source: "en" })}
                    extra={
                        <Button
                            icon={<RefreshCw size={14} />}
                            size="small"
                            onClick={() => refetchInvites()}
                            loading={invitesLoading}
                        >
                            {td("Refresh", { source: "en" })}
                        </Button>
                    }
                >
                    <DataTable
                        dataSource={invitations}
                        columns={inviteColumns}
                        containerClassName={tableV2 ? "dr-table-v2" : undefined}
                        tableLayout={tableV2 ? "fixed" : undefined}
                        rowKey="id"
                        size="small"
                        loading={invitesLoading}
                        emptyState={{ description: "No invitations sent yet" }}
                        paginationData={{
                            current_page: invitePage,
                            last_page: Math.ceil(totalCount / 10),
                            per_page: 10,
                            total: totalCount,
                            from: null,
                            to: null,
                        }}
                        onPageChange={(p) => setInvitePage(p)}
                        scroll={tableV2 ? undefined : { y: "calc(100vh - 480px)" }}
                    />
                </Card>
            </motion.div>
        </div>
    );
};

// ── Deals Tab ────────────────────────────────────────────────────
const DealsTab: React.FC = () => {
    const { td } = useTd();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState("");
    const [selectedDownline, setSelectedDownline] = useState<number | null>(
        null,
    );

    const { data: downlineData } = useDownlineList();
    const downlines: DownlineListItem[] = (downlineData as any)?.data ?? [];

    const params: Record<string, string | number | boolean> = {
        page,
        per_page: 15,
    };
    if (search) params.search = search;
    if (selectedDownline) params.downline_agent_id = selectedDownline;

    const { data: dealsData, isLoading, refetch } = useAgentDeals(params);

    const deals: Deal[] = (dealsData as any)?.data ?? [];
    const totalDeals = (dealsData as any)?.total ?? 0;

    const dealColumns = [
        {
            title: td("Deal Name", { source: "en" }),
            key: "deal_name",
            width: 250,
            render: (_: any, record: Deal) => (
                <Tooltip title={record.name}>
                    <Link
                        href={`/account/deals/${record.id}`}
                        className="text-gray-900 hover:text-blue-600 hover:underline font-medium truncate block max-w-full"
                    >
                        {record.name}
                    </Link>
                </Tooltip>
            ),
        },
        {
            title: td("Contact", { source: "en" }),
            key: "contact",
            width: 180,
            render: (_: any, record: Deal) => {
                if (!record.contact)
                    return <span className="text-gray-400">--</span>;
                return (
                    <div>
                        <div className="text-sm font-medium text-gray-900 truncate">
                            {record.contact.client_name}
                        </div>
                        {record.contact.client_email && (
                            <div className="text-xs text-gray-500 truncate">
                                {record.contact.client_email}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: td("Stage", { source: "en" }),
            key: "stage",
            width: 140,
            render: (_: any, record: Deal) => {
                if (!record.lead_stage)
                    return <span className="text-gray-400">--</span>;
                return (
                    <div className="flex items-center gap-2">
                        <div
                            className="w-2 h-2 rounded-full flex-shrink-0"
                            style={{
                                backgroundColor:
                                    record.lead_stage.label_color || "#007bff",
                            }}
                        />
                        <span className="text-sm text-gray-900 truncate">
                            {td(record.lead_stage.name, { source: "en" })}
                        </span>
                    </div>
                );
            },
        },
        {
            title: td("Assigned Agent", { source: "en" }),
            key: "agent",
            width: 160,
            render: (_: any, record: Deal) => {
                if (!record.lead_agent?.user)
                    return <span className="text-gray-400">--</span>;
                return (
                    <UserIndicator
                        data={record.lead_agent.user}
                        size="sm"
                        maxNameLength={15}
                    />
                );
            },
        },
        {
            title: td("Value", { source: "en" }),
            key: "value",
            width: 110,
            align: "right" as const,
            render: (_: any, record: Deal) => {
                const symbol =
                    record.currency?.currency_symbol ?? currencySymbol;
                return (
                    <span className="font-medium text-gray-900">
                        {symbol}
                        {record.value?.toLocaleString(undefined, {
                            minimumFractionDigits: 2,
                        })}
                    </span>
                );
            },
        },
        {
            title: td("Created", { source: "en" }),
            key: "created_at",
            width: 110,
            render: (_: any, record: Deal) =>
                record.created_at ? (
                    <span className="text-gray-900 text-sm">
                        {formatCompanyDate(record.created_at)}
                    </span>
                ) : (
                    <span className="text-gray-400">--</span>
                ),
        },
    ];

    return (
        <div className="flex flex-col gap-y-4">
            {/* Filters */}
            <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ duration: 0.3 }}
            >
                <Card size="small" className="shadow-sm">
                    <div className="flex flex-wrap items-center gap-3">
                        <Select
                            placeholder={td("My Deals", { source: "en" })}
                            allowClear
                            showSearch
                            optionFilterProp="label"
                            style={{ minWidth: 220 }}
                            value={selectedDownline}
                            onChange={(val) => {
                                setSelectedDownline(val ?? null);
                                setPage(1);
                            }}
                            options={downlines.map((d) => ({
                                value: d.id,
                                label: `${d.name} (${d.email})`,
                            }))}
                        />
                        <Input
                            placeholder={td("Search deals...", { source: "en" })}
                            prefix={
                                <Search size={14} className="text-gray-400" />
                            }
                            allowClear
                            style={{ maxWidth: 260 }}
                            value={search}
                            onChange={(e) => {
                                setSearch(e.target.value);
                                setPage(1);
                            }}
                        />
                        <Button
                            icon={<RefreshCw size={14} />}
                            size="small"
                            onClick={() => refetch()}
                            loading={isLoading}
                        >
                            {td("Refresh", { source: "en" })}
                        </Button>
                    </div>
                </Card>
            </motion.div>

            {/* Deals Table */}
            <motion.div
                initial={{ opacity: 0, y: 20 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ duration: 0.4, delay: 0.1 }}
            >
                <Card size="small" className="shadow-sm">
                    <DataTable
                        dataSource={deals}
                        columns={dealColumns}
                        rowKey="id"
                        size="small"
                        loading={isLoading}
                        scroll={{ y: "calc(100vh - 420px)" }}
                        emptyState={{
                            description: selectedDownline
                                ? "No deals found for this downline"
                                : "No deals found",
                        }}
                        paginationData={{
                            current_page: page,
                            last_page: Math.ceil(totalDeals / 15),
                            per_page: 15,
                            total: totalDeals,
                            from: null,
                            to: null,
                        }}
                        onPageChange={(p) => setPage(p)}
                    />
                </Card>
            </motion.div>
        </div>
    );
};

// ── Agent Level History Section ──────────────────────────────────
const AgentLevelHistorySection: React.FC<{ agentId: number }> = ({
    agentId,
}) => {
    const { td } = useTd();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const { data, isLoading } = useLevelHistory({
        agent_id: agentId,
        per_page: 10,
    });
    const records: AgentLevelHistory[] = (data as any)?.data ?? [];

    if (isLoading) {
        return <Spin size="small" />;
    }

    if (records.length === 0) {
        return (
            <Empty
                description={td("No level history", { source: "en" })}
                image={Empty.PRESENTED_IMAGE_SIMPLE}
            />
        );
    }

    return (
        <Timeline
            items={records.map((r) => ({
                color: r.system_assigned ? "blue" : "green",
                children: (
                    <div>
                        <div className="flex items-center gap-2">
                            <Tag color="blue">
                                {td(r.level?.name ?? "Unknown Level", { source: "en" })}
                            </Tag>
                            {r.system_assigned && (
                                <Tag color="default" className="text-xs">
                                    {td("Auto", { source: "en" })}
                                </Tag>
                            )}
                        </div>
                        <div className="text-xs text-gray-500 mt-1">
                            {formatCompanyDateTime(r.assigned_at)}
                        </div>
                        {r.trigger_deal && (
                            <div className="text-xs text-gray-400 mt-0.5">
                                Triggered by: {r.trigger_deal.name} (
                                {currencySymbol}
                                {r.trigger_deal.value?.toLocaleString()})
                            </div>
                        )}
                        {r.assigned_by_user && (
                            <div className="text-xs text-gray-400 mt-0.5">
                                Assigned by: {r.assigned_by_user.name}
                            </div>
                        )}
                    </div>
                ),
            }))}
        />
    );
};

// ── Agent Detail Content ─────────────────────────────────────────
const AgentDetailContent: React.FC<{
    node: AgentHierarchyNode;
    extraContent?: React.ReactNode;
}> = ({ node, extraContent }) => {
    const { td } = useTd();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    return (
        <div className="flex flex-col gap-y-4">
            {/* Header */}
            <div className="flex items-center gap-3">
                <div className="w-14 h-14 rounded-full bg-indigo-100 flex items-center justify-center text-indigo-600 text-xl font-bold">
                    {node.name?.charAt(0) ?? "?"}
                </div>
                <div className="flex-1">
                    <div className="font-semibold text-lg">{node.name}</div>
                    <div className="text-sm text-gray-500">{node.email}</div>
                    {node.joined_date && (
                        <div className="text-xs text-gray-400">
                            Joined{" "}
                            {formatCompanyDate(node.joined_date)}
                        </div>
                    )}
                </div>
                <Link
                    href={`/account/mlm/agents/${node.id}/dashboard`}
                    className="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium text-indigo-600 hover:text-indigo-800 border border-indigo-200 rounded-lg hover:bg-indigo-50 transition-colors"
                >
                    <ExternalLink size={14} />
                    {td("View Dashboard", { source: "en" })}
                </Link>
            </div>

            {/* Overview Card */}
            <Card
                size="small"
                title={
                    <div className="flex items-center gap-2">
                        <Users size={14} className="text-indigo-500" />
                        <span>{td("Overview", { source: "en" })}</span>
                    </div>
                }
            >
                <Descriptions column={2} size="small">
                    <Descriptions.Item label={td("Level", { source: "en" })}>
                        {node.level_name ? (
                            <Tag color="blue">{node.level_name}</Tag>
                        ) : (
                            "Unranked"
                        )}
                    </Descriptions.Item>
                    <Descriptions.Item label={td("Direct Downlines", { source: "en" })}>
                        {node.children?.length ?? 0}
                    </Descriptions.Item>
                </Descriptions>
            </Card>

            {/* Metrics Card */}
            <Card
                size="small"
                title={
                    <div className="flex items-center gap-2">
                        <BarChart3 size={14} className="text-indigo-500" />
                        <span>{td("All-Time Metrics", { source: "en" })}</span>
                    </div>
                }
            >
                <div className="grid grid-cols-2 gap-4">
                    <div className="text-center p-3 rounded-lg bg-blue-50 border border-blue-100">
                        <div className="text-2xl font-bold text-blue-700">
                            {node.nsa ?? 0}
                        </div>
                        <div className="text-xs text-blue-600">
                            {td("Individual Sales", { source: "en" })}
                        </div>
                    </div>
                    <div className="text-center p-3 rounded-lg bg-purple-50 border border-purple-100">
                        <div className="text-2xl font-bold text-purple-700">
                            {node.nsd ?? 0}
                        </div>
                        <div className="text-xs text-purple-600">
                            {td("Team Sales", { source: "en" })}
                        </div>
                    </div>
                    <div className="text-center p-3 rounded-lg bg-green-50 border border-green-100">
                        <div className="text-2xl font-bold text-green-700">
                            {currencySymbol}
                            {(node.vsa ?? 0).toLocaleString()}
                        </div>
                        <div className="text-xs text-green-600">
                            {td("Individual Revenue", { source: "en" })}
                        </div>
                    </div>
                    <div className="text-center p-3 rounded-lg bg-amber-50 border border-amber-100">
                        <div className="text-2xl font-bold text-amber-700">
                            {currencySymbol}
                            {(node.vsd ?? 0).toLocaleString()}
                        </div>
                        <div className="text-xs text-amber-600">
                            {td("Team Revenue", { source: "en" })}
                        </div>
                    </div>
                </div>
            </Card>

            {/* Level History Card */}
            <Card
                size="small"
                title={
                    <div className="flex items-center gap-2">
                        <History size={14} className="text-indigo-500" />
                        <span>{td("Level History", { source: "en" })}</span>
                    </div>
                }
            >
                <AgentLevelHistorySection agentId={node.id} />
            </Card>

            {/* Extra content (e.g. downline deals) */}
            {extraContent}
        </div>
    );
};

// ── Main Page ────────────────────────────────────────────────────
const MyNetwork: React.FC<Props> = ({ network: initialNetwork }) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { data, isLoading, refetch } = useMyNetwork();
    const network: AgentHierarchyNode | null =
        (data as any)?.data ?? initialNetwork;

    const [selectedNode, setSelectedNode] = useState<AgentHierarchyNode | null>(
        null,
    );
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [fullscreenOpen, setFullscreenOpen] = useState(false);
    const [viewMode, setViewMode] = useState<"tree" | "list">("list");

    const handleNodeClick = (node: AgentHierarchyNode) => {
        setSelectedNode(node);
        setDrawerOpen(true);
    };

    /** Find the "self" node in the tree (may be root or child of upline). */
    const findSelf = (
        node: AgentHierarchyNode | null,
    ): AgentHierarchyNode | null => {
        if (!node) return null;
        if (node.is_self) return node;
        for (const c of node.children ?? []) {
            const found = findSelf(c);
            if (found) return found;
        }
        return null;
    };

    /** Count only downline nodes (excludes upline and self). */
    const countDownlines = (node: AgentHierarchyNode | null): number => {
        if (!node) return 0;
        if (node.is_upline || node.is_self) {
            return (
                node.children?.reduce((sum, c) => sum + countDownlines(c), 0) ??
                0
            );
        }
        return (
            1 +
            (node.children?.reduce((sum, c) => sum + countDownlines(c), 0) ?? 0)
        );
    };

    const selfNode = findSelf(network);
    const totalNodes = countDownlines(network);

    /** Whether the selected node is a downline (not self or upline). */
    const isDownlineNode =
        selectedNode && !selectedNode.is_self && !selectedNode.is_upline;

    return (
        <DashboardLayout>
            <PageLayout
                title={t("app.mlm.agent.network")}
                breadcrumbs={[
                    { name: t("app.mlm.title"), url: "/account/mlm/agent/dashboard" },
                    { name: t("app.mlm.agent.network") },
                ]}
            >
                <div className="max-w-7xl mx-auto">
                    <Tabs
                        defaultActiveKey="network"
                        items={[
                            {
                                key: "network",
                                label: (
                                    <span className="flex items-center gap-1.5">
                                        <GitBranch size={14} />
                                        {td("Network", { source: "en" })}
                                    </span>
                                ),
                                children: (
                                    <div className="flex flex-col gap-y-6">
                                        {/* Summary */}
                                        <motion.div
                                            initial={{ opacity: 0, y: 20 }}
                                            animate={{ opacity: 1, y: 0 }}
                                            transition={{ duration: 0.3 }}
                                            className="mb-4"
                                        >
                                            <Card
                                                size="small"
                                                className="shadow-sm"
                                            >
                                                <div className="flex items-center justify-between">
                                                    <div className="flex items-center gap-4">
                                                        <GitBranch
                                                            size={18}
                                                            className="text-indigo-500"
                                                        />
                                                        <span className="text-sm text-gray-600">
                                                            {td("Total Downlines:", { source: "en" })}{" "}
                                                            <strong>
                                                                {totalNodes}
                                                            </strong>
                                                        </span>
                                                        {selfNode && (
                                                            <span className="text-sm text-gray-600">
                                                                {td("Direct:", { source: "en" })}{" "}
                                                                <strong>
                                                                    {selfNode
                                                                        .children
                                                                        ?.length ??
                                                                        0}
                                                                </strong>
                                                            </span>
                                                        )}
                                                    </div>
                                                    <Space>
                                                        <Segmented
                                                            value={viewMode}
                                                            onChange={(val) =>
                                                                setViewMode(
                                                                    val as
                                                                        | "tree"
                                                                        | "list",
                                                                )
                                                            }
                                                            options={[
                                                                {
                                                                    value: "list",
                                                                    icon: (
                                                                        <OrderedListOutlined />
                                                                    ),
                                                                },
                                                                {
                                                                    value: "tree",
                                                                    icon: (
                                                                        <PartitionOutlined
                                                                            rotate={
                                                                                90
                                                                            }
                                                                        />
                                                                    ),
                                                                },
                                                            ]}
                                                        />
                                                        <Button
                                                            icon={
                                                                <Maximize2
                                                                    size={14}
                                                                />
                                                            }
                                                            size="small"
                                                            onClick={() =>
                                                                setFullscreenOpen(
                                                                    true,
                                                                )
                                                            }
                                                        >
                                                            {td("Fullscreen", { source: "en" })}
                                                        </Button>
                                                        <Button
                                                            icon={
                                                                <RefreshCw
                                                                    size={14}
                                                                />
                                                            }
                                                            size="small"
                                                            onClick={() =>
                                                                refetch()
                                                            }
                                                            loading={isLoading}
                                                        >
                                                            {td("Refresh", { source: "en" })}
                                                        </Button>
                                                    </Space>
                                                </div>
                                            </Card>
                                        </motion.div>

                                        {/* Tree */}
                                        <motion.div
                                            initial={{ opacity: 0, y: 20 }}
                                            animate={{ opacity: 1, y: 0 }}
                                            transition={{
                                                duration: 0.4,
                                                delay: 0.1,
                                            }}
                                        >
                                            <Card
                                                className="shadow-sm"
                                                bodyStyle={{
                                                    padding: 0,
                                                    minHeight: 500,
                                                }}
                                                style={{ marginBottom: 0 }}
                                            >
                                                {isLoading ? (
                                                    <div className="flex items-center justify-center h-96">
                                                        <Spin size="large" />
                                                    </div>
                                                ) : network ? (
                                                    viewMode === "tree" ? (
                                                        <div
                                                            style={{
                                                                height: "calc(100vh - 340px)",
                                                                minHeight: 500,
                                                            }}
                                                        >
                                                            <AgentTreeView
                                                                data={[network]}
                                                                onNodeClick={
                                                                    handleNodeClick
                                                                }
                                                                orientation="vertical"
                                                            />
                                                        </div>
                                                    ) : (
                                                        <AgentListView
                                                            data={[network]}
                                                            onNodeClick={
                                                                handleNodeClick
                                                            }
                                                            height={Math.max(
                                                                500,
                                                                window.innerHeight -
                                                                    340,
                                                            )}
                                                        />
                                                    )
                                                ) : (
                                                    <div className="flex items-center justify-center h-96">
                                                        <Empty description={td("You don't have any downlines yet.", { source: "en" })} />
                                                    </div>
                                                )}
                                            </Card>
                                        </motion.div>
                                    </div>
                                ),
                            },
                            {
                                key: "invitations",
                                label: (
                                    <span className="flex items-center gap-1.5">
                                        <Mail size={14} />
                                        {td("Invitations", { source: "en" })}
                                    </span>
                                ),
                                children: <InvitationsTab />,
                            },
                            {
                                key: "deals",
                                label: (
                                    <span className="flex items-center gap-1.5">
                                        <Briefcase size={14} />
                                        {td("Deals", { source: "en" })}
                                    </span>
                                ),
                                children: <DealsTab />,
                            },
                        ]}
                    />

                    {/* Fullscreen Modal */}
                    <Modal
                        title={
                            <div className="flex items-center gap-2">
                                <GitBranch
                                    size={18}
                                    className="text-indigo-500"
                                />
                                <span>{td("My Network", { source: "en" })}</span>
                            </div>
                        }
                        open={fullscreenOpen}
                        onCancel={() => setFullscreenOpen(false)}
                        footer={null}
                        width="95vw"
                        style={{ top: 20 }}
                        styles={{
                            body: {
                                padding: 0,
                                height: "calc(90vh - 55px)",
                                overflow: "hidden",
                            },
                        }}
                        destroyOnClose
                    >
                        {network ? (
                            viewMode === "tree" ? (
                                <AgentTreeView
                                    data={[network]}
                                    onNodeClick={handleNodeClick}
                                    orientation="vertical"
                                    height={window.innerHeight * 0.9 - 55}
                                />
                            ) : (
                                <AgentListView
                                    data={[network]}
                                    onNodeClick={handleNodeClick}
                                    height={window.innerHeight * 0.9 - 55}
                                />
                            )
                        ) : (
                            <div className="flex items-center justify-center h-96">
                                <Empty description={td("No network data available", { source: "en" })} />
                            </div>
                        )}
                    </Modal>

                    {/* Node Detail Drawer (with Downline Deals) */}
                    <Drawer
                        title={td("Agent Details", { source: "en" })}
                        open={drawerOpen}
                        onClose={() => {
                            setDrawerOpen(false);
                            setSelectedNode(null);
                        }}
                        size="large"
                    >
                        {selectedNode && (
                            <AgentDetailContent
                                node={selectedNode}
                                extraContent={
                                    isDownlineNode ? (
                                        <Card
                                            size="small"
                                            title={
                                                <div className="flex items-center gap-2">
                                                    <Briefcase
                                                        size={14}
                                                        className="text-indigo-500"
                                                    />
                                                    <span>{td("Deals", { source: "en" })}</span>
                                                </div>
                                            }
                                        >
                                            <DownlineDealsSection
                                                agentId={selectedNode.id}
                                            />
                                        </Card>
                                    ) : undefined
                                }
                            />
                        )}
                    </Drawer>
                </div>
            </PageLayout>
        </DashboardLayout>
    );
};

export default MyNetwork;
