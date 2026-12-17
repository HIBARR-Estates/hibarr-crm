import { useState } from "react";
import { Task } from "@/Types/Task";
import TaskStatusDropdownPill, {
    type TaskboardColumn,
} from "@/Features/Dashboard/Components/TaskStatusDropdownPill";
import {
    dismissUndoToast,
    showUndoToast,
} from "@/Components/Redesign/table/undoToast";
import { useTd } from "@/Hooks/useDynamicTranslation";

interface TaskStatusCellV2Props {
    task: Task;
    columns: TaskboardColumn[];
    disabled?: boolean;
    /** Saves the new status; resolves false when the save failed. */
    onChange: (task: Task, slug: string, columnId: number) => Promise<boolean>;
}

/**
 * Status as an inline dropdown (the existing coloured pill). A pick saves at once and the row keeps the
 * new status in place; the toast offers Undo, which saves the previous status again.
 */
export default function TaskStatusCellV2({
    task,
    columns,
    disabled = false,
    onChange,
}: TaskStatusCellV2Props) {
    const { td } = useTd();
    const [saving, setSaving] = useState(false);
    const toastKey = `task-status-${task.id}`;

    const handleChange = async (slug: string, columnId: number) => {
        if (slug === task.status) return;
        const previousSlug = task.status;
        const previousColumn = columns.find((column) => column.slug === previousSlug);
        dismissUndoToast(toastKey);
        setSaving(true);
        const ok = await onChange(task, slug, columnId);
        setSaving(false);
        if (!ok || !previousColumn) return;
        showUndoToast({
            key: toastKey,
            text: td("Status updated", { source: "en" }),
            undoLabel: td("Undo", { source: "en" }),
            onUndo: async () => {
                await onChange(task, previousSlug, previousColumn.id);
            },
        });
    };

    return (
        <TaskStatusDropdownPill
            status={task.status}
            columns={columns}
            disabled={disabled || saving}
            loading={saving}
            onChange={handleChange}
        />
    );
}
