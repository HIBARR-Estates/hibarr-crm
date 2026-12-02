import { useState } from "react";
import { usePage } from "@inertiajs/react";
import Badge from "@/Components/Redesign/primitives/Badge";
import { Icon, initialsFromName } from "@/Components/Redesign";
import AgentPicker from "@/Components/Redesign/primitives/AgentPicker";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useLeadRelationshipManagers, {
    type LeadRelationshipManager,
} from "../../hooks/useLeadRelationshipManagers";

interface Props {
    leadId: number;
}

/**
 * Relationship managers of a lead: avatars + an "add" picker (managers only).
 * RMs have the same access as the lead owner; they are not shown if the
 * feature is off.
 */
export default function LeadRelationshipManagers({ leadId }: Props) {
    const { td } = useTd();
    const { managers, add, remove, saving, enabled, canManage } =
        useLeadRelationshipManagers(leadId);
    const accessVia = (usePage().props as { accessVia?: "rm" | "team" | null }).accessVia ?? null;
    const [picking, setPicking] = useState(false);
    const [removing, setRemoving] = useState<LeadRelationshipManager | null>(null);

    const viaBadge = accessVia ? (
        <Badge variant="gray">
            {accessVia === "rm" ? td("Via relationship manager", { source: "en" }) : td("Via team", { source: "en" })}
        </Badge>
    ) : null;

    if (!enabled && !viaBadge) return null;
    if (managers.length === 0 && !canManage && !viaBadge) return null;

    return (
        <div
            className="lr-rm"
            style={{ display: "inline-flex", alignItems: "center", gap: 6, position: "relative" }}
        >
            {viaBadge}
            <span
                style={{
                    fontSize: 10,
                    fontWeight: 700,
                    letterSpacing: "0.06em",
                    textTransform: "uppercase",
                    color: "var(--dr-text-hint)",
                }}
            >
                {td("Relationship managers", { source: "en" })}
            </span>

            {managers.map((m) => (
                <button
                    key={m.id}
                    type="button"
                    title={
                        canManage
                            ? `${m.name ?? ""} — ${td("Remove", { source: "en" })}`
                            : (m.name ?? "")
                    }
                    disabled={!canManage || saving}
                    onClick={() => setRemoving(m)}
                    style={{
                        width: 30,
                        height: 30,
                        borderRadius: "50%",
                        background: "var(--dr-navy)",
                        color: "var(--dr-white)",
                        border: "none",
                        fontSize: 11,
                        fontWeight: 700,
                        cursor: canManage ? "pointer" : "default",
                    }}
                >
                    {initialsFromName(m.name)}
                </button>
            ))}

            {canManage ? (
                <button
                    type="button"
                    aria-label={td("Add relationship manager", { source: "en" })}
                    aria-expanded={picking}
                    disabled={saving}
                    onClick={() => setPicking((v) => !v)}
                    style={{
                        width: 30,
                        height: 30,
                        borderRadius: "50%",
                        background: "var(--dr-bg)",
                        border: "1px dashed var(--dr-border)",
                        color: "var(--dr-text-muted)",
                        cursor: "pointer",
                    }}
                >
                    <Icon name="plus" size={14} />
                </button>
            ) : null}

            {picking ? (
                <div
                    className="dr-menu"
                    role="dialog"
                    aria-label={td("Add relationship manager", { source: "en" })}
                    style={{ position: "absolute", top: "100%", left: 0, zIndex: 20, minWidth: 270, padding: 10 }}
                >
                    <AgentPicker
                        onPick={(agent) => {
                            setPicking(false);
                            void add(agent);
                        }}
                        autoFocus
                        searchPlaceholder={td("Search agents…", { source: "en" })}
                        loadingLabel={td("Loading…", { source: "en" })}
                        emptyLabel={td("No agents match", { source: "en" })}
                    />
                </div>
            ) : null}

            <ConfirmDialog
                open={removing != null}
                title={td("Remove relationship manager?", { source: "en" })}
                message={`${removing?.name ?? ""} ${td("will lose access to this lead unless they have it another way.", { source: "en" })}`}
                confirmLabel={td("Remove", { source: "en" })}
                confirmLoading={saving}
                onConfirm={() => {
                    if (removing) void remove(removing.id).then(() => setRemoving(null));
                }}
                onCancel={() => setRemoving(null)}
            />
        </div>
    );
}
