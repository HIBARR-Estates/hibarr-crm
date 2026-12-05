import type {
    FinDraft,
    FinKindOption,
    FinLine,
    FinTypeOption,
    FinWorkspace,
} from "../components/financials/types";

/**
 * Local-first draft editing, as pure functions. The hook keeps the last server
 * payload and a small overlay of what the person has changed since; the view
 * the page renders is the payload with the overlay applied, so an edit, an
 * added line or a removal shows at once and the request that saves it can run
 * behind the scenes. No hooks, no I/O.
 */

export type DraftFieldPatch = Partial<Pick<FinDraft, "as_of_date" | "source" | "notes">>;

export interface DraftOverlay {
    /** Unsaved changes per line id (real or temporary). */
    lines: Record<number, Partial<FinLine>>;
    /** Lines added locally whose POST has not returned yet (negative ids). */
    added: FinLine[];
    /** Lines removed locally whose DELETE has not returned yet. */
    removed: number[];
    draft: DraftFieldPatch;
}

export const EMPTY_OVERLAY: DraftOverlay = { lines: {}, added: [], removed: [], draft: {} };

export function isTemporaryId(id: number): boolean {
    return id < 0;
}

/** A line as the server will create it: the type's defaults, in the draft's currency. */
export function buildTemporaryLine(
    tempId: number,
    kind: FinKindOption,
    type: FinTypeOption,
    currency: string,
): FinLine {
    return {
        id: tempId,
        clientKey: `tmp-${-tempId}`,
        type_key: type.key,
        type_label: type.label,
        kind_key: kind.key,
        kind_label: kind.label,
        role: kind.role,
        amount: 0,
        currency,
        frequency: type.default_frequency ?? "once",
        certainty: type.default_certainty ?? "likely",
        available_from: null,
        contributor_label: null,
        contributor_lead_id: null,
        proof_file_id: null,
        note: null,
        converted_amount: currency ? 0 : null,
        rate: null,
        previous_line_id: null,
        previous: null,
    };
}

/** Best local guess of the converted figure until the server answers with the real one. */
function estimateConversion(line: FinLine, base: string, rates: FinDraft["rates"]): Pick<FinLine, "converted_amount" | "rate"> {
    if (line.currency === base) return { converted_amount: line.amount, rate: null };
    const rate = rates[line.currency]?.rate ?? null;
    return rate === null ? { converted_amount: null, rate: null } : { converted_amount: line.amount * rate, rate };
}

function withPatch(line: FinLine, patch: Partial<FinLine> | undefined, draft: FinDraft): FinLine {
    if (!patch) return line;
    const merged = { ...line, ...patch };
    return "amount" in patch || "currency" in patch
        ? { ...merged, ...estimateConversion(merged, draft.currency, draft.rates) }
        : merged;
}

/**
 * The payload with the overlay on top. Overlay entries are keyed by a line's
 * canonical id: the temporary id it was created under, or its own id when it
 * came from the server. `canonicalOf` maps a saved line's real id back to that
 * temporary id, so a row keeps its identity (and focus) after its POST returns.
 */
export function applyOverlay(
    workspace: FinWorkspace | null,
    overlay: DraftOverlay,
    canonicalOf: ReadonlyMap<number, number>,
): FinWorkspace | null {
    if (workspace === null || workspace.draft === null) return workspace;

    const draft = workspace.draft;
    const removed = new Set(overlay.removed);
    const lines = [...draft.lines, ...overlay.added]
        .filter((line) => !removed.has(canonicalOf.get(line.id) ?? line.id))
        .map((line) => {
            const canonical = canonicalOf.get(line.id) ?? line.id;
            return {
                ...withPatch(line, overlay.lines[canonical], draft),
                clientKey: canonical < 0 ? `tmp-${-canonical}` : String(canonical),
            };
        });

    return { ...workspace, draft: { ...draft, ...overlay.draft, lines } };
}

export function isEmptyOverlay(overlay: DraftOverlay): boolean {
    return (
        overlay.added.length === 0 &&
        overlay.removed.length === 0 &&
        Object.keys(overlay.lines).length === 0 &&
        Object.keys(overlay.draft).length === 0
    );
}
