import { useMemo, useState } from "react";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import Badge from "@/Components/Redesign/primitives/Badge";
import CompletionDot from "@/Components/Redesign/primitives/CompletionDot";
import Icon from "@/Components/Redesign/primitives/Icon";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import type { DealInfoSectionId } from "../../types";

interface SidebarItem {
    id: DealInfoSectionId;
    label: string;
    icon: string;
    badge?: string;
    badgeVariant: "blue" | "gray";
    later?: boolean;
    searchTerms?: string[];
    completion?: { filled: number; total: number };
    /** Label/badge already translated by the caller — skip `td()`. */
    localized?: boolean;
}

interface NavGroup {
    label: string;
    /** Group label already translated by the caller — skip `td()`. */
    localized?: boolean;
    items: SidebarItem[];
}

interface DealInfoSidebarProps {
    navGroups: NavGroup[];
    activeSection: DealInfoSectionId;
    onSectionChange: (section: DealInfoSectionId) => void;
    /** crm.deal-info-count-indicator — dot instead of the "filled/total" text badge. */
    showCompletionDot?: boolean;
    /** Sidebar heading — defaults to Deal information; Lead info passes its own. */
    title?: string;
    /** Product-tour spotlight id; deals keep the default, leads pass `lead-info-sidebar`. */
    tourTarget?: string;
}

export default function DealInfoSidebar({
    navGroups,
    activeSection,
    onSectionChange,
    showCompletionDot = false,
    title,
    tourTarget = "deal-info-sidebar",
}: DealInfoSidebarProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    const [search, setSearch] = useState("");
    const sidebarTitle = title ?? t("pages.deals.sidebar.title");

    const query = search.trim().toLowerCase();
    const filteredGroups = useMemo(() => {
        if (!query) return navGroups;
        return navGroups
            .map((group) => ({
                ...group,
                items: group.items.filter(
                    (item) =>
                        item.label.toLowerCase().includes(query) ||
                        (item.searchTerms ?? []).some((term) =>
                            term.toLowerCase().includes(query),
                        ),
                ),
            }))
            .filter((group) => group.items.length > 0);
    }, [navGroups, query]);
    const hasNoMatches = query.length > 0 && filteredGroups.length === 0;

    return (
        <aside
            data-tour={tourTarget}
            className="min-h-[500px] pt-0.5"
            style={{ borderRight: `1px solid ${T.BORDER}` }}
        >
            <div className="dr-label pr-2.5 pb-1" style={{ fontSize: 12 }}>
                {sidebarTitle}
            </div>
            <div className="pr-2.5 pb-2">
                <input
                    className="dr-input"
                    type="search"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={t("pages.deals.sidebar.search_placeholder")}
                    aria-label={t("pages.deals.sidebar.search_aria")}
                    style={{ fontSize: 12, padding: "6px 9px" }}
                />
            </div>
            {hasNoMatches && (
                <div
                    className="px-2.5 py-1.5 text-xs italic"
                    style={{ color: T.TEXT_MUTED }}
                >
                    {t("pages.deals.sidebar.no_match")} "{search}"
                </div>
            )}
            {filteredGroups.map((group, groupIndex) => (
                <div key={group.label || `group-${groupIndex}`}>
                    {group.label ? (
                        <div
                            className="px-2.5 pb-1 pt-2.5 text-[12px] font-semibold uppercase tracking-[0.05em]"
                            style={{ color: T.TEXT_HINT }}
                        >
                            {group.localized ? group.label : td(group.label, { source: "en" })}
                        </div>
                    ) : null}
                    {group.items.map((item) => {
                        const isActive = item.id === activeSection;
                        const showDot =
                            showCompletionDot &&
                            item.completion != null &&
                            item.completion.total > 0;

                        return (
                            <button
                                key={item.id}
                                type="button"
                                onClick={() => onSectionChange(item.id)}
                                className={[
                                    "flex w-full cursor-pointer items-center justify-between border-l-2 px-2.5 py-1.5 text-left text-[13px] font-normal",
                                    "hover:border-dr-blue hover:bg-dr-blue-light hover:font-medium hover:text-dr-blue",
                                    isActive
                                        ? "border-dr-blue bg-dr-blue-light font-medium text-dr-blue"
                                        : "border-transparent text-dr-text-muted",
                                ].join(" ")}
                            >
                                <span className="flex items-center gap-1.5">
                                    <Icon name={item.icon} size={14} />
                                    {item.localized ? item.label : td(item.label, { source: "en" })}
                                </span>
                                {showDot ? (
                                    isActive ? (
                                        <Badge variant={item.badgeVariant}>
                                            {item.localized ? item.badge : td(item.badge!, { source: "en" })}
                                        </Badge>
                                    ) : (
                                        <CompletionDot
                                            filled={item.completion!.filled}
                                            total={item.completion!.total}
                                        />
                                    )
                                ) : (
                                    item.badge != null && (
                                        <Badge variant={item.badgeVariant}>
                                            {item.localized ? item.badge : td(item.badge, { source: "en" })}
                                        </Badge>
                                    )
                                )}
                            </button>
                        );
                    })}
                </div>
            ))}
        </aside>
    );
}
