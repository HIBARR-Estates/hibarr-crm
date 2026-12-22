import { useEffect, useRef, useState } from "react";
import axios from "axios";
import { usePage } from "@inertiajs/react";
import { useQueryClient } from "@tanstack/react-query";
import { invalidateOnSuccess } from "@/lib/api/utils";
import { getCurrentQueryParams } from "@/lib/inertiaQuery";
import { buildBulkTargetPayload, type BulkTarget } from "./bulkTarget";

/**
 * Rows per request. Some bulk fields write several rows per record (audit log,
 * timeline), so one request for a large selection outlives the server's time
 * limit and stops part-way.
 */
export const BULK_BATCH_SIZE = 50;

type SkippedRows = Array<{ count: number; reason: string }>;

interface BulkResponse {
    status?: string;
    message?: string;
    ids?: number[];
    skipped_count?: number;
    summary?: { updated?: number; deleted?: number; skipped?: SkippedRows };
}

export interface BulkRunResult {
    /** Rows the server reported as updated / deleted. */
    affected: number;
    skipped: SkippedRows;
    /** Rows in batches that completed, out of `total`. */
    processed: number;
    total: number;
    /** Set when the run stopped early; earlier batches stay applied. */
    error?: { message?: string };
}

function errorMessage(error: unknown): string | undefined {
    if (axios.isAxiosError(error)) {
        const message = (error.response?.data as BulkResponse | undefined)
            ?.message;
        return typeof message === "string" ? message : undefined;
    }
    return error instanceof Error ? error.message : undefined;
}

/**
 * Runs a bulk action in batches, one request after the other, and adds up the
 * per-batch summaries. The server first says which rows the run covers, so rows
 * that stop matching the filters part-way are still reached, and rows the user
 * may not touch are counted as skipped instead of failing a batch.
 */
export function useBulkRunner(endpoint: string) {
    const auth = usePage().props.auth as
        | { user?: { company_id?: number | string } }
        | undefined;
    const queryClient = useQueryClient();
    const runningRef = useRef(false);
    const [progress, setProgress] = useState<{
        processed: number;
        total: number;
    } | null>(null);
    const running = progress !== null;

    // The browser sends the batches, so unloading the document (close, refresh, a
    // legacy Blade page) would stop the run. An Inertia visit does not unload it:
    // run() is not tied to this component being mounted and goes on to the end.
    useEffect(() => {
        if (!running) return;
        const warn = (event: BeforeUnloadEvent) => event.preventDefault();
        window.addEventListener("beforeunload", warn);
        return () => window.removeEventListener("beforeunload", warn);
    }, [running]);

    const post = async (
        data: Record<string, unknown>,
    ): Promise<BulkResponse> => {
        const response = await axios.post<BulkResponse>(endpoint, data, {
            headers: {
                Accept: "application/json",
                "X-COMPANY-ID": auth?.user?.company_id || "",
            },
        });
        // Refusals come back as HTTP 200 with a non-success status.
        if (response.data?.status !== "success") {
            throw new Error(response.data?.message || "");
        }
        return response.data;
    };

    const run = async (
        target: BulkTarget,
        action: Record<string, unknown> & { action_type: string },
    ): Promise<BulkRunResult | null> => {
        if (runningRef.current) return null;
        runningRef.current = true;

        const skipped = new Map<string, number>();
        const result: BulkRunResult = {
            affected: 0,
            skipped: [],
            processed: 0,
            total: target.count,
        };
        const addSkipped = (rows: SkippedRows = []) =>
            rows.forEach(({ count, reason }) => {
                if (count > 0) {
                    skipped.set(reason, (skipped.get(reason) ?? 0) + count);
                }
            });

        let runId: string | null = null;
        setProgress({ processed: 0, total: target.count });

        try {
            let ids: number[];
            if (target.mode === "ids" && target.count <= BULK_BATCH_SIZE) {
                ids = target.ids;
            } else {
                // Only "all matching" depends on the filters in the URL.
                const query =
                    target.mode === "all_matching"
                        ? getCurrentQueryParams()
                        : {};
                delete query.page;
                delete query.per_page;
                const resolved = await post({
                    ...query,
                    ...buildBulkTargetPayload(target),
                    action_type: "resolve_ids",
                    for_action: action.action_type,
                });
                ids = resolved.ids ?? [];
                addSkipped([
                    {
                        count: resolved.skipped_count ?? 0,
                        reason: "skipped (no access or no longer exist)",
                    },
                ]);
            }
            if (ids.length === 0) throw new Error("");
            result.total = ids.length;
            setProgress({ processed: 0, total: ids.length });

            // Lets the server send one notification for the run, not one per batch.
            if (ids.length > BULK_BATCH_SIZE) {
                runId = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
            }

            for (let start = 0; start < ids.length; start += BULK_BATCH_SIZE) {
                const batch = ids.slice(start, start + BULK_BATCH_SIZE);
                const { summary } = await post({
                    ...action,
                    row_ids: batch.join(","),
                    // The last batch also sends the run's single notification.
                    ...(runId
                        ? {
                              bulk_run_id: runId,
                              bulk_run_final:
                                  start + BULK_BATCH_SIZE >= ids.length,
                          }
                        : {}),
                });
                result.affected +=
                    summary?.updated ?? summary?.deleted ?? batch.length;
                addSkipped(summary?.skipped);
                result.processed += batch.length;
                setProgress({
                    processed: result.processed,
                    total: ids.length,
                });
            }
        } catch (error) {
            result.error = { message: errorMessage(error) };
        }

        if (result.error && runId && "relationship_manager_mode" in action) {
            // Stopped early, so no last batch went out: notify for the rows already
            // saved. Best effort, as the rows themselves do not depend on it.
            await post({
                action_type: "finish_bulk_run",
                bulk_run_id: runId,
            }).catch(() => undefined);
        }

        if (result.processed > 0) invalidateOnSuccess(queryClient, endpoint);
        result.skipped = Array.from(skipped, ([reason, count]) => ({
            reason,
            count,
        }));
        runningRef.current = false;
        setProgress(null);
        return result;
    };

    return { run, running, progress };
}
