import { useCallback, useState } from "react";
import axios from "axios";

export type TeamLevel = "hidden" | "view" | "manage";
export const TEAM_ENTITIES = ["leads", "deals", "tasks", "calls", "meetings"] as const;
export type TeamEntity = (typeof TEAM_ENTITIES)[number];

export type TeamLevels = Record<`${TeamEntity}_level`, TeamLevel>;
export type MemberLevels = Record<`${TeamEntity}_level`, TeamLevel | null>;

export interface TeamMember extends MemberLevels {
    id: number;
    user_id: number;
    name: string | null;
    image: string | null;
    role: "lead" | "member";
    notify_team_events: boolean;
}

/** How a team level lands on the members' roles: roles that already see all, roles that can't be widened, roles it changes. */
export type TeamEffectiveness = Record<TeamEntity, { already_all: number; blocked: number; applies: number }>;

export interface AgentTeam extends TeamLevels {
    effectiveness?: TeamEffectiveness;
    id: number;
    name: string;
    has_lead: boolean;
    members_count: number;
    members: TeamMember[];
}

/** Everything the "Add team" modal collects; the server creates team, lead and members in one transaction. */
export type NewTeamPayload = Partial<TeamLevels> & {
    name: string;
    lead_user_id?: number | null;
    member_ids?: number[];
};

const JSON_HEADERS = { Accept: "application/json" };

/** Team CRUD. Each response carries the whole team, which replaces the local copy — no page reload. */
export default function useAgentTeams(initial: AgentTeam[]) {
    const [teams, setTeams] = useState<AgentTeam[]>(initial);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    /** Runs a mutation; resolves true on success so callers know whether to close their modal. */
    const run = useCallback(async (fn: () => Promise<void>): Promise<boolean> => {
        setSaving(true);
        setError(null);
        try {
            await fn();
            return true;
        } catch (e) {
            const message =
                (axios.isAxiosError(e) &&
                    (e.response?.data?.errors
                        ? (Object.values(e.response.data.errors).flat()[0] as string)
                        : e.response?.data?.message)) ||
                (e instanceof Error ? e.message : "error");
            setError(String(message));
            return false;
        } finally {
            setSaving(false);
        }
    }, []);

    const replace = (team: AgentTeam) =>
        setTeams((current) => current.map((t) => (t.id === team.id ? team : t)));

    const clearError = useCallback(() => setError(null), []);

    const createTeam = (payload: NewTeamPayload) =>
        run(async () => {
            const { data } = await axios.post<{ data: AgentTeam }>(route("agent-teams.store"), payload, { headers: JSON_HEADERS });
            setTeams((current) => [...current, data.data].sort((a, b) => a.name.localeCompare(b.name)));
        });

    const updateTeam = (id: number, patch: Partial<TeamLevels> & { name?: string }) =>
        run(async () => {
            const { data } = await axios.put<{ data: AgentTeam }>(route("agent-teams.update", id), patch, { headers: JSON_HEADERS });
            replace(data.data);
        });

    const deleteTeam = (id: number) =>
        run(async () => {
            await axios.delete(route("agent-teams.destroy", id), { headers: JSON_HEADERS });
            setTeams((current) => current.filter((t) => t.id !== id));
        });

    const addMember = (teamId: number, userId: number, role: "lead" | "member" = "member") =>
        run(async () => {
            const { data } = await axios.post<{ data: AgentTeam }>(
                route("agent-teams.members.store", teamId),
                { user_id: userId, role },
                { headers: JSON_HEADERS },
            );
            replace(data.data);
        });

    const updateMember = (teamId: number, memberId: number, patch: Partial<MemberLevels> & { role?: "lead" | "member"; notify_team_events?: boolean }) =>
        run(async () => {
            const { data } = await axios.put<{ data: AgentTeam }>(
                route("agent-teams.members.update", [teamId, memberId]),
                patch,
                { headers: JSON_HEADERS },
            );
            replace(data.data);
        });

    const removeMember = (teamId: number, memberId: number) =>
        run(async () => {
            await axios.delete(route("agent-teams.members.destroy", [teamId, memberId]), { headers: JSON_HEADERS });
            setTeams((current) =>
                current.map((t) => {
                    if (t.id !== teamId) return t;
                    const members = t.members.filter((m) => m.id !== memberId);
                    return { ...t, members, members_count: members.length, has_lead: members.some((m) => m.role === "lead") };
                }),
            );
        });

    return { teams, saving, error, clearError, createTeam, updateTeam, deleteTeam, addMember, updateMember, removeMember };
}
