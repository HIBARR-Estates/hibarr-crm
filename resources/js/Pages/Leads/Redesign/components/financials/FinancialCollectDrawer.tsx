import { type ReactNode, useMemo, useState } from "react";
import Button from "@/Components/Redesign/primitives/Button";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import Drawer from "@/Components/Redesign/primitives/Drawer";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import type { LeadContactFile } from "@/Types/api/file";
import { TabDeferredSkeleton } from "@/Pages/Deals/Redesign/components/workspace/overview/overviewShared";
import type { LeadFinancials } from "../../hooks/useLeadFinancials";
import { draftChangeCounts, formatDate, formatMoney, groupsForEditing } from "../../adapters/financialFormat";
import { useSourceLabel } from "./FinancialBits";
import FinancialKindCard from "./FinancialKindCard";
import type { FinDraft, FinSource, FinWorkspace } from "./types";

const EDITABLE_SOURCES: FinSource[] = ["call", "consultation", "client_form", "manual"];

interface FinancialCollectDrawerProps {
    open: boolean;
    financials: LeadFinancials;
    /** Null while the draft is still being created: the sheet opens first and fills in. */
    draft: FinDraft | null;
    workspace: FinWorkspace;
    files: LeadContactFile[];
    onClose: () => void;
    /** Finalising needs its own permission; without it the sheet only saves the draft. */
    canFinalise: boolean;
    onReview: () => void;
}

function Step({ number, title, hint, action, children }: { number: number; title: string; hint: string; action?: ReactNode; children: ReactNode }) {
    return (
        <section className="flex flex-col" style={{ gap: 16 }}>
            <header className="flex items-start" style={{ gap: 12 }}>
                <span
                    aria-hidden="true"
                    className="flex shrink-0 items-center justify-center"
                    style={{ width: 28, height: 28, borderRadius: 999, background: T.NAVY, color: T.WHITE, fontSize: 13, fontWeight: 600 }}
                >
                    {number}
                </span>
                <div style={{ flex: 1, minWidth: 0 }}>
                    <h3 style={{ margin: 0, fontSize: 16, fontWeight: 600, color: T.TEXT }}>{title}</h3>
                    <p style={{ margin: "2px 0 0", fontSize: 13, color: T.TEXT_MUTED }}>{hint}</p>
                </div>
                {action}
            </header>
            <div className="flex flex-col">{children}</div>
        </section>
    );
}

const FIELD_LABEL = { display: "block", marginBottom: 6, fontSize: 12, fontWeight: 600, color: T.TEXT_MUTED } as const;

/**
 * The assessment sheet, in three numbered steps: (1) where the figures come
 * from and their date, (2) the lines, grouped by kind, (3) review and finalise.
 * Pre-filled from the last final assessment (marked "copied" until touched) and
 * saved as you go in the background; nothing reaches filters, automations or the
 * API until the draft is finalised.
 */
export default function FinancialCollectDrawer({
    open,
    financials,
    draft,
    workspace,
    files,
    onClose,
    canFinalise,
    onReview,
}: FinancialCollectDrawerProps) {
    const { t } = useTranslation();
    const sourceLabel = useSourceLabel();
    const [confirmDiscard, setConfirmDiscard] = useState(false);
    const [focusKey, setFocusKey] = useState<string | null>(null);

    const { options, settings } = workspace;
    const lines = draft?.lines ?? [];
    const groups = useMemo(() => groupsForEditing(lines, options.kinds), [lines, options.kinds]);
    const counts = useMemo(() => draftChangeCounts(lines), [lines]);
    const copiedFrom = workspace.current?.as_of_date ?? null;
    const sources = draft && !EDITABLE_SOURCES.includes(draft.source) ? [...EDITABLE_SOURCES, draft.source] : EDITABLE_SOURCES;
    const preview = draft?.preview.totals ?? null;
    const base = draft?.currency ?? workspace.settings.reporting_currency;
    const crypto = options.crypto_currencies;

    const close = () => {
        void financials.flush();
        setFocusKey(null);
        onClose();
    };

    const review = async () => {
        if (await financials.flush()) onReview();
    };

    const add = (typeKey: string) => {
        const tempId = financials.addLine(typeKey);
        if (tempId !== null) setFocusKey(`tmp-${-tempId}`);
    };

    const totals = preview
        ? [
              { label: t("pages.leads.financials.stats.available_now"), value: preview.available_now },
              { label: t("pages.leads.financials.stats.income"), value: preview.income_monthly },
              { label: t("pages.leads.financials.stats.commitments"), value: preview.commitments_monthly },
              { label: t("pages.leads.financials.stats.disposable"), value: preview.disposable_monthly },
          ]
        : [];

    return (
        <>
            <Drawer
                open={open}
                title={workspace.current ? t("pages.leads.financials.drawer.title_update") : t("pages.leads.financials.drawer.title_new")}
                subtitle={
                    copiedFrom
                        ? t("pages.leads.financials.drawer.subtitle_copied", { date: formatDate(copiedFrom) })
                        : t("pages.leads.financials.drawer.subtitle_blank")
                }
                onClose={close}
                width={880}
                footer={
                    <>
                        <span style={{ flex: "1 1 160px", fontSize: 13, color: T.TEXT_MUTED, whiteSpace: "nowrap" }} role="status">
                            {!draft
                                ? t("pages.leads.financials.drawer.starting")
                                : financials.saving
                                  ? t("pages.leads.financials.drawer.saving")
                                  : t("pages.leads.financials.drawer.saved", {
                                        edited: counts.edited,
                                        added: counts.new,
                                        unchanged: counts.carried,
                                    })}
                        </span>
                        <Button variant="ghost" disabled={!draft} onClick={() => setConfirmDiscard(true)} style={{ color: T.RED }}>
                            {t("pages.leads.financials.drawer.discard")}
                        </Button>
                        <Button variant={canFinalise ? "ghost" : "primary"} onClick={close}>
                            {t("pages.leads.financials.drawer.close")}
                        </Button>
                    </>
                }
            >
                <div className="dr-fin-sheet flex flex-col" style={{ gap: 28 }}>
                    {financials.failure?.message && (
                        <div role="alert" style={{ padding: "10px 14px", borderRadius: 10, background: T.RED_SOFT, border: `1px solid ${T.RED_MID}`, color: T.RED, fontSize: 13 }}>
                            {financials.failure.message}
                        </div>
                    )}

                    {!draft ? (
                        <TabDeferredSkeleton rows={5} />
                    ) : (
                        <>
                            <Step
                                number={1}
                                title={t("pages.leads.financials.drawer.step_details")}
                                hint={t("pages.leads.financials.drawer.step_details_hint")}
                            >
                                <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(190px, 1fr))", gap: 14, alignItems: "start" }}>
                                    <div style={{ gridColumn: "1 / -1" }}>
                                        <span style={FIELD_LABEL}>{t("pages.leads.financials.drawer.source")}</span>
                                        <Segmented<FinSource>
                                            value={draft.source}
                                            ariaLabel={t("pages.leads.financials.drawer.source")}
                                            fullWidth
                                            options={sources.map((value) => ({ value, label: sourceLabel(value) }))}
                                            onChange={(value) => financials.updateDraft({ source: value })}
                                        />
                                    </div>
                                    <div>
                                        <label htmlFor="fin-as-of" style={FIELD_LABEL}>
                                            {t("pages.leads.financials.drawer.as_of")}
                                        </label>
                                        <input
                                            id="fin-as-of"
                                            type="date"
                                            className="dr-input"
                                            value={draft.as_of_date}
                                            onChange={(event) => event.target.value && financials.updateDraft({ as_of_date: event.target.value })}
                                        />
                                    </div>
                                    <div>
                                        <span style={FIELD_LABEL}>{t("pages.leads.financials.drawer.reported_in")}</span>
                                        <div className="dr-input" style={{ display: "flex", alignItems: "center", background: T.SURFACE_2, fontWeight: 600, minHeight: 41 }}>
                                            {draft.currency}
                                        </div>
                                    </div>
                                </div>
                            </Step>

                            <Step
                                number={2}
                                title={t("pages.leads.financials.drawer.step_lines")}
                                hint={t("pages.leads.financials.drawer.step_lines_hint")}
                            >
                                <div className="flex flex-col" style={{ gap: 14 }}>
                                    {groups.map((group) => (
                                        <FinancialKindCard
                                            key={group.kindKey}
                                            group={group}
                                            kind={options.kinds.find((entry) => entry.key === group.kindKey)}
                                            counted={preview?.by_kind?.[group.kindKey]}
                                            baseCurrency={draft.currency}
                                            copiedFrom={copiedFrom}
                                            fiatCurrencies={options.fiat_currencies}
                                            cryptoCurrencies={crypto}
                                            files={files}
                                            focusKey={focusKey}
                                            onAdd={add}
                                            onChange={financials.updateLine}
                                            onRemove={financials.removeLine}
                                        />
                                    ))}
                                    {!settings.crypto_provider_ready && lines.some((line) => crypto.includes(line.currency)) && (
                                        <p style={{ margin: 0, fontSize: 13, color: T.AMBER }}>{t("pages.leads.financials.drawer.no_provider")}</p>
                                    )}
                                </div>
                            </Step>

                            <Step
                                number={3}
                                title={t("pages.leads.financials.drawer.step_review")}
                                hint={t("pages.leads.financials.drawer.step_review_hint")}
                            >
                                <div style={{ border: `1px solid ${T.BORDER}`, borderRadius: 12, background: T.WHITE, padding: 16 }} className="flex flex-col">
                                    {totals.length > 0 ? (
                                        <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(150px, 1fr))", gap: 14 }}>
                                            {totals.map((stat) => (
                                                <div key={stat.label} style={{ minWidth: 0 }}>
                                                    <div style={{ fontSize: 12, color: T.TEXT_MUTED, whiteSpace: "nowrap" }}>{stat.label}</div>
                                                    <div style={{ fontSize: 18, fontWeight: 600, fontVariantNumeric: "tabular-nums", whiteSpace: "nowrap" }}>
                                                        {formatMoney(stat.value, base, crypto)}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    ) : (
                                        <p style={{ margin: 0, fontSize: 13, color: T.TEXT_MUTED }}>
                                            {lines.length === 0 ? t("pages.leads.financials.drawer.totals_pending") : t("pages.leads.financials.finalise.totals_blocked")}
                                        </p>
                                    )}
                                    <div className="flex flex-wrap items-center" style={{ gap: 12, marginTop: 16, paddingTop: 14, borderTop: `1px solid ${T.BORDER_SOFT}` }}>
                                        {canFinalise ? (
                                            <>
                                                <span style={{ flex: "1 1 200px", fontSize: 13, color: T.TEXT_MUTED }}>
                                                    {t("pages.leads.financials.draft.not_counted")}
                                                </span>
                                                <Button variant="primary" onClick={() => void review()} disabled={lines.length === 0}>
                                                    {t("pages.leads.financials.drawer.review")}
                                                </Button>
                                            </>
                                        ) : (
                                            <span style={{ fontSize: 13, color: T.TEXT_MUTED }}>{t("pages.leads.financials.drawer.needs_finaliser")}</span>
                                        )}
                                    </div>
                                </div>
                            </Step>
                        </>
                    )}
                </div>
            </Drawer>

            <ConfirmDialog
                open={confirmDiscard}
                title={t("pages.leads.financials.drawer.discard")}
                message={t("pages.leads.financials.drawer.discard_message")}
                confirmLabel={t("pages.leads.financials.drawer.discard")}
                danger
                confirmLoading={financials.pending === "discard"}
                zIndex={1400}
                onCancel={() => setConfirmDiscard(false)}
                onConfirm={async () => {
                    const ok = await financials.discardDraft();
                    setConfirmDiscard(false);
                    if (ok) close();
                }}
            />
        </>
    );
}
