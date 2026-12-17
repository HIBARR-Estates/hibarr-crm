import { useMemo, useState } from "react";
import DashboardLayout from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import OfferFormModal from "@/Features/Offers/OfferFormModal";
import DeleteOffer from "@/Features/Offers/DeleteOffer";
import { useGenericEntityAction } from "@/Hooks/useGenericEntityAction";
import type { Offer } from "@/Types/api/offers";
import type { Developer } from "@/Types/developerProject";
import {
    PlusOutlined,
    EditOutlined,
    DeleteOutlined,
    EyeOutlined,
    ReloadOutlined,
} from "@ant-design/icons";
import { router, usePage } from "@inertiajs/react";
import { Button, Tag, Select, Space, Switch, App } from "antd";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import type { TableColumnsType } from "antd";
import UniversalSearchBox from "@/Components/UniversalSearchBox";
import usePageRefresh from "@/Hooks/usePageRefresh";
import dayjs from "dayjs";
import { formatCompanyDate, formatCompanyDateTime } from "@/lib/companyDateTime";
import OfferDetailDrawer from "@/Features/Offers/OfferDetailDrawer";
import { OFFER_TABLE_COLUMNS_V2 } from "@/Features/Offers/Columns/v2";
import { useTd } from "@/Hooks/useDynamicTranslation";

interface OffersIndexProps {
    pageTitle: string;
    offers: {
        data: Offer[];
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
    developers: { id: number; name: string }[];
    filters: {
        search?: string;
        active_only?: string;
        developer_id?: string;
    };
}

const Index = ({
    pageTitle,
    offers,
    developers,
    filters,
}: OffersIndexProps) => {
    const { td } = useTd();
    const {
        handleAction,
        handleClose,
        action,
        selected: offer,
    } = useGenericEntityAction<Offer>();

    const { t } = useTranslation();
    const { message } = App.useApp();
    const { refresh, isRefreshing } = usePageRefresh();
    const [togglingId, setTogglingId] = useState<number | null>(null);
    const [activeFilter, setActiveFilter] = useState<string | undefined>(
        filters.active_only,
    );
    const [developerFilter, setDeveloperFilter] = useState<string | undefined>(
        filters.developer_id,
    );

    const handleToggleActive = async (record: Offer) => {
        setTogglingId(record.id);
        try {
            const res = await fetch(route("offers.toggle", record.id), {
                method: "POST",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    "X-CSRF-TOKEN":
                        document
                            .querySelector('meta[name="csrf-token"]')
                            ?.getAttribute("content") ?? "",
                    Accept: "application/json",
                },
            });
            const result = await res.json();
            if (result.status === "success") {
                router.reload({ only: ["offers"] });
            } else {
                message.error(result.message || "Failed to toggle offer");
            }
        } catch {
            message.error(td("Failed to toggle offer", { source: "en" }));
        } finally {
            setTogglingId(null);
        }
    };

    const applyFilter = (key: string, value: string | undefined) => {
        const params: Record<string, string | undefined> = {
            ...filters,
            [key]: value,
            page: undefined,
        };
        Object.keys(params).forEach(
            (k) => params[k] === undefined && delete params[k],
        );
        router.get(route("offers.index"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    // Five columns that fit without sideways scrolling (crm.offers-table-v2).
    const tableV2 =
        usePage<any>().props.featureFlags?.["crm.offers-table-v2"] === true;

    const columns: TableColumnsType<Offer> = useMemo(
        () =>
            tableV2
                ? OFFER_TABLE_COLUMNS_V2({
                      onAction: handleAction,
                      onToggleActive: handleToggleActive,
                      togglingId,
                      td,
                  })
                : [
            {
                title: td("Name", { source: "en" }),
                dataIndex: "name",
                key: "name",
                width: 200,
                render: (name: string, record: Offer) => (
                    <a onClick={() => handleAction("view", record)}>{name}</a>
                ),
            },
            {
                title: td("Developer", { source: "en" }),
                key: "developer",
                width: 150,
                render: (_, record) =>
                    record.developer?.name ?? (
                        <span className="text-gray-400">-</span>
                    ),
            },
            {
                title: td("Type", { source: "en" }),
                dataIndex: "type",
                key: "type",
                width: 120,
                render: (type: string) => (
                    <Tag
                        color={
                            type === "percentage"
                                ? "blue"
                                : type === "perks"
                                  ? "purple"
                                  : "green"
                        }
                    >
                        {type === "percentage"
                            ? "Percentage"
                            : type === "perks"
                              ? "Perks"
                              : "Fixed"}
                    </Tag>
                ),
            },
            {
                title: td("Value", { source: "en" }),
                key: "value",
                width: 120,
                align: "right",
                render: (_, record) =>
                    record.type === "perks"
                        ? "—"
                        : record.type === "percentage"
                          ? `${record.value}%`
                          : `${Number(record.value).toLocaleString("en-GB")}`,
            },
            {
                title: td("Max Cap", { source: "en" }),
                dataIndex: "max_discount_amount",
                key: "max_discount_amount",
                width: 120,
                align: "right",
                render: (v: number | null) =>
                    v !== null ? Number(v).toLocaleString("en-GB") : "-",
            },
            {
                title: td("Unit Types", { source: "en" }),
                dataIndex: "unit_types_count",
                key: "unit_types_count",
                width: 100,
                align: "center",
                render: (count: number | undefined) => (
                    <span
                        className={
                            count
                                ? "text-blue-600 font-medium"
                                : "text-gray-400"
                        }
                    >
                        {count ?? 0}
                    </span>
                ),
            },
            {
                title: td("Applied", { source: "en" }),
                dataIndex: "deal_applications_count",
                key: "deal_applications_count",
                width: 80,
                align: "center",
                render: (count: number) => count || 0,
            },
            {
                title: td("Date Range", { source: "en" }),
                key: "date_range",
                width: 200,
                render: (_, record) => {
                    if (!record.starts_at && !record.ends_at) return "-";
                    const start = record.starts_at
                        ? formatCompanyDate(record.starts_at)
                        : "No start";
                    const end = record.ends_at
                        ? formatCompanyDate(record.ends_at)
                        : "No end";
                    return `${start} → ${end}`;
                },
            },
            {
                title: td("Active", { source: "en" }),
                key: "is_active",
                width: 80,
                align: "center",
                render: (_, record) => (
                    <Switch
                        size="small"
                        checked={record.is_active}
                        loading={togglingId === record.id}
                        onChange={() => handleToggleActive(record)}
                    />
                ),
            },
            {
                title: td("Actions", { source: "en" }),
                key: "actions",
                width: 100,
                align: "center",
                render: (_, record) => (
                    <Space size="small">
                        <Button
                            type="text"
                            size="small"
                            icon={<EyeOutlined />}
                            title={td("View", { source: "en" })}
                            onClick={() => handleAction("view", record)}
                        />
                        <Button
                            type="text"
                            size="small"
                            icon={<EditOutlined />}
                            title={td("Edit", { source: "en" })}
                            onClick={() => handleAction("edit", record)}
                        />
                        {!record.is_active && (
                            <Button
                                type="text"
                                size="small"
                                danger
                                icon={<DeleteOutlined />}
                                title={td("Delete", { source: "en" })}
                                onClick={() => handleAction("delete", record)}
                            />
                        )}
                    </Space>
                ),
            },
        ],
        [tableV2, handleAction, togglingId],
    );

    return (
        <>
            <PageLayout
                title={t("app.offers.title")}
                breadcrumbs={[{ name: t("app.offers.title") }]}
                searchComp={
                    <UniversalSearchBox
                        placeholder={td("Search offers by name...", { source: "en" })}
                        className="w-full"
                    />
                }
            >
                <div className="max-w-7xl mx-auto space-y-6">
                    <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                        <div className="flex items-center gap-3">
                            <Button
                                type="primary"
                                icon={<PlusOutlined />}
                                onClick={() => handleAction("add")}
                            >
                                {td("Create Offer", { source: "en" })}
                            </Button>
                            <Button
                                icon={<ReloadOutlined spin={isRefreshing} />}
                                onClick={refresh}
                                disabled={isRefreshing}
                                type="text"
                            >
                                {td("Refresh", { source: "en" })}
                            </Button>
                        </div>

                        <div className="flex items-center gap-3">
                            <Select
                                placeholder={td("Developer", { source: "en" })}
                                value={developerFilter}
                                onChange={(v) => {
                                    setDeveloperFilter(v);
                                    applyFilter("developer_id", v);
                                }}
                                allowClear
                                style={{ width: 180 }}
                                size="small"
                                showSearch
                                filterOption={(input, option) =>
                                    (option?.label ?? "")
                                        .toString()
                                        .toLowerCase()
                                        .includes(input.toLowerCase())
                                }
                                options={developers.map((d) => ({
                                    label: d.name,
                                    value: String(d.id),
                                }))}
                            />
                            <Select
                                placeholder={td("Status", { source: "en" })}
                                value={activeFilter}
                                onChange={(v) => {
                                    setActiveFilter(v);
                                    applyFilter("active_only", v);
                                }}
                                allowClear
                                style={{ width: 130 }}
                                size="small"
                                options={[
                                    { label: td("Active", { source: "en" }), value: "1" },
                                    { label: td("All", { source: "en" }), value: "0" },
                                ]}
                            />
                        </div>
                    </div>

                    <DataTable
                        columns={columns}
                        dataSource={offers.data}
                        containerClassName={tableV2 ? "dr-table-v2" : undefined}
                        tableLayout={tableV2 ? "fixed" : undefined}
                        stickyActionsColumn={!tableV2}
                        rowKey="id"
                        paginationData={{
                            current_page: offers.current_page,
                            last_page: offers.last_page,
                            per_page: offers.per_page,
                            total: offers.total,
                            from: offers.from,
                            to: offers.to,
                        }}
                        onPageChange={(page) => {
                            router.get(
                                route("offers.index"),
                                { ...filters, page },
                                { preserveState: true, preserveScroll: true },
                            );
                        }}
                        scroll={
                            tableV2
                                ? { y: "calc(100vh - 280px)" }
                                : { x: 1000, y: "calc(100vh - 280px)" }
                        }
                        size="small"
                    />
                </div>
            </PageLayout>

            <OfferFormModal
                open={["add", "edit"].includes(action ?? "")}
                onClose={handleClose}
                offer={action === "edit" ? offer : null}
            />

            <OfferDetailDrawer
                open={action === "view"}
                onClose={handleClose}
                offerId={offer?.id ?? null}
                onEdit={(o: Offer) => handleAction("edit", o)}
            />

            <DeleteOffer
                open={action === "delete"}
                onClose={() => handleClose()}
                offer={action === "delete" ? (offer ?? undefined) : undefined}
            />
        </>
    );
};

Index.layout = (page: React.ReactNode) => (
    <DashboardLayout>
        <App>{page}</App>
    </DashboardLayout>
);

export default Index;
