import { useMemo, useState, type ReactNode } from "react";
import DashboardLayout from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import "@/Components/Redesign/redesign.css";
import Avatar from "@/Components/Redesign/primitives/Avatar";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import EmptyState from "@/Components/Redesign/primitives/EmptyState";
import PeoplePicker, { type PersonOption } from "@/Components/Redesign/primitives/PeoplePicker";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import SettingsPanel from "@/Components/Redesign/primitives/SettingsPanel";
import { initialsFromName } from "@/Components/Redesign/adapters/initials";
import { REDESIGN_FONT_STACK, REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import useAgentTeams, { TEAM_ENTITIES, type AgentTeam, type TeamEntity, type TeamLevel } from "./useAgentTeams";

interface PageProps {
    pageTitle: string;
    teams: AgentTeam[];
    users: PersonOption[];
}

const ENTITY_KEY: Record<TeamEntity, string> = {
    leads: "pages.agent_teams.ent_leads",
    deals: "pages.agent_teams.ent_deals",
    tasks: "pages.agent_teams.ent_tasks",
    calls: "pages.agent_teams.ent_calls",
    meetings: "pages.agent_teams.ent_meetings",
};

/**
 * Settings -> Agent teams. A team lead always sees and edits every member's
 * records. Members see teammates' records only where the team (or the member's
 * own override) says View or Manage. Team access never overrides a role's own
 * permission.
 */
export default function AgentTeamsPage({ pageTitle, teams: initialTeams, users }: PageProps) {
    const { t } = useTranslation();
    const api = useAgentTeams(initialTeams);
    const [newName, setNewName] = useState("");
    const [pickerTeam, setPickerTeam] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<AgentTeam | null>(null);

    const takenUserIds = useMemo(() => new Set(api.teams.flatMap((team) => team.members.map((m) => m.user_id))), [api.teams]);

    const levelOptions: Array<{ value: TeamLevel; label: string }> = [
        { value: "hidden", label: t("pages.agent_teams.level_hidden") },
        { value: "view", label: t("pages.agent_teams.level_view") },
        { value: "manage", label: t("pages.agent_teams.level_manage") },
    ];
    const memberOptions: Array<{ value: TeamLevel | "inherit"; label: string }> = [
        { value: "inherit", label: t("pages.agent_teams.inherit") },
        ...levelOptions,
    ];

    return (
        <PageLayout
            title={pageTitle}
            breadcrumbs={[{ name: t("app.menu.settings"), url: route("settings-overview.index") }, { name: pageTitle }]}
        >
            <div style={{ maxWidth: 980, margin: "0 auto", fontFamily: REDESIGN_FONT_STACK, display: "grid", gap: 16 }}>
                <p style={{ color: T.TEXT_MUTED, fontSize: 13, margin: 0 }}>
                    {t("pages.agent_teams.intro")}
                </p>

                <SettingsPanel>
                    <div style={{ display: "flex", gap: 8, padding: 14, flexWrap: "wrap" }}>
                        <input
                            value={newName}
                            onChange={(e) => setNewName(e.target.value)}
                            placeholder={t("pages.agent_teams.new_team_name")}
                            style={{ flex: "1 1 240px", border: `1px solid ${T.BORDER}`, borderRadius: 8, padding: "8px 12px", fontSize: 13 }}
                        />
                        <Button
                            loading={api.saving}
                            onClick={() => {
                                const name = newName.trim();
                                if (name) void api.createTeam(name).then(() => setNewName(""));
                            }}
                        >
                            {t("pages.agent_teams.create_team")}
                        </Button>
                    </div>
                    {api.error ? <div role="alert" style={{ color: T.RED, fontSize: 12.5, padding: "0 14px 12px" }}>{api.error}</div> : null}
                </SettingsPanel>

                {api.teams.length === 0 ? (
                    <EmptyState icon="users" title={t("pages.agent_teams.empty_title")} description={t("pages.agent_teams.empty_description")} />
                ) : null}

                {api.teams.map((team) => (
                    <SettingsPanel key={team.id}>
                        <div style={{ padding: 16, display: "grid", gap: 14 }}>
                            <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
                                <strong style={{ fontSize: 15, color: T.TEXT }}>{team.name}</strong>
                                {!team.has_lead ? <Badge variant="gray">{t("pages.agent_teams.no_lead")}</Badge> : null}
                                <span style={{ marginLeft: "auto" }}>
                                    <Button size="sm" onClick={() => setDeleting(team)}>{t("pages.agent_teams.delete_team")}</Button>
                                </span>
                            </div>

                            <div style={{ display: "grid", gap: 8 }}>
                                <div style={{ fontSize: 11, fontWeight: 700, textTransform: "uppercase", color: T.TEXT_HINT }}>
                                    {t("pages.agent_teams.visibility_heading")}
                                </div>
                                {TEAM_ENTITIES.map((entity) => (
                                    <div key={entity} style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
                                        <span style={{ width: 90, fontSize: 13, color: T.TEXT }}>{t(ENTITY_KEY[entity])}</span>
                                        <Segmented
                                            value={team[`${entity}_level`]}
                                            options={levelOptions}
                                            onChange={(level) => void api.updateTeam(team.id, { [`${entity}_level`]: level })}
                                            variant="raised"
                                            ariaLabel={`${team.name} ${entity}`}
                                        />
                                        {entity === "calls" ? (
                                            <span style={{ fontSize: 11.5, color: T.TEXT_HINT }}>{t("pages.agent_teams.calls_note")}</span>
                                        ) : null}
                                    </div>
                                ))}
                            </div>

                            <div style={{ display: "grid", gap: 6 }}>
                                <div style={{ fontSize: 11, fontWeight: 700, textTransform: "uppercase", color: T.TEXT_HINT }}>
                                    {t("pages.agent_teams.members")} ({team.members_count})
                                </div>
                                {team.members.map((member) => (
                                    <div key={member.id} style={{ borderTop: `1px solid ${T.BORDER_SOFT}`, padding: "10px 0", display: "grid", gap: 8 }}>
                                        <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
                                            <Avatar initials={initialsFromName(member.name)} src={member.image} size={28} />
                                            <span style={{ fontSize: 13.5, fontWeight: 600, color: T.TEXT }}>{member.name}</span>
                                            <Segmented
                                                value={member.role}
                                                options={[
                                                    { value: "member", label: t("pages.agent_teams.role_member") },
                                                    { value: "lead", label: t("pages.agent_teams.role_lead") },
                                                ]}
                                                onChange={(role) => void api.updateMember(team.id, member.id, { role })}
                                                variant="raised"
                                                ariaLabel={`${member.name} role`}
                                            />
                                            <span style={{ marginLeft: "auto" }}>
                                                <Button size="sm" onClick={() => void api.removeMember(team.id, member.id)}>{t("pages.agent_teams.remove")}</Button>
                                            </span>
                                        </div>
                                        {member.role === "member" ? (
                                            <div style={{ display: "flex", gap: 14, flexWrap: "wrap", paddingLeft: 38 }}>
                                                {TEAM_ENTITIES.map((entity) => (
                                                    <label key={entity} style={{ fontSize: 11.5, color: T.TEXT_MUTED, display: "grid", gap: 2 }}>
                                                        {t(ENTITY_KEY[entity])}
                                                        <select
                                                            value={member[`${entity}_level`] ?? "inherit"}
                                                            onChange={(e) =>
                                                                void api.updateMember(team.id, member.id, {
                                                                    [`${entity}_level`]: e.target.value === "inherit" ? null : (e.target.value as TeamLevel),
                                                                })
                                                            }
                                                            style={{ border: `1px solid ${T.BORDER}`, borderRadius: 6, padding: "3px 6px", fontSize: 12 }}
                                                        >
                                                            {memberOptions.map((o) => (
                                                                <option key={o.value} value={o.value}>
                                                                    {o.value === "inherit" ? `${o.label} (${team[`${entity}_level`]})` : o.label}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </label>
                                                ))}
                                            </div>
                                        ) : (
                                            <div style={{ paddingLeft: 38, fontSize: 11.5, color: T.TEXT_HINT, display: "grid", gap: 6 }}>
                                                <span>{t("pages.agent_teams.lead_note")}</span>
                                                <label style={{ display: "flex", alignItems: "center", gap: 6 }}>
                                                    <input
                                                        type="checkbox"
                                                        checked={member.notify_team_events}
                                                        onChange={(e) => void api.updateMember(team.id, member.id, { notify_team_events: e.target.checked })}
                                                    />
                                                    {t("pages.agent_teams.notify_label")}
                                                </label>
                                            </div>
                                        )}
                                    </div>
                                ))}

                                {pickerTeam === team.id ? (
                                    <PeoplePicker
                                        people={users.filter((u) => !takenUserIds.has(u.id))}
                                        onPick={(person) => {
                                            setPickerTeam(null);
                                            void api.addMember(team.id, person.id);
                                        }}
                                        autoFocus
                                        placeholder={t("pages.agent_teams.search_people")}
                                        emptyLabel={t("pages.agent_teams.everyone_taken")}
                                    />
                                ) : (
                                    <div>
                                        <Button size="sm" onClick={() => setPickerTeam(team.id)}>{t("pages.agent_teams.add_member")}</Button>
                                    </div>
                                )}
                            </div>
                        </div>
                    </SettingsPanel>
                ))}
            </div>

            <ConfirmDialog
                open={deleting != null}
                title={t("pages.agent_teams.delete_title")}
                message={t("pages.agent_teams.delete_message", { name: deleting?.name ?? "" })}
                confirmLabel={t("pages.agent_teams.delete_confirm")}
                confirmLoading={api.saving}
                onConfirm={() => {
                    if (deleting) void api.deleteTeam(deleting.id).then(() => setDeleting(null));
                }}
                onCancel={() => setDeleting(null)}
            />
        </PageLayout>
    );
}

AgentTeamsPage.layout = (page: ReactNode) => <DashboardLayout>{page}</DashboardLayout>;
