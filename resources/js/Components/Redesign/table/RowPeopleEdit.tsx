import { Checkbox, Popover } from "antd";
import { useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import AvatarStack from "../primitives/AvatarStack";
import Avatar from "../primitives/Avatar";
import Button from "../primitives/Button";
import { REDESIGN_TOKENS as T } from "../tokens";
import { initialsFromName } from "../adapters/initials";
import RowEditButton from "./RowEditButton";
import { dismissUndoToast, showUndoToast } from "./undoToast";

export interface RowPerson {
    id: number;
    name: string;
    image?: string | null;
}

interface RowPeopleEditLabels {
    edit: string;
    none: string;
    search: string;
    loading: string;
    empty: string;
    cancel: string;
    done: string;
    updated: string;
    undo: string;
    /** Shown instead of the name when the person is the viewer ("You"). */
    you?: string;
}

interface RowPeopleEditProps {
    /** The logged-in user: their name reads `labels.you`. */
    currentUserId?: number | null;
    toastKey: string;
    people: RowPerson[];
    /** Only people who may edit this record get the pencil; everyone else sees plain names. */
    editable: boolean;
    /** Candidates for the popover, already filtered by `onQueryChange`'s query (remote search). */
    options: RowPerson[];
    loading?: boolean;
    onQueryChange?: (query: string) => void;
    /** Called when the popover opens, so the parent can fetch the options lazily. */
    onOpen?: () => void;
    /** Saves the new set of people; resolves false when the save failed. */
    onSave: (ids: number[]) => Promise<boolean>;
    /** The record needs at least one person (a task keeps an assignee). */
    minSelected?: number;
    labels: RowPeopleEditLabels;
    /** Shown under the people, e.g. "by Mert Kaya". */
    below?: ReactNode;
}

/**
 * Several people on a row (assignees on Tasks): faces and a short name label, with a small pencil.
 * The popover has a tick box per person, search, Cancel and Done. Done saves at once, the row updates
 * in place and an Undo toast appears. The caller patches its own state from `onSave`.
 */
export default function RowPeopleEdit({
    toastKey,
    currentUserId,
    people,
    editable,
    options,
    loading = false,
    onQueryChange,
    onOpen,
    onSave,
    minSelected = 1,
    labels,
    below,
}: RowPeopleEditProps) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState("");
    const [draft, setDraft] = useState<number[]>([]);
    const [saving, setSaving] = useState(false);
    // One save at a time, Undo included: an older answer must not decide what the row shows.
    const inFlight = useRef(false);

    useEffect(() => {
        onQueryChange?.(query);
    }, [query, onQueryChange]);

    // People already on the record stay listed even when the search hides them.
    const listed = useMemo(() => {
        const byId = new Map<number, RowPerson>();
        for (const person of people) byId.set(person.id, person);
        for (const person of options) byId.set(person.id, person);
        const q = query.trim().toLowerCase();
        return [...byId.values()].filter(
            (person) => !q || person.name.toLowerCase().includes(q),
        );
    }, [people, options, query]);

    const openPopover = () => {
        setDraft(people.map((person) => person.id));
        setQuery("");
        setOpen(true);
        onOpen?.();
    };

    const save = async () => {
        const previous = people.map((person) => person.id);
        const unchanged =
            draft.length === previous.length &&
            draft.every((id) => previous.includes(id));
        if (unchanged) {
            setOpen(false);
            return;
        }
        if (inFlight.current) return;
        dismissUndoToast(toastKey);
        inFlight.current = true;
        setSaving(true);
        let ok = false;
        try {
            ok = await onSave(draft);
        } finally {
            inFlight.current = false;
            setSaving(false);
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
                setSaving(true);
                try {
                    await onSave(previous);
                } finally {
                    inFlight.current = false;
                    setSaving(false);
                }
            },
        });
    };

    const first = people[0];
    const personName = (person: RowPerson) =>
        labels.you && currentUserId != null && person.id === currentUserId
            ? labels.you
            : person.name;

    return (
        <div className="min-w-0">
            <div className="flex items-center gap-1.5 min-w-0">
                {people.length === 0 ? (
                    <span style={{ fontSize: 13, color: T.TEXT_HINT }}>{labels.none}</span>
                ) : (
                    <>
                        <AvatarStack
                            size={22}
                            max={3}
                            people={people.map((person) => ({
                                id: person.id,
                                name: person.name,
                                image: person.image,
                                type: "agent",
                            }))}
                        />
                        <span
                            className="truncate"
                            title={people.map(personName).join(", ")}
                            style={{ fontSize: 13, color: T.TEXT }}
                        >
                            {personName(first).split(" ")[0]}
                            {people.length > 1 ? ` +${people.length - 1}` : ""}
                        </span>
                    </>
                )}
                {editable && (
                    <Popover
                        trigger="click"
                        placement="bottomLeft"
                        open={open}
                        onOpenChange={(next) => {
                            if (saving) return;
                            if (next) openPopover();
                            else setOpen(false);
                        }}
                        destroyTooltipOnHide
                        content={
                            <div style={{ width: 260 }}>
                                <input
                                    className="dr-input"
                                    type="search"
                                    autoFocus
                                    value={query}
                                    onChange={(event) => setQuery(event.target.value)}
                                    placeholder={labels.search}
                                    aria-label={labels.search}
                                    style={{ marginBottom: 6, fontSize: 12, padding: "8px 10px" }}
                                />
                                <div style={{ maxHeight: 220, overflowY: "auto" }}>
                                    {listed.length === 0 ? (
                                        <div
                                            className="px-1.5 py-2 text-xs italic"
                                            style={{ color: T.TEXT_MUTED }}
                                        >
                                            {loading ? labels.loading : labels.empty}
                                        </div>
                                    ) : (
                                        listed.map((person) => {
                                            const checked = draft.includes(person.id);
                                            return (
                                                <label
                                                    key={person.id}
                                                    className="dr-menu-item cursor-pointer"
                                                    style={{ gap: 8 }}
                                                >
                                                    <Checkbox
                                                        checked={checked}
                                                        disabled={saving}
                                                        onChange={() =>
                                                            setDraft((current) =>
                                                                checked
                                                                    ? current.filter((id) => id !== person.id)
                                                                    : [...current, person.id],
                                                            )
                                                        }
                                                    />
                                                    <Avatar
                                                        type="agent"
                                                        size={22}
                                                        initials={initialsFromName(person.name)}
                                                        src={person.image}
                                                    />
                                                    <span
                                                        className="truncate"
                                                        style={{ flex: 1, fontSize: 13, textAlign: "left" }}
                                                    >
                                                        {person.name}
                                                    </span>
                                                </label>
                                            );
                                        })
                                    )}
                                </div>
                                <div className="flex justify-end gap-2" style={{ marginTop: 8 }}>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => setOpen(false)}
                                        disabled={saving}
                                    >
                                        {labels.cancel}
                                    </Button>
                                    <Button
                                        variant="primary"
                                        size="sm"
                                        onClick={() => void save()}
                                        disabled={saving || draft.length < minSelected}
                                    >
                                        {labels.done}
                                    </Button>
                                </div>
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
