import { usePage } from "@inertiajs/react";

export type RecordAccessVia =
    | "admin"
    | "role"
    | "owner"
    | "added"
    | "assignee"
    | "agent"
    | "participant"
    | "watcher"
    | "rm"
    | "team";

export interface RecordAccessTeam {
    id: number;
    name: string;
    level: "hidden" | "view" | "manage";
}

/**
 * What the signed-in user may do with ONE record, decided by the server from the same
 * gates the endpoints enforce (role scope, agent team, relationship manager).
 * `can_transfer` is only set for leads (move the owner).
 */
export interface RecordAccess {
    can_view: boolean;
    can_edit: boolean;
    can_delete: boolean;
    can_transfer: boolean | null;
    via: RecordAccessVia | null;
    team: RecordAccessTeam | null;
}

/**
 * The page's `access` prop, or null while the server leaves it out
 * (`crm.record-access-ui` off): callers then keep their role-based gates.
 */
export default function useRecordAccess(): RecordAccess | null {
    const props = usePage().props as { access?: RecordAccess | null };
    return props.access ?? null;
}
