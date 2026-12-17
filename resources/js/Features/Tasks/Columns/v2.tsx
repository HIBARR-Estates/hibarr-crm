import { Button, Dropdown, Tooltip } from "antd";
import type { TableColumnsType } from "antd";
import { MoreOutlined } from "@ant-design/icons";
import dayjs from "dayjs";
import { usePage } from "@inertiajs/react";
import { taskDateTimeToDayjs, formatTaskCompanyTime } from "@/lib/taskDateTime";
import { formatCompanyDate } from "@/lib/companyDateTime";
import PageDataSorter from "@/Components/PageDataSorter";
import { getPriorityConfig } from "@/lib/priority";
import { Task } from "@/Types/Task";
import TaskEntityLink from "@/Features/Tasks/Components/TaskEntityLink";
import TagOverflow from "@/Components/Redesign/table/TagOverflow";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import type { TaskboardColumn } from "@/Features/Dashboard/Components/TaskStatusDropdownPill";
import { useTd } from "@/Hooks/useDynamicTranslation";
import TaskAssigneesCellV2 from "./TaskAssigneesCellV2";
import TaskStatusCellV2 from "./TaskStatusCellV2";
import {
    canChangeStatusRow,
    canDeleteTaskRow,
    canEditTaskRow,
    taskActionItems,
} from "./index";

interface TasksTableColumnsV2Props {
    columns: TaskboardColumn[];
    permissions: {
        edit_tasks?: string;
        delete_tasks?: string;
        view_tasks?: string;
        change_status?: string;
    };
    onEdit: (task: Task) => void;
    onView: (task: Task) => void;
    onDuplicate: (task: Task) => void;
    onDelete: (task: Task) => void;
    /** Saves a status (slug + board column id); resolves false when the save failed. */
    onStatusChange: (task: Task, slug: string, columnId: number) => Promise<boolean>;
    /** Saves the whole assignee set; resolves false when the save failed. */
    onAssigneesChange: (task: Task, userIds: number[]) => Promise<boolean>;
}

/**
 * Tasks list in the v2 table style (flag crm.tasks-table-v2). Seven columns become four plus the menu, so
 * the table fits the usable width (1132 px on a 1440 laptop with the menu open) with no sideways scroll:
 *
 *   Task (title, priority and labels, lead or deal) · Status · Due with Created · Assignees with Assigner · ⋮
 *
 * Status is the coloured inline dropdown; the assignees change from the row with a pencil and popover,
 * both save in place with an Undo toast. Widths are percentages on a fixed table layout.
 */
export const useTasksTableColumnsV2 = ({
    columns,
    permissions,
    onEdit,
    onView,
    onDuplicate,
    onDelete,
    onStatusChange,
    onAssigneesChange,
}: TasksTableColumnsV2Props): TableColumnsType<Task> => {
    const { td } = useTd();
    const { props } = usePage();
    const userId = props.auth.user.id;
    const label = (text: string) => td(text, { source: "en" });
    // What the server decided for this row (crm.record-access-ui) wins; without it, the role scope.
    const canEdit = (record: Task) =>
        record.access ? record.access.can_edit : canEditTaskRow(permissions, record, userId);
    const canDelete = (record: Task) =>
        record.access ? record.access.can_delete : canDeleteTaskRow(permissions, record, userId);
    const canChangeStatus = (record: Task) =>
        canChangeStatusRow(permissions, record, userId) || !!record.access?.can_edit;

    return [
        {
            title: (
                <span className="flex items-center">
                    {label("Task")}
                    <PageDataSorter field="heading" routeName="tasks.index" />
                </span>
            ),
            key: "heading",
            width: "37%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const priorityColor = getPriorityConfig(record.priority).color;
                const labels = (record.labels ?? []).map((l) =>
                    td(l.label_name, { source: "en" }),
                );
                return (
                    <div className="min-w-0">
                        <Tooltip title={record.heading} mouseEnterDelay={0.6}>
                            <button
                                type="button"
                                onClick={() => onView(record)}
                                className="block w-full text-left bg-transparent border-none p-0 cursor-pointer hover:underline line-clamp-2 font-semibold"
                                style={{ fontSize: 14, color: T.NAVY, lineHeight: 1.3 }}
                            >
                                {record.heading}
                            </button>
                        </Tooltip>
                        <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1">
                            <span
                                className="uppercase"
                                style={{
                                    fontSize: 11,
                                    fontWeight: 700,
                                    letterSpacing: "0.04em",
                                    color: priorityColor,
                                }}
                            >
                                {record.priority}
                            </span>
                            {labels.length > 0 && (
                                <TagOverflow
                                    labels={labels}
                                    popoverTitle={label("Labels")}
                                    maxLabelWidth={110}
                                />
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
                    {label("Status")}
                    <PageDataSorter
                        label={label("Status")}
                        field="board_column_id"
                        routeName="tasks.index"
                    />
                </span>
            ),
            key: "status",
            width: "16%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <TaskStatusCellV2
                    task={record}
                    columns={columns}
                    disabled={!canChangeStatus(record)}
                    onChange={onStatusChange}
                />
            ),
        },
        {
            title: (
                <span className="flex items-center flex-wrap">
                    {label("Due")}
                    <PageDataSorter
                        label={label("Due")}
                        field="due_date"
                        routeName="tasks.index"
                    />
                    <span className="mx-1">·</span>
                    {label("Created")}
                    <PageDataSorter
                        label={label("Created")}
                        field="created_at"
                        routeName="tasks.index"
                    />
                </span>
            ),
            key: "due_created",
            width: "19%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const dueDate = record.due_date
                    ? taskDateTimeToDayjs(record.due_date)
                    : null;
                const now = dayjs();
                const overdue = !!dueDate && dueDate.isBefore(now, "day");
                const today = !!dueDate && dueDate.isSame(now, "day");
                return (
                    <div className="min-w-0">
                        {dueDate ? (
                            <>
                                <div
                                    className="tabular-nums truncate"
                                    style={{
                                        fontSize: 13,
                                        fontWeight: 600,
                                        color: overdue ? T.RED : today ? T.AMBER : T.TEXT,
                                    }}
                                >
                                    {formatCompanyDate(dueDate)}
                                    {overdue && <> {label("· Overdue")}</>}
                                    {today && !overdue && <> {label("· Today")}</>}
                                </div>
                                <div
                                    className="tabular-nums truncate"
                                    style={{ fontSize: 12, color: T.TEXT_MUTED }}
                                >
                                    {formatTaskCompanyTime(dueDate)}
                                </div>
                            </>
                        ) : (
                            <span style={{ color: T.TEXT_HINT }}>—</span>
                        )}
                        {record.created_at && (
                            <div
                                className="truncate"
                                style={{ fontSize: 12, color: T.TEXT_MUTED }}
                            >
                                {label("Created")}{" "}
                                {formatCompanyDate(record.created_at, {
                                    omitCurrentYear: true,
                                })}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: (
                <span className="flex items-center flex-wrap">
                    {label("Assignees")}
                    <span className="mx-1">·</span>
                    {label("Assigner")}
                </span>
            ),
            key: "assignees",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <TaskAssigneesCellV2
                    task={record}
                    editable={canEdit(record)}
                    onSave={onAssigneesChange}
                />
            ),
        },
        {
            title: <span className="sr-only">{label("Actions")}</span>,
            key: "actions",
            width: 48,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
            render: (_, record) => (
                <Dropdown
                    menu={{
                        items: taskActionItems({
                            td,
                            canEdit: !!canEdit(record),
                            canDelete: !!canDelete(record),
                            onView: () => onView(record),
                            onEdit: () => onEdit(record),
                            onDuplicate: () => onDuplicate(record),
                            onDelete: () => onDelete(record),
                        }),
                    }}
                    trigger={["click"]}
                    placement="bottomRight"
                >
                    <Button
                        type="text"
                        aria-label={label("Actions")}
                        icon={<MoreOutlined style={{ color: T.TEXT_MUTED }} />}
                    />
                </Dropdown>
            ),
        },
    ];
};
