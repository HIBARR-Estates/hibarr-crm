import { useRef } from "react";
import MenuSelect from "./MenuSelect";
import { REDESIGN_TOKENS as T } from "../tokens";
import {
    parsePastedAmount,
    regroupTypedComma,
    sanitizeAmount,
} from "../adapters/moneyInput";

export interface MoneyInputCurrency {
    /** Selected code, e.g. "EUR" or "BTC". */
    value: string;
    options: string[];
    onChange: (code: string) => void;
    /** Show a search box in the picker (long lists). */
    searchable?: boolean;
}

interface MoneyInputProps {
    /** Raw digits with at most one ".", no separators — "1500", not "1,500". */
    value: string;
    onChange: (value: string) => void;
    /** Fires on blur and Enter, for callers that save when the person is done typing. */
    onCommit?: (value: string) => void;
    /** Symbol drawn inside the field ("€", "%"); leave out for codes that have none. */
    prefix?: string;
    /** Adds a currency picker next to the amount. */
    currency?: MoneyInputCurrency;
    placeholder?: string;
    disabled?: boolean;
    ariaLabel?: string;
    id?: string;
    /** Focus the amount box when the field mounts (e.g. a line that was just added). */
    autoFocus?: boolean;
    size?: "md" | "sm";
    /** Text alignment inside the amount box; right-align in tables so digits line up. */
    align?: "left" | "right";
    /** Width of the currency picker in px. */
    currencyWidth?: number;
    /** A paste that cannot be read without guessing is ignored; this tells the caller. */
    onInvalidPaste?: () => void;
}

/** Thousand separators for display only; callers keep raw digits. */
function format(raw: string): string {
    if (raw === "") return "";
    const [whole, decimals] = raw.split(".");
    const grouped = Number(whole || 0).toLocaleString("en-GB");
    return decimals === undefined ? grouped : `${grouped}.${decimals}`;
}

/**
 * The one money field of the redesign: an amount with thousand separators,
 * typed commas read as decimals, pastes parsed without guessing, and an optional
 * attached currency picker. Used wherever a figure is entered (deal values,
 * lead financial lines) so every amount box behaves and looks the same.
 */
export default function MoneyInput({
    value,
    onChange,
    onCommit,
    prefix,
    currency,
    placeholder = "0",
    disabled,
    ariaLabel,
    id,
    autoFocus,
    size = "md",
    align = "left",
    currencyWidth = 92,
    onInvalidPaste,
}: MoneyInputProps) {
    // True while the decimal point in the value was typed as a comma.
    const commaTyped = useRef(false);
    const height = size === "sm" ? "h-9" : "h-10";

    return (
        <div className="flex w-full items-center" style={{ gap: 6 }}>
            <div className="relative min-w-0 flex-1">
                {prefix && (
                    <span
                        className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 select-none text-sm"
                        style={{ color: T.TEXT_MUTED }}
                    >
                        {prefix}
                    </span>
                )}
                <input
                    id={id}
                    autoFocus={autoFocus}
                    type="text"
                    inputMode="decimal"
                    aria-label={ariaLabel}
                    disabled={disabled}
                    value={format(value)}
                    placeholder={placeholder}
                    onChange={(e) => {
                        let text = e.target.value;
                        const native = e.nativeEvent as InputEvent;

                        // Grouping commas are only ever drawn by format(), never typed, so a
                        // typed comma is a decimal separator ("12,50"), not something to drop.
                        if (native.inputType === "insertText" && native.data === ",") {
                            const at = (e.target.selectionStart ?? text.length) - 1;
                            if (text[at] === ",") {
                                text = `${text.slice(0, at)}.${text.slice(at + 1)}`;
                                commaTyped.current = true;
                            }
                        }

                        // One optional decimal point, digits either side. "1,500" typed reads
                        // as 1500, the same as pasted; "12,50" stays 12.50.
                        const next = regroupTypedComma(sanitizeAmount(text), commaTyped.current);
                        if (!next.includes(".")) {
                            commaTyped.current = false;
                        }
                        onChange(next);
                    }}
                    onPaste={(e) => {
                        e.preventDefault();
                        commaTyped.current = false;
                        const pasted = parsePastedAmount(e.clipboardData.getData("text"));

                        if (pasted === null) {
                            onInvalidPaste?.();
                            return;
                        }

                        // The selection is in the grouped text; map it back to raw characters.
                        const shown = format(value);
                        const rawIndex = (position: number | null) =>
                            shown.slice(0, position ?? shown.length).replace(/,/g, "").length;
                        const start = rawIndex(e.currentTarget.selectionStart);
                        const end = rawIndex(e.currentTarget.selectionEnd);

                        onChange(sanitizeAmount(value.slice(0, start) + pasted + value.slice(end)));
                    }}
                    onBlur={() => onCommit?.(value)}
                    onKeyDown={(e) => {
                        if (e.key === "Enter" && onCommit) e.currentTarget.blur();
                    }}
                    className={`${height} w-full rounded-xl border border-dr-border bg-white pr-3 text-sm tabular-nums transition-colors placeholder-dr-text-hint focus:border-sky-400 focus:outline-none focus:ring-2 focus:ring-sky-100 disabled:opacity-40 ${prefix ? "pl-8" : "pl-3"}`}
                    style={{ color: T.TEXT, textAlign: align }}
                />
            </div>
            {currency && (
                <div className="shrink-0" style={{ width: currencyWidth }}>
                    <MenuSelect
                        value={currency.value}
                        fullWidth
                        disabled={disabled}
                        searchable={currency.searchable}
                        triggerStyle={{ minHeight: size === "sm" ? 36 : 40, padding: "0 10px", fontSize: 14 }}
                        options={currency.options.map((code) => ({ value: code, label: code }))}
                        onChange={(code) => currency.onChange(String(code))}
                    />
                </div>
            )}
        </div>
    );
}
