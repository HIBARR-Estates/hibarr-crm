import { useState } from "react";
import { usePage } from "@inertiajs/react";
import Badge from "@/Components/Redesign/primitives/Badge";
import { Icon, initialsFromName } from "@/Components/Redesign";
import AgentPicker from "@/Components/Redesign/primitives/AgentPicker";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import useTranslation from "@/Hooks/useTranslation";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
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
    const { t } = useTranslation();
    const { managers, add, remove, saving, error, enabled, canManage } =
        useLeadRelationshipManagers(leadId);
    const accessVia = (usePage().props as { accessVia?: "rm" | "team" | null }).accessVia ?? null;
    const [picking, setPicking] = useState(false);
    const [removing, setRemoving] = useState<LeadRelationshipManager | null>(null);

    const viaBadge = accessVia ? (
        <Badge variant="gray">
            {accessVia === "rm" ? t("pages.agent_teams.rm_via_rm") : t("pages.agent_teams.rm_via_team")}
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
                {t("pages.agent_teams.rm_title")}
            </span>

            {managers.map((m) => (
                <button
                    key={m.id}
                    type="button"
                    title={
                        canManage
                            ? `${m.name ?? ""} — ${t("pages.agent_teams.remove")}`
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
                    aria-label={t("pages.agent_teams.rm_add")}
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

            {error ? (
                <span role="alert" style={{ color: T.RED, fontSize: 11 }}>
                    {error}
                </span>
            ) : null}

            {picking ? (
                <div
                    className="dr-menu"
                    role="dialog"
                    aria-label={t("pages.agent_teams.rm_add")}
                    style={{ position: "absolute", top: "100%", left: 0, zIndex: 20, minWidth: 270, padding: 10 }}
                >
                    <AgentPicker
                        onPick={(agent) => {
                            setPicking(false);
                            void add(agent);
                        }}
                        autoFocus
                        searchPlaceholder={t("pages.agent_teams.rm_search")}
                        loadingLabel={t("pages.agent_teams.rm_loading")}
                        emptyLabel={t("pages.agent_teams.rm_none_match")}
                    />
                </div>
            ) : null}

            <ConfirmDialog
                open={removing != null}
                title={t("pages.agent_teams.rm_remove_title")}
                message={t("pages.agent_teams.rm_remove_message", { name: removing?.name ?? "" })}
                confirmLabel={t("pages.agent_teams.remove")}
                confirmLoading={saving}
                onConfirm={() => {
                    if (removing) void remove(removing.id).then(() => setRemoving(null));
                }}
                onCancel={() => setRemoving(null)}
            />
        </div>
    );
}
