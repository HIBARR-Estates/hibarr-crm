import { ReactNode, useCallback, useEffect, useMemo, useRef, useState } from "react";
import axios from "axios";
import { Deal } from "@/Types/api/deals";
import useTranslation from "@/Hooks/useTranslation";
import { useApiQuery } from "@/lib/api/client";
import {
    formatMoneyAmount,
    type CurrencyDisplay,
} from "@/Pages/Leads/Redesign/adapters/currencyAdapter";
import Button from "@/Components/Redesign/primitives/Button";
import DealMoneyInput from "./DealMoneyInput";
import Switch from "@/Components/Redesign/primitives/Switch";
import { DealModal } from "./DealModal";
import RadioInput from "../analysis/inputs/RadioInput";
import useDealValueUpdate from "../../hooks/useDealValueUpdate";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface CurrencyOption {
    id: number;
    currency_code: string;
    currency_symbol: string | null;
}

interface DealValueEditorModalProps {
    open: boolean;
    onClose: () => void;
    deal: Deal;
    dealCurrency: CurrencyDisplay;
    companyCurrency: CurrencyDisplay;
}

const numToInput = (value: number | null | undefined): string =>
    value === null || value === undefined || value === 0 ? "" : String(value);

const inputToNum = (value: string): number | null => {
    const trimmed = value.trim();
    if (trimmed === "") return null;
    const parsed = Number(trimmed);
    return Number.isFinite(parsed) ? parsed : null;
};

const round2 = (value: number): number => Math.round(value * 100) / 100;

/** A stored amount (the deal's own currency) as the company-currency figure typed here. */
const toCompanyInput = (stored: number | null | undefined, rate: number): string =>
    stored === null || stored === undefined ? "" : numToInput(round2(stored * rate));

/** What the editor opened with, so an untouched field is saved back byte-for-byte. */
interface SeedSnapshot {
    rate: number;
    manualInput: string;
    manualStored: number | null;
    discountInput: string;
    discountStored: number | null;
    deductionInput: string;
    deductionStored: number | null;
}

const EMPTY_SEED: SeedSnapshot = {
    rate: 1,
    manualInput: "",
    manualStored: null,
    discountInput: "",
    discountStored: null,
    deductionInput: "",
    deductionStored: null,
};

/**
 * Single place to edit everything that determines a deal's value: which figure
 * counts, the negotiated discount, any deduction, and the currency the value is
 * stated in with the rate back to company currency.
 *
 * Each optional adjustment sits behind a switch. A discount field standing
 * permanently at zero reads as "this deal has a discount of nothing", which is
 * a different claim from "this deal has no discount" — the switch is what makes
 * an adjustment deliberate.
 */
export default function DealValueEditorModal({
    open,
    onClose,
    deal,
    dealCurrency,
    companyCurrency,
}: DealValueEditorModalProps) {
    const { t } = useTranslation();
    const { update, isUpdating } = useDealValueUpdate(deal, true);
    const breakdown = deal.value_breakdown;

    const [valueSource, setValueSource] = useState<"manual" | "calculated">("calculated");
    const [manualValue, setManualValue] = useState("");
    const [hasDiscount, setHasDiscount] = useState(false);
    const [discountType, setDiscountType] = useState<"percent" | "fixed">("percent");
    const [discountValue, setDiscountValue] = useState("");
    const [hasDeduction, setHasDeduction] = useState(false);
    const [deduction, setDeduction] = useState("");
    const [deductionNote, setDeductionNote] = useState("");
    const [currencyId, setCurrencyId] = useState<number | null>(null);
    const [rate, setRate] = useState("");
    const [rateLoading, setRateLoading] = useState(false);
    const [rateError, setRateError] = useState(false);

    // Everything typed here is in company currency: the deal's value is fixed,
    // and the currency below only says what the lead pays in and at what rate.
    // The server stores the figures in the deal's own currency, so they are
    // converted at this boundary — on the way in with the stored rate, on the
    // way out with the one chosen here.
    const seedRef = useRef<SeedSnapshot>(EMPTY_SEED);
    const rateRequestRef = useRef(0);

    // Reseed on every open: the dialog stays mounted between openings, so
    // abandoned edits would otherwise survive a cancel.
    useEffect(() => {
        if (!open) return;
        setValueSource(breakdown?.value_source ?? "calculated");
        const storedRate = breakdown?.currency.exchange_rate || 1;
        const seededType = breakdown?.discount_type ?? "percent";
        const seed: SeedSnapshot = {
            rate: storedRate,
            manualInput: toCompanyInput(breakdown?.manual_value, storedRate),
            manualStored: breakdown?.manual_value ?? null,
            discountInput:
                seededType === "fixed"
                    ? toCompanyInput(breakdown?.discount_value, storedRate)
                    : numToInput(breakdown?.discount_value),
            discountStored: breakdown?.discount_value ?? null,
            deductionInput: toCompanyInput(breakdown?.deduction_total, storedRate),
            deductionStored: breakdown?.deduction_total ?? null,
        };
        seedRef.current = seed;
        setManualValue(seed.manualInput);
        setHasDiscount(!!breakdown?.discount_type);
        setDiscountType(seededType);
        setDiscountValue(seed.discountInput);
        setHasDeduction(!!breakdown?.deduction_total);
        setDeduction(seed.deductionInput);
        setDeductionNote(breakdown?.deduction_note ?? "");
        setCurrencyId(deal.currency_id ?? null);
        setRate(numToInput(breakdown?.currency.exchange_rate));
        setRateError(false);
        rateRequestRef.current += 1;
    }, [open, breakdown, deal.currency_id]);

    const { data: currencyData } = useApiQuery<{ data: CurrencyOption[] }>({
        path: route("form-data.index", "currencies"),
        options: { enabled: open },
    });
    const currencies = currencyData?.data ?? [];

    const selectedCurrency = currencies.find((c) => c.id === currencyId);

    // The company's own currency is already in this list, so offering a
    // separate "company default" entry alongside it listed EUR twice. The
    // default option IS the company currency row; the rest are the alternatives.
    const foreignCurrencies = currencies.filter(
        (c) => c.currency_code !== companyCurrency.code,
    );

    // The list arrives asynchronously, so until it does a deal that genuinely
    // has its own currency falls back to the breakdown's copy rather than
    // flashing as the company default and hiding the rate field.
    const resolvedCurrency: CurrencyDisplay | null =
        currencyId === null
            ? null
            : selectedCurrency
              ? {
                    code: selectedCurrency.currency_code,
                    // Fall back to the code only when the row genuinely has no
                    // symbol — never let a present symbol be skipped.
                    symbol:
                        selectedCurrency.currency_symbol || selectedCurrency.currency_code,
                }
              : dealCurrency;

    // A deal explicitly set to the company's currency is the same thing as one
    // with no currency of its own, so both land on the default option — and on
    // the company's symbol, which is where "€" went missing before.
    const activeCurrency: CurrencyDisplay =
        resolvedCurrency && resolvedCurrency.code !== companyCurrency.code
            ? resolvedCurrency
            : companyCurrency;
    const isCompanyDefault = activeCurrency.code === companyCurrency.code;

    // A rate is only meaningful once the deal is in a currency that differs
    // from the company's — hence currency first, rate second.
    const needsRate = !isCompanyDefault && !!companyCurrency.code;

    const fetchLiveRate = useCallback(async (from: string, to: string) => {
        const requestId = ++rateRequestRef.current;
        setRateLoading(true);
        setRateError(false);
        try {
            const { data } = await axios.get(route("exchange-rate.show"), {
                params: { from, to },
                headers: { Accept: "application/json" },
            });
            // The currency was changed again while this was in flight.
            if (requestId !== rateRequestRef.current) return;
            if (data?.rate) setRate(String(data.rate));
            else setRateError(true);
        } catch {
            if (requestId === rateRequestRef.current) setRateError(true);
        } finally {
            if (requestId === rateRequestRef.current) setRateLoading(false);
        }
    }, []);

    const handleCurrencyChange = (id: number | null) => {
        setCurrencyId(id);
        const code = currencies.find((c) => c.id === id)?.currency_code;
        if (!code || !companyCurrency.code || code === companyCurrency.code) {
            rateRequestRef.current += 1;
            setRateLoading(false);
            setRate("");
            setRateError(false);
            return;
        }
        void fetchLiveRate(code, companyCurrency.code);
    };

    // Company currency per 1 unit of the payment currency. Only usable once it
    // is a positive number; the preview falls back to 1 while it is blank.
    const parsedRate = needsRate ? inputToNum(rate) : 1;
    const rateIsValid = parsedRate !== null && parsedRate > 0;
    const effectiveRate = rateIsValid ? (parsedRate as number) : 1;

    // Mirrors DealValueResolver::applyAdjustments() so the figure shown is the
    // one that will be saved, with no round-trip to find out. The discount and
    // deduction come off whichever base is active, manual included.
    //
    // In company currency throughout, and independent of the payment currency.
    // The breakdown's products and packages are in the deal's stored currency,
    // so the stored rate takes them back to company currency; the server
    // re-expresses them at whatever rate is saved, which leaves this figure
    // where it is.
    const storedRate = breakdown?.currency.exchange_rate || 1;
    const finalValue = useMemo(() => {
        const base =
            valueSource === "manual"
                ? (inputToNum(manualValue) ?? 0)
                : Math.max(
                      0,
                      ((breakdown?.gross_total ?? 0) - (breakdown?.offer_discount_total ?? 0)) *
                          storedRate,
                  );

        const raw = hasDiscount ? (inputToNum(discountValue) ?? 0) : 0;
        const discount =
            base <= 0 || raw <= 0
                ? 0
                : discountType === "percent"
                  ? (base * Math.min(raw, 100)) / 100
                  : Math.min(raw, base);

        const deductionAmount = hasDeduction
            ? Math.min(
                  Math.max(0, inputToNum(deduction) ?? 0),
                  Math.max(0, base - discount),
              )
            : 0;

        return Math.max(0, base - discount - deductionAmount);
    }, [
        breakdown,
        hasDiscount,
        discountType,
        discountValue,
        hasDeduction,
        deduction,
        valueSource,
        manualValue,
        storedRate,
    ]);

    // What the lead pays, in the payment currency.
    const paymentValue = finalValue / effectiveRate;

    const handleSave = async () => {
        if (needsRate && !rateIsValid) {
            setRateError(true);
            return;
        }
        const seed = seedRef.current;
        const unchangedRate = effectiveRate === seed.rate;
        // Typed figures are company currency; the server keeps the deal's own.
        // A field the user left alone goes back exactly as it came, so a no-op
        // save cannot nudge a stored value by a cent through the round trip.
        const toStored = (typed: string, seedInput: string, seedStored: number | null) =>
            unchangedRate && typed === seedInput
                ? seedStored
                : (() => {
                      const parsed = inputToNum(typed);
                      return parsed === null ? null : round2(parsed / effectiveRate);
                  })();

        const saved = await update({
            value_source: valueSource,
            manual_value: toStored(manualValue, seed.manualInput, seed.manualStored) ?? 0,
            currency_id: currencyId,
            exchange_rate: needsRate ? effectiveRate : null,
            discount_type: hasDiscount ? discountType : null,
            discount_value: hasDiscount
                ? discountType === "fixed"
                    ? toStored(discountValue, seed.discountInput, seed.discountStored)
                    : inputToNum(discountValue)
                : null,
            deduction_amount: hasDeduction
                ? toStored(deduction, seed.deductionInput, seed.deductionStored)
                : null,
            deduction_note: hasDeduction ? deductionNote.trim() || null : null,
        });
        if (saved) onClose();
    };

    const section = (label: string, children: ReactNode, control?: ReactNode) => (
        <div
            style={{
                borderTop: `1px solid ${T.BORDER_SOFT}`,
                paddingTop: 14,
                marginTop: 14,
            }}
        >
            <div
                style={{
                    display: "flex",
                    alignItems: "center",
                    justifyContent: "space-between",
                    gap: 12,
                    marginBottom: children ? 10 : 0,
                }}
            >
                <span style={{ fontSize: 13, fontWeight: 600, color: T.TEXT }}>
                    {label}
                </span>
                {control}
            </div>
            {children}
        </div>
    );

    return (
        <DealModal
            open={open}
            onClose={onClose}
            title={t("pages.deals.info.value_insight.editor.title")}
            subtitle={deal.name}
            maxWidth={560}
            footer={
                <>
                    <Button variant="ghost" onClick={onClose} disabled={isUpdating}>
                        {t("pages.deals.info.value_insight.editor.cancel")}
                    </Button>
                    <Button variant="navy" onClick={handleSave} loading={isUpdating}>
                        {t("pages.deals.info.value_insight.editor.save")}
                    </Button>
                </>
            }
        >
            {/* Where the value comes from */}
            <div>
                <div style={{ fontSize: 13, fontWeight: 600, color: T.TEXT, marginBottom: 10 }}>
                    {t("pages.deals.info.value_insight.source")}
                </div>
                <RadioInput
                    value={valueSource}
                    onChange={(v) => setValueSource(v as "manual" | "calculated")}
                    options={[
                        {
                            value: "calculated",
                            label: t("pages.deals.info.value_insight.source_calculated"),
                        },
                        {
                            value: "manual",
                            label: t("pages.deals.info.value_insight.source_manual"),
                        },
                    ]}
                />
                {valueSource === "manual" && (
                    <div style={{ marginTop: 10 }}>
                        <DealMoneyInput
                            value={manualValue}
                            prefix={companyCurrency.symbol}
                            ariaLabel={t("pages.deals.info.value_insight.editor.manual_value")}
                            onChange={setManualValue}
                        />
                    </div>
                )}
            </div>

            {/* Discount — hidden until switched on */}
            {section(
                t("pages.deals.info.value_insight.editor.discount"),
                hasDiscount ? (
                    <>
                        <RadioInput
                            value={discountType}
                            onChange={(v) => setDiscountType(v as "percent" | "fixed")}
                            options={[
                                {
                                    value: "percent",
                                    label: t(
                                        "pages.deals.info.value_insight.editor.discount_percent",
                                    ),
                                },
                                {
                                    value: "fixed",
                                    label: t(
                                        "pages.deals.info.value_insight.editor.discount_fixed",
                                    ),
                                },
                            ]}
                        />
                        <div style={{ marginTop: 10 }}>
                            <DealMoneyInput
                                value={discountValue}
                                prefix={discountType === "percent" ? "%" : companyCurrency.symbol}
                                ariaLabel={t(
                                    "pages.deals.info.value_insight.editor.discount",
                                )}
                                onChange={setDiscountValue}
                            />
                        </div>
                    </>
                ) : null,
                <Switch
                    checked={hasDiscount}
                    onChange={() => setHasDiscount((v) => !v)}
                    aria-label={t("pages.deals.info.value_insight.editor.discount")}
                />,
            )}

            {/* Deduction — hidden until switched on */}
            {section(
                t("pages.deals.info.value_insight.editor.deduction"),
                hasDeduction ? (
                    <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
                        <DealMoneyInput
                            value={deduction}
                            prefix={companyCurrency.symbol}
                            ariaLabel={t("pages.deals.info.value_insight.editor.deduction")}
                            onChange={setDeduction}
                        />
                        <input
                            className="dr-input"
                            value={deductionNote}
                            placeholder={t(
                                "pages.deals.info.value_insight.editor.deduction_note",
                            )}
                            onChange={(e) => setDeductionNote(e.target.value)}
                        />
                    </div>
                ) : null,
                <Switch
                    checked={hasDeduction}
                    onChange={() => setHasDeduction((v) => !v)}
                    aria-label={t("pages.deals.info.value_insight.editor.deduction")}
                />,
            )}

            {/* Currency first; the rate only exists once it differs */}
            {section(
                t("pages.deals.info.value_insight.editor.currency"),
                <>
                    <select
                        className="dr-input"
                        // A deal already on the company's currency resolves to
                        // the default option rather than a duplicate entry.
                        value={isCompanyDefault ? "" : String(currencyId)}
                        onChange={(e) =>
                            handleCurrencyChange(
                                e.target.value ? Number(e.target.value) : null,
                            )
                        }
                        aria-label={t("pages.deals.info.value_insight.editor.currency")}
                    >
                        <option value="">
                            {companyCurrency.code
                                ? `${companyCurrency.code} — ${t("pages.deals.info.value_insight.editor.currency_default")}`
                                : t("pages.deals.info.value_insight.editor.currency_default")}
                        </option>
                        {foreignCurrencies.map((currency) => (
                            <option key={currency.id} value={currency.id}>
                                {currency.currency_code}
                            </option>
                        ))}
                    </select>

                    {needsRate && (
                        <div style={{ marginTop: 10 }}>
                            <div
                                style={{
                                    fontSize: 11,
                                    color: T.TEXT_MUTED,
                                    marginBottom: 6,
                                }}
                            >
                                {`1 ${activeCurrency.code} = ? ${companyCurrency.code}`}
                            </div>
                            <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
                                <DealMoneyInput
                                    value={rate}
                                    prefix={companyCurrency.symbol || ""}
                                    placeholder="1.0"
                                    disabled={rateLoading}
                                    ariaLabel={t(
                                        "pages.deals.info.value_insight.editor.exchange_rate",
                                    )}
                                    onChange={setRate}
                                />
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    style={{ whiteSpace: "nowrap", flexShrink: 0 }}
                                    loading={rateLoading}
                                    onClick={() =>
                                        void fetchLiveRate(
                                            activeCurrency.code,
                                            companyCurrency.code,
                                        )
                                    }
                                >
                                    {t("pages.deals.info.value_insight.editor.refresh_rate")}
                                </Button>
                            </div>
                            <div
                                style={{
                                    fontSize: 11,
                                    color: rateError ? T.RED : T.TEXT_HINT,
                                    marginTop: 6,
                                }}
                            >
                                {rateError
                                    ? t("pages.deals.info.value_insight.editor.rate_unavailable")
                                    : t("pages.deals.info.value_insight.editor.rate_source")}
                            </div>
                        </div>
                    )}
                </>,
            )}

            {/* The one number this dialog exists to set */}
            <div
                style={{
                    borderTop: `1px solid ${T.BORDER}`,
                    marginTop: 18,
                    paddingTop: 14,
                    display: "flex",
                    alignItems: "baseline",
                    justifyContent: "space-between",
                    gap: 12,
                }}
            >
                <span style={{ fontSize: 13, fontWeight: 600, color: T.TEXT_MUTED }}>
                    {t("pages.deals.info.value_insight.final")}
                </span>
                <span style={{ fontSize: 22, fontWeight: 700, color: T.TEXT }}>
                    {needsRate
                        ? formatMoneyAmount(paymentValue, activeCurrency)
                        : formatMoneyAmount(finalValue, companyCurrency)}
                </span>
            </div>
            {needsRate && (
                <div
                    style={{
                        fontSize: 11,
                        color: T.TEXT_HINT,
                        textAlign: "right",
                        marginTop: 2,
                    }}
                >
                    {t("pages.deals.info.value_insight.editor.fixed_at", {
                        amount: formatMoneyAmount(finalValue, companyCurrency),
                    })}
                </div>
            )}
        </DealModal>
    );
}
