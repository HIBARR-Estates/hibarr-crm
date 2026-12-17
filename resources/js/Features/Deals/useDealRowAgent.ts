import axios from "axios";
import { message } from "antd";
import { useCallback, useEffect, useState } from "react";
import type { Deal } from "@/Types/api/deals";

type LeadAgent = Deal["lead_agent"];

/**
 * Agent changes made from a Deals list row (v2 table). Saves through `deals.change_agent`, then keeps the
 * answer here and lays it over the page's rows: no Inertia reload, so the row changes at once. The overlay
 * is dropped whenever the page hands over new rows (paging, filtering), which already carry the saved agent.
 */
export default function useDealRowAgent(rows: Deal[], failedText: string) {
    const [overrides, setOverrides] = useState<Record<number, LeadAgent>>({});

    useEffect(() => {
        setOverrides({});
    }, [rows]);

    const changeAgent = useCallback(
        async (deal: Deal, agentId: number | null): Promise<boolean> => {
            try {
                const { data } = await axios.post(route("deals.change_agent"), {
                    deal_id: deal.id,
                    agent_id: agentId,
                });
                // A locked deal answers 200 with status "fail" and a message.
                if (data?.status === "fail") {
                    message.error(data.message || failedText);
                    return false;
                }
                const saved: Deal | undefined = data?.deal;
                if (!saved || !("lead_agent" in saved)) {
                    // 200 without the saved agent: do not paint the row as "Unassigned".
                    message.error(failedText);
                    return false;
                }
                setOverrides((current) => ({
                    ...current,
                    [deal.id]: saved.lead_agent ?? null,
                }));
                return true;
            } catch (error) {
                console.error("Deal agent change failed", error);
                const serverText = (
                    error as { response?: { data?: { message?: string } } }
                ).response?.data?.message;
                message.error(serverText || failedText);
                return false;
            }
        },
        [failedText],
    );

    const withOverrides = useCallback(
        (deal: Deal): Deal =>
            deal.id in overrides
                ? {
                      ...deal,
                      lead_agent: overrides[deal.id],
                      agent_id: overrides[deal.id]?.id ?? null,
                  }
                : deal,
        [overrides],
    );

    return { changeAgent, withOverrides };
}
