import axios from "axios";
import { message } from "antd";
import { useCallback, useState } from "react";
import { Deal } from "@/Types/api/deals";
import useTranslation from "@/Hooks/useTranslation";
import { useDealWorkspace } from "../context/DealWorkspaceContext";

export type DealOutcome = "won" | "lost" | null;

interface OutcomeResult {
    changed: boolean;
    from: string | null;
    to: string | null;
    reverted_commissions: number;
    paid_commissions_kept: number;
    commissions_queued: boolean;
}

/**
 * Manual won/lost override. Admin-only server-side.
 *
 * Deliberately not folded into useDealPipeline: changing the outcome is not a
 * field edit. Marking won queues MLM commission distribution and locks the deal;
 * un-marking it reverses the pending commissions and the agent's metrics. The
 * caller is expected to confirm before invoking this.
 */
export default function useDealOutcome(deal: Deal) {
    const [saving, setSaving] = useState(false);
    const { setDeal } = useDealWorkspace();
    // Toast copy comes from the lang files.
    const { t } = useTranslation();

    const setOutcome = useCallback(
        async (outcome: DealOutcome, reason?: string) => {
            if (saving) return null;
            setSaving(true);

            try {
                const response = await axios.patch(
                    route("deals.outcome.update", deal.id),
                    { outcome_status: outcome, reason: reason ?? null },
                    { headers: { Accept: "application/json" } },
                );

                if (response.data?.success && response.data?.data) {
                    setDeal(response.data.data);
                }

                const result: OutcomeResult | undefined = response.data?.outcome;

                // Report what actually happened rather than a generic "saved".
                // Commissions are queued, not written, so don't claim otherwise.
                if (result?.changed && result.reverted_commissions > 0) {
                    message.success(
                        t("pages.deals.view.outcome.reverted", { count: result.reverted_commissions }),
                    );
                } else if (result?.changed && result.commissions_queued) {
                    message.success(
                        t("pages.deals.view.outcome.queued"),
                    );
                } else {
                    message.success(t("pages.deals.view.outcome.updated"));
                }

                if (result?.paid_commissions_kept) {
                    message.warning(
                        t("pages.deals.view.outcome.paid_kept", { count: result.paid_commissions_kept }),
                    );
                }

                return result ?? null;
            } catch (error) {
                const status = axios.isAxiosError(error)
                    ? error.response?.status
                    : undefined;

                message.error(
                    status === 403
                        ? t("pages.deals.view.outcome.admin_only")
                        : t("pages.deals.view.outcome.failed"),
                );

                return null;
            } finally {
                setSaving(false);
            }
        },
        [deal.id, saving, setDeal, t],
    );

    return { setOutcome, saving };
}
