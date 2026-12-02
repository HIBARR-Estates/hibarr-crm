import { useEffect, useState } from "react";
import axios from "axios";
import Modal from "@/Components/Redesign/primitives/Modal";
import { useTd } from "@/Hooks/useDynamicTranslation";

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

const LABELS: Record<string, string> = {
    admin: "Administrator",
    role_all: "Role permission: all records",
    owner: "Owner of the record",
    added_by: "Added the record",
    agent: "Assigned agent",
    participant: "Participant",
    watcher: "Watcher (view only)",
    relationship_manager: "Relationship manager",
    team_lead: "Team lead of the owner's team (full access)",
    team_member: "Teammate (team visibility setting)",
};

/** Admin-only: lists every way the signed-in user can reach this lead or deal. */
export default function ExplainAccessModal({ open, type, id, onClose }: Props) {
    const { td } = useTd();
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
        <Modal open={open} title={td("Why can I see this?", { source: "en" })} onClose={onClose}>
            {failed ? (
                <p>{td("Could not load access details.", { source: "en" })}</p>
            ) : paths === null ? (
                <p>{td("Loading…", { source: "en" })}</p>
            ) : paths.length === 0 ? (
                <p>{td("No access path found for you on this record.", { source: "en" })}</p>
            ) : (
                <ul style={{ margin: 0, paddingLeft: 18, display: "grid", gap: 6 }}>
                    {paths.map((p) => (
                        <li key={p.path}>
                            {td(LABELS[p.path] ?? p.path, { source: "en" })}
                            {p.detail ? ` (${p.detail})` : ""}
                        </li>
                    ))}
                </ul>
            )}
        </Modal>
    );
}
