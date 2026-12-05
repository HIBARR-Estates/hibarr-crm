import { useState } from "react";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import type { LeadContactFile } from "@/Types/api/file";
import { formatMoney, type LineGroup } from "../../adapters/financialFormat";
import { RoleBadge } from "./FinancialBits";
import FinancialLineRow from "./FinancialLineRow";
import type { FinKindOption, FinLineInput, FinTotals } from "./types";

interface FinancialKindCardProps {
    group: LineGroup;
    kind: FinKindOption | undefined;
    /** Counted figure of this kind in the draft preview, when rates allow one. */
    counted: FinTotals["by_kind"][string] | undefined;
    baseCurrency: string;
    copiedFrom: string | null;
    fiatCurrencies: string[];
    cryptoCurrencies: string[];
    files: LeadContactFile[];
    focusKey: string | null;
    onAdd: (typeKey: string) => void;
    onChange: (lineId: number, input: FinLineInput) => void;
    onRemove: (lineId: number) => void;
}

/**
 * One kind (Income, Assets, ...) on the assessment sheet: a header with its
 * running figure and an "Add line" action, the types as one-click chips while
 * the kind is empty (or after pressing Add line), then its lines on the shared
 * grid under a single column header.
 */
export default function FinancialKindCard({
    group,
    kind,
    counted,
    baseCurrency,
    copiedFrom,
    fiatCurrencies,
    cryptoCurrencies,
    files,
    focusKey,
    onAdd,
    onChange,
    onRemove,
}: FinancialKindCardProps) {
    const { t } = useTranslation();
    const { td } = useTd();
    const [picking, setPicking] = useState(false);
    const types = kind?.types ?? [];
    const empty = group.lines.length === 0;
    const showTypes = types.length > 0 && (empty || picking);
    const recurring = group.role === "income" || group.role === "commitment";

    const add = (typeKey: string) => {
        setPicking(false);
        onAdd(typeKey);
    };

    return (
        <section style={{ background: T.WHITE, border: `1px solid ${T.BORDER}`, borderRadius: 12, overflow: "hidden" }}>
            <header
                className="flex items-center"
                style={{ gap: 10, padding: "10px 16px", background: T.SURFACE_SUBTLE, borderBottom: `1px solid ${T.BORDER_SOFT}`, minHeight: 52 }}
            >
                <h3 className="dr-fin-nowrap" style={{ margin: 0, fontSize: 15, fontWeight: 600, color: T.TEXT }}>
                    {td(group.kindLabel, { source: "en" })}
                </h3>
                <RoleBadge role={group.role} />
                <span className="ml-auto flex items-center" style={{ gap: 12 }}>
                    {counted && counted.counted > 0 && (
                        <strong style={{ fontSize: 13, fontVariantNumeric: "tabular-nums", whiteSpace: "nowrap" }}>
                            {formatMoney(counted.counted, baseCurrency, cryptoCurrencies)}
                            {recurring ? ` ${t("pages.leads.financials.per_month")}` : ""}
                        </strong>
                    )}
                    {types.length > 0 && !empty && (
                        <Button
                            variant="ghost"
                            size="sm"
                            icon={<Icon name="plus" size={14} />}
                            aria-expanded={picking}
                            onClick={() => setPicking((open) => !open)}
                        >
                            {t("pages.leads.financials.drawer.add_line")}
                        </Button>
                    )}
                </span>
            </header>

            {showTypes && (
                <div
                    className="flex flex-wrap items-center"
                    style={{ gap: "8px 8px", padding: "12px 16px", borderBottom: empty ? undefined : `1px solid ${T.BORDER_SOFT}`, background: T.WHITE }}
                >
                    <span style={{ fontSize: 13, color: T.TEXT_MUTED, marginRight: 4 }}>
                        {t("pages.leads.financials.drawer.add_a_line")}
                    </span>
                    {types.map((type) => (
                        <Button
                            key={type.key}
                            variant="ghost"
                            size="sm"
                            icon={<Icon name="plus" size={12} />}
                            onClick={() => add(type.key)}
                            style={{ whiteSpace: "nowrap" }}
                        >
                            {td(type.label, { source: "en" })}
                        </Button>
                    ))}
                </div>
            )}

            {!empty && (
                <>
                    <div className="dr-fin-grid dr-fin-grid-head" style={{ padding: "8px 16px", borderBottom: `1px solid ${T.BORDER_SOFT}` }}>
                        <span>{t("pages.leads.financials.cols.type")}</span>
                        <span style={{ textAlign: "right", paddingRight: 110 }}>{t("pages.leads.financials.cols.amount")}</span>
                        <span>{t("pages.leads.financials.cols.frequency")}</span>
                        <span>{t("pages.leads.financials.cols.certainty")}</span>
                        <span />
                    </div>
                    {group.lines.map((line) => (
                        <FinancialLineRow
                            key={line.clientKey ?? line.id}
                            line={line}
                            baseCurrency={baseCurrency}
                            copiedFrom={copiedFrom}
                            fiatCurrencies={fiatCurrencies}
                            cryptoCurrencies={cryptoCurrencies}
                            files={files}
                            autoFocus={line.clientKey === focusKey}
                            onChange={onChange}
                            onRemove={onRemove}
                        />
                    ))}
                </>
            )}
        </section>
    );
}
