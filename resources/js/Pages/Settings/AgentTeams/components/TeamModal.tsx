import { useMemo, useState, type ReactNode } from "react";
import Avatar from "@/Components/Redesign/primitives/Avatar";
import Button from "@/Components/Redesign/primitives/Button";
import { Modal, ModalField } from "@/Components/Redesign/primitives/Modal";
import PeoplePicker, { type PersonOption } from "@/Components/Redesign/primitives/PeoplePicker";
import { initialsFromName } from "@/Components/Redesign/adapters/initials";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import type useAgentTeams from "../useAgentTeams";
import { TEAM_ENTITIES, type AgentTeam, type TeamEntity, type TeamLevel, type TeamLevels } from "../useAgentTeams";
import TeamLevelsEditor, { DEFAULT_LEVELS } from "./TeamLevelsEditor";
import TeamMemberRow from "./TeamMemberRow";

interface Props {
    /** The team being managed, or null to create a new one. */
    team: AgentTeam | null;
    users: PersonOption[];
    /** Users who already belong to some team (one team per user). */
    takenUserIds: Set<number>;
    api: ReturnType<typeof useAgentTeams>;
    onClose: () => void;
}

function Section({ title, help, children }: { title: string; help?: string; children: ReactNode }) {
    return (
        <section style={{ marginBottom: 22 }}>
            <div style={{ fontSize: 12, fontWeight: 700, textTransform: "uppercase", letterSpacing: "0.05em", color: T.TEXT_MUTED }}>
                {title}
            </div>
            {help ? <p style={{ margin: "4px 0 10px", fontSize: 12, color: T.TEXT_HINT }}>{help}</p> : <div style={{ height: 10 }} />}
            {children}
        </section>
    );
}

function PersonChip({ person, onRemove, removeLabel }: { person: PersonOption; onRemove: () => void; removeLabel: string }) {
    return (
        <span
            style={{
                display: "inline-flex",
                alignItems: "center",
                gap: 8,
                border: `1px solid ${T.BORDER}`,
                borderRadius: 999,
                padding: "3px 6px 3px 4px",
                fontSize: 13,
                background: T.WHITE,
            }}
        >
            <Avatar initials={initialsFromName(person.name)} src={person.image} size={22} />
            {person.name}
            <button
                type="button"
                aria-label={`${removeLabel}: ${person.name}`}
                onClick={onRemove}
                style={{ border: "none", background: "none", cursor: "pointer", color: T.TEXT_HINT, fontSize: 16, lineHeight: 1, padding: "0 4px" }}
            >
                ×
            </button>
        </span>
    );
}

/**
 * Create and manage share one modal. Creating collects name, lead, defaults and
 * members, then saves them in one request. Managing stages the name and
 * defaults behind "Save changes", while member changes apply immediately
 * (each is its own request, as before) and the modal says so.
 */
export default function TeamModal({ team, users, takenUserIds, api, onClose }: Props) {
    const { t } = useTranslation();
    const creating = team === null;

    const [name, setName] = useState(team?.name ?? "");
    const [levels, setLevels] = useState<TeamLevels>(
        team
            ? (Object.fromEntries(TEAM_ENTITIES.map((e) => [`${e}_level`, team[`${e}_level`]])) as TeamLevels)
            : DEFAULT_LEVELS,
    );
    const [lead, setLead] = useState<PersonOption | null>(null);
    const [staged, setStaged] = useState<PersonOption[]>([]);
    const [pickLead, setPickLead] = useState(false);
    const [pickMember, setPickMember] = useState(false);

    const setLevel = (entity: TeamEntity, level: TeamLevel) =>
        setLevels((current) => ({ ...current, [`${entity}_level`]: level }));

    const levelsChanged = team ? TEAM_ENTITIES.some((e) => levels[`${e}_level`] !== team[`${e}_level`]) : false;
    const dirty = creating
        ? name.trim() !== "" || lead !== null || staged.length > 0 || TEAM_ENTITIES.some((e) => levels[`${e}_level`] !== "hidden")
        : name.trim() !== team.name || levelsChanged;

    const stagedIds = useMemo(() => [...staged.map((p) => p.id), ...(lead ? [lead.id] : [])], [staged, lead]);
    const available = useMemo(() => users.filter((u) => !takenUserIds.has(u.id)), [users, takenUserIds]);

    const close = () => {
        api.clearError();
        onClose();
    };

    const create = async () => {
        const ok = await api.createTeam({
            name: name.trim(),
            ...levels,
            lead_user_id: lead?.id ?? null,
            member_ids: staged.map((p) => p.id),
        });
        if (ok) onClose();
    };

    const save = async () => {
        if (!team) return;
        await api.updateTeam(team.id, { name: name.trim(), ...levels });
    };

    const nameField = (
        <ModalField label={t("pages.agent_teams.name_label")}>
            <input
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder={t("pages.agent_teams.name_placeholder")}
                maxLength={191}
            />
        </ModalField>
    );

    return (
        <Modal
            open
            title={creating ? t("pages.agent_teams.create_title") : t("pages.agent_teams.manage_title")}
            subtitle={creating ? t("pages.agent_teams.create_subtitle") : team.name}
            onClose={close}
            dirty={dirty}
            maxWidth={680}
            footer={
                creating ? (
                    <>
                        <Button onClick={close}>{t("pages.agent_teams.cancel")}</Button>
                        <Button variant="primary" loading={api.saving} disabled={name.trim() === ""} onClick={() => void create()}>
                            {t("pages.agent_teams.create_confirm")}
                        </Button>
                    </>
                ) : (
                    <>
                        <Button onClick={close}>{t("pages.agent_teams.close")}</Button>
                        <Button variant="primary" loading={api.saving} disabled={!dirty || name.trim() === ""} onClick={() => void save()}>
                            {t("pages.agent_teams.save_changes")}
                        </Button>
                    </>
                )
            }
        >
            {nameField}

            {creating ? (
                <Section title={t("pages.agent_teams.lead_label")} help={t("pages.agent_teams.lead_help")}>
                    {lead ? (
                        <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                            <PersonChip person={lead} onRemove={() => setLead(null)} removeLabel={t("pages.agent_teams.remove")} />
                        </div>
                    ) : pickLead ? (
                        <div style={{ border: `1px solid ${T.BORDER}`, borderRadius: 8, padding: 8 }}>
                            <PeoplePicker
                                people={available}
                                exclude={stagedIds}
                                onPick={(person) => {
                                    setLead(person);
                                    setPickLead(false);
                                }}
                                autoFocus
                                placeholder={t("pages.agent_teams.search_people")}
                                emptyLabel={t("pages.agent_teams.everyone_taken")}
                            />
                        </div>
                    ) : (
                        <Button size="sm" onClick={() => setPickLead(true)}>
                            {t("pages.agent_teams.choose_lead")}
                        </Button>
                    )}
                </Section>
            ) : null}

            <Section title={t("pages.agent_teams.defaults_heading")} help={t("pages.agent_teams.defaults_help")}>
                <TeamLevelsEditor
                    levels={levels}
                    onChange={setLevel}
                    ariaPrefix={name || t("pages.agent_teams.create_title")}
                    effectiveness={team?.effectiveness}
                />
            </Section>

            <Section
                title={`${t("pages.agent_teams.members")} (${creating ? staged.length : team.members_count})`}
                help={creating ? t("pages.agent_teams.members_help_create") : t("pages.agent_teams.members_help_manage")}
            >
                {creating ? (
                    staged.length > 0 ? (
                        <div style={{ display: "flex", gap: 8, flexWrap: "wrap", marginBottom: 10 }}>
                            {staged.map((person) => (
                                <PersonChip
                                    key={person.id}
                                    person={person}
                                    removeLabel={t("pages.agent_teams.remove")}
                                    onRemove={() => setStaged((current) => current.filter((p) => p.id !== person.id))}
                                />
                            ))}
                        </div>
                    ) : null
                ) : team.members.length === 0 ? (
                    <div style={{ fontSize: 12.5, color: T.TEXT_HINT, padding: "6px 0" }}>{t("pages.agent_teams.members_none")}</div>
                ) : (
                    <div>
                        {team.members.map((member) => (
                            <TeamMemberRow
                                key={member.id}
                                team={team}
                                member={member}
                                disabled={api.saving}
                                onUpdate={(patch) => void api.updateMember(team.id, member.id, patch)}
                                onRemove={() => void api.removeMember(team.id, member.id)}
                            />
                        ))}
                    </div>
                )}

                {pickMember ? (
                    <div style={{ border: `1px solid ${T.BORDER}`, borderRadius: 8, padding: 8, marginTop: 8 }}>
                        <PeoplePicker
                            people={available}
                            exclude={creating ? stagedIds : []}
                            onPick={(person) => {
                                if (creating) setStaged((current) => [...current, person]);
                                else void api.addMember(team.id, person.id);
                            }}
                            autoFocus
                            placeholder={t("pages.agent_teams.search_people")}
                            emptyLabel={t("pages.agent_teams.everyone_taken")}
                        />
                        <div style={{ marginTop: 6 }}>
                            <Button size="sm" onClick={() => setPickMember(false)}>
                                {t("pages.agent_teams.done_adding")}
                            </Button>
                        </div>
                    </div>
                ) : (
                    <Button size="sm" onClick={() => setPickMember(true)}>
                        {t("pages.agent_teams.add_members")}
                    </Button>
                )}

                {!creating ? (
                    <p style={{ margin: "10px 0 0", fontSize: 11.5, color: T.TEXT_HINT }}>{t("pages.agent_teams.members_applied_note")}</p>
                ) : null}
            </Section>

            {api.error ? (
                <div role="alert" style={{ color: T.RED, fontSize: 12.5 }}>
                    {api.error}
                </div>
            ) : null}
        </Modal>
    );
}
