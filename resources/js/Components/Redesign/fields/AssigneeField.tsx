import { useCallback, useEffect, useMemo, useState } from "react";
import { usePage } from "@inertiajs/react";
import type { PageProps } from "@/Components/DashboardLayout";
import Avatar from "@/Components/Redesign/primitives/Avatar";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import PeoplePicker, {
    type PersonOption,
} from "@/Components/Redesign/primitives/PeoplePicker";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { initialsFromName } from "@/Components/Redesign/adapters/initials";
import useTranslation from "@/Hooks/useTranslation";
import { useDebounce } from "@/Hooks/useDebounce";
import { useFormData } from "@/Hooks/useFormData";

interface EmployeeRecord {
    id: number;
    name?: string;
    designation_name?: string;
    email?: string;
    employee_detail?: {
        designation?: { name?: string } | null;
    } | null;
}

interface AssigneeFieldProps {
    value: number[];
    onChange: (ids: number[]) => void;
    disabled?: boolean;
    /** Ids in `value` that can't be removed (e.g. the deal agent / lead owner when they aren't the meeting host). */
    lockedIds?: number[];
    /** Ids that can't be picked via "+ Add" at all (e.g. the meeting host — tracked separately, never also a participant). */
    excludeIds?: number[];
    /** Shown when the user tries to remove a locked id. Receives the person's display name. Defaults to a generic explanation. */
    lockedRemovalMessage?: (name: string) => string;
    removeLabel?: string;
    addLabel?: string;
    doneLabel?: string;
    /**
     * Names for ids that are already on `value` but might not appear in the
     * "employees" directory this field searches (a different role, a person
     * outside that list's scope, or simply not loaded yet before the user
     * opens the picker) — without these, an already-picked id with no match
     * falls back to rendering as "User #<id>". Callers that already have the
     * record's resolved people (e.g. a follow-up's `participant_users`)
     * should pass them here.
     */
    knownPeople?: PersonOption[];
}

const LOCKED_REMOVAL_ERROR_TIMEOUT_MS = 5000;

function mapEmployee(employee: EmployeeRecord): PersonOption {
    return {
        id: employee.id,
        name: (employee.name || employee.email || `User #${employee.id}`).trim(),
        designation:
            employee.designation_name ||
            employee.employee_detail?.designation?.name ||
            undefined,
    };
}

/** Assignee chip field with inline people picker (remote employee directory). */
export default function AssigneeField({
    value,
    onChange,
    disabled = false,
    lockedIds = [],
    excludeIds = [],
    lockedRemovalMessage,
    removeLabel: removeLabelProp,
    addLabel: addLabelProp,
    doneLabel: doneLabelProp,
    knownPeople = [],
}: AssigneeFieldProps) {
    const { t } = useTranslation();
    const removeLabel = removeLabelProp ?? t("pages.redesign_ui.remove");
    const addLabel = addLabelProp ?? t("pages.redesign_ui.add");
    const doneLabel = doneLabelProp ?? t("pages.redesign_ui.done");
    const { props } = usePage<
        PageProps & { employees?: EmployeeRecord[] }
    >();
    const [adding, setAdding] = useState(false);
    const [query, setQuery] = useState("");
    const debouncedSearch = useDebounce(query, 300);
    const [removalError, setRemovalError] = useState<string | null>(null);

    const { data, loading, error } = useFormData<EmployeeRecord>("employees", {
        search: debouncedSearch,
        per_page: 40,
        paginate: false,
        enabled: adding && !disabled,
    });

    const handleQueryChange = useCallback((next: string) => {
        setQuery(next);
    }, []);

    const seedPeople = useMemo(() => {
        const list = Array.isArray(props.employees) ? props.employees : [];
        const people = list
            .filter((employee) => employee?.id != null)
            .map(mapEmployee);
        const currentUser = props.auth?.user;
        if (
            currentUser?.id &&
            !people.some((person) => person.id === currentUser.id)
        ) {
            people.unshift({
                id: currentUser.id,
                name: (currentUser.name || "You").trim(),
                designation: "You",
            });
        }
        return people;
    }, [props.employees, props.auth?.user]);

    const remotePeople = useMemo(
        () => ((data as EmployeeRecord[] | undefined) ?? []).map(mapEmployee),
        [data],
    );

    const people =
        remotePeople.length > 0 || !loading ? remotePeople : seedPeople;

    const byId = useMemo(() => {
        // `knownPeople` fills chips the directory hasn't surfaced yet or never
        // will; the directory's own results (fresher, more complete) win
        // whenever they cover the same id.
        const map = new Map(knownPeople.map((person) => [person.id, person]));
        for (const person of people) map.set(person.id, person);
        // Also resolve chips from seed so already-picked people always label.
        for (const person of seedPeople) {
            if (!map.has(person.id)) map.set(person.id, person);
        }
        return map;
    }, [people, seedPeople, knownPeople]);

    const blocked = !loading && Boolean(error) && people.length === 0;

    // Clear a stale error once the underlying lock state has actually moved
    // on (e.g. this id is no longer locked), and auto-dismiss after a beat.
    useEffect(() => {
        if (!removalError) return;
        const timeout = window.setTimeout(
            () => setRemovalError(null),
            LOCKED_REMOVAL_ERROR_TIMEOUT_MS,
        );
        return () => window.clearTimeout(timeout);
    }, [removalError]);

    // lockedIds is frequently a fresh array literal from the parent (a new
    // reference every render, same contents) — depend on a stable primitive
    // key instead, so this only clears the error when the lock set actually
    // changes, not on every unrelated re-render of the surrounding form.
    const lockedIdsKey = lockedIds.join(",");
    useEffect(() => {
        setRemovalError(null);
    }, [lockedIdsKey]);

    const handleRemoveAttempt = (id: number, name: string) => {
        if (lockedIds.includes(id)) {
            setRemovalError(
                lockedRemovalMessage
                    ? lockedRemovalMessage(name)
                    : t("pages.redesign_ui.cannot_remove_host", { name }),
            );
            return;
        }
        setRemovalError(null);
        onChange(value.filter((x) => x !== id));
    };

    return (
        <div>
            <div
                style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 6,
                    flexWrap: "wrap",
                    marginBottom: 6,
                }}
            >
                {value.map((id) => {
                    const person = byId.get(id);
                    const name = person?.name ?? `User #${id}`;
                    const locked = lockedIds.includes(id);
                    return (
                        <span
                            key={id}
                            style={{
                                display: "inline-flex",
                                alignItems: "center",
                                gap: 6,
                                background: T.SURFACE_2,
                                border: `1px solid ${T.BORDER}`,
                                borderRadius: 999,
                                padding: "3px 8px 3px 4px",
                            }}
                        >
                            <Avatar
                                size={20}
                                initials={initialsFromName(name)}
                            />
                            <span style={{ fontSize: 12 }}>{name}</span>
                            {!disabled && (
                                <button
                                    type="button"
                                    aria-label={`${removeLabel} ${name}`}
                                    onClick={() => handleRemoveAttempt(id, name)}
                                    style={{
                                        background: "none",
                                        border: "none",
                                        cursor: "pointer",
                                        color: locked
                                            ? T.TEXT_HINT
                                            : T.TEXT_MUTED,
                                        display: "flex",
                                        padding: 2,
                                    }}
                                >
                                    <Icon
                                        name={locked ? "lock" : "x"}
                                        size={11}
                                    />
                                </button>
                            )}
                        </span>
                    );
                })}
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={disabled}
                    onClick={() => setAdding((current) => !current)}
                >
                    {adding ? doneLabel : addLabel}
                </Button>
            </div>
            {removalError && (
                <p
                    role="alert"
                    style={{
                        fontSize: 12,
                        color: T.RED,
                        margin: "0 0 6px",
                    }}
                >
                    {removalError}
                </p>
            )}
            {adding && !disabled && (
                <PeoplePicker
                    people={people}
                    exclude={[...value, ...excludeIds]}
                    loading={loading}
                    remoteFilter
                    onQueryChange={handleQueryChange}
                    onPick={(person) => onChange([...value, person.id])}
                    getEmptyLabel={(q) => {
                        if (blocked) {
                            return t("pages.redesign_ui.directory_unavailable");
                        }
                        if (!loading && people.length === 0 && !q.trim()) {
                            return t("pages.redesign_ui.no_employees");
                        }
                        if (!q.trim()) return t("pages.redesign_ui.no_employees_left");
                        return t("pages.redesign_ui.no_employees_match", { query: q });
                    }}
                />
            )}
        </div>
    );
}
