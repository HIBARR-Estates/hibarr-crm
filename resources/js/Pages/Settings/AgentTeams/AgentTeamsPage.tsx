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
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import useAgentTeams, { TEAM_ENTITIES, type AgentTeam, type TeamEntity, type TeamLevel } from "./useAgentTeams";

interface PageProps {
    pageTitle: string;
    teams: AgentTeam[];
    users: PersonOption[];
}

const ENTITY_LABEL: Record<TeamEntity, string> = {
    leads: "Leads",
    deals: "Deals",
    tasks: "Tasks",
    calls: "Calls",
    meetings: "Meetings",
};

/**
 * Settings -> Agent teams. A team lead always sees and edits every member's
 * records. Members see teammates' records only where the team (or the member's
 * own override) says View or Manage. Team access never overrides a role's own
 * permission.
 */
export default function AgentTeamsPage({ pageTitle, teams: initialTeams, users }: PageProps) {
    const { t } = useTranslation();
    const { td } = useTd();
    const api = useAgentTeams(initialTeams);
    const [newName, setNewName] = useState("");
    const [pickerTeam, setPickerTeam] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<AgentTeam | null>(null);

    const takenUserIds = useMemo(() => new Set(api.teams.flatMap((team) => team.members.map((m) => m.user_id))), [api.teams]);

    const levelOptions: Array<{ value: TeamLevel; label: string }> = [
        { value: "hidden", label: td("Hidden", { source: "en" }) },
        { value: "view", label: td("View", { source: "en" }) },
        { value: "manage", label: td("Manage", { source: "en" }) },
    ];
    const memberOptions: Array<{ value: TeamLevel | "inherit"; label: string }> = [
        { value: "inherit", label: td("Inherit", { source: "en" }) },
        ...levelOptions,
    ];

    return (
        <PageLayout
            title={pageTitle}
            breadcrumbs={[{ name: t("app.menu.settings"), url: route("settings-overview.index") }, { name: pageTitle }]}
        >
            <div style={{ maxWidth: 980, margin: "0 auto", fontFamily: REDESIGN_FONT_STACK, display: "grid", gap: 16 }}>
                <p style={{ color: T.TEXT_MUTED, fontSize: 13, margin: 0 }}>
                    {td("A team lead can see and edit every member's records. Members see teammates' records only where the setting allows it, and never beyond their own role permissions.", { source: "en" })}
                </p>

                <SettingsPanel>
                    <div style={{ display: "flex", gap: 8, padding: 14, flexWrap: "wrap" }}>
                        <input
                            value={newName}
                            onChange={(e) => setNewName(e.target.value)}
                            placeholder={td("New team name", { source: "en" })}
                            style={{ flex: "1 1 240px", border: `1px solid ${T.BORDER}`, borderRadius: 8, padding: "8px 12px", fontSize: 13 }}
                        />
                        <Button
                            loading={api.saving}
                            onClick={() => {
                                const name = newName.trim();
                                if (name) void api.createTeam(name).then(() => setNewName(""));
                            }}
                        >
                            {td("Create team", { source: "en" })}
                        </Button>
                    </div>
                    {api.error ? <div role="alert" style={{ color: T.RED, fontSize: 12.5, padding: "0 14px 12px" }}>{api.error}</div> : null}
                </SettingsPanel>

                {api.teams.length === 0 ? (
                    <EmptyState icon="users" title={td("No teams yet", { source: "en" })} description={td("Create a team to let agents see each other's work.", { source: "en" })} />
                ) : null}

                {api.teams.map((team) => (
                    <SettingsPanel key={team.id}>
                        <div style={{ padding: 16, display: "grid", gap: 14 }}>
                            <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
                                <strong style={{ fontSize: 15, color: T.TEXT }}>{team.name}</strong>
                                {!team.has_lead ? <Badge variant="gray">{td("No team lead", { source: "en" })}</Badge> : null}
                                <span style={{ marginLeft: "auto" }}>
                                    <Button size="sm" onClick={() => setDeleting(team)}>{td("Delete team", { source: "en" })}</Button>
                                </span>
                            </div>

                            <div style={{ display: "grid", gap: 8 }}>
                                <div style={{ fontSize: 11, fontWeight: 700, textTransform: "uppercase", color: T.TEXT_HINT }}>
                                    {td("What members see of each other", { source: "en" })}
                                </div>
                                {TEAM_ENTITIES.map((entity) => (
                                    <div key={entity} style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
                                        <span style={{ width: 90, fontSize: 13, color: T.TEXT }}>{td(ENTITY_LABEL[entity], { source: "en" })}</span>
                                        <Segmented
                                            value={team[`${entity}_level`]}
                                            options={levelOptions}
                                            onChange={(level) => void api.updateTeam(team.id, { [`${entity}_level`]: level })}
                                            variant="raised"
                                            ariaLabel={`${team.name} ${entity}`}
                                        />
                                        {entity === "calls" ? (
                                            <span style={{ fontSize: 11.5, color: T.TEXT_HINT }}>{td("Calls follow lead and deal access.", { source: "en" })}</span>
                                        ) : null}
                                    </div>
                                ))}
                            </div>

                            <div style={{ display: "grid", gap: 6 }}>
                                <div style={{ fontSize: 11, fontWeight: 700, textTransform: "uppercase", color: T.TEXT_HINT }}>
                                    {td("Members", { source: "en" })} ({team.members_count})
                                </div>
                                {team.members.map((member) => (
                                    <div key={member.id} style={{ borderTop: `1px solid ${T.BORDER_SOFT}`, padding: "10px 0", display: "grid", gap: 8 }}>
                                        <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
                                            <Avatar initials={initialsFromName(member.name)} src={member.image} size={28} />
                                            <span style={{ fontSize: 13.5, fontWeight: 600, color: T.TEXT }}>{member.name}</span>
                                            <Segmented
                                                value={member.role}
                                                options={[
                                                    { value: "member", label: td("Member", { source: "en" }) },
                                                    { value: "lead", label: td("Lead", { source: "en" }) },
                                                ]}
                                                onChange={(role) => void api.updateMember(team.id, member.id, { role })}
                                                variant="raised"
                                                ariaLabel={`${member.name} role`}
                                            />
                                            <span style={{ marginLeft: "auto" }}>
                                                <Button size="sm" onClick={() => void api.removeMember(team.id, member.id)}>{td("Remove", { source: "en" })}</Button>
                                            </span>
                                        </div>
                                        {member.role === "member" ? (
                                            <div style={{ display: "flex", gap: 14, flexWrap: "wrap", paddingLeft: 38 }}>
                                                {TEAM_ENTITIES.map((entity) => (
                                                    <label key={entity} style={{ fontSize: 11.5, color: T.TEXT_MUTED, display: "grid", gap: 2 }}>
                                                        {td(ENTITY_LABEL[entity], { source: "en" })}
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
                                                <span>{td("Team lead: sees and edits all members' records.", { source: "en" })}</span>
                                                <label style={{ display: "flex", alignItems: "center", gap: 6 }}>
                                                    <input
                                                        type="checkbox"
                                                        checked={member.notify_team_events}
                                                        onChange={(e) => void api.updateMember(team.id, member.id, { notify_team_events: e.target.checked })}
                                                    />
                                                    {td("Notify me when a member gets a new lead or misses a contact deadline", { source: "en" })}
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
                                        placeholder={td("Search people…", { source: "en" })}
                                        emptyLabel={td("Everyone is already in a team", { source: "en" })}
                                    />
                                ) : (
                                    <div>
                                        <Button size="sm" onClick={() => setPickerTeam(team.id)}>{td("Add member", { source: "en" })}</Button>
                                    </div>
                                )}
                            </div>
                        </div>
                    </SettingsPanel>
                ))}
            </div>

            <ConfirmDialog
                open={deleting != null}
                title={td("Delete team?", { source: "en" })}
                message={`${deleting?.name ?? ""} ${td("will be removed. Members keep their own records; they stop seeing each other's.", { source: "en" })}`}
                confirmLabel={td("Delete", { source: "en" })}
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
