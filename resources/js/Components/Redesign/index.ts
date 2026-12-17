export {
    REDESIGN_TOKENS,
    REDESIGN_TYPE,
    REDESIGN_RADIUS,
    REDESIGN_FONT_STACK,
} from "./tokens";

export {
    formatDate,
    formatDateLong,
    formatTime,
    formatDateTime,
    formatMonthShort,
    formatDateWithTime,
    setRedesignDateLocale,
    setDealDateLocale,
} from "./adapters/dateFormat";
export { initialsFromName } from "./adapters/initials";
export { default as useFloatingMenuPosition } from "./hooks/useFloatingMenuPosition";

export { default as ContactRhythmStrip } from "./ContactRhythmStrip";
export type { RhythmCell } from "./ContactRhythmStrip";
export { default as Button } from "./primitives/Button";
export { default as Badge } from "./primitives/Badge";
export { default as Icon } from "./primitives/Icon";
export { default as Avatar } from "./primitives/Avatar";
export { default as AvatarStack } from "./primitives/AvatarStack";
export type { AvatarStackPerson } from "./primitives/AvatarStack";
export { Modal, ModalField } from "./primitives/Modal";
export { default as ModalShell } from "./primitives/ModalShell";
export { default as Drawer } from "./primitives/Drawer";
export { default as PanelHeader } from "./primitives/PanelHeader";
export { default as ConfirmDialog } from "./primitives/ConfirmDialog";
export { default as Switch } from "./primitives/Switch";
export { default as DateBlock } from "./primitives/DateBlock";
export { default as Segmented } from "./primitives/Segmented";
export type { SegmentedOption } from "./primitives/Segmented";
export { default as SelectCheckbox } from "./primitives/SelectCheckbox";
export { default as ScrollArrow } from "./primitives/ScrollArrow";
export { default as Pagination, PAGE_SIZE_OPTIONS } from "./primitives/Pagination";
export { default as RowActionMenu } from "./primitives/RowActionMenu";
export type { RowAction } from "./primitives/RowActionMenu";
export { default as MenuSelect } from "./primitives/MenuSelect";
export type { MenuOption } from "./primitives/MenuSelect";
export { default as EditableField } from "./primitives/EditableField";
export { default as EditableTitle } from "./primitives/EditableTitle";
export { default as CopyValueButton } from "./primitives/CopyValueButton";
export { default as EmptyState } from "./primitives/EmptyState";
export { default as FileDropzone } from "./primitives/FileDropzone";
export { default as AttachmentFileCard } from "./primitives/AttachmentFileCard";
export { default as CollapsibleGroup } from "./primitives/CollapsibleGroup";
export { default as CompletionDot } from "./primitives/CompletionDot";
export { default as BulkActionBar } from "./primitives/BulkActionBar";
export { default as PriorityBadge } from "./primitives/PriorityBadge";
export { default as AgentPicker } from "./primitives/AgentPicker";
export type { AgentOption } from "./primitives/AgentPicker";
export { default as PeoplePicker } from "./primitives/PeoplePicker";
export type { PersonOption } from "./primitives/PeoplePicker";

export { default as CommissionRuleFields } from "./commission/CommissionRuleFields";
export {
    EMPTY_COMMISSION_RULE,
    isRuleComplete,
    ruleForSave,
    ruleNeedsValue,
} from "./commission/CommissionRuleFields";
export type { CommissionRuleDraft, CommissionRuleType } from "./commission/CommissionRuleFields";

export { default as AssigneeField } from "./fields/AssigneeField";
export { default as MeetingFormFields } from "./meeting/MeetingFormFields";
export * from "./meeting/meetingFormUtils";

export { default as AddTaskModal } from "./modals/AddTaskModal";
export { default as AddNoteModal } from "./modals/AddNoteModal";
export { default as ScheduleMeetingModal } from "./modals/ScheduleMeetingModal";
export { default as EditMeetingModal } from "./modals/EditMeetingModal";
export { default as RescheduleMeetingModal } from "./modals/RescheduleMeetingModal";
export { default as TaskDetailModal } from "./modals/TaskDetailModal";
export { default as NoteDetailModal } from "./modals/NoteDetailModal";
export { default as WorkspaceNotesTab } from "./workspace/WorkspaceNotesTab";
export { default as WorkspaceTabSectionHeader } from "./workspace/WorkspaceTabSectionHeader";
export { buildWorkspaceTaskTabSections } from "./workspace/buildWorkspaceTaskTabSections";
export type {
    WorkspaceTaskTabFilter,
    WorkspaceTaskTabSection,
} from "./workspace/buildWorkspaceTaskTabSections";
export { default as OverviewColumn } from "./workspace/OverviewColumn";
export type {
    OverviewColumnEmptyMeta,
    OverviewColumnProps,
} from "./workspace/OverviewColumn";
export {
    toWorkspaceNotePreview,
    hasNoteScopeAccess,
} from "./adapters/noteAdapter";
export type { WorkspaceNotePreview } from "./adapters/noteAdapter";
/** @deprecated Flag-off fallback only — use MeetingViewModal for viewing meetings. */
export { default as MeetingDetailModal } from "./modals/MeetingDetailModal";
export { default as MeetingViewModal } from "./modals/MeetingViewModal";
export { default as MeetingScheduleModal } from "./modals/MeetingScheduleModal";
export { default as MeetingDetailCompact } from "./modals/MeetingDetailCompact";
/** @deprecated Prefer MeetingScheduleModal — flag-gated orphan schedule entry. */
export { default as OrphanScheduleMeetingDialog } from "./modals/OrphanScheduleMeetingDialog";
export { default as ItineraryModal } from "./modals/ItineraryModal";
export type {
    ItineraryFormInput,
    ItineraryModalLabels,
} from "./modals/ItineraryModal";
export { default as ItineraryOcrScanner } from "./modals/ItineraryOcrScanner";
export { default as useFlightItineraryOcr } from "./hooks/useFlightItineraryOcr";

export { v2HeaderCell, v2BodyCell } from "./table/tableCells";
export { default as TagOverflow } from "./table/TagOverflow";
export { default as RowEditButton } from "./table/RowEditButton";
export { default as RowAgentEdit } from "./table/RowAgentEdit";
export type { RowAgent } from "./table/RowAgentEdit";
export { default as RowPeopleEdit } from "./table/RowPeopleEdit";
export type { RowPerson } from "./table/RowPeopleEdit";
export { showUndoToast, dismissUndoToast } from "./table/undoToast";
