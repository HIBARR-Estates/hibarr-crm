import Segmented from "@/Components/Redesign/primitives/Segmented";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { TEAM_ENTITIES, type TeamEffectiveness, type TeamEntity, type TeamLevel, type TeamLevels } from "../useAgentTeams";

export const ENTITY_KEY: Record<TeamEntity, string> = {
    leads: "pages.agent_teams.ent_leads",
    deals: "pages.agent_teams.ent_deals",
    tasks: "pages.agent_teams.ent_tasks",
    calls: "pages.agent_teams.ent_calls",
    meetings: "pages.agent_teams.ent_meetings",
};

export const DEFAULT_LEVELS: TeamLevels = {
    leads_level: "hidden",
    deals_level: "hidden",
    tasks_level: "hidden",
    calls_level: "hidden",
    meetings_level: "hidden",
};

interface Props {
    levels: TeamLevels;
    onChange: (entity: TeamEntity, level: TeamLevel) => void;
    ariaPrefix: string;
    /** Per-entity reach of the level on the members' roles (existing teams only). */
    effectiveness?: TeamEffectiveness;
}

/** The five "what members see of each other" rows, shared by the create and manage modals. */
export default function TeamLevelsEditor({ levels, onChange, ariaPrefix, effectiveness }: Props) {
    const { t } = useTranslation();
    const options: Array<{ value: TeamLevel; label: string }> = [
        { value: "hidden", label: t("pages.agent_teams.level_hidden") },
        { value: "view", label: t("pages.agent_teams.level_view") },
        { value: "manage", label: t("pages.agent_teams.level_manage") },
    ];

    return (
        <div style={{ display: "grid", gap: 10 }}>
            {TEAM_ENTITIES.map((entity) => {
                const reach = effectiveness?.[entity];
                const showReach = reach && levels[`${entity}_level`] !== "hidden";
                return (
                    <div key={entity}>
                        <div style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
                            <span style={{ width: 84, fontSize: 13, color: T.TEXT }}>{t(ENTITY_KEY[entity])}</span>
                            <Segmented
                                value={levels[`${entity}_level`]}
                                options={options}
                                onChange={(level) => onChange(entity, level)}
                                variant="raised"
                                ariaLabel={`${ariaPrefix} ${entity}`}
                            />
                            {entity === "calls" ? (
                                <span style={{ fontSize: 11.5, color: T.TEXT_HINT }}>{t("pages.agent_teams.calls_note")}</span>
                            ) : null}
                        </div>
                        {showReach && reach.already_all > 0 ? (
                            <div style={{ marginLeft: 96, fontSize: 11.5, color: T.TEXT_HINT }}>
                                {t("pages.agent_teams.effect_already_all", { count: reach.already_all })}
                            </div>
                        ) : null}
                        {showReach && reach.blocked > 0 ? (
                            <div style={{ marginLeft: 96, fontSize: 11.5, color: T.AMBER_TEXT }}>
                                {t("pages.agent_teams.effect_blocked", { count: reach.blocked })}
                            </div>
                        ) : null}
                    </div>
                );
            })}
        </div>
    );
}
