import { useEffect, useMemo, useState } from "react";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import MenuSelect from "@/Components/Redesign/primitives/MenuSelect";
import MoneyInput from "@/Components/Redesign/primitives/MoneyInput";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import type { LeadContactFile } from "@/Types/api/file";
import {
    CERTAINTY_ORDER,
    currencySymbol,
    draftLineState,
    FREQUENCY_ORDER,
    formatDate,
    formatDelta,
    formatMoney,
} from "../../adapters/financialFormat";
import { useFrequencyLabel } from "./FinancialBits";
import type { FinCertainty, FinLine, FinLineInput } from "./types";

interface FinancialLineRowProps {
    line: FinLine;
    /** Reporting currency of the draft. */
    baseCurrency: string;
    /** Date of the assessment this draft was copied from, for the "Copied from" tag. */
    copiedFrom: string | null;
    fiatCurrencies: string[];
    cryptoCurrencies: string[];
    files: LeadContactFile[];
    /** Focus the amount when the row appears (a line the person just added). */
    autoFocus?: boolean;
    onChange: (lineId: number, input: FinLineInput) => void;
    onRemove: (lineId: number) => void;
}

const CERTAINTY_DOT: Record<FinCertainty, string> = {
    confirmed: T.GREEN,
    likely: T.BLUE,
    uncertain: T.AMBER,
};

/** Zero shows as an empty box with a "0" placeholder, so a fresh line is ready to type into. */
/** Same height as the sm money input, so every control on a row lines up. */
const SELECT_TRIGGER = { minHeight: 36, padding: "0 10px", fontSize: 14 } as const;

const FIELD_LABEL = { display: "block", marginBottom: 4, fontSize: 12, fontWeight: 600, color: T.TEXT_MUTED } as const;

const toRaw = (amount: number) => (amount === 0 ? "" : String(amount));

/**
 * One line of the draft, laid out on the sheet's shared grid: type, amount with
 * its currency, frequency, certainty, actions. Every change is applied locally
 * at once by the parent (see useLeadFinancials); this row never waits on the
 * server. Amounts commit when the box loses focus, choices as soon as they are
 * picked.
 */
export default function FinancialLineRow({
    line,
    baseCurrency,
    copiedFrom,
    fiatCurrencies,
    cryptoCurrencies,
    files,
    autoFocus,
    onChange,
    onRemove,
}: FinancialLineRowProps) {
    const { t } = useTranslation();
    const { td } = useTd();
    const frequencyLabel = useFrequencyLabel();
    const [amount, setAmount] = useState(toRaw(line.amount));
    const [contributor, setContributor] = useState(line.contributor_label ?? "");
    const [note, setNote] = useState(line.note ?? "");
    const [expanded, setExpanded] = useState(false);
    const idBase = `fin-line-${line.clientKey ?? line.id}`;

    // Re-sync typed text only when the line itself changes (a server answer or a reset).
    useEffect(() => setAmount(toRaw(line.amount)), [line.amount]);
    useEffect(() => setContributor(line.contributor_label ?? ""), [line.contributor_label]);
    useEffect(() => setNote(line.note ?? ""), [line.note]);

    const state = draftLineState(line);
    const currencies = useMemo(
        () => [...new Set([...fiatCurrencies, ...cryptoCurrencies, line.currency])],
        [fiatCurrencies, cryptoCurrencies, line.currency],
    );
    const label = td(line.type_label, { source: "en" });
    const isForeign = line.currency !== baseCurrency;

    const commitAmount = (raw: string) => {
        const parsed = raw.trim() === "" ? 0 : Number(raw);
        if (Number.isNaN(parsed) || parsed < 0) {
            setAmount(toRaw(line.amount));
            return;
        }
        if (parsed !== line.amount) onChange(line.id, { amount: parsed });
    };

    const delta =
        state === "edited" && line.previous && line.previous.currency === line.currency
            ? formatDelta(line.amount, line.previous.amount, line.currency)
            : null;

    const hasMeta = copiedFrom !== null || isForeign || (line.certainty === "uncertain" && line.role !== "commitment");

    return (
        <div
            style={{
                padding: "12px 16px",
                borderTop: `1px solid ${T.BORDER_SOFT}`,
                background: state === "carried" ? T.WHITE : T.BLUE_WASH_SOFT,
            }}
        >
            <div className="dr-fin-grid">
                <div className="dr-fin-cell-type" style={{ minWidth: 0 }}>
                    <div className="dr-fin-nowrap" title={label} style={{ fontSize: 14, fontWeight: 600, color: T.TEXT }}>
                        {label}
                    </div>
                    {line.contributor_label && (
                        <div className="dr-fin-nowrap" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {t("pages.leads.financials.contributor", { name: line.contributor_label })}
                        </div>
                    )}
                </div>

                <div className="dr-fin-cell-amount">
                    <MoneyInput
                        id={`${idBase}-amount`}
                        size="sm"
                        align="right"
                        autoFocus={autoFocus}
                        value={amount}
                        onChange={setAmount}
                        onCommit={commitAmount}
                        prefix={currencySymbol(line.currency, cryptoCurrencies)}
                        placeholder={t("pages.leads.financials.editor.amount_placeholder")}
                        ariaLabel={t("pages.leads.financials.editor.amount_for", { type: label })}
                        currency={{
                            value: line.currency,
                            options: currencies,
                            searchable: currencies.length > 8,
                            onChange: (code) => onChange(line.id, { currency: code }),
                        }}
                    />
                </div>

                <MenuSelect
                    value={line.frequency}
                    size="sm"
                    fullWidth
                    triggerStyle={SELECT_TRIGGER}
                    options={FREQUENCY_ORDER.map((value) => ({ value, label: frequencyLabel(value) }))}
                    onChange={(value) => onChange(line.id, { frequency: value as FinLine["frequency"] })}
                />

                <MenuSelect
                    value={line.certainty}
                    size="sm"
                    fullWidth
                    triggerStyle={SELECT_TRIGGER}
                    options={CERTAINTY_ORDER.map((value) => ({
                        value,
                        label: t(`pages.leads.financials.certainties.${value}`),
                        dot: CERTAINTY_DOT[value],
                    }))}
                    onChange={(value) => onChange(line.id, { certainty: value as FinCertainty })}
                />

                <div className="flex items-center justify-end" style={{ gap: 2 }}>
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={<Icon name="more" size={14} />}
                        aria-label={t("pages.leads.financials.editor.more", { type: label })}
                        aria-expanded={expanded}
                        onClick={() => setExpanded((open) => !open)}
                    />
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={<Icon name="trash" size={14} />}
                        aria-label={t("pages.leads.financials.editor.remove_for", { type: label })}
                        onClick={() => onRemove(line.id)}
                        style={{ color: T.RED }}
                    />
                </div>
            </div>

            {hasMeta && (
                <div className="flex flex-wrap items-center" style={{ gap: "6px 10px", marginTop: 8 }}>
                    {state === "carried" && copiedFrom && (
                        <Badge variant="gray">{t("pages.leads.financials.editor.copied_from", { date: formatDate(copiedFrom) })}</Badge>
                    )}
                    {state === "edited" && <Badge variant="blue">{t("pages.leads.financials.editor.edited")}</Badge>}
                    {state === "new" && copiedFrom && <Badge variant="navy">{t("pages.leads.financials.editor.new")}</Badge>}
                    {state === "edited" && line.previous && (
                        <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {t("pages.leads.financials.editor.was", {
                                amount: formatMoney(line.previous.amount, line.previous.currency, cryptoCurrencies),
                            })}
                            {delta ? ` (${delta.text})` : ""}
                        </span>
                    )}
                    {line.certainty === "uncertain" && line.role !== "commitment" && (
                        <span style={{ fontSize: 12, color: T.ORANGE_TEXT }}>{t("pages.leads.financials.not_counted_short")}</span>
                    )}
                    {isForeign && (
                        <span style={{ fontSize: 12, color: line.rate !== null || line.converted_amount !== null ? T.TEXT_MUTED : T.AMBER }}>
                            {line.rate !== null && line.converted_amount !== null ? (
                                <>
                                    <strong style={{ fontWeight: 600, color: T.GRAY_DARKER }}>≈ {formatMoney(line.converted_amount, baseCurrency)}</strong>
                                    {" · "}
                                    {t("pages.leads.financials.editor.indicative", {
                                        ticker: line.currency,
                                        rate: formatMoney(line.rate, baseCurrency),
                                    })}
                                </>
                            ) : (
                                t("pages.leads.financials.editor.no_rate", { ticker: line.currency })
                            )}
                        </span>
                    )}
                </div>
            )}

            {expanded && (
                <div
                    style={{
                        display: "grid",
                        gridTemplateColumns: "repeat(auto-fit, minmax(200px, 1fr))",
                        gap: 12,
                        marginTop: 12,
                        padding: 14,
                        background: T.SURFACE_SUBTLE,
                        border: `1px solid ${T.BORDER_SOFT}`,
                        borderRadius: 10,
                    }}
                >
                    <div>
                        <label htmlFor={`${idBase}-from`} style={FIELD_LABEL}>
                            {t("pages.leads.financials.editor.available_from")}
                        </label>
                        <input
                            id={`${idBase}-from`}
                            type="date"
                            className="dr-input"
                            value={line.available_from ?? ""}
                            onChange={(event) => onChange(line.id, { available_from: event.target.value || null })}
                        />
                    </div>
                    <div>
                        <label htmlFor={`${idBase}-who`} style={FIELD_LABEL}>
                            {t("pages.leads.financials.editor.contributor")}
                        </label>
                        <input
                            id={`${idBase}-who`}
                            className="dr-input"
                            maxLength={120}
                            placeholder={t("pages.leads.financials.editor.contributor_hint")}
                            value={contributor}
                            onChange={(event) => setContributor(event.target.value)}
                            onBlur={() =>
                                contributor.trim() !== (line.contributor_label ?? "") &&
                                onChange(line.id, { contributor_label: contributor.trim() || null })
                            }
                        />
                    </div>
                    <div>
                        <span style={FIELD_LABEL}>
                            {t("pages.leads.financials.editor.proof")}
                        </span>
                        <MenuSelect
                            value={line.proof_file_id ?? 0}
                            fullWidth
                            size="sm"
                            searchable={files.length > 8}
                            options={[
                                { value: 0, label: t("pages.leads.financials.no_proof") },
                                ...files.map((file) => ({ value: file.id, label: file.filename })),
                            ]}
                            onChange={(value) => onChange(line.id, { proof_file_id: Number(value) || null })}
                        />
                        {files.length === 0 && (
                            <p style={{ margin: "4px 0 0", fontSize: 12, color: T.TEXT_MUTED }}>{t("pages.leads.financials.editor.proof_hint")}</p>
                        )}
                    </div>
                    <div style={{ gridColumn: "1 / -1" }}>
                        <label htmlFor={`${idBase}-note`} style={FIELD_LABEL}>
                            {t("pages.leads.financials.editor.note")}
                        </label>
                        <input
                            id={`${idBase}-note`}
                            className="dr-input"
                            maxLength={2000}
                            value={note}
                            onChange={(event) => setNote(event.target.value)}
                            onBlur={() => note.trim() !== (line.note ?? "") && onChange(line.id, { note: note.trim() || null })}
                        />
                    </div>
                </div>
            )}
        </div>
    );
}
