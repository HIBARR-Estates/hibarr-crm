import { useState } from "react";
import { usePage } from "@inertiajs/react";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import { Icon, initialsFromName } from "@/Components/Redesign";
import AgentPicker from "@/Components/Redesign/primitives/AgentPicker";
import Avatar from "@/Components/Redesign/primitives/Avatar";
import { Modal } from "@/Components/Redesign/primitives/Modal";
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
 * Relationship managers of a lead. Avatars show who they are; the labelled
 * "Add relationship manager" button (managers only) opens a dialog that says
 * what an RM is, lists the current ones with a Remove action, and holds the
 * agent picker. RMs have the same access as the lead owner; nothing is shown
 * if the feature is off.
 */
export default function LeadRelationshipManagers({ leadId }: Props) {
    const { t } = useTranslation();
    const { managers, add, remove, saving, error, enabled, canManage } =
        useLeadRelationshipManagers(leadId);
    const accessVia = (usePage().props as { accessVia?: "rm" | "team" | null }).accessVia ?? null;
    const [dialogOpen, setDialogOpen] = useState(false);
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
                    title={m.name ?? ""}
                    aria-label={m.name ?? t("pages.agent_teams.rm_title")}
                    disabled={!canManage}
                    onClick={() => setDialogOpen(true)}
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

            {managers.length === 0 ? (
                <span style={{ fontSize: 12, color: "var(--dr-text-hint)" }}>
                    {t("pages.agent_teams.rm_none_yet")}
                </span>
            ) : null}

            {canManage ? (
                <Button
                    size="sm"
                    icon={<Icon name="plus" size={13} />}
                    onClick={() => setDialogOpen(true)}
                >
                    {t("pages.agent_teams.rm_add")}
                </Button>
            ) : null}

            {error ? (
                <span role="alert" style={{ color: T.RED, fontSize: 11 }}>
                    {error}
                </span>
            ) : null}

            <Modal
                open={dialogOpen}
                title={t("pages.agent_teams.rm_title")}
                subtitle={t("pages.agent_teams.rm_dialog_help")}
                onClose={() => setDialogOpen(false)}
                closeOnBackdrop
                maxWidth={460}
                footer={<Button onClick={() => setDialogOpen(false)}>{t("pages.agent_teams.close")}</Button>}
            >
                <div style={{ marginBottom: 18 }}>
                    <div style={{ fontSize: 12, fontWeight: 700, textTransform: "uppercase", letterSpacing: "0.05em", color: T.TEXT_MUTED, marginBottom: 8 }}>
                        {t("pages.agent_teams.rm_current")}
                    </div>
                    {managers.length === 0 ? (
                        <div style={{ fontSize: 13, color: T.TEXT_HINT }}>{t("pages.agent_teams.rm_none_yet")}</div>
                    ) : (
                        managers.map((m) => (
                            <div
                                key={m.id}
                                style={{ display: "flex", alignItems: "center", gap: 10, padding: "6px 0", borderTop: `1px solid ${T.BORDER_SOFT}` }}
                            >
                                <Avatar initials={initialsFromName(m.name)} src={m.image} size={28} />
                                <span style={{ flex: 1, fontSize: 13.5, fontWeight: 600, color: T.TEXT }}>{m.name}</span>
                                {canManage ? (
                                    <Button size="sm" disabled={saving} onClick={() => setRemoving(m)}>
                                        {t("pages.agent_teams.remove")}
                                    </Button>
                                ) : null}
                            </div>
                        ))
                    )}
                </div>

                {canManage ? (
                    <div>
                        <div style={{ fontSize: 12, fontWeight: 700, textTransform: "uppercase", letterSpacing: "0.05em", color: T.TEXT_MUTED, marginBottom: 8 }}>
                            {t("pages.agent_teams.rm_add")}
                        </div>
                        <AgentPicker
                            onPick={(agent) => void add(agent)}
                            searchPlaceholder={t("pages.agent_teams.rm_search")}
                            loadingLabel={t("pages.agent_teams.rm_loading")}
                            emptyLabel={t("pages.agent_teams.rm_none_match")}
                        />
                        {error ? (
                            <div role="alert" style={{ color: T.RED, fontSize: 12.5, marginTop: 8 }}>
                                {error}
                            </div>
                        ) : null}
                    </div>
                ) : null}
            </Modal>

            <ConfirmDialog
                open={removing != null}
                title={t("pages.agent_teams.rm_remove_title")}
                message={t("pages.agent_teams.rm_remove_message", { name: removing?.name ?? "" })}
                confirmLabel={t("pages.agent_teams.remove")}
                confirmLoading={saving}
                zIndex={1310}
                onConfirm={() => {
                    if (removing) void remove(removing.id).then(() => setRemoving(null));
                }}
                onCancel={() => setRemoving(null)}
            />
        </div>
    );
}
