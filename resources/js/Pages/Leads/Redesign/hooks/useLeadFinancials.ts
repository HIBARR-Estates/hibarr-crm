import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import axios from "axios";
import { useApiQuery } from "@/lib/api/client";
import {
    applyOverlay,
    buildTemporaryLine,
    type DraftFieldPatch,
    EMPTY_OVERLAY,
    type DraftOverlay,
} from "../adapters/financialDraft";
import type {
    FinFailure,
    FinFinaliseInput,
    FinLine,
    FinLineInput,
    FinSource,
    FinWorkspace,
} from "../components/financials/types";

interface WorkspaceResponse {
    status: string;
    message?: string;
    data: FinWorkspace;
}

export type FinancialsAction =
    | "load"
    | "start"
    | "draft"
    | "line"
    | "discard"
    | "finalise"
    | "verify"
    | "refresh";

export interface LeadFinancials {
    /** False when the feature flag is off: nothing is requested and the tab is hidden. */
    enabled: boolean;
    /** The last server payload with the person's unsaved draft edits laid over it. */
    data: FinWorkspace | null;
    loading: boolean;
    loadFailed: boolean;
    /** The latest request in flight, or null. Requests run strictly one after another (queued, never dropped). */
    pending: FinancialsAction | null;
    /** True while draft edits are waiting to be sent or are being saved. */
    saving: boolean;
    /** The reason the last action was refused (cleared by the next action). */
    failure: FinFailure | null;
    startDraft: (source?: FinSource) => Promise<boolean>;
    /** Applies at once; the save runs in the background. */
    updateDraft: (changes: DraftFieldPatch) => void;
    discardDraft: () => Promise<boolean>;
    /** Adds the line locally at once and returns its temporary id (null when there is no draft). */
    addLine: (typeKey: string) => number | null;
    /** Applies at once; saves are coalesced per line and sent in the background. */
    updateLine: (lineId: number, input: FinLineInput) => void;
    removeLine: (lineId: number) => void;
    /** Sends everything still waiting and resolves once the server has it; false if a save was refused. */
    flush: () => Promise<boolean>;
    finalise: (input?: FinFinaliseInput) => Promise<boolean>;
    verify: (assessmentId: number) => Promise<boolean>;
    /** Re-read from the server, e.g. to retry a rate that could not be fetched. */
    refresh: () => Promise<boolean>;
    clearFailure: () => void;
}

const JSON_HEADERS = { headers: { Accept: "application/json" } };

/** How long edits to one line are held back so a burst of changes is one request. */
const SAVE_DELAY_MS = 300;

interface RunOptions {
    /** Runs when the server accepted the change, with the payload it returned. */
    onSuccess?: (workspace: FinWorkspace) => void;
    /** Runs when the change was refused or failed. */
    onFailure?: () => void;
    /** Leave the refusal message of the action that triggered a resync on screen. */
    keepFailure?: boolean;
}

type Request = () => Promise<{ data: WorkspaceResponse }> | null;

function lineChanges(input: FinLineInput): Partial<FinLine> {
    const { amount, ...rest } = input;
    const changes: Partial<FinLine> = { ...rest };
    if (amount !== undefined) {
        const parsed = Number(amount);
        changes.amount = Number.isFinite(parsed) ? parsed : 0;
    }
    return changes;
}

/**
 * The lead's financial assessments, as local state. The first load is a
 * background GET (never blocks first paint). Draft edits are local-first: the
 * view applies them instantly, and a queue sends each one to its endpoint
 * behind the scenes, one request after another, folding the returned payload
 * into local state. Nothing here triggers an Inertia reload.
 */
export default function useLeadFinancials(leadId: number, enabled: boolean): LeadFinancials {
    const query = useApiQuery<WorkspaceResponse>({
        path: route("lead-contact.financial.show", leadId),
        options: { enabled, staleTime: 30_000 },
    });

    const [server, setServer] = useState<FinWorkspace | null>(null);
    const [overlay, setOverlay] = useState<DraftOverlay>(EMPTY_OVERLAY);
    const [pending, setPending] = useState<FinancialsAction | null>(null);
    const [failure, setFailure] = useState<FinFailure | null>(null);
    const [unsent, setUnsent] = useState(0);

    const seededFor = useRef<number | null>(null);
    const chain = useRef<Promise<unknown>>(Promise.resolve());
    const inFlight = useRef(0);
    const failures = useRef(0);
    const serverRef = useRef<FinWorkspace | null>(null);
    serverRef.current = server;

    // Line bookkeeping, all keyed by a line's canonical id (see applyOverlay).
    const tempToReal = useRef(new Map<number, number>());
    const canonicalOf = useRef(new Map<number, number>());
    const nextTempId = useRef(0);
    const versions = useRef(new Map<number, number>());
    const outgoing = useRef(new Map<number, FinLineInput>());
    const timers = useRef(new Map<number, ReturnType<typeof setTimeout>>());
    const draftVersion = useRef(0);

    const resetLocal = useCallback(() => {
        timers.current.forEach((timer) => clearTimeout(timer));
        timers.current.clear();
        outgoing.current.clear();
        versions.current.clear();
        tempToReal.current.clear();
        canonicalOf.current.clear();
        setOverlay(EMPTY_OVERLAY);
        setUnsent(0);
    }, []);

    // Seed once per lead; later query refreshes must not clobber what an action just returned.
    useEffect(() => {
        if (!enabled) return;
        if (seededFor.current !== null && seededFor.current !== leadId) {
            seededFor.current = null;
            setServer(null);
            resetLocal();
        }
        if (seededFor.current === null && query.data?.data) {
            setServer(query.data.data);
            seededFor.current = leadId;
        }
    }, [enabled, leadId, query.data, resetLocal]);

    useEffect(
        () => () => {
            timers.current.forEach((timer) => clearTimeout(timer));
        },
        [],
    );

    const execute = useCallback(
        async (action: FinancialsAction, request: Request, options: RunOptions = {}): Promise<boolean> => {
            const call = request();
            if (call === null) return true;

            inFlight.current += 1;
            setPending(action);
            if (!options.keepFailure) setFailure(null);
            try {
                const response = await call;
                if (response.data?.status === "success" && response.data.data) {
                    options.onSuccess?.(response.data.data);
                    setServer(response.data.data);
                    seededFor.current = leadId;
                    return true;
                }
                failures.current += 1;
                options.onFailure?.();
                setFailure({ message: response.data?.message ?? "", reason: null, missingRates: [] });
                return false;
            } catch (error) {
                const body = (error as {
                    response?: {
                        data?: {
                            message?: string;
                            reason?: string;
                            missing_rates?: string[];
                            errors?: Record<string, string[]>;
                        };
                    };
                })?.response?.data;
                const firstValidation = body?.errors ? Object.values(body.errors).flat()[0] : undefined;
                failures.current += 1;
                options.onFailure?.();
                setFailure({
                    message: body?.message ?? firstValidation ?? "",
                    reason: body?.reason ?? null,
                    missingRates: body?.missing_rates ?? [],
                });
                return false;
            } finally {
                inFlight.current -= 1;
                if (inFlight.current === 0) setPending(null);
            }
        },
        [leadId],
    );

    // Strictly sequential: a field saved on blur and the next edit made straight after
    // both reach the server, in order, instead of the second being dropped.
    const run = useCallback(
        (action: FinancialsAction, request: Request, options?: RunOptions): Promise<boolean> => {
            const task = chain.current.then(() => execute(action, request, options));
            chain.current = task.catch(() => false);
            return task;
        },
        [execute],
    );

    const base = useCallback((suffix = "") => `${route("lead-contact.financial.show", leadId)}${suffix}`, [leadId]);

    /** The saved id for a canonical id, or null while a temporary line has not been saved (or failed to). */
    const realId = (canonical: number): number | null =>
        canonical < 0 ? (tempToReal.current.get(canonical) ?? null) : canonical;

    const canonical = (lineId: number): number => canonicalOf.current.get(lineId) ?? lineId;

    /** After a failed save the server is the truth again: drop local edits for that line and re-read. */
    const resync = useCallback(() => {
        void run("refresh", () => axios.get(base(), JSON_HEADERS), { keepFailure: true });
    }, [run, base]);

    const dropLineOverlay = useCallback((key: number, onlyIfVersion?: number) => {
        if (onlyIfVersion !== undefined && versions.current.get(key) !== onlyIfVersion) return;
        setOverlay((current) => {
            if (!(key in current.lines)) return current;
            const { [key]: _gone, ...lines } = current.lines;
            return { ...current, lines };
        });
    }, []);

    const sendLine = useCallback(
        (key: number) => {
            timers.current.delete(key);
            setUnsent(timers.current.size);
            const payload = outgoing.current.get(key);
            outgoing.current.delete(key);
            if (!payload) return;
            const version = versions.current.get(key);

            void run(
                "line",
                () => {
                    const id = realId(key);
                    return id === null ? null : axios.put(base(`/draft/lines/${id}`), payload, JSON_HEADERS);
                },
                {
                    onSuccess: () => dropLineOverlay(key, version),
                    onFailure: () => {
                        dropLineOverlay(key);
                        resync();
                    },
                },
            );
        },
        [run, base, dropLineOverlay, resync],
    );

    const flushTimers = useCallback(() => {
        for (const key of [...timers.current.keys()]) {
            clearTimeout(timers.current.get(key));
            sendLine(key);
        }
    }, [sendLine]);

    const flush = useCallback(async () => {
        const before = failures.current;
        flushTimers();
        await chain.current;
        return failures.current === before;
    }, [flushTimers]);

    const updateLine = useCallback(
        (lineId: number, input: FinLineInput) => {
            const key = canonical(lineId);
            setOverlay((current) => ({
                ...current,
                lines: { ...current.lines, [key]: { ...current.lines[key], ...lineChanges(input) } },
            }));
            outgoing.current.set(key, { ...outgoing.current.get(key), ...input });
            versions.current.set(key, (versions.current.get(key) ?? 0) + 1);
            clearTimeout(timers.current.get(key));
            timers.current.set(key, setTimeout(() => sendLine(key), SAVE_DELAY_MS));
            setUnsent(timers.current.size);
        },
        [sendLine],
    );

    const addLine = useCallback(
        (typeKey: string): number | null => {
            const workspace = serverRef.current;
            const draft = workspace?.draft;
            if (!workspace || !draft) return null;
            const kind = workspace.options.kinds.find((entry) => entry.types.some((type) => type.key === typeKey));
            const type = kind?.types.find((entry) => entry.key === typeKey);
            if (!kind || !type) return null;

            nextTempId.current += 1;
            const tempId = -nextTempId.current;
            const line = buildTemporaryLine(tempId, kind, type, draft.currency);
            setOverlay((current) => ({ ...current, added: [...current.added, line] }));

            const forget = () => {
                setOverlay((current) => ({ ...current, added: current.added.filter((entry) => entry.id !== tempId) }));
                dropLineOverlay(tempId);
            };

            void run(
                "line",
                () => axios.post(base("/draft/lines"), { type_key: typeKey, amount: 0 }, JSON_HEADERS),
                {
                    onSuccess: (saved) => {
                        const known = new Set<number>([
                            ...(serverRef.current?.draft?.lines.map((entry) => entry.id) ?? []),
                            ...tempToReal.current.values(),
                        ]);
                        const created = saved.draft?.lines.find((entry) => !known.has(entry.id));
                        if (created) {
                            tempToReal.current.set(tempId, created.id);
                            canonicalOf.current.set(created.id, tempId);
                        }
                        setOverlay((current) => ({
                            ...current,
                            added: current.added.filter((entry) => entry.id !== tempId),
                        }));
                    },
                    onFailure: () => {
                        forget();
                        resync();
                    },
                },
            );

            return tempId;
        },
        [run, base, dropLineOverlay, resync],
    );

    const removeLine = useCallback(
        (lineId: number) => {
            const key = canonical(lineId);
            clearTimeout(timers.current.get(key));
            timers.current.delete(key);
            outgoing.current.delete(key);
            setUnsent(timers.current.size);
            setOverlay((current) => ({ ...current, removed: [...current.removed, key] }));

            const settle = () => {
                dropLineOverlay(key);
                setOverlay((current) => ({ ...current, removed: current.removed.filter((id) => id !== key) }));
            };

            void run(
                "line",
                () => {
                    const id = realId(key);
                    return id === null ? null : axios.delete(base(`/draft/lines/${id}`), JSON_HEADERS);
                },
                {
                    onSuccess: settle,
                    onFailure: () => {
                        settle();
                        resync();
                    },
                },
            );
        },
        [run, base, dropLineOverlay, resync],
    );

    const updateDraft = useCallback(
        (changes: DraftFieldPatch) => {
            draftVersion.current += 1;
            const version = draftVersion.current;
            setOverlay((current) => ({ ...current, draft: { ...current.draft, ...changes } }));
            const clear = () => {
                if (draftVersion.current === version) setOverlay((current) => ({ ...current, draft: {} }));
            };

            void run("draft", () => axios.put(base("/draft"), changes, JSON_HEADERS), {
                onSuccess: clear,
                onFailure: () => {
                    clear();
                    resync();
                },
            });
        },
        [run, base, resync],
    );

    const data = useMemo(() => applyOverlay(server, overlay, canonicalOf.current), [server, overlay]);

    return {
        enabled,
        data,
        loading: enabled && server === null && query.isLoading,
        loadFailed: enabled && server === null && query.isError,
        pending,
        saving: pending !== null || unsent > 0,
        failure,
        startDraft: useCallback(
            (source: FinSource = "manual") =>
                run("start", () => axios.post(base("/draft"), { source }, JSON_HEADERS), { onSuccess: resetLocal }),
            [run, base, resetLocal],
        ),
        updateDraft,
        discardDraft: useCallback(
            () => run("discard", () => axios.delete(base("/draft"), JSON_HEADERS), { onSuccess: resetLocal }),
            [run, base, resetLocal],
        ),
        addLine,
        updateLine,
        removeLine,
        flush,
        finalise: useCallback(
            async (input = {}) => {
                if (!(await flush())) return false;
                return run("finalise", () => axios.post(base("/draft/finalise"), input, JSON_HEADERS), {
                    onSuccess: resetLocal,
                });
            },
            [flush, run, base, resetLocal],
        ),
        verify: useCallback(
            (assessmentId: number) =>
                run("verify", () => axios.post(base(`/assessments/${assessmentId}/verify`), {}, JSON_HEADERS)),
            [run, base],
        ),
        refresh: useCallback(() => run("refresh", () => axios.get(base(), JSON_HEADERS)), [run, base]),
        clearFailure: useCallback(() => setFailure(null), []),
    };
}
