import { Lead } from "@/Types/api/leads";
import { Deal } from "@/Types/api/deals";
import {
    Button,
    Dropdown,
    MenuProps,
    Tag,
    Empty,
} from "antd";
import { DataTable } from "@/Components/DataTable";
import {
    MoreOutlined,
    EditOutlined,
    DeleteOutlined,
    VideoCameraOutlined as VideoCallOutlined,
    PlusOutlined,
    EyeOutlined,
} from "@ant-design/icons";
import { DealFollowup } from "@/Types/api/deal-followup";
import type { TableColumnsType } from "antd";
import { Link, usePage } from "@inertiajs/react";
import { useGenericEntityAction } from "@/Hooks/useGenericEntityAction";
import EditFollowup from "@/Pages/Deals/Components/Tabs/followups/EditFollowup";
import DeleteFollowup from "@/Pages/Deals/Components/Tabs/followups/DeleteFollowup";
import MeetingViewModal from "@/Components/Redesign/modals/MeetingViewModal";
import ViewFollowup from "@/Pages/Deals/Components/Tabs/followups/ViewFollowup";
import { getStatusColor } from "@/lib/utils";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { useUserDateTime } from "@/Hooks/useUserDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";

interface Props {
    lead: Lead;
    followUps: DealFollowup[];
    permissions: Record<string, string>;
    deals: Deal[] | { id: number; name: string }[];
    onScheduleMeeting?: () => void;
}

export default function LeadFollowUpTab({
    lead,
    followUps = [],
    permissions = {},
    deals = [],
    onScheduleMeeting,
}: Props) {
    const { td } = useTd();
    const { props } = usePage();
    const { t } = useTranslation();
    const { formatDate, formatTime } = useUserDateTime();
    const user = props.auth.user;
    const {
        action,
        handleAction,
        handleClose,
        selected: followUp,
    } = useGenericEntityAction<DealFollowup>();

    const dealsForLead = deals.map((d) => ({
        id: d.id,
        name: d.name,
    }));

    const viewDeal = followUp?.deal as Deal | undefined;

    const renderMeetingLink = (record: DealFollowup) => {
        const getPlatformLabel = (location: string) => {
            switch (location) {
                case "office":
                    return "Office Meeting";
                case "phone":
                    return "Phone Meeting";
                case "physical":
                    return "Physical Meeting";
                default:
                    return null;
            }
        };

        const platformLabel = getPlatformLabel(record.location);

        if (platformLabel || !record.meeting_link) {
            return (
                <span className="text-gray-500">
                    {platformLabel || "Office Meeting"}
                </span>
            );
        }

        return (
            <a
                href={record.meeting_link}
                target="_blank"
                rel="noopener noreferrer"
                className="flex items-center space-x-2 text-blue-600 hover:text-blue-800"
            >
                <VideoCallOutlined className="text-blue-500" />
                <span className="underline">{td("Join Meeting", { source: "en" })}</span>
            </a>
        );
    };

    const legacyColumns: TableColumnsType<DealFollowup> = [
        {
            title: td("Meeting Date", { source: "en" }),
            dataIndex: "next_follow_up_date",
            key: "next_follow_up_date",
            width: 160,
            fixed: "left" as const,
            render: (_, record) => (
                <div
                    className="cursor-pointer hover:text-blue-600 transition-colors"
                    onClick={() => handleAction("view", record)}
                >
                    <div className="font-medium whitespace-nowrap">
                        {formatDate(record.next_follow_up_date)}
                    </div>
                    <div className="text-sm text-gray-500 whitespace-nowrap">
                        {formatTime(record.next_follow_up_date)}
                    </div>
                </div>
            ),
        },
        {
            title: t("app.meetings.linked_deal_column"),
            key: "linked_deal",
            width: 160,
            render: (_, record) =>
                record.deal?.id ? (
                    <Link
                        href={route("deals.show", record.deal.id)}
                        className="text-blue-600 hover:underline"
                    >
                        {record.deal.name}
                    </Link>
                ) : (
                    <span className="text-gray-400">—</span>
                ),
        },
        {
            title: td("Meeting Type", { source: "en" }),
            dataIndex: "meeting_type",
            key: "meeting_type",
            width: 140,
            render: (_, record) =>
                record.meeting_type?.name ? (
                    <span>{td(record.meeting_type.name, { source: "en" })}</span>
                ) : (
                    <span className="text-gray-500">--</span>
                ),
        },
        {
            title: td("Meeting Link", { source: "en" }),
            dataIndex: "meeting_link",
            key: "meeting_link",
            width: 150,
            render: (_, record) => renderMeetingLink(record),
        },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            width: 120,
            render: (_, { status }) => (
                <Tag
                    color={getStatusColor(status)}
                    className="capitalize whitespace-nowrap"
                >
                    {status}
                </Tag>
            ),
        },
        {
            title: td("Actions", { source: "en" }),
            key: "actions",
            width: 80,
            fixed: "right" as const,
            render: (_, record) => {
                if (!record.added_by) {
                    return null;
                }

                const canView =
                    permissions.view_lead_follow_up === "all" ||
                    (permissions.view_lead_follow_up === "added" &&
                        record.added_by?.id === user?.id);
                const canEdit =
                    record.deal_id &&
                    (permissions.edit_lead_follow_up === "all" ||
                        (permissions.edit_lead_follow_up === "added" &&
                            record.added_by?.id === user?.id));
                const canDelete =
                    permissions.delete_lead_follow_up === "all" ||
                    (permissions.delete_lead_follow_up === "added" &&
                        record.added_by?.id === user?.id);

                const menuItems: MenuProps["items"] = [
                    ...(canView
                        ? [
                              {
                                  key: "view",
                                  label: (
                                      <span>
                                          <EyeOutlined className="mr-2" />
                                          {td("View", { source: "en" })}
                                      </span>
                                  ),
                                  onClick: () => handleAction("view", record),
                              },
                          ]
                        : []),
                    ...(canEdit
                        ? [
                              {
                                  key: "edit",
                                  label: (
                                      <span>
                                          <EditOutlined className="mr-2" />
                                          {td("Edit", { source: "en" })}
                                      </span>
                                  ),
                                  onClick: () => handleAction("edit", record),
                              },
                          ]
                        : []),
                    ...(canDelete
                        ? [
                              {
                                  key: "delete",
                                  onClick: () =>
                                      handleAction("delete", record),
                                  label: (
                                      <span>
                                          <DeleteOutlined className="mr-2" />
                                          {td("Delete", { source: "en" })}
                                      </span>
                                  ),
                                  danger: true,
                              },
                          ]
                        : []),
                ];

                return menuItems.length > 0 ? (
                    <Dropdown menu={{ items: menuItems }} trigger={["click"]}>
                        <Button
                            type="text"
                            icon={<MoreOutlined />}
                            size="small"
                        />
                    </Dropdown>
                ) : null;
            },
        },
    ];

    // Four columns that fit without sideways scrolling (crm.tab-tables-v2).
    const tableV2 =
        (props as any).featureFlags?.["crm.tab-tables-v2"] === true;

    const columnsV2: TableColumnsType<DealFollowup> = [
        {
            title: td("Meeting", { source: "en" }),
            key: "next_follow_up_date",
            width: "30%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="cursor-pointer min-w-0" onClick={() => handleAction("view", record)}>
                    <div className="font-semibold whitespace-nowrap" style={{ fontSize: 14, color: T.NAVY }}>
                        {formatDate(record.next_follow_up_date)} · {formatTime(record.next_follow_up_date)}
                    </div>
                    <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                        {record.meeting_type?.name
                            ? td(record.meeting_type.name, { source: "en" })
                            : "—"}
                    </div>
                </div>
            ),
        },
        {
            title: t("app.meetings.linked_deal_column"),
            key: "linked_deal",
            width: "28%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                record.deal?.id ? (
                    <Link
                        href={route("deals.show", record.deal.id)}
                        className="font-semibold line-clamp-2"
                        style={{ fontSize: 13, color: T.NAVY }}
                    >
                        {record.deal.name}
                    </Link>
                ) : (
                    <span style={{ color: T.TEXT_HINT }}>—</span>
                ),
        },
        {
            title: td("Link", { source: "en" }),
            key: "meeting_link",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => renderMeetingLink(record),
        },
        {
            title: td("Status", { source: "en" }),
            key: "status",
            width: "14%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <Tag color={getStatusColor(record.status)} className="capitalize !mr-0">
                    {record.status}
                </Tag>
            ),
        },
        {
            ...(legacyColumns[legacyColumns.length - 1] as any),
            title: <span className="sr-only">{td("Actions", { source: "en" })}</span>,
            width: 56,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    const canAdd =
        permissions.add_lead_follow_up === "all" ||
        permissions.add_lead_follow_up === "added";

    return (
        <>
            {followUps.length === 0 && (
                <div className="p-8">
                    <Empty
                        description={
                            <div className="text-center">
                                <p className="text-gray-500 mb-2">
                                    {td("No follow-ups found", { source: "en" })}
                                </p>
                                {canAdd && onScheduleMeeting && (
                                    <Button
                                        type="primary"
                                        icon={<PlusOutlined />}
                                        onClick={onScheduleMeeting}
                                    >
                                        {t("pages.deals.actions.add_meeting")}
                                    </Button>
                                )}
                            </div>
                        }
                    />
                </div>
            )}
            {followUps.length > 0 && (
                <div className="p-6 flex flex-col gap-y-4">
                    {canAdd && onScheduleMeeting && (
                        <div className="flex justify-end">
                            <Button
                                type="primary"
                                icon={<PlusOutlined />}
                                onClick={onScheduleMeeting}
                            >
                                {t("pages.deals.actions.add_meeting")}
                            </Button>
                        </div>
                    )}
                    <div className="overflow-x-auto">
                    <DataTable
                        columns={columns}
                        dataSource={followUps}
                        containerClassName={tableV2 ? "dr-table-v2" : undefined}
                        tableLayout={tableV2 ? "fixed" : undefined}
                        stickyActionsColumn={!tableV2}
                        rowKey="id"
                        className="follow-ups-table"
                        size="small"
                        scroll={tableV2 ? undefined : { x: "max-content" }}
                    />
                    </div>
                </div>
            )}

            {followUp && viewDeal && (
                <EditFollowup
                    open={action === "edit"}
                    onClose={() => handleClose()}
                    deal={viewDeal}
                    followup={followUp}
                />
            )}

            <DeleteFollowup
                open={action === "delete"}
                onClose={() => handleClose()}
                followup={followUp}
            />

            {followUp && action === "view" && (
                <MeetingViewModal
                    meeting={followUp}
                    canEdit={false}
                    canDelete={false}
                    onClose={() => handleClose()}
                    includeSummary
                    fallback={
                        <ViewFollowup
                            open
                            onClose={() => handleClose()}
                            followup={followUp}
                            deal={viewDeal}
                            lead={lead}
                        />
                    }
                />
            )}
        </>
    );
}
