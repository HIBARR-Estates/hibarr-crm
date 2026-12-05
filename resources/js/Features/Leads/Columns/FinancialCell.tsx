import { CheckCircleFilled } from "@ant-design/icons";
import { REDESIGN_TOKENS as T, REDESIGN_TYPE } from "@/Components/Redesign/tokens";
import type { TdFn } from "@/lib/dynamicTranslation";
import type { LeadFinancialSummaryRow } from "@/Types/api/leads";

/** "€42,000" — the summary is always in a fiat reporting currency. */
function formatAmount(amount: number, currency: string): string {
    try {
        return new Intl.NumberFormat(undefined, {
            style: "currency",
            currency: currency.toUpperCase(),
            maximumFractionDigits: 0,
        }).format(amount);
    } catch {
        return `${new Intl.NumberFormat(undefined, { maximumFractionDigits: 0 }).format(amount)} ${currency}`;
    }
}

function isOverdue(refreshDueOn: string | null): boolean {
    if (!refreshDueOn) return false;
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    return new Date(`${refreshDueOn}T00:00:00`).getTime() < today.getTime();
}

/**
 * The "Available now" cell on the Leads list: the figure from the lead's current
 * final assessment, a tick once it is verified, and a flag when it is due for a refresh.
 */
export default function FinancialCell({
    summary,
    td,
}: {
    summary?: LeadFinancialSummaryRow | null;
    td: TdFn;
}) {
    if (!summary) {
        return <span style={{ color: T.TEXT_MUTED }}>—</span>;
    }

    const overdue = isOverdue(summary.refresh_due_on);

    return (
        <div className="flex flex-col gap-0.5 min-w-0">
            <span className="flex items-center gap-1.5" style={{ fontWeight: 600, color: T.NAVY }}>
                {formatAmount(Number(summary.available_now), summary.currency)}
                {summary.verified ? (
                    <CheckCircleFilled
                        title={td("Verified", { source: "en" })}
                        style={{ fontSize: 12, color: T.GREEN }}
                    />
                ) : null}
            </span>
            {overdue ? (
                <span style={{ fontSize: REDESIGN_TYPE.CAPTION, color: T.AMBER_TEXT }}>
                    {td("Refresh overdue", { source: "en" })}
                </span>
            ) : null}
        </div>
    );
}
