// Internal format: "min,max" (comma-separated). Convert from/to {min,max} JSON at the form layer.

import useTranslation from "@/Hooks/useTranslation";

interface NumberRangeInputProps {
    value: string;
    unit?: string;
    disabled?: boolean;
    onChange: (value: string) => void;
}

function parse(value: string): [string, string] {
    const [a = "", b = ""] = value.split(",");
    return [a, b];
}

const fieldClass =
    "w-full bg-white border border-dr-border rounded-xl px-3 py-2.5 text-sm text-dr-text placeholder-dr-text-hint focus:outline-none focus:ring-2 focus:ring-sky-100 focus:border-sky-400 transition-colors disabled:opacity-40";

export default function NumberRangeInput({ value, unit, disabled, onChange }: NumberRangeInputProps) {
    const { t } = useTranslation();
    const [min, max] = parse(value);

    const update = (side: "min" | "max", raw: string) => {
        if (disabled) return;
        const digits = raw.replace(/[^0-9]/g, "");
        if (side === "min") onChange(`${digits},${max}`);
        else onChange(`${min},${digits}`);
    };

    return (
        <div className="flex items-center gap-3">
            <div className="flex-1">
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-dr-text-hint mb-1">{t("pages.deals.view.analysis.min")}</label>
                <div className="relative">
                    <input
                        type="text"
                        inputMode="numeric"
                        value={min}
                        placeholder="0"
                        disabled={disabled}
                        onChange={(e) => update("min", e.target.value)}
                        className={fieldClass}
                    />
                    {unit && (
                        <span className="absolute right-3 top-1/2 -translate-y-1/2 text-xs text-dr-text-hint">{unit}</span>
                    )}
                </div>
            </div>
            <span className="text-dr-text-hint mt-5">—</span>
            <div className="flex-1">
                <label className="block text-[10px] font-semibold uppercase tracking-wider text-dr-text-hint mb-1">{t("pages.deals.view.analysis.max")}</label>
                <div className="relative">
                    <input
                        type="text"
                        inputMode="numeric"
                        value={max}
                        placeholder="0"
                        disabled={disabled}
                        onChange={(e) => update("max", e.target.value)}
                        className={fieldClass}
                    />
                    {unit && (
                        <span className="absolute right-3 top-1/2 -translate-y-1/2 text-xs text-dr-text-hint">{unit}</span>
                    )}
                </div>
            </div>
        </div>
    );
}
