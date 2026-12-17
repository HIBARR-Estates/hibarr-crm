import React, { useState, useMemo } from "react";
import { Button, Space, Typography, Row, Col } from "antd";
import type { TableRowSelection } from "antd/es/table/interface";
import {
    PlusOutlined,
    AppstoreOutlined,
    ReloadOutlined,
    FilterOutlined,
    UnorderedListOutlined,
} from "@ant-design/icons";
import dayjs from "dayjs";
import isBetween from "dayjs/plugin/isBetween";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import useTranslation from "@/Hooks/useTranslation";
import { useTd } from "@/Hooks/useDynamicTranslation";

import { TasksStats } from "@/Features/Tasks/Components/TasksStats";

import DeleteTask from "@/Features/Tasks/Components/DeleteTask";
import BulkTaskActionSelector from "@/Features/Tasks/BulkActions/BulkTaskActionSelector";
import PageLayout from "@/Components/PageLayout";
import { useGenericEntityAction } from "@/Hooks/useGenericEntityAction";
import useGenericTableRowSelection from "@/Hooks/useGenericTableRowSelection";

import useViewPreference from "@/Hooks/useViewPreference";

import { router, usePage } from "@inertiajs/react";
import { mergeQueryParams } from "@/lib/inertiaQuery";

import createTaskFilterConfig from "@/configs/taskFilterConfig";
import usePageSearchAndFilter from "@/Hooks/usePageSearchAndFilter";
import UniversalSearchBox from "@/Components/UniversalSearchBox";
import ContextualActiveFilters from "@/Components/ContextualActiveFilters";
import usePageRefresh from "@/Hooks/usePageRefresh";
import UniversalFilterDrawer from "@/Components/UniversalFilterDrawer";
import { taskApi } from "@/lib/api/tasks";
import { DataTable } from "@/Components/DataTable";
import type { LaravelPaginationMeta } from "@/Components/DataTable";
import { useTasksTableColumns } from "@/Features/Tasks/Columns";
import { useTasksTableColumnsV2 } from "@/Features/Tasks/Columns/v2";
import useTaskRowChanges from "@/Features/Tasks/Hooks/useTaskRowChanges";
import { Task } from "@/Types/Task";
import { SaveTaskModal, TaskDetailsModal } from "@/Features/Tasks/SaveTask";
import TasksKanban from "@/Features/Tasks/Components/TasksKanban";
import TasksWorkspaceRedesign from "@/Pages/Tasks/Redesign/TasksWorkspaceRedesign";
import type { TaskCommentDeleteScope } from "@/Pages/Tasks/Redesign/adapters/taskPermissions";

dayjs.extend(isBetween);

const { Text, Title } = Typography;

// Deprecated task interface - use @/Types/Task
// interface Task { ... }

// NOTE: a second `interface TaskCategory { id, project_name }` used to sit
// here — a mis-copied Project shape. Declaration merging combined it with the
// real one below, so `categories` was typed as needing project fields too.
// category?: {
//     id: number;
//     category_name: string;
// };
//     users?: Array<{
//         id: number;
//         name: string;
//         image?: string;
//     }>;
//     labels?: Array<{
//         id: number;
//         label_name: string;
//         label_color: string;
//     }>;
//     files_count?: number;
//     notes_count?: number;
//     comments_count?: number;
//     subtasks_count?: number;
//     completed_subtasks_count?: number;
//     created_at: string;
//     updated_at: string;
//     estimate_hours?: number;
//     estimate_minutes?: number;
//     is_private?: boolean;
//     billable?: boolean;
//     added_by?: number;
// }

interface TaskCategory {
    id: number;
    category_name: string;
}

interface TaskLabel {
    id: number;
    label_name: string;
    label_color: string;
}

interface TaskboardColumn {
    id: number;
    column_name: string;
    slug: string;
    label_color: string;
    priority: number;
}

interface User {
    id: number;
    name: string;
    image?: string;
    designation_name?: string;
}

interface Project {
    id: number;
    project_name: string;
    project_short_code: string;
}

interface Deal {
    id: number;
    name: string;
}

interface Lead {
    id: number;
    client_name: string;
    company_name?: string;
}

interface Property {
    id: number;
    name?: string;
    title?: string;
}

export interface TasksIndexProps extends PageProps {
    /** Mine / Team pills; null while crm.record-scope-pills is off. */
    recordScope?: import("@/Hooks/useRecordScope").RecordScopeProp | null;
    tableTasks: {
        data: Task[];
        current_page: number;
        total: number;
        per_page: number;
        last_page: number;
    };
    kanbanTasks: Task[];
    categories: TaskCategory[];
    labels: TaskLabel[];
    columns: TaskboardColumn[];
    users: User[];
    /** Full company employee list, unrestricted by the viewer's task-visibility
     *  scope — anyone should be able to @mention anyone in task comments. */
    mentionablePeople?: User[];
    projects: Project[];
    deals: Deal[];
    leads: Lead[];
    properties: Property[];
    /** Developer projects (the ones with units), for task links. */
    developerProjects?: Array<{ id: number; name: string }>;

    permissions: {
        add_tasks: string;
        edit_tasks: string;
        delete_tasks: string;
        change_status: string;
        add_task_comments?: string;
        delete_task_comments?: TaskCommentDeleteScope;
        view_tasks: string; // 'all' | 'added' | 'owned' | 'both'
        view_task_category?: string;
    };
    stats: {
        total: number;
        completed: number;
        overdue: number;
        dueToday: number;
    };
    /** Server "now" as a wall-clock string, same convention as due_date — the due-date grouping's reference point. */
    now?: string;
    /** Set by /tasks/{id} or /tasks/{id}/edit (TaskController::show/edit) so the URL stays as typed instead of redirecting to ?task=. */
    openTaskId?: number;
    /** "detail" (default) opens the view popup, "edit" opens the edit form for openTaskId. */
    openMode?: "detail" | "edit";
    /** Deferred when openTaskId's task isn't already in tableTasks/kanbanTasks (e.g. outside the default filters). */
    openTask?: Task;
    /** True when openTask is loaded via Inertia::defer rather than inline in the first response. */
    openTaskDeferred?: boolean;
    /** Set by /tasks/create (TaskController::create) — opens the Add Task popup instead of redirecting. */
    openCreate?: boolean;
    /** Quick-pill counts for the redesigned workspace (server-side). */
    taskQuickCounts?: {
        all: number;
        mine: number;
        byme: number;
        open: number;
        today: number;
        overdue: number;
        mentioned: number;
    };
}

interface TasksTableViewProps {
    tasks: Task[];
    tableTasks: TasksIndexProps["tableTasks"];
    columns: TaskboardColumn[];
    permissions: TasksIndexProps["permissions"];
    rowSelection: TableRowSelection<Task>;
    onEdit: (task: Task) => void;
    onView: (task: Task) => void;
    onDelete: (task: Task) => void;
    onDuplicate: (task: Task) => void;
    onStatusChange: (
        task: Task,
        newStatus: string,
        newColumnId: number,
    ) => void;
}

const TasksTableView: React.FC<TasksTableViewProps> = ({
    tasks,
    tableTasks,
    columns,
    permissions,
    rowSelection,
    onEdit,
    onView,
    onDelete,
    onDuplicate,
    onStatusChange,
}) => {
    // Four columns that fit without sideways scrolling, status and assignees changeable from the row
    // (crm.tasks-table-v2). Both column hooks are always called; only one is used.
    const { props: pageProps } = usePage();
    const tableV2 = pageProps.featureFlags?.["crm.tasks-table-v2"] === true;
    const { td } = useTd();
    const { changeStatus, changeAssignees, withPatches } = useTaskRowChanges(
        tasks,
        {
            status: td("Failed to update task status", { source: "en" }),
            assignees: td("Failed to update assignees", { source: "en" }),
        },
    );
    const tableRows = useMemo(
        () => (tableV2 ? tasks.map(withPatches) : tasks),
        [tableV2, tasks, withPatches],
    );
    const legacyColumns = useTasksTableColumns({
        columns,
        permissions,
        onEdit,
        onView,
        onDuplicate,
        onDelete,
        onStatusChange,
    });
    const v2Columns = useTasksTableColumnsV2({
        columns,
        permissions,
        onEdit,
        onView,
        onDuplicate,
        onDelete,
        onStatusChange: changeStatus,
        onAssigneesChange: changeAssignees,
    });
    const tableColumns = tableV2 ? v2Columns : legacyColumns;

    const paginationData: LaravelPaginationMeta = {
        current_page: tableTasks?.current_page || 1,
        last_page: tableTasks?.last_page || 1,
        per_page: tableTasks?.per_page || 50,
        total: tableTasks?.total || 0,
        from: null,
        to: null,
    };

    return (
        <DataTable
            columns={tableColumns}
            dataSource={tableRows}
            rowKey="id"
            rowSelection={rowSelection}
            containerClassName={tableV2 ? "dr-table-v2" : undefined}
            tableLayout={tableV2 ? "fixed" : undefined}
            stickyActionsColumn={!tableV2}
            paginationData={paginationData}
            onPageChange={(page) => {
                router.get(route("tasks.index"), mergeQueryParams({ page }), {
                    preserveState: true,
                    preserveScroll: true,
                });
            }}
            scroll={
                tableV2
                    ? { y: "calc(100vh - 380px)" }
                    : { x: 1000, y: "calc(100vh - 380px)" }
            }
            size="small"
        />
    );
};

const EMPTY_TASKS: Task[] = [];
const EMPTY_CATEGORIES: TaskCategory[] = [];
const EMPTY_LABELS: TaskLabel[] = [];
const EMPTY_COLUMNS: TaskboardColumn[] = [];
const EMPTY_USERS: User[] = [];
const EMPTY_PROJECTS: Project[] = [];
const EMPTY_DEALS: Deal[] = [];
const EMPTY_LEADS: Lead[] = [];
const EMPTY_PROPERTIES: Property[] = [];
const DEFAULT_PERMISSIONS: TasksIndexProps["permissions"] = {
    add_tasks: "all",
    edit_tasks: "all",
    delete_tasks: "all",
    change_status: "all",
    view_tasks: "all",
};
const DEFAULT_STATS: TasksIndexProps["stats"] = {
    total: 0,
    completed: 0,
    overdue: 0,
    dueToday: 0,
};

const LegacyTasksIndex = ({
    tableTasks,
    kanbanTasks = EMPTY_TASKS,
    categories = EMPTY_CATEGORIES,
    labels = EMPTY_LABELS,
    columns = EMPTY_COLUMNS,
    users = EMPTY_USERS,
    projects = EMPTY_PROJECTS,
    deals = EMPTY_DEALS,
    leads = EMPTY_LEADS,
    properties = EMPTY_PROPERTIES,
    permissions = DEFAULT_PERMISSIONS,
    stats = DEFAULT_STATS,
    auth,
}: TasksIndexProps) => {
    // Generic entity action hook for modals and actions
    const {
        action,
        selected: selectedTask,
        handleAction,
        handleClose: closeAction,
    } = useGenericEntityAction<Task>();
    const handleClose = () => {
        closeAction();
        router.reload();
    };

    // Table row selection
    const { selectedEntities, rowSelection, clearSelected } =
        useGenericTableRowSelection<Task>();

    // Memoize configs to prevent unnecessary re-renders and filter resets
    const filterConfig = useMemo(
        () =>
            createTaskFilterConfig({
                categories,
                labels,
                columns,
                users,
                projects,
                deals,
                leads,
                properties,
                excludeFields: ["search"],
            }),
        [
            categories,
            labels,
            columns,
            users,
            projects,
            deals,
            leads,
            properties,
        ],
    );

    // Filter and sort handlers
    // Setup search and filter contexts
    const { filter } = usePageSearchAndFilter({
        filterConfig,
    });

    const { openDrawer, filters } = filter;

    // Use server-filtered tasks directly
    const filteredTableTasks = tableTasks?.data || [];
    const filteredKanbanTasks = kanbanTasks || [];

    // Handlers using useGenericEntityAction
    const handleCreateTask = () => {
        handleAction("add");
    };

    const handleEditTask = (task: Task) => {
        handleAction("edit", task);
    };

    const handleViewTask = (task: Task) => {
        handleAction("view", task);
    };

    const handleDuplicateTask = (task: Task) => {
        // Use the SaveTaskModal with isDuplicate flag
        handleAction("duplicate", task);
    };

    const handleDeleteTask = (task: Task) => {
        handleAction("delete", task);
    };

    // Task status change handler for Kanban (Updated to new API)
    const { mutate: updateTaskStatus } = taskApi.useUpdateStatus();

    const handleStatusChange = (
        taskId: number,
        newStatus: string,
        newColumnId: number,
    ) => {
        // Optimistic update logic should be in React Query cache config,
        // but here we trigger the mutation
        updateTaskStatus(
            {
                taskId: taskId,
                status: newStatus,
            },
            {
                onSuccess: () => {
                    router.reload({
                        only: ["tableTasks", "kanbanTasks", "stats"],
                    });
                    // Optionally show a success message or refresh
                },
            },
        );
    };

    // Bulk Actions Handler
    const { mutate: bulkAction } = taskApi.useBulkAction();
    const handleBulkAction = (action: "delete" | "status") => {
        if (action === "delete") {
            // Confirm delete logic?
            bulkAction(
                {
                    action: "delete",
                    ids: selectedEntities.map((t) => t.id),
                },
                {
                    onSuccess: () => clearSelected(),
                },
            );
        }
    };

    // View mode state: table or kanban (persisted in localStorage)
    const { view, setView, isKanbanView, isTableView } = useViewPreference({
        storageKey: "tasks",
        defaultView: "table",
    });

    // ── Page-level refresh ──────────────────────────────────────────
    const { refresh, isRefreshing } = usePageRefresh();

    const { t } = useTranslation();
    const { td } = useTd();

    return (
        <>
            <PageLayout
                title={t("app.menu.tasks")}
                breadcrumbs={[{ name: t("app.menu.tasks") }]}
                searchComp={
                    <UniversalSearchBox
                        placeholder={t("app.tasks.search_placeholder")}
                        className="w-full"
                    />
                }
                filterSection={<ContextualActiveFilters />}
            >
                <div className="max-w-screen-2xl mx-auto">
                    {/* Header */}
                    <Row
                        justify="space-between"
                        align="middle"
                        style={{ marginBottom: 24 }}
                    >
                        <Col>
                            <Space direction="vertical" size={0}>
                                <Title level={2} style={{ margin: 0 }}>
                                    {t("app.menu.tasks")}
                                </Title>
                                <Text type="secondary">
                                    {t("app.tasks.manage_subtitle")}
                                </Text>
                            </Space>
                        </Col>
                        <Col>
                            <Space wrap>
                                {/* View Toggle */}
                                <div className="flex bg-gray-100 rounded-md p-1">
                                    <Button
                                        type="text"
                                        icon={<AppstoreOutlined />}
                                        size="small"
                                        className={
                                            isKanbanView
                                                ? "!bg-white !shadow-sm"
                                                : "hover:bg-white hover:shadow-sm"
                                        }
                                        title={t("app.views.kanban")}
                                        onClick={() => setView("kanban")}
                                    />

                                    <Button
                                        type="text"
                                        size="small"
                                        icon={<UnorderedListOutlined />}
                                        className={
                                            isTableView
                                                ? "!bg-white !shadow-sm"
                                                : "hover:bg-white hover:shadow-sm"
                                        }
                                        title={t("app.views.list")}
                                        onClick={() => setView("table")}
                                    />
                                </div>
                                {/* filter */}
                                <div className="flex  items-center gap-x-2">
                                    <Button
                                        icon={<FilterOutlined />}
                                        onClick={openDrawer}
                                    >
                                        {t("app.filter")}
                                    </Button>
                                </div>
                                <Button
                                    icon={
                                        <ReloadOutlined spin={isRefreshing} />
                                    }
                                    onClick={refresh}
                                    disabled={isRefreshing}
                                    type="text"
                                >
                                    {td("Refresh", { source: "en" })}
                                </Button>

                                {/* 
                            
                                <Button icon={<ImportOutlined />}>
                                    Import
                                </Button> */}
                                {permissions.add_tasks && (
                                    <Button
                                        type="primary"
                                        icon={<PlusOutlined />}
                                        onClick={handleCreateTask}
                                    >
                                        {t("app.tasks.actions.create")}
                                    </Button>
                                )}
                            </Space>
                        </Col>
                    </Row>

                    {/* Stats */}
                    <TasksStats stats={stats} />
                    <div className="flex items-center gap-3 mb-4 justify-end">
                        {/* Bulk Actions - Only show when items are selected */}
                        {selectedEntities.length > 0 && (
                            <BulkTaskActionSelector
                                selectedEntityIds={selectedEntities.map(
                                    (entity) => entity.id as number,
                                )}
                                columns={columns}
                                clearSelected={clearSelected}
                            />
                        )}
                    </div>

                    <div className="w-full">
                        {/* Table or Kanban View */}
                        {isTableView ? (
                            <TasksTableView
                                tasks={filteredTableTasks}
                                tableTasks={tableTasks}
                                columns={columns}
                                permissions={permissions}
                                rowSelection={rowSelection}
                                onEdit={handleEditTask}
                                onView={handleViewTask}
                                onDelete={handleDeleteTask}
                                onDuplicate={handleDuplicateTask}
                                onStatusChange={(
                                    task,
                                    newStatus,
                                    newColumnId,
                                ) =>
                                    handleStatusChange(
                                        task.id,
                                        newStatus,
                                        newColumnId,
                                    )
                                }
                            />
                        ) : (
                            <TasksKanban
                                tasks={filteredKanbanTasks}
                                columns={columns}
                                permissions={permissions}
                                userId={auth.user.id}
                                onEdit={handleEditTask}
                                onView={handleViewTask}
                                onDuplicate={handleDuplicateTask}
                                onDelete={handleDeleteTask}
                                onStatusChange={handleStatusChange}
                            />
                        )}
                    </div>

                    {/* Save Task Modal - handles both create and edit */}
                    <SaveTaskModal
                        key="add"
                        open={action === "add"}
                        isDuplicate={false}
                        onClose={handleClose}
                        categories={categories}
                        labels={labels}
                        columns={columns}
                        users={users}
                        projects={projects}
                        deals={deals}
                        leads={leads}
                        properties={properties}
                        td={td}
                    />
                    <SaveTaskModal
                        key="edit"
                        open={action === "edit"}
                        task={selectedTask}
                        isDuplicate={false}
                        onClose={handleClose}
                        categories={categories}
                        labels={labels}
                        columns={columns}
                        users={users}
                        projects={projects}
                        deals={deals}
                        leads={leads}
                        properties={properties}
                        td={td}
                    />
                    <SaveTaskModal
                        key="duplicate"
                        open={action === "duplicate"}
                        task={selectedTask}
                        isDuplicate={true}
                        onClose={handleClose}
                        categories={categories}
                        labels={labels}
                        columns={columns}
                        users={users}
                        projects={projects}
                        deals={deals}
                        leads={leads}
                        properties={properties}
                        td={td}
                    />

                    <TaskDetailsModal
                        task={selectedTask}
                        open={action === "view"}
                        onClose={() => handleClose()}
                        columns={columns}
                        td={td}
                    />

                    {/* Delete Task Modal */}
                    <DeleteTask
                        open={action === "delete"}
                        task={selectedTask}
                        td={td}
                        onClose={() => handleClose()}
                    />
                </div>
            </PageLayout>

            {/* Filter Drawer */}
            <UniversalFilterDrawer config={filterConfig} />
        </>
    );
};

const Index = (props: TasksIndexProps) => {
    const page = usePage();
    const useRedesign =
        page.props.featureFlags?.["crm.tasks-workspace-redesign"] === true;

    return useRedesign ? (
        <TasksWorkspaceRedesign {...props} />
    ) : (
        <LegacyTasksIndex {...props} />
    );
};

Index.layout = (page: React.ReactNode) => (
    <DashboardLayout>{page}</DashboardLayout>
);

export default Index;
