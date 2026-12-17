import { Popover } from "antd";
import { useRef, useState, type ReactNode } from "react";
import AgentPicker from "../primitives/AgentPicker";
import Avatar from "../primitives/Avatar";
import { REDESIGN_TOKENS as T } from "../tokens";
import { initialsFromName } from "../adapters/initials";
import RowEditButton from "./RowEditButton";
import { dismissUndoToast, showUndoToast } from "./undoToast";

export interface RowAgent {
    /** Lead-agent id (what the save endpoint takes), not the user id. */
    id: number;
    name: string;
    imageUrl?: string | null;
}

interface RowAgentEditLabels {
    edit: string;
    unassigned: string;
    updated: string;
    undo: string;
    searchPlaceholder?: string;
    /** Shown instead of the name when the agent is the viewer ("You"). */
    you?: string;
}

interface RowAgentEditProps {
    /** Cache key of the Undo toast: one per record. */
    toastKey: string;
    agent: RowAgent | null;
    /** The agent is the logged-in user: the row says `labels.you` instead of their name. */
    isYou?: boolean;
    /** Only people who may reassign this record get the pencil; everyone else sees plain text. */
    editable: boolean;
    /** Saves the new agent (null = unassigned); resolves false when the save failed. */
    onSave: (agentId: number | null) => Promise<boolean>;
    labels: RowAgentEditLabels;
    /** Shown under the agent, e.g. the deal watchers. */
    below?: ReactNode;
}

/**
 * The agent of a row, as plain text with a small pencil (table-style rule: changing a person from the
 * row is a pencil + popover, never an always-open dropdown box). Picking saves at once, the row updates
 * in place, and an Undo toast appears. The caller patches its own state from `onSave`.
 */
export default function RowAgentEdit({
    toastKey,
    agent,
    isYou = false,
    editable,
    onSave,
    labels,
    below,
}: RowAgentEditProps) {
    const [open, setOpen] = useState(false);
    const [pendingId, setPendingId] = useState<number | null>(null);
    // One save at a time: a second pick or an Undo click that races an in-flight save could clear the
    // spinner early and let an older answer decide what the row shows.
    const inFlight = useRef(false);

    const change = async (nextId: number | null) => {
        if (inFlight.current) return;
        if (nextId === (agent?.id ?? null)) {
            setOpen(false);
            return;
        }
        const previousId = agent?.id ?? null;
        // A pending Undo describes a superseded change: close it so it cannot race this save.
        dismissUndoToast(toastKey);
        inFlight.current = true;
        setPendingId(nextId ?? 0);
        let ok = false;
        try {
            ok = await onSave(nextId);
        } finally {
            inFlight.current = false;
            setPendingId(null);
            setOpen(false);
        }
        if (!ok) return;
        showUndoToast({
            key: toastKey,
            text: labels.updated,
            undoLabel: labels.undo,
            onUndo: async () => {
                if (inFlight.current) return;
                inFlight.current = true;
                try {
                    await onSave(previousId);
                } finally {
                    inFlight.current = false;
                }
            },
        });
    };

    return (
        <div className="min-w-0">
            <div className="flex items-center gap-1.5 min-w-0">
                {agent ? (
                    <>
                        <Avatar
                            type="agent"
                            size={22}
                            initials={initialsFromName(agent.name)}
                            src={agent.imageUrl ?? undefined}
                        />
                        <span
                            className="truncate"
                            title={agent.name}
                            style={{ fontSize: 13, color: T.TEXT }}
                        >
                            {isYou && labels.you ? labels.you : agent.name}
                        </span>
                    </>
                ) : (
                    <span style={{ fontSize: 13, color: T.TEXT_HINT }}>
                        {labels.unassigned}
                    </span>
                )}
                {editable && (
                    <Popover
                        trigger="click"
                        placement="bottomLeft"
                        open={open}
                        onOpenChange={setOpen}
                        destroyTooltipOnHide
                        content={
                            <div style={{ width: 240 }}>
                                <AgentPicker
                                    autoFocus
                                    selectedId={agent?.id ?? null}
                                    pendingId={pendingId}
                                    searchPlaceholder={labels.searchPlaceholder}
                                    onPick={(picked) => void change(picked.id)}
                                />
                                <button
                                    type="button"
                                    className="dr-menu-item"
                                    disabled={pendingId !== null}
                                    onClick={() => void change(null)}
                                    style={{
                                        marginTop: 4,
                                        color: T.TEXT_MUTED,
                                        fontSize: 13,
                                    }}
                                >
                                    {labels.unassigned}
                                </button>
                            </div>
                        }
                    >
                        <RowEditButton label={labels.edit} aria-expanded={open} />
                    </Popover>
                )}
            </div>
            {below && <div className="mt-1 min-w-0">{below}</div>}
        </div>
    );
}
