import BackButton from "@/Components/Redesign/primitives/BackButton";
import { useState, type ReactNode } from "react";
import dayjs from "dayjs";
import relativeTime from "dayjs/plugin/relativeTime";
import { Deal } from "@/Types/api/deals";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import { useDealPermissions } from "@/Hooks/useDealPermissions";
import useIsAdminRole from "@/Hooks/useIsAdminRole";
import { resolveDealOutcome, isDealValueLocked } from "@/lib/dealOutcome";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import EditableTitle from "@/Components/Redesign/primitives/EditableTitle";
import DeleteDeal from "@/Features/Deals/DeleteDeal";
import { router, usePage } from "@inertiajs/react";
import ExplainAccessModal from "@/Components/Redesign/modals/ExplainAccessModal";
import useDealOutcome, { DealOutcome } from "../../hooks/useDealOutcome";
import useDealOutcomePreview from "../../hooks/useDealOutcomePreview";
import useDealHeaderData from "../../hooks/useDealHeaderData";
import useDealInfoFieldUpdate from "../../hooks/useDealInfoFieldUpdate";
import useDealTeam from "../../hooks/useDealTeam";
import { COMMISSION_TYPE_LABELS } from "@/Features/Mlm/types";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import Avatar from "@/Components/Redesign/primitives/Avatar";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import ClickToCallButton from "@/Components/ClickToCallButton";
import { leadCallPhones } from "@/lib/leadCallPhones";
import type { EmailQuickAction } from "@/Email/types";
import useEmailUnreadCount from "@/Email/hooks/useEmailUnreadCount";
import DealValueBlock from "../primitives/DealValueBlock";
import DealActionsMenu from "./DealActionsMenu";
import DealAgentCard from "./DealAgentCard";
import DealTeamModal from "./DealTeamModal";

dayjs.extend(relativeTime);

interface DealStickyHeaderProps {
    deal: Deal;
    permissions: Record<string, string>;
    employees: any[];
    isRefreshing: boolean;
    onRefresh: () => void;
    onAddNote: () => void;
    onAddTask: () => void;
    onScheduleMeeting: () => void;
    onReplayGuide?: () => void;
    onOpenAnalysis?: () => void;
    isMobileResponsive?: boolean;
    /** Fail-closed Email Quick action (flag + pilot). */
    emailQuickAction?: EmailQuickAction | null;
    onEmail?: () => void;
    /**
     * Shown inside another page (the agent workspace's contact page), which
     * has its own back navigation and Call button and updates in place: no
     * Back, Call or Refresh here.
     */
    embedded?: boolean;
}

export default function DealStickyHeader({
    deal,
    permissions,
    employees,
    isRefreshing,
    onRefresh,
    onAddNote,
    onAddTask,
    onScheduleMeeting,
    onReplayGuide,
    onOpenAnalysis,
    isMobileResponsive = false,
    emailQuickAction = null,
    onEmail,
    embedded = false,
}: DealStickyHeaderProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    const { unread: emailUnread, available: emailUnreadAvailable } =
        useEmailUnreadCount({
            enabled: emailQuickAction != null,
            pollingInterval: 60_000,
        });
    const { default_currency_symbol: currencySymbol = "" } = usePage()
        .props as any;
    const header = useDealHeaderData(deal);
    const team = useDealTeam(deal);
    const dealPermissions = useDealPermissions(deal);
    const { handleFieldUpdate } = useDealInfoFieldUpdate();
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [explainOpen, setExplainOpen] = useState(false);
    const isAdmin = useIsAdminRole();
    const dealOutcome = useDealOutcome(deal);
    const [pendingOutcome, setPendingOutcome] = useState<{
        value: DealOutcome;
    } | null>(null);

    const outcome = resolveDealOutcome(deal);
    // Only the explicit is_locked flag locks a deal — a won deal is not
    // locked on its own (see Deal::isLocked()); commission_locked only
    // protects the value, gated separately below on DealValueBlock.
    const isLocked = !!deal.is_locked;

    // Leaving 'won' reverts commissions — fetch the real numbers only while
    // that specific confirmation is open, so the dialog can show them
    // instead of generic "commissions will be reverted" copy.
    const leavingWon =
        pendingOutcome !== null &&
        pendingOutcome.value !== "won" &&
        outcome === "won";
    const { preview, isLoading: previewLoading } = useDealOutcomePreview(
        deal.id,
        leavingWon,
    );
    const callPhones = leadCallPhones(deal.contact);
    const createdRel = deal.created_at ? dayjs(deal.created_at).fromNow() : "--";
    const updatedRel = deal.updated_at ? dayjs(deal.updated_at).fromNow() : "--";

    const money = (amount: number) =>
        `${currencySymbol}${amount.toLocaleString(undefined, {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        })}`;

    // Leaving 'won' with real numbers attached, once the preview has loaded —
    // falls back to the generic copy while loading or if nothing comes back.
    const revertMessage = (): ReactNode => {
        const generic = t("pages.deals.header.outcome.confirm_revert");
        if (!leavingWon || previewLoading || !preview?.currently_won) {
            return generic;
        }

        const pending = preview.pending_commissions;
        const paid = preview.paid_commissions;

        if (!pending?.count && !paid?.count) {
            return t("pages.deals.header.outcome.confirm_revert_none");
        }

        return (
            <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                {!!pending?.count && (
                    <div>
                        {t("pages.deals.header.outcome.confirm_revert_pending", {
                            count: pending.count,
                            amount: money(pending.total_amount),
                        })}
                        <ul style={{ margin: "4px 0 0", paddingLeft: 18 }}>
                            {pending.legs.map((leg, index) => (
                                <li key={index}>
                                    {leg.agent_name} —{" "}
                                    {COMMISSION_TYPE_LABELS[
                                        leg.type as keyof typeof COMMISSION_TYPE_LABELS
                                    ] ?? leg.type}
                                    : {money(leg.amount)}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {!!paid?.count && (
                    <div>
                        {t("pages.deals.header.outcome.confirm_revert_paid", {
                            count: paid.count,
                            amount: money(paid.total_amount),
                        })}
                    </div>
                )}
                <div>{t("pages.deals.header.outcome.confirm_revert_metrics")}</div>
            </div>
        );
    };

    return (
        <div data-tour="deal-sticky-header">
            {isLocked && (
                <div
                    role="alert"
                    className="mb-4 w-full flex items-center gap-2.5 rounded-[10px] px-3.5 py-2.5 text-[13px] font-medium"
                    style={{
                        background: T.AMBER_BANNER,
                        border: "1px solid var(--dr-amber-border)",
                        color: T.AMBER,
                    }}
                >
                    <Icon name="info" size={15} />
                    {t("pages.deals.locked_message")}
                </div>
            )}

            <div className="">
                <div className="flex flex-wrap items-start justify-between gap-6">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            {!embedded && (
                                <BackButton fallbackHref={route("deals.index")} />
                            )}
                            <EditableTitle
                                value={deal.name ?? ""}
                                canEdit={dealPermissions.canEdit}
                                ariaLabel={t("pages.deals.info.fields.deal_name")}
                                onSave={(next) => handleFieldUpdate("name", next)}
                            />
                            {outcome && (
                                <span
                                    className={`dr-pill ${
                                        outcome === "won"
                                            ? "dr-pill-green"
                                            : "dr-pill-red"
                                    }`}
                                >
                                    {outcome === "won"
                                        ? t("pages.deals.header.won")
                                        : t("pages.deals.header.lost")}
                                </span>
                            )}
                            {isLocked && (
                                <span className="dr-pill dr-pill-amber">
                                    {t("pages.deals.header.locked")}
                                </span>
                            )}
                            {!embedded && callPhones.length > 0 && (
                                <ClickToCallButton
                                    phone={callPhones[0].phone}
                                    phones={callPhones}
                                    entity={{ type: "deal", id: deal.id }}
                                    variant="link"
                                    className="dr-btn dr-btn-sm dr-btn-ghost"
                                    title={t("pages.telephony.call")}
                                    ariaLabel={t("pages.telephony.call")}
                                    dataAction="call"
                                >
                                    <Icon name="phone" size={14} />
                                    {t("pages.telephony.call")}
                                </ClickToCallButton>
                            )}
                            {emailQuickAction != null && onEmail && (
                                <Button
                                    variant="primary"
                                    size="sm"
                                    icon={
                                        <span className="relative inline-flex">
                                            <Icon name="mail" size={14} />
                                            {emailUnreadAvailable &&
                                            emailUnread > 0 ? (
                                                <span
                                                    className="absolute -right-1.5 -top-1.5 h-2 w-2 rounded-full bg-dr-red"
                                                    aria-hidden="true"
                                                    data-tour="deal-email-unread-dot"
                                                />
                                            ) : null}
                                        </span>
                                    }
                                    onClick={onEmail}
                                    title={t("pages.email.communication.title")}
                                    aria-label={
                                        emailUnreadAvailable && emailUnread > 0
                                            ? t(
                                                  "pages.email.indicator.unread_aria",
                                              ).replace(
                                                  "{{count}}",
                                                  String(emailUnread),
                                              )
                                            : t(
                                                  "pages.email.communication.title",
                                              )
                                    }
                                    data-tour="deal-email-action"
                                    data-action="email"
                                    data-email-unread={
                                        emailUnreadAvailable
                                            ? emailUnread
                                            : undefined
                                    }
                                >
                                    {t("pages.email.communication.open")}
                                </Button>
                            )}
                            <DealActionsMenu
                                onAddNote={onAddNote}
                                onAddTask={onAddTask}
                                onScheduleMeeting={onScheduleMeeting}
                                onDelete={() => setDeleteOpen(true)}
                                onReplayGuide={onReplayGuide}
                                canDelete={dealPermissions.canDelete}
                                canAddNote={
                                    !dealPermissions.isWatcherOnly &&
                                    (permissions.add_deal_note === "all" ||
                                        permissions.add_deal_note === "added" ||
                                        permissions.add_deal_note === "both")
                                }
                                canAddTask={
                                    !dealPermissions.isWatcherOnly &&
                                    (permissions.add_tasks === "all" ||
                                        permissions.add_tasks === "added" ||
                                        permissions.add_tasks === "both")
                                }
                                canScheduleMeeting={
                                    !dealPermissions.isWatcherOnly &&
                                    (permissions.add_lead_follow_up === "all" ||
                                        permissions.add_lead_follow_up ===
                                            "added")
                                }
                                onSetOutcome={
                                    isAdmin
                                        ? (value) =>
                                              setPendingOutcome({ value })
                                        : undefined
                                }
                                currentOutcome={outcome}
                                onExplainAccess={
                                    isAdmin ? () => setExplainOpen(true) : undefined
                                }
                            />
                            {isAdmin && (
                                <ExplainAccessModal
                                    open={explainOpen}
                                    type="deal"
                                    id={deal.id}
                                    onClose={() => setExplainOpen(false)}
                                />
                            )}
                            {onOpenAnalysis && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={onOpenAnalysis}
                                >
                                    {deal.analysis_status === "completed"
                                        ? td("View Analysis", { source: "en" })
                                        : td("Open Analysis", { source: "en" })}
                                </Button>
                            )}
                            {!embedded && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={onRefresh}
                                    disabled={isRefreshing}
                                >
                                    {isRefreshing
                                        ? t("pages.deals.common.refreshing")
                                        : t("pages.deals.common.refresh")}
                                </Button>
                            )}
                        </div>

                        <div className="mt-1 text-xs text-dr-text-muted">
                            {t("pages.deals.header.created_label")} {createdRel} ·{" "}
                            {t("pages.deals.header.updated_label")} {updatedRel}
                        </div>

                        <div className="mt-2 flex flex-wrap items-center gap-2">
                            <span className="text-xs text-dr-text-muted">
                                {t("pages.deals.header.participants_label")}
                            </span>
                            {team.participants.length === 0 && (
                                <span className="text-xs italic text-dr-text-muted">
                                    {t("pages.deals.common.none")}
                                </span>
                            )}
                            {team.participants.map((participant) => (
                                <span
                                    key={participant.id}
                                    className="inline-flex items-center gap-1.5 rounded-full border border-dr-border bg-white py-[3px] pl-1 pr-2.5"
                                >
                                    <Avatar
                                        type="participant"
                                        size={20}
                                        initials={participant.initials}
                                    />
                                    <span className="text-xs font-medium">
                                        {participant.name}
                                    </span>
                                </span>
                            ))}
                            <span className="ml-1 text-xs text-dr-text-muted">
                                {t("pages.deals.header.watchers_label")}
                            </span>
                            {team.watchers.length === 0 && (
                                <span className="text-xs italic text-dr-text-muted">
                                    {t("pages.deals.common.none")}
                                </span>
                            )}
                            {team.watchers.map((watcher) => (
                                <span
                                    key={watcher.id}
                                    className="inline-flex items-center gap-1.5 rounded-full border border-dr-border bg-white py-[3px] pl-1 pr-2.5"
                                >
                                    <Avatar
                                        type="watcher"
                                        size={20}
                                        initials={watcher.initials}
                                    />
                                    <span className="text-xs font-medium text-dr-text-muted">
                                        {watcher.name}
                                    </span>
                                </span>
                            ))}
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => team.setTeamModalOpen(true)}
                            >
                                {t(
                                    dealPermissions.isWatcherOnly
                                        ? "pages.deals.header.view_team"
                                        : "pages.deals.header.manage_team",
                                )}
                            </Button>
                        </div>
                    </div>

                    <div
                        className={`flex items-start gap-[18px] ${
                            isMobileResponsive ? "flex-wrap" : ""
                        }`}
                    >
                        <div data-tour="deal-value">
                            <DealValueBlock
                                deal={deal}
                                canEdit={
                                    dealPermissions.canEdit &&
                                    !isDealValueLocked(deal)
                                }
                            />
                        </div>
                        {deal.close_date && (
                            <div className="flex flex-col items-start">
                                <span className="text-xs text-dr-text-muted">
                                    {t("pages.deals.info.fields.close_date")}
                                </span>
                                <span className="text-sm font-semibold text-dr-text">
                                    {header.closeDate}
                                </span>
                            </div>
                        )}
                        <DealAgentCard
                            dealId={deal.id}
                            agent={team.agent}
                            canEdit={
                                dealPermissions.canEdit &&
                                !isDealValueLocked(deal)
                            }
                        />
                    </div>
                </div>
            </div>

            <DealTeamModal
                open={team.teamModalOpen}
                onClose={() => team.setTeamModalOpen(false)}
                dealId={deal.id}
                agent={team.agent}
                participants={team.participants}
                watchers={team.watchers}
                employees={employees ?? []}
                canEdit={dealPermissions.canEdit}
                canEditAgent={
                    dealPermissions.canEdit && !isDealValueLocked(deal)
                }
            />

            <DeleteDeal
                open={deleteOpen}
                onClose={() => setDeleteOpen(false)}
                deal={deal}
                handleSuccessCallback={() => router.visit(route("deals.index"))}
            />

            {/*
             * The warning changes with the transition, because the consequences do:
             * marking won queues payouts, leaving won reverses them, and everything
             * else is just a field change. A single generic "are you sure?" would
             * hide the one case that moves money.
             */}
            <ConfirmDialog
                open={pendingOutcome !== null}
                danger={outcome === "won" || pendingOutcome?.value === "won"}
                confirmLoading={dealOutcome.saving}
                title={t(
                    pendingOutcome?.value === "won"
                        ? "pages.deals.header.outcome.confirm_won_title"
                        : pendingOutcome?.value === "lost"
                          ? "pages.deals.header.outcome.confirm_lost_title"
                          : "pages.deals.header.outcome.confirm_clear_title",
                )}
                message={
                    pendingOutcome?.value === "won"
                        ? t("pages.deals.header.outcome.confirm_won")
                        : outcome === "won"
                          ? revertMessage()
                          : t("pages.deals.header.outcome.confirm_simple")
                }
                confirmLabel={t("pages.deals.header.outcome.confirm_button")}
                onCancel={() => setPendingOutcome(null)}
                onConfirm={async () => {
                    if (!pendingOutcome) return;
                    await dealOutcome.setOutcome(pendingOutcome.value);
                    setPendingOutcome(null);
                }}
            />
        </div>
    );
}
