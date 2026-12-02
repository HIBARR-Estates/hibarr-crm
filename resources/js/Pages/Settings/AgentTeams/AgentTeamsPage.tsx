import { useMemo, useState, type ReactNode } from "react";
import DashboardLayout from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import "@/Components/Redesign/redesign.css";
import Button from "@/Components/Redesign/primitives/Button";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import EmptyState from "@/Components/Redesign/primitives/EmptyState";
import { type PersonOption } from "@/Components/Redesign/primitives/PeoplePicker";
import { REDESIGN_FONT_STACK, REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import TeamModal from "./components/TeamModal";
import TeamsTable from "./components/TeamsTable";
import useAgentTeams, { type AgentTeam } from "./useAgentTeams";

interface PageProps {
    pageTitle: string;
    teams: AgentTeam[];
    users: PersonOption[];
}

/** `create` opens an empty modal; a number opens that team in the manage modal. */
type ModalState = "create" | number | null;

/**
 * Settings -> Agent teams. A team lead always sees and edits every member's
 * records. Members see teammates' records only where the team (or the member's
 * own override) says View or Manage. Team access never overrides a role's own
 * permission. Teams are listed in a table; creating and managing happen in a modal.
 */
export default function AgentTeamsPage({ pageTitle, teams: initialTeams, users }: PageProps) {
    const { t } = useTranslation();
    const api = useAgentTeams(initialTeams);
    const [modal, setModal] = useState<ModalState>(null);
    const [deleting, setDeleting] = useState<AgentTeam | null>(null);

    const takenUserIds = useMemo(() => new Set(api.teams.flatMap((team) => team.members.map((m) => m.user_id))), [api.teams]);
    const managed = typeof modal === "number" ? (api.teams.find((team) => team.id === modal) ?? null) : null;

    return (
        <PageLayout
            title={pageTitle}
            breadcrumbs={[{ name: t("app.menu.settings"), url: route("settings-overview.index") }, { name: pageTitle }]}
        >
            <div style={{ maxWidth: 980, margin: "0 auto", fontFamily: REDESIGN_FONT_STACK, display: "grid", gap: 16 }}>
                <div style={{ display: "flex", alignItems: "flex-start", gap: 16, flexWrap: "wrap" }}>
                    <p style={{ color: T.TEXT_MUTED, fontSize: 13, margin: 0, flex: "1 1 360px" }}>{t("pages.agent_teams.intro")}</p>
                    <Button variant="primary" onClick={() => { api.clearError(); setModal("create"); }}>
                        {t("pages.agent_teams.add_team")}
                    </Button>
                </div>

                {api.teams.length === 0 ? (
                    <EmptyState icon="users" title={t("pages.agent_teams.empty_title")} description={t("pages.agent_teams.empty_description")} />
                ) : (
                    <TeamsTable
                        teams={api.teams}
                        onManage={(team) => { api.clearError(); setModal(team.id); }}
                        onDelete={setDeleting}
                    />
                )}
            </div>

            {modal === "create" || managed ? (
                <TeamModal
                    key={managed?.id ?? "create"}
                    team={managed}
                    users={users}
                    takenUserIds={takenUserIds}
                    api={api}
                    onClose={() => setModal(null)}
                />
            ) : null}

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
