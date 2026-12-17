import axios from "axios";
import { message } from "antd";
import { useCallback, useEffect, useState } from "react";
import type { Task } from "@/Types/Task";

type RowPatch = Partial<Pick<Task, "status" | "board_column_id" | "users">>;

/**
 * Changes made from a Tasks list row (v2 table): the status dropdown and the assignee pencil. Each saves
 * through its own narrow endpoint, then keeps the answer here and lays it over the page's rows: no Inertia
 * reload, so the row changes at once. The overlay is dropped whenever the page hands over new rows
 * (paging, filtering), which already carry the saved values.
 */
export default function useTaskRowChanges(
    rows: Task[],
    failedText: { status: string; assignees: string },
) {
    const [patches, setPatches] = useState<Record<number, RowPatch>>({});

    useEffect(() => {
        setPatches({});
    }, [rows]);

    const merge = useCallback((taskId: number, patch: RowPatch) => {
        setPatches((current) => ({
            ...current,
            [taskId]: { ...current[taskId], ...patch },
        }));
    }, []);

    const fail = (error: unknown, fallback: string) => {
        console.error("Task row change failed", error);
        const serverText = (
            error as { response?: { data?: { message?: string } } }
        ).response?.data?.message;
        message.error(serverText || fallback);
        return false;
    };

    const changeStatus = useCallback(
        async (task: Task, slug: string, columnId: number): Promise<boolean> => {
            try {
                const { data } = await axios.post(route("tasks.change_status"), {
                    taskId: task.id,
                    status: slug,
                });
                // An unknown column answers 200 with status "fail" and a message.
                if (data?.status === "fail") {
                    message.error(data.message || failedText.status);
                    return false;
                }
                merge(task.id, { status: slug, board_column_id: columnId });
                return true;
            } catch (error) {
                return fail(error, failedText.status);
            }
        },
        [merge, failedText.status],
    );

    const changeAssignees = useCallback(
        async (task: Task, userIds: number[]): Promise<boolean> => {
            try {
                const { data } = await axios.post(
                    route("tasks.assignees", task.id),
                    { user_ids: userIds },
                );
                if (data?.status === "fail") {
                    message.error(data.message || failedText.assignees);
                    return false;
                }
                const saved: Task | undefined = data?.data;
                merge(task.id, { users: saved?.users ?? [] });
                return true;
            } catch (error) {
                return fail(error, failedText.assignees);
            }
        },
        [merge, failedText.assignees],
    );

    const withPatches = useCallback(
        (task: Task): Task =>
            patches[task.id] ? { ...task, ...patches[task.id] } : task,
        [patches],
    );

    return { changeStatus, changeAssignees, withPatches };
}
