import { useEffect, useMemo, useState } from "react";
import { message } from "antd";
import { router } from "@inertiajs/react";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import {
    BULK_BATCH_SIZE,
    useBulkRunner,
} from "@/Features/BulkActions/useBulkRunner";
import type { Task } from "@/Types/Task";
import type { TaskboardColumn } from "@/Features/Dashboard/Components/TaskStatusDropdownPill";
import { createTaskBulkUpdateFields } from "../config/taskBulkUpdateFields";
import {
    buildBulkFilterScope,
    type BulkTarget,
} from "@/Features/BulkActions/bulkTarget";

const PROGRESS_KEY = "tasks-bulk-progress";

interface UserOption {
    id: number;
    name: string;
    image?: string;
}

interface CategoryOption {
    id: number;
    category_name: string;
}

interface UseTasksBulkActionsArgs {
    columns: TaskboardColumn[];
    categories: CategoryOption[];
    users: UserOption[];
    selected: Set<number>;
    selectedIds: number[];
    /** True once the user has extended selection to every row matching the filters, not just the loaded page. */
    selectAllMatching: boolean;
    /** Total rows matching the current filters (from the paginator), used when selectAllMatching is set. */
    matchingTotal: number;
    /** Active list filters — included in all-matching bulk POST bodies. */
    filters?: Record<string, unknown>;
    patchTasks: (updater: (prev: Task[]) => Task[]) => void;
    clearSelection: () => void;
}

/**
 * Bulk status / assignee / delete for the redesigned tasks workspace.
 * Same endpoint the deal/lead workspace task tabs use; patches local lists
 * for an explicit id selection, or reloads the list once when the target is
 * "all matching filters" — that set can include rows beyond the loaded
 * page, so there's nothing local to patch for those.
 */
export default function useTasksBulkActions({
    columns,
    categories,
    users,
    selected,
    selectedIds,
    selectAllMatching,
    matchingTotal,
    filters,
    patchTasks,
    clearSelection,
}: UseTasksBulkActionsArgs) {
    const { t } = useTranslation();
    const { td } = useTd();
    const [confirmBulkDelete, setConfirmBulkDelete] = useState(false);
    const [bulkUpdateOpen, setBulkUpdateOpen] = useState(false);

    const bulkFilterScope = useMemo(
        () => buildBulkFilterScope(filters),
        [filters],
    );

    const { run, running, progress, withProgress, describeFailure, forgetUnfinished } =
        useBulkRunner(route("tasks.apply_quick_action"), {
            filterScope: bulkFilterScope,
        });

    // Another selection is another run, not the rest of a stopped one.
    useEffect(forgetUnfinished, [selected, selectAllMatching, forgetUnfinished]);

    const [busyLabel, setBusyLabel] = useState("");
    const progressText =
        progress && progress.total > BULK_BATCH_SIZE
            ? withProgress(busyLabel)
            : null;
    useEffect(() => {
        if (progressText === null) return;
        message.open({
            key: PROGRESS_KEY,
            type: "loading",
            content: progressText,
            duration: 0,
        });
    }, [progressText]);
    useEffect(() => {
        if (!running) return;
        return () => message.destroy(PROGRESS_KEY);
    }, [running]);

    const bulkUpdateFields = useMemo(
        () => createTaskBulkUpdateFields({ columns, categories, users }),
        [columns, categories, users],
    );

    const target: BulkTarget = selectAllMatching
        ? { mode: "all_matching", count: matchingTotal }
        : { mode: "ids", ids: selectedIds, count: selectedIds.length };

    const bulkUpdateTarget = target;

    const reloadTaskList = () =>
        router.reload({
            only: ["tableTasks", "kanbanTasks", "taskQuickCounts", "stats"],
        });

    const updateText = {
        busy: t("pages.bulk_actions.updating"),
        failed: td("Failed to update tasks", { source: "en" }),
    };

    const applyBulkAction = async (
        action: Record<string, unknown> & { action_type: string },
        { busy, failed }: { busy: string; failed: string },
        patchSelected: (prev: Task[]) => Task[],
    ) => {
        setBusyLabel(busy);
        const result = await run(target, action);
        if (!result) return;
        setConfirmBulkDelete(false);

        if (result.error) {
            message.error(describeFailure(result, failed), 10);
            // Earlier batches are saved; the selection stays for another try.
            if (result.processed > 0) reloadTaskList();
            return;
        }

        if (result.message) message.success(result.message);
        if (selectAllMatching) reloadTaskList();
        else patchTasks(patchSelected);
        clearSelection();
    };

    const bulkSetStatus = (column: TaskboardColumn) =>
        applyBulkAction(
            { action_type: "change-status", status: column.id },
            updateText,
            (prev) =>
                prev.map((task) =>
                    selected.has(task.id)
                        ? {
                              ...task,
                              status: column.slug,
                              board_column_id: column.id,
                              board_column: {
                                  id: column.id,
                                  column_name: column.column_name,
                                  slug: column.slug,
                                  label_color: column.label_color,
                              },
                              completed_on:
                                  column.slug === "done"
                                      ? new Date().toISOString().slice(0, 10)
                                      : undefined,
                          }
                        : task,
                ),
        );

    const bulkReassign = (assigneeId: number) => {
        const assignee = users.find((user) => user.id === assigneeId);
        return applyBulkAction(
            { action_type: "change-assignee", user_id: [assigneeId] },
            updateText,
            (prev) =>
                prev.map((task) =>
                    selected.has(task.id)
                        ? {
                              ...task,
                              users: assignee
                                  ? [
                                        {
                                            id: assignee.id,
                                            name: assignee.name,
                                            image: assignee.image,
                                        },
                                    ]
                                  : [],
                          }
                        : task,
                ),
        );
    };

    const bulkDelete = () =>
        applyBulkAction(
            { action_type: "delete" },
            {
                busy: t("pages.bulk_actions.deleting"),
                failed: td("Failed to delete tasks", { source: "en" }),
            },
            (prev) => prev.filter((task) => !selected.has(task.id)),
        );

    return {
        bulkBusy: running,
        bulkSetStatus,
        bulkReassign,
        bulkDelete,
        confirmBulkDelete,
        setConfirmBulkDelete,
        bulkUpdateOpen,
        setBulkUpdateOpen,
        bulkUpdateFields,
        bulkUpdateTarget,
        bulkFilterScope,
    };
}
