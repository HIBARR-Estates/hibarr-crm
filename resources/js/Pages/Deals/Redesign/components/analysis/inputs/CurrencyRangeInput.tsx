import { useEffect, useRef, useState } from "react";
import useTranslation from "@/Hooks/useTranslation";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { ANALYSIS_CURRENCIES } from "../data/currencies";

interface CurrencyRangeInputProps {
    value: string;
    onChange: (value: string) => void;
}

function parse(value: string): { code: string; min: string; max: string } {
    const [code = "GBP", min = "", max = ""] = value.split("|");
    return { code, min, max };
}

function fmt(raw: string): string {
    const digits = raw.replace(/[^0-9]/g, "");
    return digits ? parseInt(digits).toLocaleString("en-GB") : "";
}

export default function CurrencyRangeInput({ value, onChange }: CurrencyRangeInputProps) {
    const { t } = useTranslation();
    const { code, min, max } = parse(value);
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState("");
    const ref = useRef<HTMLDivElement>(null);

    const currency = ANALYSIS_CURRENCIES.find((c) => c.code === code) ?? ANALYSIS_CURRENCIES[0];
    const filtered = ANALYSIS_CURRENCIES.filter(
        (c) =>
            c.code.toLowerCase().includes(search.toLowerCase()) ||
            c.name.toLowerCase().includes(search.toLowerCase()),
    );

    useEffect(() => {
        const handler = (e: MouseEvent) => {
            if (ref.current && !ref.current.contains(e.target as Node)) {
                setOpen(false);
                setSearch("");
            }
        };
        document.addEventListener("mousedown", handler);
        return () => document.removeEventListener("mousedown", handler);
    }, []);

    const update = (newCode: string, newMin: string, newMax: string) =>
        onChange(`${newCode}|${newMin}|${newMax}`);

    const fieldClass =
        "w-full h-10 bg-white border border-dr-border rounded-r-xl pl-7 pr-3 text-sm placeholder-dr-text-hint focus:outline-none focus:ring-2 focus:ring-sky-100 focus:border-sky-400 transition-colors";

    return (
        <div className="space-y-2" ref={ref}>
            {/* Currency selector */}
            <div className="relative inline-block">
                <button
                    type="button"
                    onClick={() => setOpen((o) => !o)}
                    className="flex items-center gap-1.5 px-3 py-1.5 border rounded-lg text-sm font-semibold transition-colors"
                    style={
                        open
                            ? { backgroundColor: T.BLUE_LIGHT, borderColor: "var(--dr-sky)", boxShadow: "0 0 0 2px var(--dr-sky-soft)" }
                            : { backgroundColor: T.SURFACE_2, borderColor: T.BORDER }
                    }
                >
                    <span style={{ color: T.TEXT }}>{currency.code}</span>
                    <span className="text-xs" style={{ color: T.TEXT_MUTED }}>{currency.symbol}</span>
                    <svg
                        className={`w-3 h-3 transition-transform ${open ? "rotate-180" : ""}`}
                        style={{ color: T.TEXT_MUTED }}
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        strokeWidth={2}
                    >
                        <path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" />
                    </svg>
                </button>

                {open && (
                    <div
                        className="absolute z-30 top-9 left-0 w-60 bg-white border border-dr-border rounded-xl shadow-lg overflow-hidden"
                    >
                        <div className="p-2 border-b border-dr-border-soft">
                            <input
                                autoFocus
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder={t("pages.deals.view.analysis.search_currency")}
                                className="w-full text-sm px-2 py-1.5 bg-dr-surface-2 border border-dr-border rounded-lg outline-none focus:border-sky-400"
                            />
                        </div>
                        <div className="max-h-48 overflow-y-auto py-1">
                            {filtered.map((c) => (
                                <button
                                    key={c.code}
                                    type="button"
                                    onClick={() => { update(c.code, min, max); setOpen(false); setSearch(""); }}
                                    className="w-full flex items-center gap-2 px-3 py-2 text-sm transition-colors text-left"
                                    style={c.code === code ? { backgroundColor: T.NAVY, color: "#fff" } : { color: T.TEXT }}
                                >
                                    <span className="font-semibold w-10 shrink-0">{c.code}</span>
                                    <span className="text-xs" style={{ opacity: c.code === code ? 0.7 : 1, color: c.code === code ? "#fff" : T.TEXT_MUTED }}>
                                        {c.name}
                                    </span>
                                </button>
                            ))}
                        </div>
                    </div>
                )}
            </div>

            {/* Min / Max inputs */}
            <div className="flex items-center gap-3">
                <div className="flex-1">
                    <label
                        className="block text-[10px] font-semibold uppercase tracking-wider mb-1"
                        style={{ color: T.TEXT_MUTED }}
                    >
                        {t("pages.deals.view.analysis.min")}
                    </label>
                    <div className="flex">
                        <span
                            className="h-10 flex items-center px-2.5 border border-r-0 border-dr-border rounded-l-xl text-sm font-medium shrink-0"
                            style={{ backgroundColor: T.SURFACE_2, color: T.TEXT_MUTED }}
                        >
                            {currency.symbol}
                        </span>
                        <input
                            type="text"
                            inputMode="numeric"
                            value={fmt(min)}
                            placeholder="0"
                            onChange={(e) => update(code, e.target.value.replace(/[^0-9]/g, ""), max)}
                            className={fieldClass}
                            style={{ color: T.TEXT }}
                        />
                    </div>
                </div>
                <span className="mt-5" style={{ color: T.BORDER }}>—</span>
                <div className="flex-1">
                    <label
                        className="block text-[10px] font-semibold uppercase tracking-wider mb-1"
                        style={{ color: T.TEXT_MUTED }}
                    >
                        {t("pages.deals.view.analysis.max")}
                    </label>
                    <div className="flex">
                        <span
                            className="h-10 flex items-center px-2.5 border border-r-0 border-dr-border rounded-l-xl text-sm font-medium shrink-0"
                            style={{ backgroundColor: T.SURFACE_2, color: T.TEXT_MUTED }}
                        >
                            {currency.symbol}
                        </span>
                        <input
                            type="text"
                            inputMode="numeric"
                            value={fmt(max)}
                            placeholder="0"
                            onChange={(e) => update(code, min, e.target.value.replace(/[^0-9]/g, ""))}
                            className={fieldClass}
                            style={{ color: T.TEXT }}
                        />
                    </div>
                </div>
            </div>
        </div>
    );
}
