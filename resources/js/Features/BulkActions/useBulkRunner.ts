import { useCallback, useRef, useState } from "react";
import axios from "axios";
import { usePage } from "@inertiajs/react";
import { useQueryClient } from "@tanstack/react-query";
import { invalidateOnSuccess } from "@/lib/api/utils";
import { getCurrentQueryParams } from "@/lib/inertiaQuery";
import useTranslation from "@/Hooks/useTranslation";
import { fmt } from "@/Features/Filters/controls";
import {
    buildBulkTargetPayload,
    type BulkFilterScope,
    type BulkTarget,
} from "./bulkTarget";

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
    /** Rows in batches that completed, out of `total`; both cover a resumed run as a whole. */
    processed: number;
    total: number;
    /** The server's own message for the last batch. */
    message?: string;
    /** Set when the run stopped early; earlier batches stay applied. */
    error?: { message?: string };
}

interface Options {
    resolve?: boolean;
    /** Filters of an "all matching" target that the page's URL may not carry. */
    filterScope?: BulkFilterScope;
    /** How the endpoint takes the ids of a batch; `row_ids` by default. */
    rowsPayload?: (ids: number[]) => Record<string, unknown>;
}

const rowIdsPayload = (ids: number[]) => ({ row_ids: ids.join(",") });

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
 * The endpoint must support the `resolve_ids` and `finish_bulk_run` actions, or the
 * caller sets `resolve: false` and only ever passes explicit ids.
 */
export function useBulkRunner(
    endpoint: string,
    { resolve = true, filterScope, rowsPayload = rowIdsPayload }: Options = {},
) {
    const { t } = useTranslation();
    const auth = usePage().props.auth as
        | { user?: { company_id?: number | string } }
        | undefined;
    const queryClient = useQueryClient();
    const runningRef = useRef(false);
    /** What a stopped run had left and its totals so far, for the same submission made again. */
    const unfinishedRef = useRef<{
        key: string;
        ids: number[];
        processed: number;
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

        // The browser sends the batches, so unloading the document (close, refresh, a
        // legacy Blade page) would stop the run. An Inertia visit does not unload it:
        // the run goes on after this component unmounts, and so must the warning.
        const warn = (event: BeforeUnloadEvent) => {
            event.preventDefault();
            // Older browsers only ask when this is set.
            event.returnValue = true;
        };
        window.addEventListener("beforeunload", warn);

        let runId: string | null = null;
        let ids: number[] = [];
        /** Of `ids`; `result.processed` also counts what a stopped run did before. */
        let done = 0;
        // Only "all matching" depends on the list's filters, and never on its paging.
        const query: Record<string, unknown> =
            target.mode === "all_matching"
                ? { ...getCurrentQueryParams(), ...filterScope }
                : {};
        delete query.page;
        delete query.per_page;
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
                result.processed = unfinished.processed;
                result.affected = unfinished.affected;
                addSkipped(unfinished.skipped);
            } else if (
                target.mode === "ids" &&
                (!resolve || target.count <= BULK_BATCH_SIZE)
            ) {
                ids = target.ids;
            } else {
                const resolved = await post({
                    ...query,
                    ...buildBulkTargetPayload(target),
                    action_type: "resolve_ids",
                    for_action: action.action_type,
                    for_fields: action.fields,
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
            result.total = result.processed + ids.length;
            setProgress({ processed: result.processed, total: result.total });

            // Lets the server send one notification for the run, not one per batch.
            // A resumed run sends its own: the stopped one already notified for the
            // rows it saved, as nobody may ever come back to finish it.
            if (resolve && ids.length > BULK_BATCH_SIZE) {
                runId = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
            }

            for (let start = 0; start < ids.length; start += BULK_BATCH_SIZE) {
                const batch = ids.slice(start, start + BULK_BATCH_SIZE);
                const { summary, message } = await post({
                    ...action,
                    ...rowsPayload(batch),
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
                result.message = message;
                addSkipped(summary?.skipped);
                done += batch.length;
                result.processed += batch.length;
                setProgress({
                    processed: result.processed,
                    total: result.total,
                });
            }
        } catch (error) {
            result.error = { message: errorMessage(error) };
            const left = ids.slice(done);
            if (left.length > 0) {
                unfinishedRef.current = {
                    key,
                    ids: left,
                    processed: result.processed,
                    affected: result.affected,
                    skipped: skippedRows(),
                };
            }
        }

        if (result.error && runId) {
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

    /** Adds "50 / 400" to a busy label once a run takes more than one batch. */
    const withProgress = (label: string) =>
        progress && progress.total > BULK_BATCH_SIZE
            ? `${label} ${fmt(progress.processed)} / ${fmt(progress.total)}`
            : label;

    /** Why a run failed and, when earlier batches are saved, how far it got. */
    const describeFailure = (result: BulkRunResult, fallback: string) => {
        const detail = result.error?.message || fallback;

        return result.processed === 0
            ? detail
            : `${detail} ${t("pages.bulk_actions.stopped_after", {
                  done: fmt(result.processed),
                  total: fmt(result.total),
              })}`;
    };

    return {
        run,
        running,
        progress,
        forgetUnfinished,
        withProgress,
        describeFailure,
    };
}
