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
import useRecordAccess from "@/Hooks/useRecordAccess";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useLeadRelationshipManagers, {
    type LeadRelationshipManager,
} from "../../hooks/useLeadRelationshipManagers";

interface Props {
    leadId: number;
    /** The lead owner's user id: an owner can't also be a relationship manager. */
    ownerUserId?: number | null;
}

/** How many avatars the card shows before the rest collapse into the "+N" in its label. */
const MAX_AVATARS = 2;

const AVATAR_SIZE = 34;

/**
 * Relationship managers of a lead, in the same card style as the lead owner.
 * The whole card is the one entry point (managers only): it opens a dialog that
 * says what an RM is, lists the current ones with a Remove action, and holds the
 * agent picker. RMs have the same access as the lead owner; nothing is shown if
 * the feature is off.
 */
export default function LeadRelationshipManagers({ leadId, ownerUserId = null }: Props) {
    const { t } = useTranslation();
    const { managers, add, remove, saving, pendingAgentId, error, enabled, canManage } =
        useLeadRelationshipManagers(leadId);
    const accessVia = (usePage().props as { accessVia?: "rm" | "team" | null }).accessVia ?? null;
    const recordAccess = useRecordAccess();
    const [dialogOpen, setDialogOpen] = useState(false);
    const [removing, setRemoving] = useState<LeadRelationshipManager | null>(null);

    const viaBadge = accessVia ? (
        <Badge variant="gray">
            {accessVia === "rm"
                ? t("pages.agent_teams.rm_via_rm")
                : recordAccess?.team
                  ? t("pages.agent_teams.via_team_named", {
                        team: recordAccess.team.name,
                        level: t(`pages.agent_teams.level_${recordAccess.team.level}`),
                    })
                  : t("pages.agent_teams.rm_via_team")}
        </Badge>
    ) : null;

    const showCard = enabled && (managers.length > 0 || canManage);
    if (!showCard && !viaBadge) return null;

    const shown = managers.slice(0, MAX_AVATARS);
    const extra = managers.length - shown.length;
    const summary =
        managers.length === 0
            ? null
            : managers.length === 1
              ? (managers[0].name ?? "")
              : `${managers[0].name ?? ""} +${managers.length - 1}`;

    const chip = (
        <>
            {managers.length > 0 ? (
                <span style={{ display: "inline-flex", flexShrink: 0 }}>
                    {shown.map((m, index) => (
                        <span
                            key={m.id}
                            style={{
                                width: AVATAR_SIZE,
                                height: AVATAR_SIZE,
                                borderRadius: "50%",
                                background: "var(--dr-navy)",
                                color: "var(--dr-white)",
                                display: "flex",
                                alignItems: "center",
                                justifyContent: "center",
                                fontSize: 12,
                                fontWeight: 700,
                                marginLeft: index === 0 ? 0 : -10,
                                boxShadow: "0 0 0 2px var(--dr-surface)",
                            }}
                        >
                            {initialsFromName(m.name)}
                        </span>
                    ))}
                    {extra > 0 ? (
                        <span
                            style={{
                                width: AVATAR_SIZE,
                                height: AVATAR_SIZE,
                                borderRadius: "50%",
                                background: "var(--dr-bg)",
                                color: "var(--dr-text-muted)",
                                display: "flex",
                                alignItems: "center",
                                justifyContent: "center",
                                fontSize: 11,
                                fontWeight: 700,
                                marginLeft: -10,
                                boxShadow: "0 0 0 2px var(--dr-surface)",
                            }}
                        >
                            +{extra}
                        </span>
                    ) : null}
                </span>
            ) : (
                <span
                    style={{
                        width: AVATAR_SIZE,
                        height: AVATAR_SIZE,
                        borderRadius: "50%",
                        background: "var(--dr-bg)",
                        border: "1px dashed var(--dr-border)",
                        display: "flex",
                        alignItems: "center",
                        justifyContent: "center",
                        color: "var(--dr-text-muted)",
                        flexShrink: 0,
                    }}
                >
                    <Icon name="users" size={15} />
                </span>
            )}
            <span style={{ minWidth: 0 }}>
                <span
                    style={{
                        display: "block",
                        fontSize: 10,
                        fontWeight: 700,
                        letterSpacing: "0.06em",
                        textTransform: "uppercase",
                        color: "var(--dr-text-hint)",
                    }}
                >
                    {t("pages.agent_teams.rm_title")}
                </span>
                <span
                    style={{
                        display: "block",
                        fontSize: 13,
                        fontWeight: 600,
                        color: summary ? "var(--dr-text)" : "var(--dr-blue)",
                        overflow: "hidden",
                        textOverflow: "ellipsis",
                        whiteSpace: "nowrap",
                    }}
                >
                    {summary ?? t("pages.agent_teams.rm_add")}
                </span>
            </span>
        </>
    );

    const cardStyle = {
        display: "inline-flex",
        alignItems: "center",
        gap: 10,
        background: "var(--dr-surface)",
        border: "1px solid var(--dr-border)",
        borderRadius: 10,
        padding: "8px 12px",
    } as const;

    return (
        <div style={{ display: "inline-flex", alignItems: "center", gap: 8 }}>
            {viaBadge}

            {showCard ? (
                canManage ? (
                    <button
                        type="button"
                        className="lr-owner-card"
                        aria-haspopup="dialog"
                        aria-label={
                            summary
                                ? `${t("pages.agent_teams.rm_title")}: ${summary}`
                                : t("pages.agent_teams.rm_add")
                        }
                        onClick={() => setDialogOpen(true)}
                        style={{ ...cardStyle, cursor: "pointer", fontFamily: "inherit", textAlign: "left" }}
                    >
                        {chip}
                    </button>
                ) : (
                    <div className="lr-owner-card" style={cardStyle}>
                        {chip}
                    </div>
                )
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
                    <div
                        style={{
                            fontSize: 12,
                            fontWeight: 700,
                            textTransform: "uppercase",
                            letterSpacing: "0.05em",
                            color: T.TEXT_MUTED,
                            marginBottom: 8,
                        }}
                    >
                        {t("pages.agent_teams.rm_current")}
                    </div>
                    {managers.length === 0 ? (
                        <div style={{ fontSize: 13, color: T.TEXT_HINT }}>{t("pages.agent_teams.rm_none_yet")}</div>
                    ) : (
                        managers.map((m) => (
                            <div
                                key={m.id}
                                style={{
                                    display: "flex",
                                    alignItems: "center",
                                    gap: 10,
                                    padding: "6px 0",
                                    borderTop: `1px solid ${T.BORDER_SOFT}`,
                                }}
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
                        <div
                            style={{
                                fontSize: 12,
                                fontWeight: 700,
                                textTransform: "uppercase",
                                letterSpacing: "0.05em",
                                color: T.TEXT_MUTED,
                                marginBottom: 8,
                            }}
                        >
                            {t("pages.agent_teams.rm_add")}
                        </div>
                        {/* People already added (and the owner) are left out; the picked agent shows a spinner while it saves. */}
                        <AgentPicker
                            excludeUserIds={[...managers.map((m) => m.id), ...(ownerUserId != null ? [ownerUserId] : [])]}
                            pendingId={pendingAgentId}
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
