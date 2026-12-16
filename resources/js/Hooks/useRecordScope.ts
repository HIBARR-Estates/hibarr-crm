import { useCallback, useEffect } from "react";
import { router } from "@inertiajs/react";
import { mergeQueryParams } from "@/lib/inertiaQuery";

/** `referred` and `managed` are offered on the leads list only. */
export type RecordScopeKey = "mine" | "referred" | "managed" | "team" | "all";
export type RecordScopeEntity =
    | "leads"
    | "tasks"
    | "meetings"
    | "calls"
    | "deals";

/** `recordScope` Inertia prop: what the server resolved for this page (null while the feature is off). */
export interface RecordScopeProp {
    active: RecordScopeKey;
    pills: RecordScopeKey[];
    team: { id: number; name: string } | null;
    userId: number;
}

export const RECORD_SCOPE_PARAM = "record_scope";

/** Same name and value shape the server reads (App\Services\Visibility\RecordScope). */
export function rememberRecordScope(
    entity: string,
    userId: number,
    value: string,
): void {
    try {
        document.cookie = `hibarr_scope_${entity}=${userId}:${value}; path=/; max-age=31536000; SameSite=Lax`;
    } catch {
        /* cookies blocked: the page still works, it just opens on Mine next time */
    }
}

/**
 * Mine / Team / All pills for a list page.
 *
 * - remembers the active pill per user and page, so the page reopens on it;
 * - keeps `?record_scope=` in the URL, so paging, bulk "select all matching" and shared links
 *   all carry the same pill the list shows (written with replaceState: no request, no entry);
 * - `change()` is a normal Inertia visit back to page 1.
 */
export function useRecordScope(
    entity: RecordScopeEntity,
    scope: RecordScopeProp | null | undefined,
    options: { only?: string[]; param?: string } = {},
) {
    const param = options.param ?? RECORD_SCOPE_PARAM;
    const only = options.only;
    const active = scope?.active;
    const userId = scope?.userId;

    useEffect(() => {
        if (!active || userId === undefined) return;
        rememberRecordScope(entity, userId, active);

        const url = new URL(window.location.href);
        if (url.searchParams.get(param) !== active) {
            url.searchParams.set(param, active);
            window.history.replaceState(window.history.state, "", url.toString());
        }
    }, [entity, active, userId, param]);

    const change = useCallback(
        (next: RecordScopeKey) => {
            if (!scope || next === scope.active) return;
            rememberRecordScope(entity, scope.userId, next);
            router.get(
                window.location.pathname,
                mergeQueryParams({ [param]: next, page: 1 }),
                {
                    preserveState: true,
                    preserveScroll: true,
                    ...(only ? { only } : {}),
                },
            );
        },
        [entity, scope, param, only],
    );

    return { scope: scope ?? null, change };
}
