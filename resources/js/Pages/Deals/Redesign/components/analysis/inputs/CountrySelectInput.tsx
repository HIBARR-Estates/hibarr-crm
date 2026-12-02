import { useEffect, useRef, useState } from "react";
import useTranslation from "@/Hooks/useTranslation";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import FloatingDropdown from "../ui/FloatingDropdown";
import { ANALYSIS_COUNTRIES } from "../data/countries";

interface CountrySelectInputProps {
    value: string;
    placeholder?: string;
    onChange: (value: string) => void;
}

export default function CountrySelectInput({ value, placeholder, onChange }: CountrySelectInputProps) {
    const { t } = useTranslation();
    const resolvedPlaceholder = placeholder ?? t("pages.deals.view.analysis.select_country");
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState("");
    const containerRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        const handler = (e: MouseEvent) => {
            if (
                !containerRef.current?.contains(e.target as Node) &&
                !document.body.lastElementChild?.contains(e.target as Node)
            ) {
                setOpen(false);
                setSearch("");
            }
        };
        document.addEventListener("mousedown", handler);
        return () => document.removeEventListener("mousedown", handler);
    }, []);

    const selected = ANALYSIS_COUNTRIES.find((c) => c.name === value);
    const filtered = ANALYSIS_COUNTRIES.filter((c) =>
        c.name.toLowerCase().includes(search.toLowerCase()),
    );

    return (
        <div ref={containerRef} className="relative">
            <button
                ref={triggerRef}
                type="button"
                onClick={() => setOpen((o) => !o)}
                className="w-full flex items-center gap-2 bg-white border rounded-xl px-3 py-2.5 text-sm transition-colors text-left"
                style={open ? { borderColor: "var(--dr-sky)", boxShadow: "0 0 0 2px var(--dr-sky-soft)" } : { borderColor: T.BORDER }}
            >
                {selected ? (
                    <>
                        <span className="text-base leading-none">{selected.flag}</span>
                        <span style={{ color: T.TEXT }}>{selected.name}</span>
                    </>
                ) : (
                    <span style={{ color: T.TEXT_HINT }}>{resolvedPlaceholder}</span>
                )}
                <svg
                    className={`w-4 h-4 ml-auto shrink-0 transition-transform ${open ? "rotate-180" : ""}`}
                    style={{ color: T.TEXT_MUTED }}
                    fill="none"
                    viewBox="0 0 24 24"
                    stroke="currentColor"
                    strokeWidth={2}
                >
                    <path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" />
                </svg>
            </button>

            <FloatingDropdown anchorRef={triggerRef} open={open} minWidth={240}>
                <div className="bg-white border border-dr-border rounded-xl shadow-lg overflow-hidden">
                    <div className="p-2 border-b border-dr-border-soft">
                        <input
                            autoFocus
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={t("pages.deals.view.analysis.search_countries")}
                            className="w-full text-sm px-2 py-1.5 bg-dr-surface-2 border border-dr-border rounded-lg outline-none focus:border-sky-400"
                        />
                    </div>
                    <div className="max-h-52 overflow-y-auto py-1">
                        {filtered.map((c) => (
                            <button
                                key={c.code}
                                type="button"
                                onClick={() => { onChange(c.name); setOpen(false); setSearch(""); }}
                                className="w-full flex items-center gap-2.5 px-3 py-2 text-sm transition-colors text-left"
                                style={value === c.name ? { backgroundColor: T.NAVY, color: "#fff" } : { color: T.TEXT }}
                            >
                                <span className="text-base">{c.flag}</span>
                                <span className="flex-1">{c.name}</span>
                                {value === c.name && (
                                    <svg className="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2.5} style={{ color: "var(--dr-sky)" }}>
                                        <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                                    </svg>
                                )}
                            </button>
                        ))}
                        {filtered.length === 0 && (
                            <p className="text-xs px-3 py-3" style={{ color: T.TEXT_HINT }}>{t("pages.deals.view.analysis.no_countries")}</p>
                        )}
                    </div>
                </div>
            </FloatingDropdown>
        </div>
    );
}
