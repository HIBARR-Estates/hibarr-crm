import { useEffect, useRef, useState } from "react";
import axios from "axios";
import type { ContactSla } from "@/Pages/Leads/Redesign/adapters/contactSla";

type SlaMap = Record<number, ContactSla>;

/** The batch endpoint answers at most this many ids per call. */
const BATCH = 200;

/**
 * The contact clock of each row on the Leads list, kept in step with the rows.
 *
 * The first page load gets the clocks from the deferred `contactSlas` prop. Every later change
 * of rows (paging, sorting, search, filters, pills, refresh) reloads only `leads`, so this
 * fetches the clocks for the new rows in the background from the batch endpoint and merges
 * them in. The rows paint first; the column shows its loading state until the clocks land.
 * No page reload and no second run of the leads query.
 *
 * Returns null while the clocks for the current rows are loading.
 */
export default function useLeadContactSlas(
    rows: { id: number }[],
    initial: SlaMap | undefined,
    enabled: boolean,
): SlaMap | null {
    const [slas, setSlas] = useState<SlaMap | null>(initial ?? null);
    const [pending, setPending] = useState(false);
    const firstRows = useRef(rows);
    // Rows whose clock came from the batch endpoint: newer than the first-load snapshot.
    const fetched = useRef(new Set<number>());

    // The deferred prop of the first load (later partial reloads keep it unchanged). It can land
    // after a batch fetch, so it never replaces a clock fetched since.
    useEffect(() => {
        if (!initial) return;
        setSlas((prev) => {
            const next: SlaMap = { ...(prev ?? {}) };
            Object.entries(initial).forEach(([id, sla]) => {
                if (!fetched.current.has(Number(id))) next[Number(id)] = sla;
            });
            return next;
        });
    }, [initial]);

    useEffect(() => {
        if (!enabled || rows === firstRows.current) return;
        const ids = rows.map((row) => row.id);
        if (ids.length === 0) return;

        let cancelled = false;
        setPending(true);
        const batches: number[][] = [];
        for (let i = 0; i < ids.length; i += BATCH) {
            batches.push(ids.slice(i, i + BATCH));
        }
        Promise.all(
            batches.map((batch) =>
                axios.get(route("lead-contact.contact-slas"), {
                    params: { ids: batch },
                }),
            ),
        )
            .then((responses) => {
                if (cancelled) return;
                ids.forEach((id) => fetched.current.add(id));
                const fresh: SlaMap = Object.assign(
                    {},
                    ...responses.map((response) => response.data?.data ?? {}),
                );
                setSlas((prev) => {
                    // Replace these rows' clocks: one that has stopped is left out of the reply.
                    const next: SlaMap = { ...(prev ?? {}) };
                    ids.forEach((id) => delete next[id]);
                    return { ...next, ...fresh };
                });
            })
            .catch(() => {
                /* keep what we had; the cells show their last known clock */
            })
            .finally(() => {
                if (!cancelled) setPending(false);
            });

        return () => {
            cancelled = true;
        };
    }, [rows, enabled]);

    return pending ? null : slas;
}
