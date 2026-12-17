import { getStatusColor } from "@/lib/utils";
import TaskStatusDropdownPill from "@/Features/Dashboard/Components/TaskStatusDropdownPill";
import {
    Tag,
    Tooltip,
    Dropdown,
    Button,
} from "antd";
import type { TableColumnsType } from "antd";
import {
    EyeOutlined,
    EditOutlined,
    DeleteOutlined,
    MoreOutlined,
    CheckSquareOutlined,
} from "@ant-design/icons";
import type { MenuProps } from "antd";
import dayjs from "dayjs";
import { usePage } from "@inertiajs/react";
import {
    taskDateTimeToDayjs,
    formatTaskCompanyTime,
} from "@/lib/taskDateTime";
import { formatCompanyDate } from "@/lib/companyDateTime";

import PageDataSorter from "@/Components/PageDataSorter";
import { getPriorityConfig } from "@/lib/priority";
import { Task } from "@/Types/Task";
import MultiUserIndicator from "@/Components/MultiUserIndicator";
import TaskEntityLink from "@/Features/Tasks/Components/TaskEntityLink";
import { withMobileResponsiveColumns } from "@/Components/DataTable";
import useMobileResponsiveLayoutFlag from "@/Hooks/useMobileResponsiveLayoutFlag";
import { useTd } from "@/Hooks/useDynamicTranslation";
import type { TdFn } from "@/lib/dynamicTranslation";

/** Lower-priority columns hidden below 1024px so the primary fields stay visible. */
const HIDDEN_ON_MOBILE = ["assigner", "created_at"];

// Types based on Laravel Task model

type TaskPermissions = {
    change_status?: string;
    edit_tasks?: string;
    delete_tasks?: string;
    view_tasks?: string;
};

const ownsOrAdded = (
    scope: string | undefined,
    record: Task,
    userId: number,
): boolean =>
    scope === "all" ||
    (scope === "added" && record.added_by === userId) ||
    (scope === "owned" && !!record.users?.some((u) => u.id === userId)) ||
    (scope === "both" &&
        (record.added_by === userId ||
            !!record.users?.some((u) => u.id === userId)));

/** The row's ⋮ menu: view, edit, duplicate, delete. Shared by the legacy and v2 tables. */
export const taskActionItems = ({
    td,
    canEdit,
    canDelete,
    onView,
    onEdit,
    onDuplicate,
    onDelete,
}: {
    td: TdFn;
    canEdit: boolean;
    canDelete: boolean;
    onView: () => void;
    onEdit: () => void;
    onDuplicate: () => void;
    onDelete: () => void;
}): MenuProps["items"] =>
    [
        {
            key: "view",
            icon: <EyeOutlined />,
            label: td("View Details", { source: "en" }),
            onClick: onView,
        },
        {
            key: "edit",
            icon: <EditOutlined />,
            label: td("Edit Task", { source: "en" }),
            onClick: onEdit,
            disabled: !canEdit,
        },
        {
            key: "duplicate",
            icon: <CheckSquareOutlined />,
            label: td("Duplicate", { source: "en" }),
            onClick: onDuplicate,
        },
        {
            type: "divider",
        },
        {
            key: "delete",
            icon: <DeleteOutlined />,
            label: td("Delete", { source: "en" }),
            danger: true,
            onClick: onDelete,
            disabled: !canDelete,
        },
    ].filter(Boolean) as MenuProps["items"];

/** Whether the viewer may edit this task, by their edit_tasks scope. Shared by the legacy and v2 tables. */
export const canEditTaskRow = (
    permissions: TaskPermissions | undefined,
    record: Task,
    userId: number,
): boolean => ownsOrAdded(permissions?.edit_tasks, record, userId);

/** Whether the viewer may change this task's status, by their change_status scope. */
export const canChangeStatusRow = (
    permissions: TaskPermissions | undefined,
    record: Task,
    userId: number,
): boolean => ownsOrAdded(permissions?.change_status, record, userId);

export const canDeleteTaskRow = (
    permissions: TaskPermissions | undefined,
    record: Task,
    userId: number,
): boolean => ownsOrAdded(permissions?.delete_tasks, record, userId);

interface TaskboardColumn {
    id: number;
    column_name: string;
    slug: string;
    label_color: string;
    priority: number;
}

interface TasksTableColumnsProps {
    columns: TaskboardColumn[];
    permissions: {
        edit_tasks?: string;
        delete_tasks?: string;
        view_tasks?: string;
    };
    onEdit: (task: Task) => void;
    onView: (task: Task) => void;
    onDuplicate: (task: Task) => void;
    onDelete: (task: Task) => void;
    onStatusChange?: (task: Task, newStatus: string, newColumnId: number) => void;
    exclude?: string[];
}

export const useTasksTableColumns = ({
    columns,
    permissions,
    onEdit,
    onView,
    onDuplicate,
    onDelete,
    onStatusChange,
    exclude = [],
}: TasksTableColumnsProps): TableColumnsType<Task> => {
    const { td } = useTd();
    const { props } = usePage();
    const userId = props.auth.user.id;
    const isMobileResponsive = useMobileResponsiveLayoutFlag();


    const tableColumns: TableColumnsType<Task> = [
        {
            title: (
                <span className="flex items-center">
                    {td("Title", { source: "en" })}
                    <PageDataSorter field="heading" routeName="tasks.index" />
                </span>
            ),
            dataIndex: "heading",
            key: "heading",
            width: 340,
            render: (_: string, record: Task) => {
                const priority = record.priority;
                const priorityColor = getPriorityConfig(priority).color;
                return (
                    <div className="py-1">
                        <Tooltip title={record.heading}>
                            <span
                                className="cursor-pointer font-medium hover:underline"
                                onClick={() => onView(record)}
                            >
                                {record.heading}
                            </span>
                        </Tooltip>
                        <div className="mt-0.5 flex flex-wrap items-center gap-1.5">
                            <span
                                className="text-[10px] font-semibold uppercase tracking-wide"
                                style={{ color: priorityColor }}
                            >
                                {priority}
                            </span>
                            {record.labels && record.labels.length > 0 && (
                                <>
                                    <span className="text-gray-300">·</span>
                                    {record.labels.slice(0, 2).map((label) => (
                                        <Tag key={label.id} color={label.label_color} style={{ margin: 0 }}>
                                            {td(label.label_name, { source: "en" })}
                                        </Tag>
                                    ))}
                                    {record.labels.length > 2 && (
                                        <Tooltip
                                            title={record.labels
                                                .slice(2)
                                                .map((l) => l.label_name)
                                                .join(", ")}
                                        >
                                            <Tag style={{ margin: 0 }}>+{record.labels.length - 2}</Tag>
                                        </Tooltip>
                                    )}
                                </>
                            )}
                        </div>
                        {record.deals && record.deals.length > 0 ? (
                            <TaskEntityLink
                                type="deal"
                                id={record.deals[0].id}
                                name={record.deals[0].name}
                                className="mt-0.5"
                            />
                        ) : record.leads && record.leads.length > 0 ? (
                            <TaskEntityLink
                                type="lead"
                                id={record.leads[0].id}
                                name={record.leads[0].client_name}
                                className="mt-0.5"
                            />
                        ) : null}
                    </div>
                );
            },
        },

        {
            title: (
                <span className="flex items-center">
                    {td("Status", { source: "en" })}
                    <PageDataSorter
                        label={td("Status", { source: "en" })}
                        field="board_column_id"
                        routeName="tasks.index"
                    />
                </span>
            ),
            dataIndex: "status",
            key: "status",
            render: (status: string, record: Task) => {
                const boardColumn = columns.find((col) => col.slug === status);
                if (!onStatusChange) {
                    return (
                        <Tag color={getStatusColor(status)}>
                            {td(boardColumn?.column_name || status, { source: "en" })}
                        </Tag>
                    );
                }
                return (
                    <TaskStatusDropdownPill
                        status={status}
                        columns={columns}
                        onChange={(slug, id) => onStatusChange!(record, slug, id)}
                    />
                );
            },
        },
        {
            title: (
                <span className="flex items-center">
                    {td("Due Date", { source: "en" })}
                    <PageDataSorter
                        label={td("Due Date", { source: "en" })}
                        field="due_date"
                        routeName="tasks.index"
                    />
                </span>
            ),
            dataIndex: "due_date",
            key: "due_date",
            render: (date: string) => {
                if (!date) return <span className="text-gray-400">—</span>;

                const dueDate = taskDateTimeToDayjs(date);
                if (!dueDate) return <span className="text-gray-400">—</span>;
                const now = dayjs();
                const isOverdue = dueDate.isBefore(now, "day");
                const isDueToday = dueDate.isSame(now, "day");
                const color = isOverdue ? "#ef4444" : isDueToday ? "#f59e0b" : "inherit";

                return (
                    <div className="py-0.5">
                        <div className="font-medium tabular-nums" style={{ color }}>
                            {formatCompanyDate(dueDate)}
                        </div>
                        <div className="text-xs tabular-nums text-gray-400">
                            {formatTaskCompanyTime(dueDate)}
                            {isOverdue && (
                                <span className="ml-1.5 font-semibold text-red-500">{td("· Overdue", { source: "en" })}</span>
                            )}
                            {isDueToday && !isOverdue && (
                                <span className="ml-1.5 font-semibold text-amber-500">{td("· Today", { source: "en" })}</span>
                            )}
                        </div>
                    </div>
                );
            },
        },
        {
            title: "Assigner",
            key: "assigner",
            width: 140,
            render: (_: string, record: Task) => {
                const assigner = record.assigner ?? record.created_by;
                if (!assigner) {
                    return <span className="text-gray-400">--</span>;
                }

                return <MultiUserIndicator users={[assigner]} size="sm" showNames colorful />;
            },
        },
        {
            title: "Assignees",
            key: "assignee",
            width: 120,
            render: (_: string, record: Task) => {
                if (!record.users || record.users.length === 0) {
                    return <span className="text-gray-400">--</span>;
                }

                return (
                    <MultiUserIndicator
                        users={record.users}
                        size="sm"
                        showNames={false}
                        maxCount={3}
                        colorful
                    />
                );
            },
        },
        {
            title: (
                <span className="flex items-center">
                    {td("Created", { source: "en" })}
                    <PageDataSorter
                        label={td("Created", { source: "en" })}
                        field="created_at"
                        routeName="tasks.index"
                    />
                </span>
            ),
            dataIndex: "created_at",
            key: "created_at",
            render: (date: string) => {
                if (!date) return <span className="text-gray-400">--</span>;

                return (
                    <span className="text-gray-900">
                        {formatCompanyDate(date, { omitCurrentYear: true })}
                    </span>
                );
            },
        },
        {
            title: "",
            key: "actions",
            width: 40,
            render: (_: string, record: Task) => {
                const canEdit = canEditTaskRow(permissions, record, userId);
                // Check permission before displaying the ability to delete a task
                const canDelete = canDeleteTaskRow(permissions, record, userId);

                const actionItems = taskActionItems({
                    td,
                    canEdit: !!canEdit,
                    canDelete: !!canDelete,
                    onView: () => onView(record),
                    onEdit: () => onEdit(record),
                    onDuplicate: () => onDuplicate(record),
                    onDelete: () => onDelete(record),
                });

                return (
                    <Dropdown
                        menu={{ items: actionItems }}
                        trigger={["click"]}
                        placement="bottomRight"
                    >
                        <Button
                            type="text"
                            icon={<MoreOutlined />}
                            size="small"
                        />
                    </Dropdown>
                );
            },
        },
    ].filter((column) => !exclude.includes(column.key as string));

    return withMobileResponsiveColumns(
        tableColumns,
        HIDDEN_ON_MOBILE,
        isMobileResponsive,
    );
};
