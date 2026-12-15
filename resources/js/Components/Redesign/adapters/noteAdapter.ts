import type { IntegrationOrigin, Note } from "@/Types/api/note";
import dayjs from "dayjs";
import relativeTime from "dayjs/plugin/relativeTime";
import { formatUserDate } from "@/lib/userDateTime";
import { initialsFromName } from "./initials";

dayjs.extend(relativeTime);

export interface WorkspaceNotePreview {
    id: number;
    title: string;
    preview: string;
    body: string;
    authorName: string;
    authorInitials: string;
    createdAt: Date | null;
    createdAtLabel: string;
    timeLabel: string;
    edited: boolean;
    integrationOrigin: IntegrationOrigin | null;
}

function parseNoteDate(value: string | undefined): {
    date: Date | null;
    label: string;
} {
    if (!value) {
        // Newly created notes without a serialized created_at still exist "now".
        const now = new Date();
        return { date: now, label: formatUserDate(now, "Just now") };
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        const now = new Date();
        return { date: now, label: formatUserDate(now, "Just now") };
    }
    return { date, label: formatUserDate(date, "Just now") };
}

function stripHtml(html: string): string {
    return html.replace(/<[^>]*>/g, "").replace(/&nbsp;/g, " ").trim();
}

/**
 * Single source of truth for "does this note body count as non-empty?".
 * Backs both the AddNoteModal save-button/dirty state and the create-note
 * hooks' server-boundary check, so the two can never disagree about what
 * counts as empty rich text. Changing that definition belongs here only.
 */
export function hasNoteBodyHtml(html: string): boolean {
    return stripHtml(html).length > 0;
}

/**
 * Store responses occasionally omit `details` or arrive before the notes index
 * refetch; keep the HTML the user just submitted so list/detail renderers don't
 * fall back to plain-text previews.
 */
export function normalizeNoteDetailsFromSave<T extends { details?: string; created_at?: string; updated_at?: string }>(
    note: T,
    submittedHtml: string,
): T {
    const submitted = submittedHtml.trim();
    const fromApi = note.details?.trim() ?? "";
    const now = new Date().toISOString();
    return {
        ...note,
        details: fromApi || submitted,
        created_at: note.created_at || now,
        updated_at: note.updated_at || note.created_at || now,
    };
}

/** dayjs().fromNow() alone drifts between "a day ago" and "2 days ago" with
 * no clear rule a reader can predict. Special-casing yesterday and falling
 * back to the shared absolute date past a week keeps the transitions
 * deliberate instead of whatever dayjs's raw thresholds happen to produce. */
type Translate = (key: string) => string;

function relativeNoteLabel(date: Date, absoluteFallback: string, t?: Translate): string {
    const diffDays = dayjs().startOf("day").diff(dayjs(date).startOf("day"), "day");
    if (diffDays === 1) return t ? t("pages.deals.view.notes.yesterday") : "Yesterday";
    if (diffDays >= 2 && diffDays < 7) return dayjs(date).fromNow();
    if (diffDays >= 7) return absoluteFallback;
    return dayjs(date).fromNow();
}

/** `t` localises the fallbacks (no body, unknown author, "Yesterday"); English when omitted. */
export function toWorkspaceNotePreview(note: Note, t?: Translate): WorkspaceNotePreview {
    const { date, label } = parseNoteDate(note.created_at);
    const body = stripHtml(note.details?.trim() || "");
    const authorName =
        note.added_by?.name ??
        (note as Note & { added_by_user?: { name?: string } }).added_by_user
            ?.name ??
        (t ? t("pages.deals.workspace.notes.unknown_author") : "Unknown");
    const noDetails = t ? t("pages.deals.view.notes.no_details") : "No note details yet.";
    return {
        id: note.id,
        // Left empty (not "Untitled note") when the note has no title —
        // consumers fall back to showing the author name instead of a
        // placeholder string in that slot.
        title: note.title?.trim() || "",
        preview: body || noDetails,
        body: body || noDetails,
        authorName,
        authorInitials: initialsFromName(authorName),
        createdAt: date,
        createdAtLabel: label,
        timeLabel: date ? relativeNoteLabel(date, label, t) : label,
        edited: Boolean(note.updated_at && note.updated_at !== note.created_at),
        integrationOrigin: note.integration_origin ?? null,
    };
}

/** Permission scopes are "all" | "added" | "owned" | "both" | "none".
 * "added" = notes you wrote. "owned" = notes on a lead/deal you may edit (yours, or a
 * teammate's through your team) — the page is only open to people who can see the record,
 * so "owned" and "both" show the action and the server (`NoteAccess`) has the final say. */
export function hasNoteScopeAccess(
    scope: string | undefined,
    isOwner: boolean,
): boolean {
    return (
        scope === "all" ||
        scope === "both" ||
        scope === "owned" ||
        (scope === "added" && isOwner)
    );
}
