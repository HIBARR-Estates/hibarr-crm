/**
 * Pure merge rules behind useLeadContactSlas, kept apart so they can be tested without React.
 * Maps are keyed by lead id.
 */
export type SlaMap<T> = Record<number, T>;

/** Ids of the rows, cut into batches of at most `size` (the endpoint's limit). */
export function batchIds(ids: number[], size: number): number[][] {
    const batches: number[][] = [];
    for (let i = 0; i < ids.length; i += size) {
        batches.push(ids.slice(i, i + size));
    }
    return batches;
}

/**
 * Lays the first-load snapshot over what is held, except for rows fetched since: a snapshot
 * that lands late must not replace a newer clock.
 */
export function mergeInitial<T>(
    prev: SlaMap<T> | null,
    initial: SlaMap<T>,
    fetched: ReadonlySet<number>,
): SlaMap<T> {
    const next: SlaMap<T> = { ...(prev ?? {}) };
    Object.entries(initial).forEach(([id, sla]) => {
        if (!fetched.has(Number(id))) next[Number(id)] = sla;
    });
    return next;
}

/**
 * Replaces the clocks of the fetched rows with the fresh answer. A row missing from the answer
 * has no running clock any more, so its old one is dropped.
 */
export function replaceRows<T>(
    prev: SlaMap<T> | null,
    ids: number[],
    fresh: SlaMap<T>,
): SlaMap<T> {
    const next: SlaMap<T> = { ...(prev ?? {}) };
    ids.forEach((id) => delete next[id]);
    return { ...next, ...fresh };
}
