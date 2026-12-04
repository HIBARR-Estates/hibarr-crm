import { type ReactNode, useState } from "react";
import { router } from "@inertiajs/react";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import { useUserDateTime } from "@/Hooks/useUserDateTime";
import Avatar from "@/Components/Redesign/primitives/Avatar";
import Button from "@/Components/Redesign/primitives/Button";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import Icon from "@/Components/Redesign/primitives/Icon";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import { Modal } from "@/Components/Redesign/primitives/Modal";
import { initialsFromName } from "@/Components/Redesign/adapters/initials";
import {
    REDESIGN_RADIUS as R,
    REDESIGN_TOKENS as T,
} from "@/Components/Redesign/tokens";
import {
    getMeetingStatusDisplay,
    toWorkspaceMeetingListItem,
} from "@/Pages/Deals/Redesign/adapters/meetingListAdapter";
import { resolveMeetingDisplayTimezone } from "@/Pages/Meetings/Redesign/adapters/meetingTimeLabel";
import { meetingRecordLink } from "@/Components/Redesign/meeting/meetingRecordLink";
import MeetingLeadBlock from "@/Components/Redesign/meeting/MeetingLeadBlock";
import { meetingAttendees } from "@/Components/Redesign/meeting/meetingAttendees";
import { meetingLeadInfo } from "@/Components/Redesign/meeting/meetingPeople";
import useMeetingAttendanceConfirmationFlag from "@/Hooks/useMeetingAttendanceConfirmationFlag";
import MeetingConfirmationPanel from "@/Components/Redesign/meeting/MeetingConfirmationPanel";
import MeetingCalendarSyncRow from "@/Components/Redesign/meeting/MeetingCalendarSyncRow";
import MeetingLocationPanel from "@/Components/Redesign/meeting/MeetingLocationPanel";
import type { DealFollowup } from "@/Types/api/deal-followup";
import useMeetingUiLabel from "@/Components/Redesign/meeting/useMeetingUiLabel";

type Panel = "info" | "summary" | "confirmation";

interface MeetingDetailCompactProps {
    meeting: DealFollowup;
    canEdit: boolean;
    canDelete: boolean;
    /**
     * Rescheduling separately from editing. Defaults to canEdit.
     * Dashboard / next-action surfaces need them apart (edit needs a deal;
     * reschedule does not).
     */
    canReschedule?: boolean;
    /** Cancelling separately from editing. Defaults to canEdit. */
    canCancel?: boolean;
    userId?: number;
    onClose: () => void;
    onEdit: () => void;
    onDelete: () => void;
    /** Opens the caller's reschedule form (nested or sibling). */
    onReschedule?: () => void;
    onCancelMeeting?: () => void;
    onMarkHeld?: () => void;
    isUpdating?: boolean;
    /**
     * The AI summary, shown under the second tab. Omit to hide the Summary tab
     * (dashboard / next-action callers that do not ship summary content).
     */
    summaryPanel?: ReactNode;
    /** Which tab to open on first paint — e.g. summary pills land on Summary. */
    initialPanel?: Panel;
    onOpenSourceEmail?: () => void;
    openSourceEmailLabel?: string;
    /** Retries a failed automatic meeting link; shown only when the caller passes it. */
    onGenerateLink?: () => void;
    generatingLink?: boolean;
}

/** One icon + label + value line of the details list. */
function InfoRow({
    icon,
    primary,
    secondary,
    action,
}: {
    icon: string;
    primary: ReactNode;
    secondary?: ReactNode;
    action?: ReactNode;
}) {
    return (
        <div
            className="flex items-center gap-3 py-2.5"
            style={{ borderBottom: `1px solid ${T.BORDER_SOFT}` }}
        >
            <span
                aria-hidden="true"
                className="flex h-[30px] w-[30px] shrink-0 items-center justify-center"
                style={{ background: T.SURFACE_2, borderRadius: R.MD }}
            >
                <Icon name={icon} size={15} color={T.TEXT_MUTED} />
            </span>
            <span className="min-w-0 flex-1">
                <span
                    className="block truncate font-semibold height-auto"
                    style={{
                        fontSize: 13.5,
                        color: T.TEXT,
                        lineHeight: "normal",
                    }}
                >
                    {primary}
                </span>
                {secondary && (
                    <span
                        className="mt-px block truncate"
                        style={{ fontSize: 12, color: T.TEXT_MUTED }}
                    >
                        {secondary}
                    </span>
                )}
            </span>
            {action && <span className="shrink-0">{action}</span>}
        </div>
    );
}

/**
 * The compact meeting dialog — the alternative to `MeetingDetailModal`.
 *
 * Same information, arranged as a scannable list of icon/label/value rows
 * rather than stacked panels, so the whole meeting reads at a glance without
 * scrolling. Built entirely from the redesign's own tokens and primitives:
 * the mockup this follows carried its own palette, and a second palette is
 * how a design system stops being one.
 *
 * RSVP state is deliberately absent for everyone but the organiser — the
 * follow-up model records no per-attendee response, and a row of invented
 * "Pending" badges would read as data.
 */
export default function MeetingDetailCompact({
    meeting: meetingProp,
    canEdit,
    canDelete,
    canReschedule,
    canCancel,
    userId,
    onClose,
    onEdit,
    onDelete,
    onReschedule,
    onCancelMeeting,
    onMarkHeld,
    isUpdating = false,
    summaryPanel,
    initialPanel = "info",
    onOpenSourceEmail,
    openSourceEmailLabel,
    onGenerateLink,
    generatingLink = false,
}: MeetingDetailCompactProps) {
    const { td } = useTd();
    const ui = useMeetingUiLabel();
    const { t } = useTranslation();
    const { formatDate, formatDateTime } = useUserDateTime();
    const [panel, setPanel] = useState<Panel>(
        initialPanel === "summary" && summaryPanel ? "summary" : "info",
    );
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [confirmCancel, setConfirmCancel] = useState(false);
    const [showAllAttendees, setShowAllAttendees] = useState(false);
    // Patched locally the moment a confirmation saves, so the tab flips to
    // its read-only state right away rather than waiting on the next reload.
    const [confirmationPatch, setConfirmationPatch] =
        useState<Partial<DealFollowup> | null>(null);
    const meeting = confirmationPatch
        ? { ...meetingProp, ...confirmationPatch }
        : meetingProp;
    const showConfirmationTab = useMeetingAttendanceConfirmationFlag();

    const item = toWorkspaceMeetingListItem(meeting);
    // Host and participants, not the participants alone.
    const attendees = meetingAttendees(meeting);
    const ATTENDEES_COLLAPSED_LIMIT = 4;
    const visibleAttendees = showAllAttendees
        ? attendees
        : attendees.slice(0, ATTENDEES_COLLAPSED_LIMIT);
    const hiddenAttendeeCount = attendees.length - visibleAttendees.length;
    const record = meetingRecordLink(meeting);
    const isActionable =
        (item.isUpcoming || item.isLive) && item.statusLabel === "scheduled";
    const showReschedule = (canReschedule ?? canEdit) && isActionable && !!onReschedule;
    const showCancel = (canCancel ?? canEdit) && isActionable && !!onCancelMeeting;

    return (
        <>
            <Modal
                open
                onClose={onClose}
                closeOnBackdrop
                // ~56% roomier than the original 460px (two rounds of "make
                // it bigger" — 460 → 600 → 720) — enough for the record name,
                // its stage pill and the attendee rows without wrapping.
                maxWidth={720}
                title={td(item.title, { source: "en" })}
                subtitle={
                    <span className="mt-1.5 flex flex-wrap gap-1.5">
                        {(() => {
                            const status = getMeetingStatusDisplay(item);
                            return (
                                <span className={`dr-pill ${status.tone}`}>
                                    <span
                                        aria-hidden="true"
                                        className="rounded-full"
                                        style={{
                                            width: 6,
                                            height: 6,
                                            background: status.dotColor,
                                        }}
                                    />
                                    {ui(status.label)}
                                </span>
                            );
                        })()}
                    </span>
                }
                footer={
                    <>
                        {canDelete && (
                            <Button
                                variant="ghost"
                                style={{ color: T.RED }}
                                onClick={() => setConfirmDelete(true)}
                                disabled={isUpdating}
                            >
                                {t("pages.deals.common.delete")}
                            </Button>
                        )}
                        {showCancel && (
                            <Button
                                variant="ghost"
                                style={{ color: T.RED }}
                                onClick={() => setConfirmCancel(true)}
                                disabled={isUpdating}
                            >
                                {t(
                                    "pages.deals.workspace.meetings.cancel_meeting",
                                )}
                            </Button>
                        )}
                        <span style={{ flex: 1 }} />
                        {onGenerateLink ? (
                            <Button
                                variant="ghost"
                                onClick={onGenerateLink}
                                disabled={isUpdating || generatingLink}
                                loading={generatingLink}
                            >
                                {t("pages.deals.workspace.meetings.generate_link")}
                            </Button>
                        ) : null}
                        {onOpenSourceEmail && openSourceEmailLabel ? (
                            <Button
                                variant="ghost"
                                onClick={onOpenSourceEmail}
                                disabled={isUpdating}
                            >
                                {openSourceEmailLabel}
                            </Button>
                        ) : null}
                        {onMarkHeld &&
                            item.isConcluded &&
                            item.statusLabel !== "completed" && (
                                <Button
                                    variant="ghost"
                                    onClick={onMarkHeld}
                                    disabled={isUpdating}
                                >
                                    {t("pages.meetings.ui.mark_held")}
                                </Button>
                            )}
                        {showReschedule && (
                            <Button
                                variant="ghost"
                                onClick={onReschedule}
                                disabled={isUpdating}
                            >
                                {t(
                                    "pages.deals.workspace.meetings.reschedule",
                                )}
                            </Button>
                        )}
                        {canEdit && (
                            <Button
                                variant="primary"
                                onClick={onEdit}
                                disabled={isUpdating}
                            >
                                {t("pages.deals.common.edit")}
                            </Button>
                        )}
                    </>
                }
            >
                <div className="mb-4">
                    <Segmented<Panel>
                        value={panel}
                        onChange={setPanel}
                        fullWidth
                        variant="raised"
                        ariaLabel={t("pages.meetings.ui.meeting_views")}
                        options={[
                            { value: "info", label: t("pages.meetings.ui.meeting_info") },
                            ...(summaryPanel
                                ? [
                                      {
                                          value: "summary" as const,
                                          label: t("pages.meetings.ui.summary"),
                                      },
                                  ]
                                : []),
                            ...(showConfirmationTab
                                ? [
                                      {
                                          value: "confirmation" as const,
                                          label: t("pages.meetings.ui.meeting_outcome"),
                                      },
                                  ]
                                : []),
                        ]}
                    />
                </div>

                {panel === "confirmation" ? (
                    <MeetingConfirmationPanel
                        meeting={meeting}
                        onSaved={(patch) =>
                            setConfirmationPatch((prev) => ({
                                ...prev,
                                ...patch,
                            }))
                        }
                    />
                ) : panel === "summary" && summaryPanel ? (
                    summaryPanel
                ) : (
                    <>
                        <div
                            className="mb-4"
                            style={{ borderTop: `1px solid ${T.BORDER_SOFT}` }}
                        >
                            {/* The lead is who the meeting is with: first, with
                                how to reach them and the deal under it. */}
                            {meetingLeadInfo(meeting) && (
                                <div
                                    className="pt-2.5"
                                    style={{
                                        borderBottom: `1px solid ${T.BORDER_SOFT}`,
                                    }}
                                >
                                    <MeetingLeadBlock meeting={meeting} />
                                </div>
                            )}

                            {!meetingLeadInfo(meeting) && record && (
                                <InfoRow
                                    icon={
                                        record.type === "deal"
                                            ? "briefcase"
                                            : "user"
                                    }
                                    primary={
                                        record.href ? (
                                            <button
                                                type="button"
                                                className="dr-meeting-record text-left"
                                                onClick={() =>
                                                    record.href &&
                                                    router.visit(record.href)
                                                }
                                            >
                                                {td(record.name)}
                                            </button>
                                        ) : (
                                            td(record.name)
                                        )
                                    }
                                    secondary={
                                        record.type === "deal"
                                            ? t("pages.meetings.ui.deal")
                                            : t("pages.meetings.ui.lead")
                                    }
                                />
                            )}

                            <InfoRow
                                icon="calendar"
                                primary={formatDate(item.startsAt, "-")}
                                secondary={
                                    meeting.created_at
                                        ? `${t("pages.meetings.ui.created")} ${formatDateTime(meeting.created_at)}`
                                        : undefined
                                }
                            />

                            <InfoRow
                                icon="clock"
                                primary={item.timeRangeLabel}
                                secondary={`${item.durationMinutes} ${t(
                                    "pages.deals.workspace.meetings.min_label",
                                )} · ${resolveMeetingDisplayTimezone(meeting.timezone)}`}
                            />

                            <div className="py-2.5" style={{ borderBottom: `1px solid ${T.BORDER_SOFT}` }}>
                                <MeetingLocationPanel
                                    meeting={meeting}
                                    actionable={isActionable}
                                />
                            </div>

                            <MeetingCalendarSyncRow
                                meeting={meeting}
                                userId={userId}
                            />
                        </div>

                        <div className="mb-4">
                            <div
                                className="mb-2.5 flex items-center gap-1.5 font-semibold"
                                style={{ fontSize: 12.5, color: T.TEXT_MUTED }}
                            >
                                <span>
                                    {t(
                                        "pages.deals.workspace.meetings.attendees",
                                    )}
                                </span>
                                <span
                                    style={{
                                        fontWeight: 400,
                                        color: T.TEXT_HINT,
                                    }}
                                >
                                    {attendees.length}
                                </span>
                            </div>

                            {attendees.length === 0 ? (
                                <div
                                    className="italic"
                                    style={{
                                        fontSize: 13,
                                        color: T.TEXT_MUTED,
                                    }}
                                >
                                    {t("pages.deals.common.none")}
                                </div>
                            ) : (
                                <>
                                    <div className="flex flex-col gap-2">
                                        {visibleAttendees.map((person) => (
                                            <div
                                                key={person.id}
                                                className="flex items-center gap-2.5"
                                            >
                                                <Avatar
                                                    type="participant"
                                                    size={28}
                                                    initials={initialsFromName(
                                                        person.name,
                                                    )}
                                                />
                                                <span
                                                    className="flex-1 truncate font-medium"
                                                    style={{ fontSize: 13 }}
                                                >
                                                    {person.name}
                                                </span>
                                                {person.isHost && (
                                                    <span className="dr-pill dr-pill-blue">
                                                        {t("pages.meetings.ui.organizer")}
                                                    </span>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                    {attendees.length >
                                        ATTENDEES_COLLAPSED_LIMIT && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setShowAllAttendees(
                                                    (current) => !current,
                                                )
                                            }
                                            className="mt-2 font-semibold"
                                            style={{
                                                background: "none",
                                                border: "none",
                                                padding: 0,
                                                cursor: "pointer",
                                                fontFamily: "inherit",
                                                fontSize: 12.5,
                                                color: T.BLUE,
                                            }}
                                        >
                                            {showAllAttendees
                                                ? t("pages.meetings.ui.show_fewer")
                                                : `${t("pages.meetings.ui.show")} ${hiddenAttendeeCount} ${t("pages.meetings.ui.more")}`}
                                        </button>
                                    )}
                                </>
                            )}
                        </div>

                        {meeting.remark && (
                            <div>
                                <div
                                    className="mb-2.5 font-semibold"
                                    style={{
                                        fontSize: 12.5,
                                        color: T.TEXT_MUTED,
                                    }}
                                >
                                    {t(
                                        "pages.deals.workspace.meetings.agenda_label",
                                    )}
                                </div>
                                <div
                                    className="whitespace-pre-line"
                                    style={{
                                        fontSize: 13,
                                        lineHeight: 1.55,
                                        color: T.TEXT_MUTED,
                                        background: T.SURFACE_2,
                                        borderRadius: R.LG,
                                        padding: "12px 14px",
                                    }}
                                >
                                    {meeting.remark}
                                </div>
                            </div>
                        )}
                    </>
                )}
            </Modal>

            <ConfirmDialog
                open={confirmDelete}
                title={t("pages.meetings.ui.delete_this_meeting")}
                message={t("pages.meetings.ui.the_meeting_and_its_reminders_are_removed")}
                confirmLabel={t("pages.deals.common.delete")}
                danger
                onConfirm={() => {
                    setConfirmDelete(false);
                    onDelete();
                }}
                onCancel={() => setConfirmDelete(false)}
            />

            <ConfirmDialog
                open={confirmCancel}
                title={t("pages.meetings.ui.cancel_this_meeting")}
                message={t("pages.meetings.ui.the_meeting_is_marked_cancelled_attendees_are")}
                confirmLabel={t(
                    "pages.deals.workspace.meetings.cancel_meeting",
                )}
                danger
                onConfirm={() => {
                    setConfirmCancel(false);
                    onCancelMeeting?.();
                }}
                onCancel={() => setConfirmCancel(false)}
            />
        </>
    );
}
