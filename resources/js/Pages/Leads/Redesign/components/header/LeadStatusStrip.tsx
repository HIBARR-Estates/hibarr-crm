import { useEffect, useRef, useState } from "react";
import { Icon } from "@/Components/Redesign";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import {
    LIFECYCLE_PATH_ICONS,
    LIFECYCLE_PATH_KEYS,
    LIFECYCLE_STATUS_TONE,
    lifecycleToneColors,
} from "../../config/lifecycleBanners";
import type { LeadStatusOption } from "./StatusDropdown";

interface LeadStatusStripProps {
    statusKey: string;
    statuses: LeadStatusOption[];
    onSelect: (key: string) => void;
    saving?: boolean;
}

/** Blend a hex colour towards white (0 = unchanged, 1 = white). */
function lighten(hex: string, amount: number): string {
    const h = hex.replace("#", "");
    if (h.length !== 6) return hex;
    const channel = (i: number) => {
        const c = parseInt(h.slice(i, i + 2), 16);
        return Math.round(c + (255 - c) * amount)
            .toString(16)
            .padStart(2, "0");
    };
    return `#${channel(0)}${channel(2)}${channel(4)}`;
}

/**
 * The lead's status as a horizontal strip of buttons: New, Contacted, Qualifying, Qualified, Converted, with the
 * side statuses (not reached, callback, nurturing, lost, not fit) behind "Other". The current step is a solid
 * fill in its status colour, finished steps are faded tints of theirs, steps ahead are neutral. One click sets
 * the status, exactly as the old dropdown did.
 */
export default function LeadStatusStrip({
    statusKey,
    statuses,
    onSelect,
    saving = false,
}: LeadStatusStripProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    const [hover, setHover] = useState<string | null>(null);
    const [menuOpen, setMenuOpen] = useState(false);
    const menuRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!menuOpen) return undefined;
        const onDoc = (event: MouseEvent) => {
            if (menuRef.current && !menuRef.current.contains(event.target as Node)) {
                setMenuOpen(false);
            }
        };
        document.addEventListener("mousedown", onDoc);
        return () => document.removeEventListener("mousedown", onDoc);
    }, [menuOpen]);

    useEffect(() => {
        if (saving) setMenuOpen(false);
    }, [saving]);

    const path = LIFECYCLE_PATH_KEYS.map((key) =>
        statuses.find((status) => status.key === key),
    ).filter((status): status is LeadStatusOption => Boolean(status));
    const pathKeys = new Set(path.map((status) => status.key));
    const side = statuses.filter((status) => !pathKeys.has(status.key));
    const activeIndex = path.findIndex((status) => status.key === statusKey);
    const activeSide = side.find((status) => status.key === statusKey) ?? null;

    const activeSideColors = activeSide ? lifecycleToneColors(activeSide.key) : null;
    // A side status in force turns the Other button into a solid chip in that status's colour.
    const otherButtonStyle: React.CSSProperties = activeSideColors
        ? {
              background: activeSideColors.solid,
              border: `1px solid ${activeSideColors.solid}`,
              color: "#fff",
          }
        : {
              background: T.SURFACE,
              border: `1px solid ${menuOpen ? T.BLUE : T.BORDER}`,
              color: menuOpen ? T.BLUE : T.NAVY,
          };

    return (
        <div
            data-tour="lead-status-strip"
            role="group"
            aria-label={t("pages.leads.status_strip.aria")}
            style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}
        >
            <div
                style={{
                    flex: "1 1 320px",
                    minWidth: 0,
                    display: "flex",
                    gap: 2,
                    padding: 4,
                    borderRadius: 12,
                    background: T.SKELETON,
                }}
            >
                {path.map((status, index) => {
                    const colors = lifecycleToneColors(status.key);
                    const current = index === activeIndex;
                    const done = activeIndex >= 0 && index < activeIndex;
                    const hovered = hover === status.key && !current;
                    const label = td(status.label, { source: "en" });
                    let style: React.CSSProperties;
                    if (current) {
                        style = { background: colors.solid, color: "#fff" };
                    } else if (hovered) {
                        style = {
                            background: T.SURFACE,
                            color: colors.solid,
                            boxShadow: `inset 0 0 0 2px ${colors.solid}`,
                        };
                    } else if (done) {
                        // Finished: a pale tint of its own colour that sits back behind the current step.
                        style = {
                            background: lighten(colors.soft, 0.55),
                            // Faded by the pale tint and the lighter weight; the label keeps the status colour
                            // itself so it stays above the 4.5:1 text contrast on that tint.
                            color: colors.solid,
                            fontWeight: 500,
                        };
                    } else {
                        style = { background: "transparent", color: T.TEXT_MUTED };
                    }
                    return (
                        <button
                            key={status.key}
                            type="button"
                            disabled={saving}
                            aria-current={current ? "step" : undefined}
                            aria-label={
                                current
                                    ? label
                                    : t("pages.leads.status_strip.set_status_to", {
                                          status: label,
                                      })
                            }
                            onClick={() => {
                                if (!current) onSelect(status.key);
                            }}
                            onMouseEnter={() => setHover(status.key)}
                            onMouseLeave={() => setHover(null)}
                            onFocus={() => setHover(status.key)}
                            onBlur={() => setHover(null)}
                            style={{
                                position: "relative",
                                flex: "1 1 0",
                                minWidth: 0,
                                padding: "0 6px",
                                height: 34,
                                border: 0,
                                borderRadius: 9,
                                fontFamily: "inherit",
                                fontSize: 14,
                                fontWeight: 600,
                                cursor: current ? "default" : "pointer",
                                display: "inline-flex",
                                alignItems: "center",
                                justifyContent: "center",
                                gap: 8,
                                whiteSpace: "nowrap",
                                ...style,
                            }}
                        >
                            {hovered && (
                                <span
                                    role="tooltip"
                                    style={{
                                        position: "absolute",
                                        left: "50%",
                                        bottom: "calc(100% + 4px)",
                                        transform: "translateX(-50%)",
                                        background: T.NAVY,
                                        color: "#fff",
                                        fontSize: 11,
                                        fontWeight: 600,
                                        padding: "5px 9px",
                                        borderRadius: 6,
                                        whiteSpace: "nowrap",
                                        zIndex: 5,
                                        pointerEvents: "none",
                                    }}
                                >
                                    {t("pages.leads.status_strip.set_status_to", {
                                        status: label,
                                    })}
                                </span>
                            )}
                            <Icon
                                name={
                                    done
                                        ? "check"
                                        : (LIFECYCLE_PATH_ICONS[status.key] ?? "check")
                                }
                                size={done ? 13 : 15}
                            />
                            <span
                                style={{
                                    minWidth: 0,
                                    overflow: "hidden",
                                    textOverflow: "ellipsis",
                                }}
                            >
                                {label}
                            </span>
                            {current && saving && (
                                <span
                                    className="v2-pill-status-spinner"
                                    aria-hidden="true"
                                />
                            )}
                        </button>
                    );
                })}
            </div>

            {side.length > 0 && (
                <div
                    ref={menuRef}
                    data-tour="lead-status-other"
                    style={{ position: "relative", flex: "none" }}
                >
                    <button
                        type="button"
                        disabled={saving}
                        aria-haspopup="listbox"
                        aria-expanded={menuOpen}
                        onClick={() => setMenuOpen((open) => !open)}
                        className="v2-btn"
                        style={{
                            height: 42,
                            borderRadius: 12,
                            padding: "0 16px",
                            whiteSpace: "nowrap",
                            ...otherButtonStyle,
                        }}
                    >
                        {activeSide
                            ? td(activeSide.label, { source: "en" })
                            : t("pages.leads.status_strip.other")}{" "}
                        <Icon name="chevron-down" size={12} />
                    </button>
                    {menuOpen && !saving && (
                        <div
                            className="v2-menu"
                            role="listbox"
                            style={{ minWidth: 220, maxHeight: 360, overflow: "auto" }}
                        >
                            <div className="v2-menu-label capitalize">
                                {t("pages.leads.status_strip.set_status")}
                            </div>
                            {side.map((option) => {
                                const active = statusKey === option.key;
                                return (
                                    <button
                                        key={option.key}
                                        type="button"
                                        role="option"
                                        aria-selected={active}
                                        className={`v2-menu-item${active ? " active" : ""} capitalize`}
                                        onClick={() => {
                                            if (!active) onSelect(option.key);
                                            setMenuOpen(false);
                                        }}
                                    >
                                        <span
                                            className={`v2-pill v2-pill-${
                                                LIFECYCLE_STATUS_TONE[option.key] ?? "gray"
                                            }`}
                                            style={{ pointerEvents: "none" }}
                                        >
                                            {td(option.label, { source: "en" })}
                                        </span>
                                        <span style={{ flex: 1 }} />
                                        {active && <Icon name="check" size={14} />}
                                    </button>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
