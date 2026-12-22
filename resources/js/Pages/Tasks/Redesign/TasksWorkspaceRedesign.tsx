import { useCallback, useEffect, useMemo, useState } from "react";
import { router } from "@inertiajs/react";
import { mergeQueryParams } from "@/lib/inertiaQuery";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import useIsAdminRole from "@/Hooks/useIsAdminRole";
import PageLayout from "@/Components/PageLayout";
import ProductTour, {
} from "@/Components/ProductTour/ProductTour";
import UniversalSearchBox from "@/Components/UniversalSearchBox";
import createTaskFilterConfig from "@/configs/taskFilterConfig";
import usePageSearchAndFilter from "@/Hooks/usePageSearchAndFilter";
import { useFilter } from "@/contexts/FilterContext";
import useTaskStatus from "@/Hooks/useTaskStatus";
import type { Task } from "@/Types/Task";
import type { TasksIndexProps } from "@/Pages/Tasks/Index";
import { rememberRecordScope } from "@/Hooks/useRecordScope";
import type { GroupMode, QuickFilterCounts, QuickFilterKey } from "./components/TasksFilterBar";
import TasksPagination from "./components/TasksPagination";
import TasksBulkBar from "./components/TasksBulkBar";
import TasksListView from "./components/TasksListView";
import TasksBoardView from "./components/TasksBoardView";
import TasksWorkspaceChrome from "./components/header/TasksWorkspaceChrome";
import TasksWorkspaceModals from "./components/workspace/TasksWorkspaceModals";
import { buildTaskRowActions } from "./components/list/buildTaskRowActions";
import useTasksFilters, {
    type TasksFilterState,
} from "./hooks/useTasksFilters";
import useTasksViewNavigation from "./hooks/useTasksViewNavigation";
import useTasksUrlSync from "./hooks/useTasksUrlSync";
import useTasksWorkspaceMutations from "./hooks/useTasksWorkspaceMutations";
import useTasksServerPagination from "./hooks/useTasksServerPagination";
import usePersistedPageSize from "@/Hooks/usePersistedPageSize";
import useTasksWorkspaceUiState from "./hooks/useTasksWorkspaceUiState";
import useTaskExtras from "./hooks/useTaskExtras";
import useTaskSelection from "./hooks/useTaskSelection";
import useTasksBulkActions from "./hooks/useTasksBulkActions";
import buildTaskGroups from "./lib/buildTaskGroups";
import type { LeadSavedView as SavedView } from "@/Features/Filters/useLeadSavedViews";
import { parseTaskDateTime } from "@/lib/taskDateTime";
import { toTaskViewModel, type TaskViewModel } from "./adapters/taskViewModel";
import {
    asCommentDeleteScope,
    canAdd,
    canChangeStatus,
    canCommentOnTask,
    canEditTask,
    hasAnyDeletePermission,
} from "./adapters/taskPermissions";
import {
    formLinksPayload,
    toRecordPool,
    type TaskFormValues,
} from "./adapters/taskFormValues";
import {
    afterCreateTaskFormSubmit,
    afterUpdateTaskFormSubmit,
    patchTaskListExtrasCounts,
} from "./adapters/taskFormSubmitAdapter";
import { type DensityOption } from "./config/taskDesignTokens";
import { REDESIGN_FONT_STACK } from "@/Components/Redesign/tokens";
import {
    buildTaskListTourSteps,
    TASKS_LIST_TOUR_ID,
    TASKS_LIST_TOUR_LABELS,
} from "./config/taskListTourSteps";

import "@/Components/Redesign/redesign.css";
import "./tasks-redesign.css";

export interface TasksWorkspaceRedesignProps extends TasksIndexProps {
    savedViews?: SavedView[];
}

const DENSITY: DensityOption = "comfortable";
const PRIORITY_TREATMENT: "stripe" | "pill" = "stripe";
const SHOW_ROW_CATEGORY = true;
const BOARD_CARD_META: "full" | "minimal" = "full";

const EMPTY_TASKS: Task[] = [];
const EMPTY_CATEGORIES: TasksWorkspaceRedesignProps["categories"] = [];
const EMPTY_LABELS: TasksWorkspaceRedesignProps["labels"] = [];
const EMPTY_USERS: TasksWorkspaceRedesignProps["users"] = [];
const EMPTY_COLUMNS: TasksWorkspaceRedesignProps["columns"] = [];
const EMPTY_PROJECTS: TasksWorkspaceRedesignProps["projects"] = [];
const EMPTY_DEALS: TasksWorkspaceRedesignProps["deals"] = [];
const EMPTY_LEADS: TasksWorkspaceRedesignProps["leads"] = [];
const EMPTY_PROPERTIES: TasksWorkspaceRedesignProps["properties"] = [];
const EMPTY_DEV_PROJECTS: NonNullable<
    TasksWorkspaceRedesignProps["developerProjects"]
> = [];
const EMPTY_SAVED_VIEWS: SavedView[] = [];
const DEFAULT_STATS: TasksWorkspaceRedesignProps["stats"] = {
    total: 0,
    completed: 0,
    overdue: 0,
    dueToday: 0,
};
const DEFAULT_TABLE_TASKS: NonNullable<
    TasksWorkspaceRedesignProps["tableTasks"]
> = {
    data: EMPTY_TASKS,
    current_page: 1,
    total: 0,
    per_page: 15,
    last_page: 1,
};

export default function TasksWorkspaceRedesign({
    tableTasks,
    kanbanTasks = EMPTY_TASKS,
    taskQuickCounts,
    categories = EMPTY_CATEGORIES,
    labels = EMPTY_LABELS,
    users = EMPTY_USERS,
    mentionablePeople,
    columns = EMPTY_COLUMNS,
    projects = EMPTY_PROJECTS,
    deals = EMPTY_DEALS,
    leads = EMPTY_LEADS,
    properties = EMPTY_PROPERTIES,
    developerProjects = EMPTY_DEV_PROJECTS,
    permissions,
    stats = DEFAULT_STATS,
    savedViews = EMPTY_SAVED_VIEWS,
    filters,
    auth,
    now,
    openTaskId,
    openTask,
    openTaskDeferred,
    openMode,
    openCreate,
    featureFlags,
    recordScope = null,
}: TasksWorkspaceRedesignProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    const userId = auth.user.id;
    const isAdmin = useIsAdminRole();
    const canManageTaskCategories =
        isAdmin || permissions?.view_task_category === "all";

    const [boardTasks, setBoardTasks] = useState<Task[]>(kanbanTasks);
    const [listTasks, setListTasks] = useState<Task[]>(tableTasks?.data ?? []);
    const [taskSettingsOpen, setTaskSettingsOpen] = useState(false);
    const { view, setView } = useTasksViewNavigation();
    const showProductTour =
        featureFlags?.["crm.tasks-workspace-redesign"] === true &&
        featureFlags?.["crm.list-product-tours"] === true;
    const taskListTourSteps = useMemo(
        () => buildTaskListTourSteps(setView),
        [setView],
    );
    const [groupMode, setGroupMode] = useState<GroupMode>("due");
    const {
        addOpen,
        setAddOpen,
        editingTaskId,
        setEditingTaskId,
        duplicatingTaskId,
        setDuplicatingTaskId,
    } = useTasksWorkspaceUiState();
    const [addBoardColumnId, setAddBoardColumnId] = useState<number | null>(
        null,
    );
    const [selectedTaskId, setSelectedTaskId] = useState<number | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<Task | null>(null);
    const [refreshing, setRefreshing] = useState(false);

    const quickFilter = (
        (filters as { quick_filter?: string } | undefined)?.quick_filter ??
        "all"
    ) as QuickFilterKey;

    // Mine / Team pills (crm.record-scope-pills): the page reopens on the last one used.
    useEffect(() => {
        if (recordScope) {
            rememberRecordScope("tasks", recordScope.userId, quickFilter);
        }
    }, [recordScope, quickFilter]);

    const patchTasks = useCallback((updater: (prev: Task[]) => Task[]) => {
        setBoardTasks(updater);
        setListTasks(updater);
    }, []);

    const { persistExtras } = useTaskExtras();
    const {
        selected,
        selectedIds,
        clearSelection: clearRowSelection,
        toggleSelect: toggleSelectRow,
        toggleGroupSelection: toggleGroupSelectionRows,
        allSelected,
    } = useTaskSelection();

    // "Select all N matching filters" — the bulk bar's own selection targets
    // only the currently-loaded page; this extends it to every row the
    // filters match, resolved server-side (see resolveBulkTaskIds()).
    const [selectAllMatching, setSelectAllMatching] = useState(false);
    const clearSelection = useCallback(() => {
        setSelectAllMatching(false);
        clearRowSelection();
    }, [clearRowSelection]);
    // Any manual row/group/page-level pick has to drop "all matching" first —
    // otherwise the bulk bar keeps showing (and acting on) the full matching
    // set while silently ignoring the checkbox the user just clicked.
    const toggleSelect = useCallback(
        (id: number) => {
            setSelectAllMatching(false);
            toggleSelectRow(id);
        },
        [toggleSelectRow],
    );
    const toggleGroupSelection = useCallback(
        (ids: number[], select: boolean) => {
            setSelectAllMatching(false);
            toggleGroupSelectionRows(ids, select);
        },
        [toggleGroupSelectionRows],
    );

    const { persistPageSize } = usePersistedPageSize({
        storageKey: "hibarr_tasks_per_page",
        currentPerPage: tableTasks?.per_page ?? 15,
        onRestore: (perPage) => {
            router.get(
                route("tasks.index"),
                mergeQueryParams({ page: 1, per_page: perPage }),
                {
                    only: ["tableTasks"],
                    preserveState: true,
                    preserveScroll: true,
                },
            );
        },
    });

    const {
        tableTasks: pagedTableTasks,
        isPaging,
        navigateToPage,
        changePageSize,
    } = useTasksServerPagination({
        tableTasks: tableTasks ?? DEFAULT_TABLE_TASKS,
        onPersistPageSize: persistPageSize,
    });

    const completedSlugs = useMemo(
        () =>
            columns
                .filter((column) => column.slug === "done")
                .map((column) => column.slug),
        [columns],
    );

    const { setStatus, isPending } = useTaskStatus((taskId, slug) => {
        const column = columns.find((item) => item.slug === slug);
        patchTasks((prev) =>
            prev.map((task) =>
                task.id === taskId
                    ? {
                          ...task,
                          status: slug,
                          board_column_id: column?.id ?? task.board_column_id,
                          board_column: task.board_column
                              ? { ...task.board_column, slug }
                              : column
                                ? {
                                      id: column.id,
                                      column_name: column.column_name,
                                      slug: column.slug,
                                      label_color: column.label_color,
                                  }
                                : undefined,
                          completed_on:
                              slug === "done"
                                  ? new Date().toISOString().slice(0, 10)
                                  : undefined,
                      }
                    : task,
            ),
        );
    });

    const {
        createTask,
        isCreating,
        createErrors,
        clearCreateErrors,
        updateTask,
        isUpdating,
        updateErrors,
        clearUpdateErrors,
    } = useTasksWorkspaceMutations(patchTasks, editingTaskId);

    const recordPool = useMemo(
        () => toRecordPool({ deals, leads, properties, developerProjects }),
        [deals, leads, properties, developerProjects],
    );

    const { activeCount } = useTasksFilters(
        (filters ?? {}) as TasksFilterState,
    );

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
        [categories, labels, columns, users, projects, deals, leads, properties],
    );
    usePageSearchAndFilter({ filterConfig });
    const { openDrawer } = useFilter();

    // Due-date grouping compares each task's wall-clock due date against
    // this — using the browser's own `new Date()` put tasks in the wrong
    // today/overdue/upcoming bucket whenever the viewer's timezone doesn't
    // match the one due dates are already expressed in.
    const serverNow = useMemo(() => parseTaskDateTime(now) ?? new Date(), [now]);

    const boardViewModels = useMemo(
        () =>
            boardTasks.map((task) =>
                toTaskViewModel(task, completedSlugs, serverNow),
            ),
        [boardTasks, completedSlugs, serverNow],
    );
    const listViewModels = useMemo(
        () =>
            listTasks.map((task) =>
                toTaskViewModel(task, completedSlugs, serverNow),
            ),
        [listTasks, completedSlugs, serverNow],
    );

    const counts: QuickFilterCounts = taskQuickCounts ?? {
        all: stats.total,
        mine: 0,
        team: 0,
        byme: 0,
        open: Math.max(0, stats.total - stats.completed),
        today: stats.dueToday,
        overdue: stats.overdue,
        mentioned: 0,
    };

    const groups = useMemo(
        () => buildTaskGroups(listViewModels, groupMode),
        [listViewModels, groupMode],
    );

    const allViewModels = useMemo(() => {
        const byId = new Map<number, TaskViewModel>();
        [...boardViewModels, ...listViewModels].forEach((vm) =>
            byId.set(vm.id, vm),
        );
        if (
            openTaskId &&
            openTask &&
            !byId.has(openTaskId)
        ) {
            byId.set(
                openTaskId,
                toTaskViewModel(openTask, completedSlugs, serverNow),
            );
        }
        return byId;
    }, [
        boardViewModels,
        listViewModels,
        openTaskId,
        openTask,
        completedSlugs,
        serverNow,
    ]);

    // Open the deep-linked popup from URL props once on mount.
    useEffect(() => {
        if (openCreate) {
            setAddOpen(true);
            return;
        }
        if (!openTaskId) return;
        if (openMode === "edit") {
            setEditingTaskId(openTaskId);
        } else {
            setSelectedTaskId(openTaskId);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Merge deferred openTask into local lists once it arrives.
    useEffect(() => {
        if (!openTaskId || !openTask) return;
        patchTasks((prev) =>
            prev.some((task) => task.id === openTask.id)
                ? prev.map((task) =>
                      task.id === openTask.id ? { ...task, ...openTask } : task,
                  )
                : [openTask, ...prev],
        );
    }, [openTask, openTaskId, patchTasks]);

    useTasksUrlSync({ view, addOpen, editingTaskId, selectedTaskId });

    const selectedVm = selectedTaskId
        ? (allViewModels.get(selectedTaskId) ?? null)
        : null;
    const editingVm = editingTaskId
        ? (allViewModels.get(editingTaskId) ?? null)
        : null;
    const duplicatingVm = duplicatingTaskId
        ? (allViewModels.get(duplicatingTaskId) ?? null)
        : null;

    const openCount = Math.max(0, stats.total - stats.completed);
    const headline = `${stats.overdue} ${td("overdue")} · ${stats.dueToday} ${td("due today")} · ${openCount} ${td("open across your records")}`;

    const doneColumn = columns.find((column) => column.slug === "done");
    const openColumn =
        columns.find((column) => column.slug === "in_progress") ??
        columns.find((column) => column.slug === "to_do") ??
        columns[0];

    const toggleDone = (vm: TaskViewModel) => {
        if (!canChangeStatus(vm.task, permissions, userId)) return;
        const target = vm.done ? openColumn : doneColumn;
        if (target) setStatus(vm.id, target.slug);
    };

    useEffect(() => {
        setBoardTasks(kanbanTasks);
    }, [kanbanTasks]);

    // Mirror board resync (`[kanbanTasks]`): sync from server/optimistic page
    // payload fields — not the hook return object, which was a new reference
    // every render and clobbered optimistic completes (incl. notification deep links).
    useEffect(() => {
        setListTasks(pagedTableTasks.data);
    }, [pagedTableTasks.data, pagedTableTasks.current_page]);

    const filterSignature = useMemo(
        () => JSON.stringify(filters ?? {}),
        [filters],
    );

    // Result count changed, or the filters/search producing it did (even if
    // the count happens to coincidentally match) — either way the matching
    // set may no longer be what the user meant when they picked "all
    // matching", so drop it rather than silently carrying it over.
    useEffect(() => {
        setSelectAllMatching(false);
    }, [pagedTableTasks.total, filterSignature]);

    const handleQuickFilter = (key: QuickFilterKey) => {
        router.get(
            route("tasks.index"),
            mergeQueryParams({
                // With the scope pills on, a missing param means "the remembered pill", so All is explicit.
                quick_filter: key === "all" && !recordScope ? "" : key,
                page: 1,
            }),
            {
                only: [
                    "tableTasks",
                    "taskQuickCounts",
                    "stats",
                    "kanbanTasks",
                    "filters",
                    "now",
                ],
                preserveState: true,
                preserveScroll: true,
            },
        );
    };

    const handleRefresh = () => {
        setRefreshing(true);
        router.reload({
            only: [
                "kanbanTasks",
                "tableTasks",
                "stats",
                "savedViews",
                "taskQuickCounts",
                "now",
            ],
            onSuccess: (page) => {
                const props = page.props as {
                    kanbanTasks?: Task[];
                    tableTasks?: typeof tableTasks;
                };
                if (props.kanbanTasks) setBoardTasks(props.kanbanTasks);
                if (props.tableTasks) setListTasks(props.tableTasks.data);
            },
            onFinish: () => setRefreshing(false),
        });
    };

    const bulk = useTasksBulkActions({
        columns,
        categories,
        users,
        selected,
        selectedIds,
        selectAllMatching,
        matchingTotal: pagedTableTasks.total,
        filters: filters as Record<string, unknown> | undefined,
        patchTasks,
        clearSelection,
    });

    const allVisibleSelected = allSelected(listViewModels.map((vm) => vm.id));

    const submitCreate = (values: TaskFormValues, onDone: () => void) =>
        createTask(
            { ...values, links: formLinksPayload(values) },
            afterCreateTaskFormSubmit(
                values,
                persistExtras,
                onDone,
                (task, result) => {
                    patchTasks((prev) =>
                        patchTaskListExtrasCounts(prev, task.id, result),
                    );
                },
            ),
        );

    const submitUpdate = (taskId: number, values: TaskFormValues) =>
        updateTask(
            taskId,
            { ...values, links: formLinksPayload(values) },
            afterUpdateTaskFormSubmit(
                taskId,
                values,
                persistExtras,
                () => setEditingTaskId(null),
                (result) => {
                    patchTasks((prev) =>
                        patchTaskListExtrasCounts(prev, taskId, result),
                    );
                },
            ),
        );

    const rowActions = (vm: TaskViewModel) =>
        buildTaskRowActions({
            vm,
            permissions,
            userId,
            onOpen: (item) => setSelectedTaskId(item.id),
            onToggleDone: toggleDone,
            onEdit: setEditingTaskId,
            onDuplicate: setDuplicatingTaskId,
            onDelete: setDeleteTarget,
        });

    return (
        <PageLayout
            title={t("app.menu.tasks")}
            breadcrumbs={[{ name: t("app.menu.tasks") }]}
            searchComp={
                <div data-tour="tasks-list-search">
                    <UniversalSearchBox
                        placeholder={t("app.tasks.search_placeholder")}
                        className="w-full"
                    />
                </div>
            }
            mainContentClassName="p-0"
        >
            {showProductTour && (
                <ProductTour
                    tourId={TASKS_LIST_TOUR_ID}
                    steps={taskListTourSteps}
                    labels={TASKS_LIST_TOUR_LABELS}
                />
            )}
            <div style={{ fontFamily: REDESIGN_FONT_STACK }}>
            <TasksWorkspaceChrome
                view={view}
                onViewChange={setView}
                onRefresh={handleRefresh}
                refreshing={refreshing}
                onAddTask={() => {
                    setAddBoardColumnId(null);
                    setAddOpen(true);
                }}
                canAddTask={canAdd(permissions?.add_tasks)}
                headline={headline}
                showTaskSettings={canManageTaskCategories}
                onOpenTaskSettings={() => setTaskSettingsOpen(true)}
                quickFilter={quickFilter}
                onQuickFilter={handleQuickFilter}
                counts={counts}
                groupMode={groupMode}
                onGroupMode={setGroupMode}
                activeFilterCount={activeCount}
                onOpenFilters={openDrawer}
                totalItems={pagedTableTasks.total}
                team={recordScope?.team ?? null}
            />

            <div
                className={`relative mx-auto w-full max-w-screen-2xl px-7 pt-[22px] ${
                    view === "board" ? "pb-4" : "pb-14"
                }`}
                data-tour="tasks-list-body"
                style={
                    {
                        minHeight: view === "board" ? undefined : 320,
                        "--tasks-board-offset": "328px",
                    } as React.CSSProperties
                }
            >
                {view === "list" ? (
                    <>
                        <TasksBulkBar
                            count={
                                selectAllMatching
                                    ? pagedTableTasks.total
                                    : selected.size
                            }
                            matchingTotal={pagedTableTasks.total}
                            selectAllMatching={selectAllMatching}
                            onSelectAllMatching={() =>
                                setSelectAllMatching(true)
                            }
                            columns={columns}
                            users={users}
                            busy={bulk.bulkBusy}
                            canReassign={permissions?.edit_tasks === "all"}
                            canDelete={hasAnyDeletePermission(
                                permissions?.delete_tasks,
                            )}
                            canBulkUpdate={permissions?.edit_tasks === "all"}
                            allSelected={allVisibleSelected}
                            onToggleSelectAll={() =>
                                toggleGroupSelection(
                                    listViewModels.map((vm) => vm.id),
                                    !allVisibleSelected,
                                )
                            }
                            onSetStatus={bulk.bulkSetStatus}
                            onReassign={bulk.bulkReassign}
                            onBulkUpdate={() => bulk.setBulkUpdateOpen(true)}
                            onDelete={() => bulk.setConfirmBulkDelete(true)}
                            onClear={clearSelection}
                        />
                        <div
                            className={`tasks-list-card${isPaging ? " tasks-list-card--paging" : ""}`}
                        >
                            <TasksListView
                                groups={groups}
                                columns={columns}
                                density={DENSITY}
                                priorityTreatment={PRIORITY_TREATMENT}
                                showRowCategory={SHOW_ROW_CATEGORY}
                                onOpen={(vm) => setSelectedTaskId(vm.id)}
                                onStatusChange={(vm, slug) =>
                                    setStatus(vm.id, slug)
                                }
                                isStatusPending={isPending}
                                rowActions={rowActions}
                                selected={selected}
                                onToggleSelect={(vm) => toggleSelect(vm.id)}
                                onToggleGroup={(items, select) =>
                                    toggleGroupSelection(
                                        items.map((item) => item.id),
                                        select,
                                    )
                                }
                            />
                            <TasksPagination
                                page={pagedTableTasks.current_page}
                                pageSize={pagedTableTasks.per_page}
                                totalItems={pagedTableTasks.total}
                                onPageChange={navigateToPage}
                                onPageSizeChange={changePageSize}
                            />
                        </div>
                    </>
                ) : (
                    <TasksBoardView
                        tasks={boardViewModels}
                        columns={columns}
                        cardMeta={BOARD_CARD_META}
                        canMove={(vm) =>
                            canChangeStatus(vm.task, permissions, userId)
                        }
                        onOpen={(vm) => setSelectedTaskId(vm.id)}
                        onMove={(vm, column) => setStatus(vm.id, column.slug)}
                        pageSize={pagedTableTasks.per_page}
                        rowActions={rowActions}
                        onAddToColumn={
                            canAdd(permissions?.add_tasks)
                                ? (column) => {
                                      setAddBoardColumnId(column.id);
                                      setAddOpen(true);
                                  }
                                : undefined
                        }
                    />
                )}
            </div>
            </div>

            <TasksWorkspaceModals
                selectedVm={selectedVm}
                editingVm={editingVm}
                duplicatingVm={duplicatingVm}
                addOpen={addOpen}
                addBoardColumnId={addBoardColumnId}
                onCloseAdd={() => {
                    setAddOpen(false);
                    setAddBoardColumnId(null);
                }}
                onCloseEdit={() => setEditingTaskId(null)}
                onCloseDuplicate={() => setDuplicatingTaskId(null)}
                onCloseDetail={() => setSelectedTaskId(null)}
                onEditFromDetail={() => {
                    if (selectedVm) {
                        setSelectedTaskId(null);
                        setEditingTaskId(selectedVm.id);
                    }
                }}
                onToggleDone={() => {
                    if (selectedVm) toggleDone(selectedVm);
                }}
                canWriteSelected={
                    selectedVm
                        ? canChangeStatus(selectedVm.task, permissions, userId)
                        : false
                }
                canManageChecklist={
                    selectedVm
                        ? canEditTask(selectedVm.task, permissions, userId)
                        : false
                }
                canComment={
                    selectedVm
                        ? canCommentOnTask(selectedVm.task, permissions, userId)
                        : false
                }
                deleteCommentScope={asCommentDeleteScope(
                    permissions?.delete_task_comments,
                )}
                togglingSelected={
                    selectedVm ? isPending(selectedVm.id) : false
                }
                mentionablePeople={mentionablePeople ?? users}
                currentUser={{
                    id: userId,
                    name: auth.user.name,
                    image:
                        users.find((user) => user.id === userId)?.image ??
                        null,
                }}
                onChecklistChange={(taskId, items) =>
                    patchTasks((prev) =>
                        prev.map((task) =>
                            task.id === taskId
                                ? { ...task, subtasks: items }
                                : task,
                        ),
                    )
                }
                isCreating={isCreating}
                isUpdating={isUpdating}
                createErrors={createErrors}
                updateErrors={updateErrors}
                clearCreateErrors={clearCreateErrors}
                clearUpdateErrors={clearUpdateErrors}
                categories={categories}
                users={users}
                columns={columns}
                recordPool={recordPool}
                onCreate={(values) => {
                    const closing = addOpen
                        ? () => {
                              setAddOpen(false);
                              setAddBoardColumnId(null);
                          }
                        : () => setDuplicatingTaskId(null);
                    submitCreate(values, closing);
                }}
                onUpdate={submitUpdate}
                filterConfig={filterConfig}
                totalItems={pagedTableTasks.total}
                deleteTarget={deleteTarget}
                onCloseDelete={() => setDeleteTarget(null)}
                onDeleted={(taskId) => {
                    patchTasks((prev) => prev.filter((task) => task.id !== taskId));
                    setDeleteTarget(null);
                    setSelectedTaskId(null);
                }}
                confirmBulkDelete={bulk.confirmBulkDelete}
                selectedCount={
                    selectAllMatching ? pagedTableTasks.total : selected.size
                }
                bulkBusy={bulk.bulkBusy}
                onConfirmBulkDelete={bulk.bulkDelete}
                onCancelBulkDelete={() => bulk.setConfirmBulkDelete(false)}
                bulkUpdateOpen={bulk.bulkUpdateOpen}
                onCloseBulkUpdate={(operationSucceeded) => {
                    bulk.setBulkUpdateOpen(false);
                    if (operationSucceeded) {
                        clearSelection();
                        router.reload({
                            only: ["tableTasks", "taskQuickCounts", "stats"],
                        });
                    }
                }}
                bulkUpdateTarget={bulk.bulkUpdateTarget}
                bulkFilterScope={bulk.bulkFilterScope}
                bulkUpdateFields={bulk.bulkUpdateFields}
                taskSettingsOpen={taskSettingsOpen}
                onCloseTaskSettings={() => setTaskSettingsOpen(false)}
                deferAttachments={Boolean(
                    openTaskDeferred && selectedVm?.id === openTaskId,
                )}
            />
        </PageLayout>
    );
}
