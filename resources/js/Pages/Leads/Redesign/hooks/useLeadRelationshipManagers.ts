import { useCallback, useEffect, useState } from "react";
import axios from "axios";
import { usePage } from "@inertiajs/react";
import type { AgentOption } from "@/Components/Redesign/primitives/AgentPicker";
import { resolveUserIdFromAgent } from "./useLeadOwnerReassign";

export interface LeadRelationshipManager {
    id: number;
    name: string | null;
    image: string | null;
    source: "manual" | "automation";
    can_see_commission: boolean;
    assigned_by: number | null;
}

interface RmPageProps {
    relationshipManagers?: LeadRelationshipManager[];
    relationshipManagerPermissions?: { enabled: boolean; can_manage: boolean };
}

/**
 * Relationship managers (RMs) of a lead. Seeded from the deferred Inertia prop,
 * then patched from each mutation response — no page reload.
 */
export default function useLeadRelationshipManagers(leadId: number) {
    const props = usePage().props as unknown as RmPageProps;
    const [managers, setManagers] = useState<LeadRelationshipManager[]>(
        props.relationshipManagers ?? [],
    );
    const [saving, setSaving] = useState(false);
    // The agent whose add is in flight: the picker shows a spinner on that row.
    const [pendingAgentId, setPendingAgentId] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);

    // The prop is deferred: it arrives after first paint.
    useEffect(() => {
        if (Array.isArray(props.relationshipManagers)) {
            setManagers(props.relationshipManagers);
        }
    }, [props.relationshipManagers]);

    const add = useCallback(
        async (agent: AgentOption) => {
            setSaving(true);
            setPendingAgentId(agent.id);
            setError(null);
            try {
                const userId = agent.userId ?? (await resolveUserIdFromAgent(agent));
                const { data } = await axios.post<{ data: LeadRelationshipManager[] }>(
                    route("lead-contact.relationship-managers.store", leadId),
                    { user_ids: [userId] },
                    { headers: { Accept: "application/json" } },
                );
                setManagers(data.data);
            } catch (e) {
                const errors = axios.isAxiosError(e) ? e.response?.data?.errors : null;
                setError(errors ? String(Object.values(errors).flat()[0]) : e instanceof Error ? e.message : "error");
            } finally {
                setSaving(false);
                setPendingAgentId(null);
            }
        },
        [leadId],
    );

    const remove = useCallback(
        async (userId: number) => {
            setSaving(true);
            setError(null);
            try {
                await axios.delete(
                    route("lead-contact.relationship-managers.destroy", [leadId, userId]),
                    { headers: { Accept: "application/json" } },
                );
                setManagers((current) => current.filter((m) => m.id !== userId));
            } catch (e) {
                setError(e instanceof Error ? e.message : "error");
            } finally {
                setSaving(false);
            }
        },
        [leadId],
    );

    return {
        managers,
        add,
        remove,
        saving,
        pendingAgentId,
        error,
        enabled: props.relationshipManagerPermissions?.enabled ?? false,
        canManage: props.relationshipManagerPermissions?.can_manage ?? false,
    };
}
