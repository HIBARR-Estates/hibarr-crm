import { useEffect, useState } from "react";
import axios from "axios";
import { Modal } from "@/Components/Redesign/primitives/Modal";
import useTranslation from "@/Hooks/useTranslation";

interface Path {
    path: string;
    detail?: string;
}

interface Props {
    open: boolean;
    type: "lead" | "deal";
    id: number;
    onClose: () => void;
}

const KNOWN_PATHS = [
    "admin",
    "role_all",
    "owner",
    "added_by",
    "agent",
    "participant",
    "watcher",
    "relationship_manager",
    "team_lead",
    "team_member",
];

/** Admin-only: lists every way the signed-in user can reach this lead or deal. */
export default function ExplainAccessModal({ open, type, id, onClose }: Props) {
    const { t } = useTranslation();
    const [paths, setPaths] = useState<Path[] | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        if (!open) return;
        setPaths(null);
        setFailed(false);
        axios
            .get<{ data: { paths: Path[] } }>(route("visibility.explain"), {
                params: { type, id },
                headers: { Accept: "application/json" },
            })
            .then((response) => setPaths(response.data.data.paths))
            .catch(() => setFailed(true));
    }, [open, type, id]);

    return (
        <Modal open={open} title={t("pages.agent_teams.x_title")} onClose={onClose}>
            {failed ? (
                <p>{t("pages.agent_teams.x_failed")}</p>
            ) : paths === null ? (
                <p>{t("pages.agent_teams.x_loading")}</p>
            ) : paths.length === 0 ? (
                <p>{t("pages.agent_teams.x_none")}</p>
            ) : (
                <ul style={{ margin: 0, paddingLeft: 18, display: "grid", gap: 6 }}>
                    {paths.map((p) => (
                        <li key={p.path}>
                            {KNOWN_PATHS.includes(p.path) ? t(`pages.agent_teams.p_${p.path}`) : p.path}
                            {p.detail ? ` (${p.detail})` : ""}
                        </li>
                    ))}
                </ul>
            )}
        </Modal>
    );
}
