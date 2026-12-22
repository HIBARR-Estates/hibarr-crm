import { useCallback, useRef, useState } from "react";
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
    /** Rows the server reported as updated / deleted, earlier parts of a resumed run included. */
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
 *
 * Batching is opt-in: the endpoint must support `resolve_ids`. Without `batched`
 * the whole target goes out in one request.
 */
export function useBulkRunner(
    endpoint: string,
    { batched = false }: { batched?: boolean } = {},
) {
    const auth = usePage().props.auth as
        | { user?: { company_id?: number | string } }
        | undefined;
    const queryClient = useQueryClient();
    const runningRef = useRef(false);
    /** What a stopped run had left and its totals so far, for the same submission made again. */
    const unfinishedRef = useRef<{
        key: string;
        ids: number[];
        affected: number;
        skipped: SkippedRows;
    } | null>(null);
    const [progress, setProgress] = useState<{
        processed: number;
        total: number;
    } | null>(null);
    const running = progress !== null;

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

        const skippedRows = (): SkippedRows =>
            Array.from(skipped, ([reason, count]) => ({ reason, count }));

        setProgress({ processed: 0, total: target.count });

        // The list's filters, without its paging: the action is not about one page.
        const filters = getCurrentQueryParams();
        delete filters.page;
        delete filters.per_page;

        if (!batched) {
            try {
                const { summary } = await post({
                    ...buildBulkTargetPayload(target),
                    ...filters,
                    ...action,
                });
                result.affected =
                    summary?.updated ?? summary?.deleted ?? target.count;
                result.skipped = summary?.skipped ?? [];
                result.processed = target.count;
                invalidateOnSuccess(queryClient, endpoint);
            } catch (error) {
                result.error = { message: errorMessage(error) };
            }
            runningRef.current = false;
            setProgress(null);
            return result;
        }

        // The browser sends the batches, so unloading the document (close, refresh, a
        // legacy Blade page) would stop the run. An Inertia visit does not unload it:
        // the run goes on after this component unmounts, and so must the warning.
        const warn = (event: BeforeUnloadEvent) => event.preventDefault();
        window.addEventListener("beforeunload", warn);

        let runId: string | null = null;
        let ids: number[] = [];
        // Only "all matching" depends on the filters in the URL.
        const query = target.mode === "all_matching" ? filters : {};
        const key = JSON.stringify([
            query,
            buildBulkTargetPayload(target),
            action,
        ]);
        const unfinished = unfinishedRef.current;
        unfinishedRef.current = null;

        try {
            if (unfinished?.key === key) {
                // Resolving again could reach other rows than the stopped run covered.
                ids = unfinished.ids;
                result.affected = unfinished.affected;
                addSkipped(unfinished.skipped);
            } else if (
                target.mode === "ids" &&
                target.count <= BULK_BATCH_SIZE
            ) {
                ids = target.ids;
            } else {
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
            // A resumed run sends its own: the stopped one already notified for the
            // rows it saved, as nobody may ever come back to finish it.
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
            const left = ids.slice(result.processed);
            if (left.length > 0) {
                unfinishedRef.current = {
                    key,
                    ids: left,
                    affected: result.affected,
                    skipped: skippedRows(),
                };
            }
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
        result.skipped = skippedRows();
        window.removeEventListener("beforeunload", warn);
        runningRef.current = false;
        setProgress(null);
        return result;
    };

    /** Makes the next run start afresh instead of finishing a stopped one. */
    const forgetUnfinished = useCallback(() => {
        unfinishedRef.current = null;
    }, []);

    return { run, running, progress, forgetUnfinished };
}
