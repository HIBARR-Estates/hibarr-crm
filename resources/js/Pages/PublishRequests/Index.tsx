import { useState } from "react";
import { usePage } from "@inertiajs/react";
import DashboardLayout from "../../Components/DashboardLayout";
import PageLayout from "../../Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import {
    Tag,
    Button,
    Segmented,
    Space,
    Tooltip,
    Modal,
    Input,
    Empty,
} from "antd";
import {
    CheckCircleOutlined,
    CloseCircleOutlined,
    ClockCircleOutlined,
    EyeOutlined,
} from "@ant-design/icons";
import type { TableColumnsType } from "antd";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import { useApiQuery } from "@/lib/api/client";
import { useApiMutate } from "@/lib/api/client/useApiMutate";
import type { ApiSuccessResponse } from "@/lib/api/types";
import { generatePropertySubtitle } from "@/lib/utils";
import { formatCompanyDateTime } from "@/lib/companyDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { REQUEST_TABLE_COLUMNS_V2 } from "@/Features/Requests/Columns/v2";

interface PublishRequest {
    id: number;
    property_id: number;
    requesting_agent_id: number;
    company_id: number;
    status: "pending" | "approved" | "rejected";
    message: string | null;
    response_message: string | null;
    reviewed_by: number | null;
    reviewed_at: string | null;
    created_at: string;
    updated_at: string;
    property?: {
        id: number;
        title: string;
        display_title: string;
        reference_code: string;
    };
    requesting_agent?: {
        id: number;
        name: string;
        email: string;
        image: string | null;
    };
    reviewer?: {
        id: number;
        name: string;
        email: string;
    };
}

interface PaginatedResponse {
    data: PublishRequest[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

const statusColors: Record<string, string> = {
    pending: "orange",
    approved: "green",
    rejected: "red",
};

const statusIcons: Record<string, React.ReactNode> = {
    pending: <ClockCircleOutlined />,
    approved: <CheckCircleOutlined />,
    rejected: <CloseCircleOutlined />,
};

const Index = () => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { props } = usePage<any>();
    const isSalesManager =
        props.auth?.permissions?.manage_property_publish_requests === "all" ||
        props.auth?.permissions?.manage_property_publish_requests === 4;

    const [direction, setDirection] = useState<string>("all");
    const [statusFilter, setStatusFilter] = useState<string>("");
    const [page, setPage] = useState(1);

    // Response modal state
    const [respondModal, setRespondModal] = useState<{
        open: boolean;
        action: "approve" | "reject" | null;
        request: PublishRequest | null;
    }>({ open: false, action: null, request: null });
    const [responseMessage, setResponseMessage] = useState("");

    // Detail modal state
    const [detailModal, setDetailModal] = useState<{
        open: boolean;
        request: PublishRequest | null;
    }>({ open: false, request: null });

    // Build query params
    const params: Record<string, string | number> = { page };
    if (direction !== "all") params.direction = direction;
    if (statusFilter) params.status = statusFilter;

    // Fetch requests
    const { data, isLoading, refetch } = useApiQuery<{
        data: PaginatedResponse;
    }>({
        path: route("publish-requests.index"),
        params,
    });

    const requests = data?.data?.data ?? [];
    const pagination = data?.data;

    // Approve mutation
    const { mutate: approveRequest, isPending: isApproving } = useApiMutate<
        { response_message?: string },
        any,
        ApiSuccessResponse<any>
    >(
        respondModal.request
            ? route("publish-requests.approve", respondModal.request.id)
            : "",
        "POST",
        () => {
            setRespondModal({ open: false, action: null, request: null });
            setResponseMessage("");
            refetch();
        },
    );

    // Reject mutation
    const { mutate: rejectRequest, isPending: isRejecting } = useApiMutate<
        { response_message?: string },
        any,
        ApiSuccessResponse<any>
    >(
        respondModal.request
            ? route("publish-requests.reject", respondModal.request.id)
            : "",
        "POST",
        () => {
            setRespondModal({ open: false, action: null, request: null });
            setResponseMessage("");
            refetch();
        },
    );

    const handleRespond = (
        request: PublishRequest,
        action: "approve" | "reject",
    ) => {
        setRespondModal({ open: true, action, request });
    };

    const handleSubmitResponse = () => {
        const payload = responseMessage
            ? { response_message: responseMessage }
            : {};
        if (respondModal.action === "approve") {
            approveRequest(payload);
        } else {
            rejectRequest(payload);
        }
    };

    const legacyColumns: TableColumnsType<PublishRequest> = [
        {
            title: td("Property", { source: "en" }),
            key: "property",
            render: (_, record) => {
                const propertyTitle =
                    (record.property &&
                        generatePropertySubtitle(record.property as any)) ||
                    record.property?.display_title ||
                    record.property?.title ||
                    "N/A";

                return (
                    <div>
                        <a
                            href={`/account/properties/${record.property?.id}`}
                            className="font-medium"
                        >
                            {propertyTitle}
                        </a>
                        {record.property?.reference_code && (
                            <div className="text-xs text-gray-500">
                                {record.property.reference_code}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: td("Requesting Agent", { source: "en" }),
            key: "requesting_agent",
            render: (_, record) => (
                <span>{record.requesting_agent?.name || "Unknown"}</span>
            ),
        },
        {
            title: td("Status", { source: "en" }),
            key: "status",
            width: 130,
            render: (_, record) => (
                <Tag
                    icon={statusIcons[record.status]}
                    color={statusColors[record.status]}
                >
                    {record.status.charAt(0).toUpperCase() +
                        record.status.slice(1)}
                </Tag>
            ),
        },
        {
            title: td("Message", { source: "en" }),
            key: "message",
            ellipsis: true,
            render: (_, record) => (
                <span className="text-gray-600">
                    {record.message || (
                        <span className="italic text-gray-400">{td("No message", { source: "en" })}</span>
                    )}
                </span>
            ),
        },
        {
            title: td("Submitted", { source: "en" }),
            key: "created_at",
            width: 160,
            render: (_, record) => formatCompanyDateTime(record.created_at),
        },
        {
            title: td("Reviewer", { source: "en" }),
            key: "reviewer",
            width: 150,
            render: (_, record) => (
                <span>
                    {record.reviewer?.name || (
                        <span className="text-gray-400 italic">-</span>
                    )}
                </span>
            ),
        },
        {
            title: td("Actions", { source: "en" }),
            key: "actions",
            width: 200,
            render: (_, record) => (
                <Space>
                    <Tooltip title={td("View details", { source: "en" })}>
                        <Button
                            size="small"
                            icon={<EyeOutlined />}
                            onClick={() =>
                                setDetailModal({ open: true, request: record })
                            }
                        />
                    </Tooltip>
                    {isSalesManager && record.status === "pending" && (
                        <>
                            <Button
                                size="small"
                                type="primary"
                                onClick={() => handleRespond(record, "approve")}
                            >
                                {td("Approve", { source: "en" })}
                            </Button>
                            <Button
                                size="small"
                                danger
                                onClick={() => handleRespond(record, "reject")}
                            >
                                {td("Reject", { source: "en" })}
                            </Button>
                        </>
                    )}
                </Space>
            ),
        },
    ];

    // Five columns that fit without sideways scrolling (crm.requests-table-v2).
    const tableV2 =
        usePage<any>().props.featureFlags?.["crm.requests-table-v2"] === true;

    const columns: TableColumnsType<PublishRequest> = tableV2
        ? REQUEST_TABLE_COLUMNS_V2<PublishRequest & any>({
              kind: "publish",
              statusColors,
              getPropertyTitle: (record) =>
                  (record.property && generatePropertySubtitle(record.property as any)) || record.property?.display_title || record.property?.title || "N/A",
              canRespond: (record) => isSalesManager && record.status === "pending",
              negativeAction: { key: "reject", label: td("Reject", { source: "en" }) },
              onRespond: (record, action) =>
                  handleRespond(record, action as any),
              onView: (record) => setDetailModal({ open: true, request: record }),
              dateLabel: td("Submitted", { source: "en" }),
              td,
          })
        : legacyColumns;

    return (
        <DashboardLayout>
            <PageLayout
                title={t("app.properties.actions.publish_requests")}
                breadcrumbs={[
                    {
                        name: t("app.menu.properties"),
                        url: route("properties.index"),
                    },
                    { name: t("app.properties.actions.publish_requests") },
                ]}
            >
                <div className="max-w-7xl mx-auto space-y-6">
                    <div className="mb-4 flex items-center justify-between gap-4 flex-wrap">
                        <Segmented
                            options={[
                                { label: td("All", { source: "en" }), value: "all" },
                                { label: td("My Requests", { source: "en" }), value: "mine" },
                                ...(isSalesManager
                                    ? [
                                          {
                                              label: td("Pending Review", { source: "en" }),
                                              value: "pending_review",
                                          },
                                      ]
                                    : []),
                            ]}
                            value={direction}
                            onChange={(val) => {
                                setDirection(val as string);
                                setPage(1);
                            }}
                        />
                        <Space>
                            <Segmented
                                options={[
                                    { label: td("All Statuses", { source: "en" }), value: "" },
                                    { label: td("Pending", { source: "en" }), value: "pending" },
                                    { label: td("Approved", { source: "en" }), value: "approved" },
                                    { label: td("Rejected", { source: "en" }), value: "rejected" },
                                ]}
                                value={statusFilter}
                                onChange={(val) => {
                                    setStatusFilter(val as string);
                                    setPage(1);
                                }}
                            />
                        </Space>
                    </div>

                    <DataTable
                        dataSource={requests}
                        columns={columns}
                        containerClassName={tableV2 ? "dr-table-v2" : undefined}
                        tableLayout={tableV2 ? "fixed" : undefined}
                        stickyActionsColumn={!tableV2}
                        rowKey="id"
                        loading={isLoading}
                        paginationData={
                            pagination
                                ? ({
                                      current_page: pagination.current_page,
                                      last_page: pagination.last_page,
                                      per_page: pagination.per_page,
                                      total: pagination.total,
                                      from: null,
                                      to: null,
                                  } as LaravelPaginationMeta)
                                : null
                        }
                        onPageChange={(p) => setPage(p)}
                        emptyState={{ description: "No publish requests yet" }}
                        scroll={tableV2 ? { y: "calc(100vh - 280px)" } : { x: 1000, y: "calc(100vh - 280px)" }}
                    />
                </div>

                {/* Approve/Reject Response Modal */}
                <Modal
                    title={
                        respondModal.action === "approve"
                            ? "Approve Publish Request"
                            : "Reject Publish Request"
                    }
                    open={respondModal.open}
                    onOk={handleSubmitResponse}
                    onCancel={() => {
                        if (!isApproving && !isRejecting) {
                            setRespondModal({
                                open: false,
                                action: null,
                                request: null,
                            });
                            setResponseMessage("");
                        }
                    }}
                    confirmLoading={isApproving || isRejecting}
                    okText={
                        respondModal.action === "approve" ? "Approve" : "Reject"
                    }
                    okButtonProps={{
                        danger: respondModal.action === "reject",
                    }}
                >
                    {respondModal.request && (
                        <div className="py-2">
                            <p className="mb-2">
                                <strong>{td("Property:", { source: "en" })}</strong>{" "}
                                {respondModal.request.property?.display_title ||
                                    respondModal.request.property?.title}
                            </p>
                            <p className="mb-2 text-gray-500 text-sm">
                                <strong>{td("Ref:", { source: "en" })}</strong>{" "}
                                {respondModal.request.property?.reference_code}
                            </p>
                            <p className="mb-2">
                                <strong>{td("Requesting Agent:", { source: "en" })}</strong>{" "}
                                {respondModal.request.requesting_agent?.name}
                            </p>
                            {respondModal.request.message && (
                                <p className="mb-3 text-gray-600">
                                    <strong>Agent&apos;s Message:</strong>{" "}
                                    {respondModal.request.message}
                                </p>
                            )}
                            <Input.TextArea
                                placeholder={
                                    respondModal.action === "approve"
                                        ? "Optional message to the agent"
                                        : "Optional reason for rejection"
                                }
                                value={responseMessage}
                                onChange={(e) =>
                                    setResponseMessage(e.target.value)
                                }
                                rows={3}
                                maxLength={1000}
                                showCount
                            />
                        </div>
                    )}
                </Modal>

                {/* Detail Modal */}
                <Modal
                    title={td("Publish Request Details", { source: "en" })}
                    open={detailModal.open}
                    onCancel={() =>
                        setDetailModal({ open: false, request: null })
                    }
                    footer={null}
                    width={500}
                >
                    {detailModal.request && (
                        <div className="py-2 space-y-3">
                            <div>
                                <span className="text-gray-500 text-sm">
                                    {td("Property", { source: "en" })}
                                </span>
                                <div className="font-medium">
                                    {detailModal.request.property
                                        ?.display_title ||
                                        detailModal.request.property?.title}
                                </div>
                                <div className="text-xs text-gray-500">
                                    {
                                        detailModal.request.property
                                            ?.reference_code
                                    }
                                </div>
                            </div>
                            <div>
                                <span className="text-gray-500 text-sm">
                                    {td("Requesting Agent", { source: "en" })}
                                </span>
                                <div>
                                    {detailModal.request.requesting_agent?.name}
                                </div>
                                <div className="text-xs text-gray-500">
                                    {
                                        detailModal.request.requesting_agent
                                            ?.email
                                    }
                                </div>
                            </div>
                            <div>
                                <span className="text-gray-500 text-sm">
                                    {td("Status", { source: "en" })}
                                </span>
                                <div>
                                    <Tag
                                        icon={
                                            statusIcons[
                                                detailModal.request.status
                                            ]
                                        }
                                        color={
                                            statusColors[
                                                detailModal.request.status
                                            ]
                                        }
                                    >
                                        {detailModal.request.status
                                            .charAt(0)
                                            .toUpperCase() +
                                            detailModal.request.status.slice(1)}
                                    </Tag>
                                </div>
                            </div>
                            {detailModal.request.message && (
                                <div>
                                    <span className="text-gray-500 text-sm">
                                        Agent&apos;s Message
                                    </span>
                                    <div>{detailModal.request.message}</div>
                                </div>
                            )}
                            {detailModal.request.response_message && (
                                <div>
                                    <span className="text-gray-500 text-sm">
                                        Reviewer&apos;s Response
                                    </span>
                                    <div>
                                        {detailModal.request.response_message}
                                    </div>
                                </div>
                            )}
                            {detailModal.request.reviewer && (
                                <div>
                                    <span className="text-gray-500 text-sm">
                                        {td("Reviewed By", { source: "en" })}
                                    </span>
                                    <div>
                                        {detailModal.request.reviewer.name}
                                    </div>
                                </div>
                            )}
                            <div>
                                <span className="text-gray-500 text-sm">
                                    {td("Submitted At", { source: "en" })}
                                </span>
                                <div>
                                    {formatCompanyDateTime(
                                        detailModal.request.created_at,
                                    )}
                                </div>
                            </div>
                            {detailModal.request.reviewed_at && (
                                <div>
                                    <span className="text-gray-500 text-sm">
                                        {td("Reviewed At", { source: "en" })}
                                    </span>
                                    <div>
                                        {formatCompanyDateTime(
                                            detailModal.request.reviewed_at,
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                </Modal>
            </PageLayout>
        </DashboardLayout>
    );
};

export default Index;
