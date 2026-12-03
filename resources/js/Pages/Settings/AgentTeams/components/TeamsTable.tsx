import Avatar from "@/Components/Redesign/primitives/Avatar";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import { initialsFromName } from "@/Components/Redesign/adapters/initials";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { TEAM_ENTITIES, type AgentTeam } from "../useAgentTeams";
import { ENTITY_KEY } from "./TeamLevelsEditor";

interface Props {
    teams: AgentTeam[];
    onManage: (team: AgentTeam) => void;
    onDelete: (team: AgentTeam) => void;
}

const TH: React.CSSProperties = {
    textAlign: "left",
    padding: "10px 14px",
    fontSize: 11,
    fontWeight: 700,
    textTransform: "uppercase",
    letterSpacing: "0.05em",
    color: T.TEXT_HINT,
    background: T.SURFACE_2,
    borderBottom: `1px solid ${T.BORDER}`,
    whiteSpace: "nowrap",
};
const TD: React.CSSProperties = { padding: "12px 14px", fontSize: 13, color: T.TEXT, verticalAlign: "middle" };

/** One row per team. Everything about a team is edited in the manage modal, not inline. */
export default function TeamsTable({ teams, onManage, onDelete }: Props) {
    const { t } = useTranslation();

    return (
        <div style={{ border: `1px solid ${T.BORDER}`, borderRadius: 10, overflowX: "auto", background: T.WHITE }}>
            <table style={{ width: "100%", minWidth: 760, borderCollapse: "collapse" }}>
                <thead>
                    <tr>
                        <th style={TH}>{t("pages.agent_teams.col_team")}</th>
                        <th style={TH}>{t("pages.agent_teams.col_lead")}</th>
                        <th style={TH}>{t("pages.agent_teams.col_members")}</th>
                        <th style={TH}>{t("pages.agent_teams.col_access")}</th>
                        <th style={{ ...TH, textAlign: "right" }}>
                            <span className="sr-only">{t("pages.agent_teams.col_actions")}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {teams.map((team) => {
                        const leads = team.members.filter((m) => m.role === "lead");
                        const visible = TEAM_ENTITIES.filter((entity) => team[`${entity}_level`] !== "hidden");
                        return (
                            <tr key={team.id} style={{ borderTop: `1px solid ${T.BORDER_SOFT}` }}>
                                <td style={TD}>
                                    <button
                                        type="button"
                                        onClick={() => onManage(team)}
                                        style={{
                                            background: "none",
                                            border: "none",
                                            padding: 0,
                                            font: "inherit",
                                            fontWeight: 600,
                                            color: T.TEXT,
                                            cursor: "pointer",
                                            textAlign: "left",
                                        }}
                                    >
                                        {team.name}
                                    </button>
                                </td>
                                <td style={TD}>
                                    {leads.length === 0 ? (
                                        <Badge variant="gray">{t("pages.agent_teams.no_lead")}</Badge>
                                    ) : (
                                        <div style={{ display: "grid", gap: 4 }}>
                                            {leads.map((lead) => (
                                                <span key={lead.id} style={{ display: "inline-flex", alignItems: "center", gap: 8 }}>
                                                    <Avatar initials={initialsFromName(lead.name)} src={lead.image} size={24} />
                                                    {lead.name}
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                </td>
                                <td style={TD}>{team.members_count}</td>
                                <td style={TD}>
                                    {visible.length === 0 ? (
                                        <span style={{ color: T.TEXT_HINT, fontSize: 12 }}>{t("pages.agent_teams.access_none")}</span>
                                    ) : (
                                        <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
                                            {visible.map((entity) => (
                                                <Badge key={entity} variant={team[`${entity}_level`] === "manage" ? "green" : "blue"}>
                                                    {t(ENTITY_KEY[entity])} · {t(`pages.agent_teams.level_${team[`${entity}_level`]}`)}
                                                </Badge>
                                            ))}
                                        </div>
                                    )}
                                </td>
                                <td style={{ ...TD, textAlign: "right", whiteSpace: "nowrap" }}>
                                    <span style={{ display: "inline-flex", gap: 8 }}>
                                        <Button size="sm" onClick={() => onManage(team)}>
                                            {t("pages.agent_teams.manage_team")}
                                        </Button>
                                        <Button size="sm" variant="danger" onClick={() => onDelete(team)}>
                                            {t("pages.agent_teams.delete_team")}
                                        </Button>
                                    </span>
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
