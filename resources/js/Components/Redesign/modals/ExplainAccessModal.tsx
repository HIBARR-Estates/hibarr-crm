import { useEffect, useState } from "react";
import axios from "axios";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import { Modal } from "@/Components/Redesign/primitives/Modal";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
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

    const heading = (
        <div
            style={{
                display: "flex",
                alignItems: "center",
                gap: 8,
                marginBottom: 10,
                fontSize: 12,
                fontWeight: 700,
                textTransform: "uppercase",
                letterSpacing: "0.05em",
                color: T.TEXT_MUTED,
            }}
        >
            {t("pages.agent_teams.x_paths_heading")}
            {paths && paths.length > 0 ? <Badge variant="blue">{paths.length}</Badge> : null}
        </div>
    );

    return (
        <Modal
            open={open}
            title={t("pages.agent_teams.x_title")}
            subtitle={t(type === "lead" ? "pages.agent_teams.x_subtitle_lead" : "pages.agent_teams.x_subtitle_deal")}
            onClose={onClose}
            closeOnBackdrop
            maxWidth={480}
            footer={<Button onClick={onClose}>{t("pages.agent_teams.close")}</Button>}
        >
            {failed ? (
                <div role="alert" style={{ color: T.RED, fontSize: 13 }}>
                    {t("pages.agent_teams.x_failed")}
                </div>
            ) : paths === null ? (
                <div style={{ color: T.TEXT_MUTED, fontSize: 13 }}>{t("pages.agent_teams.x_loading")}</div>
            ) : paths.length === 0 ? (
                <div
                    style={{
                        padding: "18px 16px",
                        textAlign: "center",
                        fontSize: 13,
                        color: T.TEXT_MUTED,
                        background: T.SURFACE_2,
                        border: `1px dashed ${T.BORDER}`,
                        borderRadius: 10,
                    }}
                >
                    {t("pages.agent_teams.x_none")}
                </div>
            ) : (
                <>
                    {heading}
                    <ul
                        style={{
                            listStyle: "none",
                            margin: 0,
                            padding: 0,
                            border: `1px solid ${T.BORDER}`,
                            borderRadius: 10,
                            overflow: "hidden",
                            background: T.WHITE,
                        }}
                    >
                        {paths.map((p, index) => (
                            <li
                                key={p.path}
                                style={{
                                    display: "flex",
                                    alignItems: "center",
                                    gap: 10,
                                    padding: "11px 14px",
                                    fontSize: 13.5,
                                    color: T.TEXT,
                                    borderTop: index === 0 ? "none" : `1px solid ${T.BORDER_SOFT}`,
                                }}
                            >
                                <span style={{ color: T.GREEN, display: "inline-flex" }}>
                                    <Icon name="check" size={15} />
                                </span>
                                <span style={{ flex: 1, minWidth: 0 }}>
                                    {KNOWN_PATHS.includes(p.path) ? t(`pages.agent_teams.p_${p.path}`) : p.path}
                                </span>
                                {p.detail ? (
                                    <span style={{ fontSize: 12, color: T.TEXT_HINT, whiteSpace: "nowrap" }}>{p.detail}</span>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Modal>
    );
}
