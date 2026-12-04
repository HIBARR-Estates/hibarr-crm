import { router } from "@inertiajs/react";
import useTranslation from "@/Hooks/useTranslation";
import { useWhatsNewSummary } from "@/Components/WhatsNew/whatsNewSummary";
import Icon from "../primitives/Icon";

/**
 * What's New in the agent workspace header, beside the bell. Shows how many
 * features the user hasn't opened yet; hidden while crm.whats-new is off.
 */
export default function AgentWhatsNewButton() {
    const { t } = useTranslation();
    const summary = useWhatsNewSummary();

    if (!summary) return null;

    const count = summary.unseenCount;
    const isNew = summary.navBadges.includes("whats-new");
    const label =
        count > 0
            ? `${t("whats_new.menu.label")} (${t("whats_new.menu.unseen_count", { count })})`
            : t("whats_new.menu.label");

    return (
        <div className="agent-ws__bell">
            <a
                href={summary.url}
                className={`agent-bell__button agent-whats-new${count > 0 ? " agent-whats-new--unseen" : ""}`}
                aria-label={label}
                title={label}
                onClick={(event) => {
                    if (event.metaKey || event.ctrlKey || event.shiftKey) return;
                    event.preventDefault();
                    router.visit(summary.url);
                }}
            >
                <Icon name="spark" size={18} />
                {count > 0 ? (
                    <span className="agent-bell__badge agent-whats-new__badge">
                        {count > 99 ? "99+" : count}
                    </span>
                ) : isNew ? (
                    <span className="agent-whats-new__dot" aria-hidden="true" />
                ) : null}
            </a>
        </div>
    );
}
