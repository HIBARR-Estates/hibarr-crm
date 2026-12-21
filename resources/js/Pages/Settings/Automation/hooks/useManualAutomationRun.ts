import { useCallback, useState } from "react";
import axios from "axios";
import { AutomationStat } from "../types";
import { useAutomationWorkspace } from "../context/AutomationWorkspaceContext";

export interface ManualRunRecord {
    id: number;
    label: string;
    sublabel: string | null;
}

export interface ManualRunResult {
    ok: boolean;
    outcome: string | null;
    /** Server-worded explanation, already translated. */
    message: string;
}

/**
 * Runs one automation by hand on one lead/deal ("Run now"). On success the response's fresh run
 * stat is patched into the workspace context, so the list's Runs / Last run columns move without a
 * reload — same local-state-as-source-of-truth rule as the other automation mutations.
 */
export default function useManualAutomationRun() {
    const { setAutomationStats } = useAutomationWorkspace();
    const [running, setRunning] = useState(false);

    const run = useCallback(
        async (automationId: number, recordId: number): Promise<ManualRunResult> => {
            setRunning(true);
            try {
                const res = await axios.post(
                    route("deal-automations.manual-run", automationId),
                    { record_id: recordId },
                    { headers: { Accept: "application/json" } },
                );
                const stat = res.data?.data?.stat as (AutomationStat & { automation_id: number }) | null | undefined;
                if (stat) {
                    setAutomationStats((prev) => ({
                        ...prev,
                        [automationId]: { runs: stat.runs, last_run_at: stat.last_run_at },
                    }));
                }
                const outcome: string | null = res.data?.data?.outcome ?? null;
                // Only the server's own "ran"/"queued" counts; any other 2xx (e.g. a redirected page) is not a run.
                return { ok: outcome === "ran" || outcome === "queued", outcome, message: res.data?.message ?? "" };
            } catch (error: any) {
                // A refusal ("conditions not met") is an answer, not a crash: the server words it.
                return {
                    ok: false,
                    outcome: error?.response?.data?.data?.outcome ?? null,
                    message: error?.response?.data?.message ?? "",
                };
            } finally {
                setRunning(false);
            }
        },
        [setAutomationStats],
    );

    return { run, running };
}

/** Searches the records an automation can be run on, as the admin types. */
export async function searchManualRunRecords(
    automationId: number,
    query: string,
    signal?: AbortSignal,
): Promise<ManualRunRecord[]> {
    const res = await axios.get(route("deal-automations.manual-run.records", automationId), {
        headers: { Accept: "application/json" },
        params: { q: query },
        signal,
    });

    return (res.data?.data ?? []) as ManualRunRecord[];
}
