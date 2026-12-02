import { useEffect, useMemo, useState } from "react";
import Avatar from "./Avatar";
import { REDESIGN_TOKENS as T } from "../tokens";
import { initialsFromName } from "../adapters/initials";
import useTranslation from "@/Hooks/useTranslation";

export interface PersonOption {
    id: number;
    name: string;
    designation?: string;
    image?: string | null;
}

interface PeoplePickerProps {
    people: PersonOption[];
    exclude?: number[];
    onPick: (person: PersonOption) => void;
    autoFocus?: boolean;
    placeholder?: string;
    emptyLabel?: string;
    /** Override empty state; receives the current query string. */
    getEmptyLabel?: (query: string) => string;
    /** Id of the person currently being assigned — shows a spinner on their row. */
    pendingId?: number | null;
    loading?: boolean;
    /**
     * When true, client-side filtering is skipped — parent filters via API.
     * Query is still reported through onQueryChange.
     */
    remoteFilter?: boolean;
    /** Fired whenever the search box changes (for remote-directory fetches). */
    onQueryChange?: (query: string) => void;
    /**
     * Hides the built-in search box — for callers that already drive
     * filtering from elsewhere (e.g. an inline `@mention` textarea) and only
     * want the result list/rows.
     */
    showSearchInput?: boolean;
}

/** Local-list or remote-backed people picker with search. */
export default function PeoplePicker({
    people,
    exclude = [],
    onPick,
    autoFocus,
    placeholder: placeholderProp,
    emptyLabel,
    getEmptyLabel,
    pendingId,
    loading = false,
    remoteFilter = false,
    onQueryChange,
    showSearchInput = true,
}: PeoplePickerProps) {
    const { t } = useTranslation();
    const placeholder = placeholderProp ?? t("pages.redesign_ui.search_employees");
    const [query, setQuery] = useState("");
    const q = query.trim().toLowerCase();

    useEffect(() => {
        onQueryChange?.(query);
    }, [query, onQueryChange]);

    const results = useMemo(() => {
        const available = people.filter(
            (person) => !exclude.includes(person.id),
        );
        if (remoteFilter || !q) return available;
        return available.filter(
            (person) =>
                person.name.toLowerCase().includes(q) ||
                (person.designation || "").toLowerCase().includes(q),
        );
    }, [people, exclude, q, remoteFilter]);

    const defaultEmpty = () => {
        if (loading) return t("pages.redesign_ui.loading_employees");
        if (people.length === 0) return t("pages.redesign_ui.no_employees");
        if (!q) return t("pages.redesign_ui.no_employees_left");
        return t("pages.redesign_ui.no_employees_match", { query });
    };

    return (
        <div>
            {showSearchInput && (
                <input
                    className="dr-input"
                    type="search"
                    aria-label={placeholder}
                    placeholder={placeholder}
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    autoFocus={autoFocus}
                    disabled={loading && people.length === 0}
                    style={{
                        marginBottom: 6,
                        fontSize: 12,
                        padding: "8px 10px",
                    }}
                />
            )}
            <div style={{ maxHeight: 200, overflowY: "auto" }}>
                {results.length === 0 ? (
                    <div
                        className="px-1.5 py-2 text-xs italic"
                        style={{ color: T.TEXT_MUTED }}
                    >
                        {getEmptyLabel?.(query) ?? emptyLabel ?? defaultEmpty()}
                    </div>
                ) : (
                    results.map((person) => {
                        const isPending = person.id === pendingId;
                        return (
                            <button
                                key={person.id}
                                type="button"
                                className="dr-menu-item"
                                disabled={pendingId != null}
                                style={{
                                    opacity:
                                        pendingId != null && !isPending
                                            ? 0.5
                                            : 1,
                                    cursor:
                                        pendingId != null
                                            ? "default"
                                            : "pointer",
                                }}
                                onClick={() => onPick(person)}
                            >
                                <Avatar
                                    type="agent"
                                    size={24}
                                    initials={initialsFromName(person.name)}
                                    src={person.image}
                                />
                                <span
                                    style={{
                                        flex: 1,
                                        minWidth: 0,
                                        textAlign: "left",
                                    }}
                                >
                                    <span
                                        style={{ display: "block", fontSize: 13 }}
                                    >
                                        {person.name}
                                    </span>
                                    {person.designation && (
                                        <span
                                            style={{
                                                display: "block",
                                                fontSize: 12,
                                                color: T.TEXT_MUTED,
                                            }}
                                        >
                                            {person.designation}
                                        </span>
                                    )}
                                </span>
                                {isPending && (
                                    <span
                                        aria-hidden="true"
                                        className="flex h-3.5 w-3.5 shrink-0 items-center justify-center"
                                    >
                                        <span
                                            className="h-3 w-3 animate-spin rounded-full border-2 border-solid border-current border-t-transparent"
                                            style={{ color: T.TEXT_MUTED }}
                                        />
                                    </span>
                                )}
                            </button>
                        );
                    })
                )}
            </div>
        </div>
    );
}
