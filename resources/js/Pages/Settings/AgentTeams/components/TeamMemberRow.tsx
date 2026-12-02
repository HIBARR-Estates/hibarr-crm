import { useState } from "react";
import Avatar from "@/Components/Redesign/primitives/Avatar";
import Button from "@/Components/Redesign/primitives/Button";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import { initialsFromName } from "@/Components/Redesign/adapters/initials";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { TEAM_ENTITIES, type AgentTeam, type MemberLevels, type TeamLevel, type TeamMember } from "../useAgentTeams";
import { ENTITY_KEY } from "./TeamLevelsEditor";

interface Props {
    team: AgentTeam;
    member: TeamMember;
    disabled?: boolean;
    onUpdate: (patch: Partial<MemberLevels> & { role?: "lead" | "member"; notify_team_events?: boolean }) => void;
    onRemove: () => void;
}

/** A member inside the manage modal: role, optional per-member access overrides, remove. Edits apply immediately. */
export default function TeamMemberRow({ team, member, disabled, onUpdate, onRemove }: Props) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const overrides = TEAM_ENTITIES.filter((entity) => member[`${entity}_level`] != null).length;

    const levelOptions: Array<{ value: TeamLevel | "inherit"; label: string }> = [
        { value: "inherit", label: t("pages.agent_teams.inherit") },
        { value: "hidden", label: t("pages.agent_teams.level_hidden") },
        { value: "view", label: t("pages.agent_teams.level_view") },
        { value: "manage", label: t("pages.agent_teams.level_manage") },
    ];

    return (
        <div style={{ borderTop: `1px solid ${T.BORDER_SOFT}`, padding: "10px 0", display: "grid", gap: 8 }}>
            <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
                <Avatar initials={initialsFromName(member.name)} src={member.image} size={28} />
                <span style={{ fontSize: 13.5, fontWeight: 600, color: T.TEXT, minWidth: 0 }}>{member.name}</span>
                <Segmented
                    value={member.role}
                    options={[
                        { value: "member", label: t("pages.agent_teams.role_member") },
                        { value: "lead", label: t("pages.agent_teams.role_lead") },
                    ]}
                    onChange={(role) => onUpdate({ role })}
                    variant="raised"
                    ariaLabel={`${member.name} ${t("pages.agent_teams.role_label")}`}
                />
                <span style={{ marginLeft: "auto", display: "inline-flex", gap: 6 }}>
                    {member.role === "member" ? (
                        <Button size="sm" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
                            {t("pages.agent_teams.custom_access")}
                            {overrides > 0 ? ` (${overrides})` : ""}
                        </Button>
                    ) : null}
                    <Button size="sm" disabled={disabled} onClick={onRemove}>
                        {t("pages.agent_teams.remove")}
                    </Button>
                </span>
            </div>

            {member.role === "lead" ? (
                <div style={{ paddingLeft: 38, fontSize: 11.5, color: T.TEXT_HINT, display: "grid", gap: 6 }}>
                    <span>{t("pages.agent_teams.lead_note")}</span>
                    <label style={{ display: "flex", alignItems: "center", gap: 6 }}>
                        <input
                            type="checkbox"
                            checked={member.notify_team_events}
                            onChange={(e) => onUpdate({ notify_team_events: e.target.checked })}
                        />
                        {t("pages.agent_teams.notify_label")}
                    </label>
                </div>
            ) : null}

            {member.role === "member" && open ? (
                <div style={{ paddingLeft: 38, display: "grid", gap: 8 }}>
                    <span style={{ fontSize: 11.5, color: T.TEXT_HINT }}>{t("pages.agent_teams.custom_access_help")}</span>
                    <div style={{ display: "flex", gap: 14, flexWrap: "wrap" }}>
                        {TEAM_ENTITIES.map((entity) => (
                            <label key={entity} style={{ fontSize: 11.5, color: T.TEXT_MUTED, display: "grid", gap: 2 }}>
                                {t(ENTITY_KEY[entity])}
                                <select
                                    value={member[`${entity}_level`] ?? "inherit"}
                                    onChange={(e) =>
                                        onUpdate({
                                            [`${entity}_level`]: e.target.value === "inherit" ? null : (e.target.value as TeamLevel),
                                        })
                                    }
                                    style={{ border: `1px solid ${T.BORDER}`, borderRadius: 6, padding: "3px 6px", fontSize: 12 }}
                                >
                                    {levelOptions.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.value === "inherit" ? `${o.label} (${t(`pages.agent_teams.level_${team[`${entity}_level`]}`)})` : o.label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        ))}
                    </div>
                </div>
            ) : null}
        </div>
    );
}
