import React, { useCallback, useState } from "react";
import { router, usePage } from "@inertiajs/react";
import DashboardLayout from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import {
    Tag,
    Select,
    Input,
    DatePicker,
    Button,
    Tooltip,
    Space,
    Drawer,
    Typography,
} from "antd";
import type { TableColumnsType } from "antd";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import {
    ReloadOutlined,
    FilterOutlined,
    ClearOutlined,
    UserOutlined,
    ThunderboltOutlined,
    ApiOutlined,
    CheckCircleOutlined,
    CloseCircleOutlined,
    ExclamationCircleOutlined,
    MinusCircleOutlined,
    MessageOutlined,
    ArrowDownOutlined,
    ArrowUpOutlined,
} from "@ant-design/icons";
import dayjs from "dayjs";
import { formatCompanyDateTime } from "@/lib/companyDateTime";
import relativeTime from "dayjs/plugin/relativeTime";
import { onBehalfOfName } from "@/Components/CrmEvents/onBehalfOf";
import type {
    CrmEvent,
    CrmEventCategory,
    CrmEventStatus,
    CrmEventDirection,
    CrmEventGenerationType,
} from "@/Types/api/crm-event";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { CRM_EVENT_COLUMNS_V2 } from "@/Features/CrmEvents/Columns/v2";

dayjs.extend(relativeTime);

const { Text } = Typography;
const { RangePicker } = DatePicker;

// ────────────────────────────────────────────────────────────────────────────
// Types
// ────────────────────────────────────────────────────────────────────────────

interface FilterOption {
    value: string;
    label: string;
}

interface PaginatedEvents {
    data: CrmEvent[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number;
    to: number;
}

interface CrmEventsIndexProps {
    pageTitle: string;
    events: PaginatedEvents;
    categories: CrmEventCategory[];
    filters: Record<string, string | undefined>;
    filterOptions: {
        generation_types: FilterOption[];
        statuses: FilterOption[];
        directions: FilterOption[];
        sources: FilterOption[];
    };
}

// ────────────────────────────────────────────────────────────────────────────
// Display config maps
// ────────────────────────────────────────────────────────────────────────────

const GENERATION_CONFIG: Record<
    string,
    { label: string; icon: React.ReactNode; color: string }
> = {
    user_generated: { label: "Agent", icon: <UserOutlined />, color: "green" },
    system_generated: {
        label: "System",
        icon: <ThunderboltOutlined />,
        color: "blue",
    },
    external: { label: "External", icon: <ApiOutlined />, color: "orange" },
};

/** `labelKey` is resolved with t() where the column renders. */
const STATUS_CONFIG: Record<
    CrmEventStatus,
    { labelKey: string; icon: React.ReactNode; color: string }
> = {
    completed: {
        labelKey: "pages.deals.timeline.status_completed",
        icon: <CheckCircleOutlined />,
        color: "success",
    },
    error_occurred: {
        labelKey: "pages.deals.timeline.status_error",
        icon: <CloseCircleOutlined />,
        color: "error",
    },
    missed: {
        labelKey: "pages.deals.timeline.status_missed",
        icon: <ExclamationCircleOutlined />,
        color: "warning",
    },
    rejected: {
        labelKey: "pages.deals.timeline.status_rejected",
        icon: <MinusCircleOutlined />,
        color: "volcano",
    },
    voicemail: {
        labelKey: "pages.call_summary.voicemail",
        icon: <MessageOutlined />,
        color: "blue",
    },
};

const DIRECTION_CONFIG: Record<
    CrmEventDirection,
    { label: string; icon: React.ReactNode; color: string }
> = {
    inbound: { label: "Inbound", icon: <ArrowDownOutlined />, color: "cyan" },
    outbound: {
        label: "Outbound",
        icon: <ArrowUpOutlined />,
        color: "geekblue",
    },
};

// ────────────────────────────────────────────────────────────────────────────
// Component
// ────────────────────────────────────────────────────────────────────────────

function Index({
    pageTitle,
    events,
    categories,
    filters,
    filterOptions,
}: CrmEventsIndexProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [localFilters, setLocalFilters] = useState<
        Record<string, string | undefined>
    >({ ...filters });

    // Navigate with filters
    const applyFilters = useCallback(
        (overrides: Record<string, string | undefined> = {}) => {
            const merged = { ...localFilters, ...overrides };
            // Remove empty values
            const cleaned: Record<string, string> = {};
            for (const [k, v] of Object.entries(merged)) {
                if (v) cleaned[k] = v;
            }
            router.get("/account/crm-events", cleaned, {
                preserveState: true,
                preserveScroll: true,
            });
        },
        [localFilters],
    );

    const clearFilters = useCallback(() => {
        setLocalFilters({});
        router.get("/account/crm-events", {}, { preserveState: true });
    }, []);

    const handleSearch = useCallback(
        (value: string) => {
            const next = { ...localFilters, search: value || undefined };
            setLocalFilters(next);
            applyFilters(next);
        },
        [localFilters, applyFilters],
    );

    // Table columns
    const legacyColumns: TableColumnsType<CrmEvent> = [
        {
            title: td("Event", { source: "en" }),
            dataIndex: ["event_type", "name"],
            key: "event",
            width: 220,
            render: (_: any, record: CrmEvent) => (
                <div>
                    <Text strong className="text-[13px]">
                        {td(record.event_type?.name ?? "Unknown", { source: "en" })}
                    </Text>
                    {record.event_type?.category && (
                        <div>
                            <Tag className="text-[10px] mt-0.5" color="default">
                                {td(record.event_type.category.name, { source: "en" })}
                            </Tag>
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: td("Origin", { source: "en" }),
            dataIndex: "generation_type",
            key: "generation_type",
            width: 110,
            render: (val: string) => {
                const cfg = GENERATION_CONFIG[val];
                return cfg ? (
                    <Tag icon={cfg.icon} color={cfg.color}>
                        {cfg.label}
                    </Tag>
                ) : (
                    val
                );
            },
        },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            width: 110,
            render: (val: CrmEventStatus) => {
                const cfg = STATUS_CONFIG[val];
                return cfg ? (
                    <Tag icon={cfg.icon} color={cfg.color}>
                        {t(cfg.labelKey)}
                    </Tag>
                ) : (
                    (val ?? "—")
                );
            },
        },
        {
            title: td("Direction", { source: "en" }),
            dataIndex: "direction",
            key: "direction",
            width: 100,
            render: (val: CrmEventDirection | null) => {
                if (!val) return <Text type="secondary">—</Text>;
                const cfg = DIRECTION_CONFIG[val];
                return cfg ? (
                    <Tag icon={cfg.icon} color={cfg.color}>
                        {cfg.label}
                    </Tag>
                ) : (
                    val
                );
            },
        },
        {
            title: td("User", { source: "en" }),
            dataIndex: "user",
            key: "user",
            width: 220,
            render: (_: any, record: CrmEvent) => {
                const behalfName = onBehalfOfName(record.metadata);

                return record.user ? (
                    <Text className="text-[13px]">
                        <UserOutlined className="mr-1 text-gray-400" />
                        {behalfName
                            ? t("app.impersonation.onBehalfOf", {
                                  admin: record.user.name,
                                  name: behalfName,
                              })
                            : record.user.name}
                    </Text>
                ) : (
                    <Text type="secondary">—</Text>
                );
            },
        },
        {
            title: td("Model", { source: "en" }),
            key: "model",
            width: 130,
            render: (_: any, record: CrmEvent) =>
                record.model_type ? (
                    <Text className="text-[12px] text-gray-500">
                        {record.model_type}
                        {record.model_id ? ` #${record.model_id}` : ""}
                    </Text>
                ) : (
                    <Text type="secondary">—</Text>
                ),
        },
        {
            title: td("Source", { source: "en" }),
            dataIndex: "source",
            key: "source",
            width: 90,
            render: (val: string | null) =>
                val ? (
                    <Tag className="text-[10px]" color="default">
                        {val}
                    </Tag>
                ) : (
                    "—"
                ),
        },
        {
            title: td("Message", { source: "en" }),
            key: "message",
            width: 200,
            ellipsis: true,
            render: (_: any, record: CrmEvent) => {
                const msg = record.metadata?.comment as string | undefined;
                return msg ? (
                    <Tooltip title={msg}>
                        <Text className="text-[12px] text-gray-600">{msg}</Text>
                    </Tooltip>
                ) : (
                    <Text type="secondary">—</Text>
                );
            },
        },
        {
            title: td("Occurred", { source: "en" }),
            dataIndex: "occurred_at",
            key: "occurred_at",
            width: 140,
            sorter: true,
            render: (val: string) => (
                <Tooltip title={formatCompanyDateTime(val, { separator: " " })}>
                    <Text className="text-[12px]">{dayjs(val).fromNow()}</Text>
                </Tooltip>
            ),
        },
    ];

    // Five columns that fit without sideways scrolling (crm.crm-events-table-v2).
    const tableV2 =
        usePage<any>().props.featureFlags?.["crm.crm-events-table-v2"] === true;

    const columns: TableColumnsType<CrmEvent> = tableV2
        ? CRM_EVENT_COLUMNS_V2({
              generationConfig: GENERATION_CONFIG,
              statusConfig: STATUS_CONFIG,
              directionConfig: DIRECTION_CONFIG,
              t,
              td,
          })
        : legacyColumns;

    const hasActiveFilters = Object.values(filters).some((v) => v);

    return (
        <PageLayout title={pageTitle} breadcrumbs={[{ name: t("app.crm_events.title") }]}>
            <div className="max-w-7xl mx-auto">
                {/* Toolbar */}
                <div className="flex items-center justify-between mb-4 gap-3 flex-wrap">
                    <Input.Search
                        placeholder={td("Search events, users, UUID…", { source: "en" })}
                        allowClear
                        defaultValue={filters.search}
                        onSearch={handleSearch}
                        style={{ maxWidth: 320 }}
                    />

                    <Space>
                        <Button
                            icon={<FilterOutlined />}
                            onClick={() => setFiltersOpen(true)}
                            type={hasActiveFilters ? "primary" : "default"}
                            ghost={hasActiveFilters}
                        >
                            Filters
                            {hasActiveFilters && (
                                <span className="ml-1 bg-blue-500 text-white rounded-full text-[10px] w-4 h-4 inline-flex items-center justify-center">
                                    {
                                        Object.values(filters).filter(Boolean)
                                            .length
                                    }
                                </span>
                            )}
                        </Button>
                        {hasActiveFilters && (
                            <Button
                                icon={<ClearOutlined />}
                                onClick={clearFilters}
                            >
                                {td("Clear", { source: "en" })}
                            </Button>
                        )}
                        <Button
                            icon={<ReloadOutlined />}
                            onClick={() => router.reload()}
                        />
                    </Space>
                </div>

                {/* Table */}
                <DataTable<CrmEvent>
                    dataSource={events.data}
                    columns={columns}
                    rowKey="uuid"
                    size="small"
                    containerClassName={tableV2 ? "dr-table-v2" : undefined}
                    tableLayout={tableV2 ? "fixed" : undefined}
                    scroll={
                        tableV2
                            ? { y: "calc(100vh - 280px)" }
                            : { x: 1200, y: "calc(100vh - 280px)" }
                    }
                    paginationData={{
                        current_page: events.current_page,
                        last_page: events.last_page,
                        per_page: events.per_page,
                        total: events.total,
                        from: events.from,
                        to: events.to,
                    }}
                    onPageChange={(page) => {
                        router.get(
                            "/account/crm-events",
                            {
                                ...filters,
                                page: String(page),
                                per_page: String(events.per_page),
                            },
                            { preserveState: true, preserveScroll: true },
                        );
                    }}
                    onChange={(_pagination, _tableFilters, sorter) => {
                        if (!Array.isArray(sorter) && sorter.field) {
                            applyFilters({
                                sort_by: String(sorter.field),
                                sort_direction:
                                    sorter.order === "ascend" ? "asc" : "desc",
                            });
                        }
                    }}
                />

                {/* Filters Drawer */}
                <Drawer
                    title={td("Filter Events", { source: "en" })}
                    open={filtersOpen}
                    onClose={() => setFiltersOpen(false)}
                    width={360}
                    extra={
                        <Button
                            type="primary"
                            onClick={() => {
                                applyFilters();
                                setFiltersOpen(false);
                            }}
                        >
                            {td("Apply", { source: "en" })}
                        </Button>
                    }
                >
                    <div className="flex flex-col gap-4">
                        <div>
                            <label className="text-xs font-medium text-gray-600 mb-1 block">
                                {td("Category", { source: "en" })}
                            </label>
                            <Select
                                className="w-full"
                                placeholder={td("All categories", { source: "en" })}
                                allowClear
                                value={localFilters.category_slug}
                                onChange={(val) =>
                                    setLocalFilters({
                                        ...localFilters,
                                        category_slug: val,
                                    })
                                }
                                options={categories.map((c) => ({
                                    label: c.name,
                                    value: c.slug,
                                }))}
                            />
                        </div>
                        <div>
                            <label className="text-xs font-medium text-gray-600 mb-1 block">
                                {td("Origin", { source: "en" })}
                            </label>
                            <Select
                                className="w-full"
                                placeholder={td("All origins", { source: "en" })}
                                allowClear
                                value={localFilters.generation_type}
                                onChange={(val) =>
                                    setLocalFilters({
                                        ...localFilters,
                                        generation_type: val,
                                    })
                                }
                                options={filterOptions.generation_types}
                            />
                        </div>
                        <div>
                            <label className="text-xs font-medium text-gray-600 mb-1 block">
                                {td("Status", { source: "en" })}
                            </label>
                            <Select
                                className="w-full"
                                placeholder={td("All statuses", { source: "en" })}
                                allowClear
                                value={localFilters.status}
                                onChange={(val) =>
                                    setLocalFilters({
                                        ...localFilters,
                                        status: val,
                                    })
                                }
                                options={filterOptions.statuses}
                            />
                        </div>
                        <div>
                            <label className="text-xs font-medium text-gray-600 mb-1 block">
                                {td("Direction", { source: "en" })}
                            </label>
                            <Select
                                className="w-full"
                                placeholder={td("All directions", { source: "en" })}
                                allowClear
                                value={localFilters.direction}
                                onChange={(val) =>
                                    setLocalFilters({
                                        ...localFilters,
                                        direction: val,
                                    })
                                }
                                options={filterOptions.directions}
                            />
                        </div>
                        <div>
                            <label className="text-xs font-medium text-gray-600 mb-1 block">
                                {td("Source", { source: "en" })}
                            </label>
                            <Select
                                className="w-full"
                                placeholder={td("All sources", { source: "en" })}
                                allowClear
                                value={localFilters.source}
                                onChange={(val) =>
                                    setLocalFilters({
                                        ...localFilters,
                                        source: val,
                                    })
                                }
                                options={filterOptions.sources}
                            />
                        </div>
                        <div>
                            <label className="text-xs font-medium text-gray-600 mb-1 block">
                                {td("Date Range", { source: "en" })}
                            </label>
                            <RangePicker
                                className="w-full"
                                value={
                                    localFilters.date_from &&
                                    localFilters.date_to
                                        ? [
                                              dayjs(localFilters.date_from),
                                              dayjs(localFilters.date_to),
                                          ]
                                        : undefined
                                }
                                onChange={(dates) => {
                                    setLocalFilters({
                                        ...localFilters,
                                        date_from:
                                            dates?.[0]?.format("YYYY-MM-DD") ??
                                            undefined,
                                        date_to:
                                            dates?.[1]?.format("YYYY-MM-DD") ??
                                            undefined,
                                    });
                                }}
                            />
                        </div>
                    </div>
                </Drawer>
            </div>
        </PageLayout>
    );
}

Index.layout = (page: React.ReactNode) => (
    <DashboardLayout>{page}</DashboardLayout>
);

export default Index;
