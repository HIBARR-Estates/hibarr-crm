import React, { useState, useMemo } from "react";
import {
    Card,
    Form,
    Input,
    InputNumber,
    DatePicker,
    Button,
    Tag,
    Empty,
    Spin,
    Popconfirm,
    Modal,
} from "antd";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import { motion } from "framer-motion";
import {
    Plus,
    Pencil,
    Trash2,
    CalendarDays,
    XCircle,
    RefreshCw,
} from "lucide-react";
import dayjs from "dayjs";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import {
    useMlmCycles,
    useMlmCycleDetail,
    useCreateCycle,
    useUpdateCycle,
    useDeleteCycle,
    useForceCompleteEnrollment,
    useResnapshot,
    useMlmSettings,
} from "@/Features/Mlm/api";
import {
    CycleStatusBadge,
    EnrollmentStatusBadge,
} from "@/Features/Mlm/Components";
import type {
    MlmCycle,
    MlmCycleFormData,
    CycleStatus,
} from "@/Features/Mlm/types";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { usePage } from "@inertiajs/react";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props extends PageProps {}

/* ------------------------------------------------------------------ */
/*  Create / Edit Modal                                                */
/* ------------------------------------------------------------------ */
const CycleFormModal: React.FC<{
    open: boolean;
    editingCycle: MlmCycle | null;
    defaultOverflow: number;
    onClose: () => void;
    onSaved: () => void;
}> = ({ open, editingCycle, defaultOverflow, onClose, onSaved }) => {
    const { td } = useTd();
    const [form] = Form.useForm();

    const isEdit = !!editingCycle;
    const title = isEdit
        ? `Edit Cycle: ${editingCycle!.name}`
        : "Create New Cycle";

    const handleSuccess = () => {
        onSaved();
        onClose();
    };

    const createCycle = useCreateCycle(handleSuccess);
    const updateCycle = useUpdateCycle(editingCycle?.id ?? 0, handleSuccess);
    const isSaving = createCycle.isPending || updateCycle.isPending;

    React.useEffect(() => {
        if (open) {
            if (editingCycle) {
                form.setFieldsValue({
                    name: editingCycle.name,
                    start_date: dayjs(editingCycle.start_date),
                    end_date: dayjs(editingCycle.end_date),
                    max_overflow_multiplier:
                        editingCycle.max_overflow_multiplier,
                });
            } else {
                form.resetFields();
                form.setFieldsValue({
                    max_overflow_multiplier: defaultOverflow,
                });
            }
        }
    }, [open, editingCycle, form, defaultOverflow]);

    const handleSubmit = async () => {
        try {
            const values = await form.validateFields();
            const payload: MlmCycleFormData = {
                name: values.name,
                start_date: values.start_date.format("YYYY-MM-DD"),
                end_date: values.end_date.format("YYYY-MM-DD"),
                max_overflow_multiplier: values.max_overflow_multiplier,
            };

            if (isEdit) {
                updateCycle.mutate(payload);
            } else {
                createCycle.mutate(payload);
            }
        } catch {
            // form validation failed
        }
    };

    return (
        <Modal
            title={title}
            open={open}
            onCancel={onClose}
            onOk={handleSubmit}
            confirmLoading={isSaving}
            okText={isEdit ? "Save Changes" : "Create Cycle"}
            destroyOnClose
        >
            <Form form={form} layout="vertical" className="mt-4">
                <Form.Item
                    label={td("Cycle Name", { source: "en" })}
                    name="name"
                    rules={[
                        { required: true, message: "Required" },
                        { max: 100, message: "Max 100 characters" },
                    ]}
                >
                    <Input placeholder="e.g. Q1 2026" />
                </Form.Item>

                <Form.Item
                    label={td("Start Date", { source: "en" })}
                    name="start_date"
                    rules={[{ required: true, message: "Required" }]}
                >
                    <DatePicker className="w-full" />
                </Form.Item>

                <Form.Item
                    label={td("End Date", { source: "en" })}
                    name="end_date"
                    rules={[{ required: true, message: "Required" }]}
                >
                    <DatePicker className="w-full" />
                </Form.Item>
                {/* 
                <Form.Item
                    label="Overflow Multiplier"
                    name="max_overflow_multiplier"
                    tooltip="When an agent doesn't meet criteria within this cycle, they can continue for (duration × multiplier) extra days. 0 disables overflow."
                    rules={[{ required: true, message: "Required" }]}
                >
                    <InputNumber
                        min={0}
                        max={5}
                        step={0.1}
                        className="w-full"
                    />
                </Form.Item> */}
            </Form>
        </Modal>
    );
};

/* ------------------------------------------------------------------ */
/*  Force-Complete Button (own hook per row)                            */
/* ------------------------------------------------------------------ */
const ForceCompleteButton: React.FC<{
    cycleId: number;
    enrollmentId: number;
    onCompleted: () => void;
}> = ({ cycleId, enrollmentId, onCompleted }) => {
    const { td } = useTd();
    const mutation = useForceCompleteEnrollment(
        cycleId,
        enrollmentId,
        onCompleted,
    );

    return (
        <Popconfirm
            title={td("Force-complete this enrollment?", { source: "en" })}
            description={td("The agent's cycle will end and they will be re-enrolled in the current cycle.", { source: "en" })}
            onConfirm={() => mutation.mutate({})}
        >
            <Button
                size="small"
                danger
                icon={<XCircle size={12} />}
                loading={mutation.isPending}
            >
                {td("End", { source: "en" })}
            </Button>
        </Popconfirm>
    );
};

/* ------------------------------------------------------------------ */
/*  Delete Cycle Button (own hook per row)                             */
/* ------------------------------------------------------------------ */
const DeleteCycleButton: React.FC<{
    cycleId: number;
    onDeleted: () => void;
}> = ({ cycleId, onDeleted }) => {
    const { td } = useTd();
    const mutation = useDeleteCycle(cycleId, onDeleted);

    return (
        <Popconfirm
            title={td("Delete this cycle?", { source: "en" })}
            onConfirm={() => mutation.mutate({})}
        >
            <Button
                size="small"
                type="text"
                danger
                icon={<Trash2 size={14} />}
                loading={mutation.isPending}
            />
        </Popconfirm>
    );
};

/* ------------------------------------------------------------------ */
/*  Resnapshot Button (active cycles — emergency correction)           */
/* ------------------------------------------------------------------ */
const ResnapshotButton: React.FC<{
    cycleId: number;
    onCompleted: () => void;
}> = ({ cycleId, onCompleted }) => {
    const { td } = useTd();
    const mutation = useResnapshot(cycleId, onCompleted);

    return (
        <Popconfirm
            title={td("Re-snapshot levels for this cycle?", { source: "en" })}
            description={td("This will update the frozen level rules used for commission calculations. Already-calculated commissions are not affected.", { source: "en" })}
            onConfirm={() => mutation.mutate({})}
            okText={td("Re-snapshot", { source: "en" })}
        >
            <Button
                size="small"
                type="text"
                icon={<RefreshCw size={14} />}
                loading={mutation.isPending}
                title={td("Re-snapshot levels", { source: "en" })}
            />
        </Popconfirm>
    );
};

/* ------------------------------------------------------------------ */
/*  Expandable Enrollment Row                                          */
/* ------------------------------------------------------------------ */
const EnrollmentSubTable: React.FC<{ cycleId: number }> = ({ cycleId }) => {
    const { td } = useTd();
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const { data, isLoading, refetch } = useMlmCycleDetail(cycleId);
    const enrollments = (data as any)?.data?.enrollments ?? [];

    const legacyColumns = [
        {
            title: td("Agent", { source: "en" }),
            key: "agent",
            render: (_: any, r: any) => (
                <div>
                    <div className="font-medium text-sm">{r.agent_name}</div>
                    <div className="text-xs text-gray-500">{r.agent_email}</div>
                </div>
            ),
        },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            render: (v: string) => <EnrollmentStatusBadge status={v as any} />,
        },
        {
            title: td("Start", { source: "en" }),
            dataIndex: "effective_start_date",
            key: "start",
            render: (v: string) => formatCompanyDate(v, "-"),
        },
        {
            title: td("End", { source: "en" }),
            dataIndex: "effective_end_date",
            key: "end",
            render: (v: string) => formatCompanyDate(v, "-"),
        },
        {
            title: td("Individual Sales", { source: "en" }),
            key: "nsa",
            align: "right" as const,
            render: (_: any, r: any) => r.metrics?.nsa ?? 0,
        },
        {
            title: td("Team Sales", { source: "en" }),
            key: "nsd",
            align: "right" as const,
            render: (_: any, r: any) => r.metrics?.nsd ?? 0,
        },
        {
            title: td("Individual Revenue", { source: "en" }),
            key: "vsa",
            align: "right" as const,
            render: (_: any, r: any) =>
                `${currencySymbol}${(r.metrics?.vsa ?? 0).toLocaleString()}`,
        },
        {
            title: td("Team Revenue", { source: "en" }),
            key: "vsd",
            align: "right" as const,
            render: (_: any, r: any) =>
                `${currencySymbol}${(r.metrics?.vsd ?? 0).toLocaleString()}`,
        },
        {
            title: td("Level", { source: "en" }),
            key: "level",
            render: (_: any, r: any) =>
                r.level_achieved ? (
                    <Tag color="gold">{r.level_achieved}</Tag>
                ) : (
                    <Tag>—</Tag>
                ),
        },
        {
            title: td("Overflow", { source: "en" }),
            key: "overflow",
            render: (_: any, r: any) =>
                r.is_overflowing ? (
                    <Tag color="orange">Yes — {r.days_remaining}d left</Tag>
                ) : (
                    <span className="text-gray-400 text-xs">{td("No", { source: "en" })}</span>
                ),
        },
        {
            title: "",
            key: "actions",
            width: 100,
            render: (_: any, r: any) =>
                r.status === "active" || r.status === "extended" ? (
                    <ForceCompleteButton
                        cycleId={cycleId}
                        enrollmentId={r.id}
                        onCompleted={() => refetch()}
                    />
                ) : null,
        },
    ];

    // Five columns that fit without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const columnsV2 = [
        {
            title: `${td("Agent", { source: "en" })} · ${td("Level", { source: "en" })}`,
            key: "agent",
            width: "24%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, r: any) => (
                <div className="min-w-0">
                    <div className="truncate font-semibold" style={{ fontSize: 14, color: T.NAVY }}>
                        {r.agent_name}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {r.level_achieved ?? r.agent_email}
                    </div>
                </div>
            ),
        },
        {
            title: `${td("Status", { source: "en" })} · ${td("Period", { source: "en" })}`,
            key: "status",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, r: any) => (
                <div className="flex flex-col items-start gap-1">
                    <EnrollmentStatusBadge status={r.status as any} />
                    <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {formatCompanyDate(r.effective_start_date, "-")} → {formatCompanyDate(r.effective_end_date, "-")}
                    </span>
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{`${td("Sales", { source: "en" })} · ${td("Team", { source: "en" })}`}</span>,
            key: "sales",
            width: "16%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, r: any) => (
                <div className="tabular-nums">
                    <div className="font-semibold" style={{ fontSize: 14, color: T.TEXT }}>{r.metrics?.nsa ?? 0}</div>
                    <div style={{ fontSize: 12, color: T.TEXT_MUTED }}>{r.metrics?.nsd ?? 0} {td("team", { source: "en" })}</div>
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{`${td("Revenue", { source: "en" })} · ${td("Team", { source: "en" })}`}</span>,
            key: "revenue",
            width: "20%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, r: any) => (
                <div className="tabular-nums min-w-0">
                    <div className="font-semibold truncate" style={{ fontSize: 14, color: T.TEXT }}>
                        {currencySymbol}{(r.metrics?.vsa ?? 0).toLocaleString()}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {currencySymbol}{(r.metrics?.vsd ?? 0).toLocaleString()} {td("team", { source: "en" })}
                    </div>
                </div>
            ),
        },
        {
            ...(legacyColumns[9] as any),
            title: td("Overflow", { source: "en" }),
            width: "18%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
        },
        {
            ...(legacyColumns[10] as any),
            title: <span className="sr-only">{td("Actions", { source: "en" })}</span>,
            width: 90,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "right" }),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    return (
        <div className="p-2 bg-gray-50 rounded">
            <DataTable
                columns={columns}
                dataSource={enrollments}
                containerClassName={tableV2 ? "dr-table-v2" : undefined}
                tableLayout={tableV2 ? "fixed" : undefined}
                stickyActionsColumn={!tableV2}
                rowKey="id"
                size="small"
                loading={isLoading}
                scroll={tableV2 ? undefined : { x: "max-content" }}
                emptyState={{ description: "No enrollments in this cycle" }}
            />
        </div>
    );
};

/* ------------------------------------------------------------------ */
/*  Main Page                                                          */
/* ------------------------------------------------------------------ */
const CycleManagement: React.FC<Props> = () => {
    const { td } = useTd();
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const { data, isLoading, refetch } = useMlmCycles({
        page,
        per_page: 15,
    });
    const cycles = (data as any) ?? {
        data: [],
        total: 0,
        current_page: 1,
        per_page: 15,
    };

    const { data: settingsData } = useMlmSettings();
    const defaultOverflow: number =
        (settingsData as any)?.data?.default_overflow_multiplier ?? 1.0;

    const [modalOpen, setModalOpen] = useState(false);
    const [editingCycle, setEditingCycle] = useState<MlmCycle | null>(null);

    const openCreate = () => {
        setEditingCycle(null);
        setModalOpen(true);
    };

    const openEdit = (cycle: MlmCycle) => {
        setEditingCycle(cycle);
        setModalOpen(true);
    };

    const legacyColumns = [
        {
            title: "#",
            dataIndex: "cycle_number",
            key: "cycle_number",
            width: 60,
        },
        {
            title: td("Name", { source: "en" }),
            dataIndex: "name",
            key: "name",
            render: (v: string) => <span className="font-medium">{v}</span>,
        },
        {
            title: td("Start", { source: "en" }),
            dataIndex: "start_date",
            key: "start_date",
            render: (v: string) => formatCompanyDate(v, "-"),
        },
        {
            title: td("End", { source: "en" }),
            dataIndex: "end_date",
            key: "end_date",
            render: (v: string) => formatCompanyDate(v, "-"),
        },
        {
            title: td("Duration", { source: "en" }),
            dataIndex: "duration_days",
            key: "duration_days",
            render: (v: number) => `${v} days`,
        },
        {
            title: td("Days Left", { source: "en" }),
            dataIndex: "days_remaining",
            key: "days_remaining",
            render: (v: number, record: MlmCycle) =>
                record.status === "active" ? (
                    <Tag color={v <= 7 ? "red" : v <= 14 ? "orange" : "blue"}>
                        {v}d
                    </Tag>
                ) : (
                    <span className="text-gray-400">—</span>
                ),
        },
        // {
        //     title: "Overflow ×",
        //     dataIndex: "max_overflow_multiplier",
        //     key: "overflow",
        //     render: (v: number) => `${Number(v).toFixed(1)}×`,
        // },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            render: (v: string) => <CycleStatusBadge status={v as any} />,
        },
        {
            title: td("Enrollments", { source: "en" }),
            dataIndex: "enrollments_count",
            key: "enrollments_count",
            align: "right" as const,
        },
        {
            title: "",
            key: "actions",
            width: 120,
            render: (_: any, record: MlmCycle) => {
                const isUpcoming = record.status === "upcoming";
                const isActive = record.status === "active";
                const hasEnrollments = (record.enrollments_count ?? 0) > 0;

                return (
                    <div className="flex gap-1">
                        {isUpcoming && (
                            <Button
                                size="small"
                                type="text"
                                icon={<Pencil size={14} />}
                                onClick={() => openEdit(record)}
                            />
                        )}
                        {isUpcoming && !hasEnrollments && (
                            <DeleteCycleButton
                                cycleId={record.id}
                                onDeleted={() => refetch()}
                            />
                        )}
                        {isActive && (
                            <ResnapshotButton
                                cycleId={record.id}
                                onCompleted={() => refetch()}
                            />
                        )}
                    </div>
                );
            },
        },
    ];

    // Four columns that fit without sideways scrolling (crm.mlm-tables-v2).
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.mlm-tables-v2"] === true;

    const columnsV2 = [
        {
            title: td("Cycle", { source: "en" }),
            key: "cycle",
            width: "28%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: MlmCycle) => (
                <div className="min-w-0">
                    <div className="truncate font-semibold" style={{ fontSize: 14, color: T.NAVY }}>
                        #{record.cycle_number} · {record.name}
                    </div>
                </div>
            ),
        },
        {
            title: `${td("Start", { source: "en" })} · ${td("Duration", { source: "en" })}`,
            key: "period",
            width: "26%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: MlmCycle) => (
                <div className="min-w-0">
                    <div className="truncate" style={{ fontSize: 13, color: T.TEXT }}>
                        {formatCompanyDate(record.start_date, "-")} → {formatCompanyDate(record.end_date, "-")}
                    </div>
                    <div style={{ fontSize: 12, color: T.TEXT_MUTED }}>{record.duration_days} {td("days", { source: "en" })}</div>
                </div>
            ),
        },
        {
            title: `${td("Status", { source: "en" })} · ${td("Days Left", { source: "en" })}`,
            key: "status",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: MlmCycle) => (
                <div className="flex flex-col items-start gap-1">
                    <CycleStatusBadge status={record.status as any} />
                    {record.status === "active" && (
                        <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {record.days_remaining} {td("days left", { source: "en" })}
                        </span>
                    )}
                </div>
            ),
        },
        {
            title: <span className="flex justify-end">{td("Enrollments", { source: "en" })}</span>,
            key: "enrollments_count",
            width: "14%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_: any, record: MlmCycle) => (
                <span className="font-semibold tabular-nums" style={{ fontSize: 14, color: T.TEXT }}>
                    {record.enrollments_count ?? 0}
                </span>
            ),
        },
        {
            ...(legacyColumns[legacyColumns.length - 1] as any),
            title: <span className="sr-only">{td("Actions", { source: "en" })}</span>,
            width: 110,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "right" }),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    return (
        <DashboardLayout>
            <PageLayout
                title={t("app.mlm.admin.cycle_management")}
                breadcrumbs={[
                    { name: t("app.mlm.title"), url: "/account/mlm/dashboard" },
                    { name: t("app.mlm.admin.cycle_management") },
                ]}
            >
                <div className="max-w-7xl mx-auto">
                    <motion.div
                        initial={{ opacity: 0, y: 20 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.4 }}
                    >
                        <Card
                            title={
                                <div className="flex items-center gap-2">
                                    <CalendarDays
                                        size={18}
                                        className="text-indigo-500"
                                    />
                                    <span className="font-semibold">
                                        {td("Cycles", { source: "en" })}
                                    </span>
                                </div>
                            }
                            className="shadow-sm"
                            extra={
                                <Button
                                    type="primary"
                                    icon={<Plus size={14} />}
                                    onClick={openCreate}
                                >
                                    {td("New Cycle", { source: "en" })}
                                </Button>
                            }
                        >
                            <DataTable
                                columns={columns}
                                dataSource={cycles.data ?? []}
                                containerClassName={tableV2 ? "dr-table-v2" : undefined}
                                tableLayout={tableV2 ? "fixed" : undefined}
                                stickyActionsColumn={!tableV2}
                                rowKey="id"
                                loading={isLoading}
                                size="middle"
                                paginationData={{
                                    current_page: cycles.current_page ?? 1,
                                    last_page: Math.ceil((cycles.total ?? 0) / (cycles.per_page ?? 15)),
                                    per_page: cycles.per_page ?? 15,
                                    total: cycles.total ?? 0,
                                    from: null,
                                    to: null,
                                }}
                                onPageChange={(p) => setPage(p)}
                                expandable={{
                                    expandedRowRender: (record: MlmCycle) => (
                                        <EnrollmentSubTable
                                            cycleId={record.id}
                                        />
                                    ),
                                    rowExpandable: (record: MlmCycle) =>
                                        (record.enrollments_count ?? 0) > 0,
                                }}
                                emptyState={{ description: "No cycles yet. Click 'New Cycle' to create one." }}
                                scroll={tableV2 ? undefined : { x: "max-content" }}
                            />
                        </Card>
                    </motion.div>

                    <CycleFormModal
                        open={modalOpen}
                        editingCycle={editingCycle}
                        defaultOverflow={defaultOverflow}
                        onClose={() => setModalOpen(false)}
                        onSaved={() => refetch()}
                    />
                </div>
            </PageLayout>
        </DashboardLayout>
    );
};

export default CycleManagement;
