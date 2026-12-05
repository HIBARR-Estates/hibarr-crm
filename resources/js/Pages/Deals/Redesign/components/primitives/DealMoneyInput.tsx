import MoneyInput from "@/Components/Redesign/primitives/MoneyInput";

interface DealMoneyInputProps {
    /** Raw digits, no separators — "1500", not "1,500". */
    value: string;
    /** Prefix shown inside the field: a currency symbol, or "%" for a rate. */
    prefix: string;
    placeholder?: string;
    disabled?: boolean;
    ariaLabel?: string;
    onChange: (value: string) => void;
    /**
     * A pasted amount that cannot be read without guessing (e.g. "1,2,3") is
     * ignored and the field keeps its value; this tells the caller so it can say so.
     */
    onInvalidPaste?: () => void;
}

/**
 * Money field for amounts already denominated in a known currency: a deal's
 * discount and deduction are by definition in that deal's currency, so there is
 * no per-field currency picker. A thin wrapper over the shared MoneyInput.
 */
export default function DealMoneyInput(props: DealMoneyInputProps) {
    return <MoneyInput {...props} />;
}
