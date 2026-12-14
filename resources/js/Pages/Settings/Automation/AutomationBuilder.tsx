import { useMemo, useRef, useState } from "react";
import { Select } from "antd";
import { PlusOutlined } from "@ant-design/icons";
import Button from "@/Components/Redesign/primitives/Button";
import Switch from "@/Components/Redesign/primitives/Switch";
import Segmented from "@/Components/Redesign/primitives/Segmented";
import Icon from "@/Components/Redesign/primitives/Icon";
import SearchableSelect from "@/Components/Redesign/primitives/SearchableSelect";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { Automation, ConditionLogic, DealAutomationAction, DealAutomationCondition, SubjectType, TriggerKey } from "./types";
import { actionTypeIcon, actionTypeName, actionTypeDescription, triggerLabel, triggerExplanation, TRIGGER_SUBJECT } from "./shared";
import { resolveSampleTags } from "./adapters/emailPreview";
import { channelOptions } from "./config/entryFields";
import { conditionFieldGroups, conditionValueOptions, DEAL_SETTABLE_FIELDS, fieldValueOptions, fieldValueType, LEAD_MULTI_VALUE_FIELDS, leadSetFieldValueOptions, parseIdList, mergeTagGroups, operatorsForFieldType, parseUtmField, utmFieldKey, UtmTouchMode } from "./config/builderFields";
import { serializeAction } from "./config/actionFields";
import useUtmValueOptions from "./hooks/useUtmValueOptions";
import { useAutomationWorkspace } from "./context/AutomationWorkspaceContext";
import useAutomationMutations from "./hooks/useAutomationMutations";
import TagPickerButton from "./components/TagPickerButton";
import UnconnectedTagsWarning from "./components/UnconnectedTagsWarning";
import DealAdjustmentValueInput from "./components/DealAdjustmentValueInput";

interface AutomationBuilderProps {
    automation?: Automation;
    onBack: () => void;
}

function newAction(subjectType: SubjectType): DealAutomationAction {
    return {
        action_type: subjectType === "deal" ? "stage_transition" : "set_field_value",
        target_stage_id: null,
        target_pipeline_id: null,
        forward_only: true,
        field_name: null,
        field_value: null,
        email_template_id: null,
        recipient_types: ["client"],
        recipient_user_ids: null,
        recipient_emails: null,
        title: null,
        content: null,
        assignee_type: "lead_owner",
        assignee_user_id: null,
        assigner_type: "lead_owner",
        assigner_user_id: null,
        due_date_delta_value: null,
        due_date_delta_unit: "days",
        due_time: null,
        meta_event_name: null,
        meta_event_value: null,
        meta_event_value_source: null,
        wait_duration_value: null,
        wait_duration_unit: "minutes",
        assign_strategy: "specific_user",
        assign_user_id: null,
        assign_pool_id: null,
        assign_when_owned: "skip",
        assign_notify: false,
        assign_can_see_commission: false,
    };
}

/** The server keeps assign_lead_owner's config in `payload`; the editor works on flat fields. */
function hydrateAction(action: DealAutomationAction): DealAutomationAction {
    if (action.action_type === "assign_relationship_manager" && action.payload) {
        return {
            ...action,
            assign_user_id: action.payload.user_id ?? null,
            assign_can_see_commission: !!action.payload.can_see_commission,
        };
    }
    if (action.action_type !== "assign_lead_owner" || !action.payload) return action;
    return {
        ...action,
        assign_strategy: action.payload.strategy ?? "specific_user",
        assign_user_id: action.payload.user_id ?? null,
        assign_pool_id: action.payload.pool_id ?? null,
        assign_when_owned: action.payload.when_owned ?? "skip",
        assign_notify: !!action.payload.notify,
    };
}

function newCondition(): DealAutomationCondition {
    return { field: "", operator: "=", value: "" };
}

function userLabel(u: { id: number; name?: string; first_name?: string; last_name?: string }): string {
    return u.name || [u.first_name, u.last_name].filter(Boolean).join(" ") || `#${u.id}`;
}

const NOVA_ALLOWED_DOMAIN = "hibarr.de";
/** Matches the server caps in DealAutomationController (title max:255, Nova content 5000). */
const NOVA_TITLE_MAX = 255;
const NOVA_MESSAGE_MAX = 5000;

/**
 * Length in Unicode code points — what the server's mb_strlen / max rules count.
 * String#length and the maxLength attribute count UTF-16 units, so an emoji
 * would count twice and block content the server accepts.
 */
function codePointLength(text: string | null | undefined): number {
    return Array.from(text ?? "").length;
}

/**
 * Apply an edit from `prev` to `next` within `max` code points. Only the newly
 * inserted text is trimmed to the space left, so typing or pasting into the middle
 * of a full field never deletes the text after the cursor. An edit that doesn't
 * grow the field (a deletion, or a value already over the limit being shortened)
 * passes through unchanged.
 */
function limitInsertion(prev: string, next: string, max: number): string {
    const before = Array.from(prev);
    const after = Array.from(next);
    if (after.length <= max || after.length <= before.length) return next;

    let start = 0;
    while (start < before.length && before[start] === after[start]) start++;
    let end = 0;
    while (
        end < before.length - start &&
        end < after.length - start &&
        before[before.length - 1 - end] === after[after.length - 1 - end]
    ) {
        end++;
    }

    const removed = before.length - start - end;
    const room = max - (before.length - removed);
    if (room <= 0) return prev;

    const inserted = after.slice(start, after.length - end).slice(0, room);
    return [...after.slice(0, start), ...inserted, ...after.slice(after.length - end)].join("");
}
const BASIC_EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

function isHibarrEmail(email?: string | null): boolean {
    if (!email) return false;
    const cleaned = email.trim().toLowerCase();
    if (!BASIC_EMAIL_RE.test(cleaned)) return false;
    const at = cleaned.lastIndexOf("@");
    return at > 0 && cleaned.slice(at + 1) === NOVA_ALLOWED_DOMAIN;
}

function invalidNovaEmailTokens(raw?: string | null): string[] {
    if (!raw || !raw.trim()) return [];
    return raw
        .split(/[,;\r\n]+/)
        .map((token) => token.trim())
        .filter((token) => token.length > 0 && !isHibarrEmail(token));
}

function Connector() {
    return (
        <div className="flex flex-col items-center py-2">
            <div style={{ width: 2, height: 22, background: "#d5dbe4" }} />
        </div>
    );
}

const fieldLabelStyle = { fontSize: 12, fontWeight: 600, color: T.TEXT_MUTED, display: "block", marginBottom: 5 } as const;

export default function AutomationBuilder({ automation, onBack }: AutomationBuilderProps) {
    const { t } = useTranslation();
    const { td } = useTd();
    const { catalog, templates, metaEvents, automations } = useAutomationWorkspace();
    const { createAutomation, updateAutomation, isSaving } = useAutomationMutations();

    const [name, setName] = useState(automation?.name ?? t("app.automation.untitledAutomation"));
    const [category, setCategory] = useState<string>(automation?.category ?? "");
    const [subjectType, setSubjectType] = useState<SubjectType>(automation?.subject_type ?? "deal");
    const [pipelineId, setPipelineId] = useState<number | null>(automation?.pipeline_id ?? null);
    const [trigger, setTrigger] = useState<TriggerKey | null>(automation?.trigger ?? null);
    const [dateField, setDateField] = useState<string | null>(automation?.date_field ?? null);
    const [dateRecurrence, setDateRecurrence] = useState<"yearly" | "once" | null>(automation?.date_recurrence ?? null);
    const [meetingTypeIds, setMeetingTypeIds] = useState<number[]>(automation?.meeting_type_ids ?? []);
    const [entryChannelUuids, setEntryChannelUuids] = useState<string[]>(automation?.entry_channel_uuids ?? []);
    const [entryIncludeDescendants, setEntryIncludeDescendants] = useState<boolean>(automation?.entry_channel_include_descendants ?? true);
    const [waitMode, setWaitMode] = useState<"immediate" | "wait">(automation?.wait_duration_value ? "wait" : "immediate");
    const [waitValue, setWaitValue] = useState<string>(automation?.wait_duration_value ? String(automation.wait_duration_value) : "5");
    const [waitUnit, setWaitUnit] = useState<string>(automation?.wait_duration_unit ?? "minutes");
    const [active, setActive] = useState(automation?.active ?? true);
    const [priority, setPriority] = useState<string>(String(automation?.priority ?? 0));
    const [conditionLogic, setConditionLogic] = useState<ConditionLogic>(automation?.condition_logic ?? "all");
    const [conditions, setConditions] = useState<DealAutomationCondition[]>(automation?.conditions ?? []);
    const [actions, setActions] = useState<DealAutomationAction[]>(
        automation?.actions?.length ? automation.actions.map(hydrateAction) : [newAction(subjectType)],
    );

    const saveInProgress = isSaving(automation?.id ?? "new");

    const existingCategories = useMemo(
        () => Array.from(new Set(automations.map((a) => a.category).filter((c): c is string => !!c))).sort((a, b) => a.localeCompare(b)),
        [automations],
    );

    const allowedTriggers = useMemo(
        () => (Object.keys(TRIGGER_SUBJECT) as TriggerKey[]).filter((k) => {
            const s = TRIGGER_SUBJECT[k];
            return s === "any" || s === subjectType;
        }),
        [subjectType],
    );

    const allowedActionTypes = catalog ? (subjectType === "deal" ? catalog.dealActionTypes : catalog.leadActionTypes) : [];

    const fieldGroups = catalog ? conditionFieldGroups(subjectType, catalog) : [];
    const utmValueOptions = useUtmValueOptions(conditions.map((c) => c.field));
    const mergeGroups = useMemo(
        () => (catalog ? mergeTagGroups(subjectType, catalog) : []),
        [catalog, subjectType],
    );

    // Stable per-field ref objects (keyed by "title-<i>" etc.) for the merge-tag
    // picker to insert into at cursor position — a plain array-of-useRef can't
    // be used here since `actions` grows/shrinks, and hooks can't run in a loop.
    const fieldRefObjects = useRef(new Map<string, { current: HTMLInputElement | HTMLTextAreaElement | null }>());
    function getFieldRef(key: string) {
        if (!fieldRefObjects.current.has(key)) {
            fieldRefObjects.current.set(key, { current: null });
        }
        return fieldRefObjects.current.get(key)!;
    }

    const stagesForPipeline = (pid: number | null) =>
        catalog ? catalog.stages.filter((s) => !pid || s.lead_pipeline_id === pid) : [];

    function updateAction(index: number, patch: Partial<DealAutomationAction>) {
        setActions((prev) => prev.map((a, i) => (i === index ? { ...a, ...patch } : a)));
    }

    function removeAction(index: number) {
        setActions((prev) => prev.filter((_, i) => i !== index));
    }

    function updateCondition(index: number, patch: Partial<DealAutomationCondition>) {
        setConditions((prev) =>
            prev.map((c, i) => {
                if (i !== index) return c;
                const next = { ...c, ...patch };
                if (patch.field !== undefined) {
                    let allowed = operatorsForFieldType(fieldValueType(next.field, catalog));
                    if (next.field === "pipeline_stage_id") {
                        allowed = allowed.filter((op) => op.value !== "exists");
                    }
                    if (!allowed.some((op) => op.value === next.operator)) {
                        next.operator = (allowed[0]?.value ?? "=") as DealAutomationCondition["operator"];
                    }
                }
                return next;
            }),
        );
    }

    function removeCondition(index: number) {
        setConditions((prev) => prev.filter((_, i) => i !== index));
    }

    async function handleSave() {
        const payload: Record<string, unknown> = {
            name,
            category: category.trim() || null,
            subject_type: subjectType,
            pipeline_id: subjectType === "deal" ? pipelineId : null,
            trigger: trigger || null,
            trigger_date_field: trigger === "date_based" ? dateField : null,
            trigger_date_recurrence: trigger === "date_based" ? dateRecurrence : null,
            trigger_meeting_type_ids: trigger === "meeting_attended" ? meetingTypeIds : [],
            trigger_entry_channel_uuids: trigger === "lead_entry_received" ? entryChannelUuids : [],
            trigger_entry_channel_include_descendants: trigger === "lead_entry_received" ? entryIncludeDescendants : true,
            wait_duration_value: waitMode === "wait" && waitValue ? Number(waitValue) : null,
            wait_duration_unit: waitMode === "wait" && waitValue ? waitUnit : null,
            priority: Number(priority) || 0,
            active: active ? 1 : 0,
            condition_logic: conditionLogic,
            conditions: conditions.filter((c) => c.field).map((c) => ({ field: c.field, operator: c.operator, value: c.value })),
            actions: actions.map(serializeAction),
        };

        const saved = automation
            ? await updateAutomation(automation.id, payload)
            : await createAutomation(payload);

        if (saved) onBack();
    }

    const hasInvalidNovaActions = actions.some((a) => {
        if (a.action_type !== "send_nova_message") return false;
        // maxLength only stops typing; a merge-tag insert can still push a field past its cap.
        if (codePointLength(a.content) > NOVA_MESSAGE_MAX || codePointLength(a.title) > NOVA_TITLE_MAX) return true;
        if (invalidNovaEmailTokens(a.recipient_emails).length > 0) return true;
        if (catalog && (a.recipient_user_ids ?? []).length > 0) {
            return (a.recipient_user_ids ?? []).some((uid) => {
                const u = catalog.users.find((candidate) => candidate.id === uid);
                return u ? !isHibarrEmail(u.email) : false;
            });
        }
        return false;
    });

    const trigger_ = trigger; // avoid shadow lint noise below
    const triggerSub = trigger_
        ? t("app.automation.triggerHint")
        : t("app.automation.selectTriggerHint");

    return (
        <div>
            <button
                type="button"
                onClick={onBack}
                className="inline-flex items-center gap-1.5 border-0 bg-transparent cursor-pointer p-0 mb-3"
                style={{ fontSize: 12, fontWeight: 600, color: T.TEXT_MUTED }}
            >
                <Icon name="chevron-left" size={15} />
                {t("app.automation.backToAutomations")}
            </button>

            <div className="flex items-start justify-between gap-4 mb-5 flex-wrap">
                <div className="min-w-0 flex-1">
                    <input
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        className="border-0 bg-transparent outline-none"
                        style={{
                            fontFamily: "inherit",
                            fontSize: 22,
                            fontWeight: 700,
                            color: T.NAVY,
                            padding: "2px 4px",
                            marginLeft: -4,
                            borderRadius: 6,
                            width: "100%",
                            maxWidth: 480,
                        }}
                    />
                    <div className="flex items-center gap-4 mt-2 flex-wrap">
                        <label className="flex items-center gap-2" style={{ fontSize: 13, color: T.TEXT_MUTED }}>
                            {t("app.automation.automationFor")}
                            <SearchableSelect
                                value={subjectType}
                                onChange={(value) => {
                                    const next = value as SubjectType;
                                    setSubjectType(next);
                                    setPipelineId(null);
                                    setTrigger(null);
                                    setDateField(null);
                                    setDateRecurrence(null);
                                    setConditions([]);
                                    setActions([newAction(next)]);
                                }}
                                options={[
                                    { value: "deal", label: t("app.automation.deals") },
                                    { value: "lead", label: t("app.automation.leads") },
                                ]}
                                style={{ width: 110 }}
                            />
                        </label>
                        <label className="flex items-center gap-2" style={{ fontSize: 13, color: T.TEXT_MUTED }}>
                            {t("app.automation.priority")}
                            <input
                                type="number"
                                value={priority}
                                onChange={(e) => setPriority(e.target.value)}
                                className="dr-input"
                                style={{ width: 70 }}
                            />
                        </label>
                        <label className="flex items-center gap-2" style={{ fontSize: 13, color: T.TEXT_MUTED }} title={t("app.automation.categoryHint")}>
                            {t("app.automation.category")}
                            <input
                                list="automation-categories"
                                value={category}
                                maxLength={100}
                                onChange={(e) => setCategory(e.target.value)}
                                placeholder={t("app.automation.categoryPlaceholder")}
                                className="dr-input"
                                style={{ width: 200 }}
                            />
                            <datalist id="automation-categories">
                                {existingCategories.map((c) => (
                                    <option key={c} value={c} />
                                ))}
                            </datalist>
                        </label>
                    </div>
                </div>
                <div className="flex gap-2">
                    <Button variant="ghost" onClick={onBack}>
                        {t("app.cancel")}
                    </Button>
                    <Button variant="primary" loading={saveInProgress} onClick={handleSave} disabled={!name.trim() || actions.length === 0 || hasInvalidNovaActions}>
                        {t("app.automation.saveAutomation")}
                    </Button>
                </div>
            </div>

            <div className="grid gap-6 items-start" style={{ gridTemplateColumns: "minmax(0,1fr) 300px" }}>
                <div className="flex flex-col">
                    {/* trigger */}
                    <div className="rounded-[10px] border bg-white p-4" style={{ borderColor: T.BORDER }}>
                        <div className="mb-2.5" style={{ fontSize: 11, fontWeight: 700, letterSpacing: "0.05em", textTransform: "uppercase", color: T.NAVY }}>
                            {t("app.automation.when")}
                        </div>
                        <SearchableSelect
                            value={trigger ?? undefined}
                            onChange={(value) => {
                                const next = (value ?? null) as TriggerKey | null;
                                setTrigger(next);
                                if (next !== "date_based") {
                                    setDateField(null);
                                    setDateRecurrence(null);
                                }
                            }}
                            options={allowedTriggers.map((k) => ({ value: k, label: td(triggerLabel(k)) }))}
                            allowClear
                            placeholder={t("app.automation.selectTrigger")}
                            className="w-full"
                        />

                        {!trigger && (
                            <div
                                className="rounded-lg flex items-start gap-2 mt-2.5"
                                style={{ background: T.AMBER_SOFT, border: `1px solid ${T.AMBER_MID}`, padding: "10px 12px", fontSize: 12, color: T.AMBER }}
                            >
                                <span style={{ marginTop: 1 }}>
                                    <Icon name="info" size={13} />
                                </span>
                                <span>{t("app.automation.noTriggerWarning")}</span>
                            </div>
                        )}

                        {trigger && (
                            <p className="mt-2 mb-0" style={{ fontSize: 12, color: T.TEXT_MUTED, lineHeight: 1.5 }}>
                                {td(triggerExplanation(trigger))}
                            </p>
                        )}

                        {trigger === "date_based" && catalog && (
                            <div className="grid grid-cols-2 gap-3 mt-3">
                                <div>
                                    <label style={fieldLabelStyle}>{t("app.automation.dateField")}</label>
                                    <SearchableSelect
                                        value={dateField ?? undefined}
                                        onChange={(value) => setDateField(value ?? null)}
                                        options={Object.entries(catalog.dateFields[subjectType] ?? {}).map(([key, label]) => ({ value: key, label }))}
                                        allowClear
                                        placeholder={t("app.automation.selectField")}
                                        className="w-full"
                                    />
                                </div>
                                <div>
                                    <label style={fieldLabelStyle}>{t("app.automation.recurrence")}</label>
                                    <SearchableSelect
                                        value={dateRecurrence ?? undefined}
                                        onChange={(value) => setDateRecurrence((value ?? null) as "yearly" | "once" | null)}
                                        options={Object.entries(catalog.dateRecurrences).map(([key, label]) => ({ value: key, label }))}
                                        allowClear
                                        placeholder={t("app.automation.selectRecurrence")}
                                        className="w-full"
                                    />
                                </div>
                            </div>
                        )}

                        {trigger === "meeting_attended" && catalog && (
                            <div className="mt-3">
                                <label style={fieldLabelStyle}>{t("app.automation.meetingTypeScope")}</label>
                                <Select
                                    mode="multiple"
                                    value={meetingTypeIds}
                                    onChange={(values) => setMeetingTypeIds(values)}
                                    options={(catalog.meetingTypes ?? []).map((mt) => ({ value: mt.id, label: mt.name }))}
                                    showSearch
                                    optionFilterProp="label"
                                    allowClear
                                    placeholder={t("app.automation.allMeetingTypes")}
                                    className="w-full"
                                />
                                <div className="mt-1.5" style={{ fontSize: 11, color: T.TEXT_HINT }}>
                                    {meetingTypeIds.length === 0
                                        ? t("app.automation.meetingTypeScopeAll")
                                        : t("app.automation.meetingTypeScopeSome")}
                                </div>
                            </div>
                        )}

                        {trigger === "lead_entry_received" && catalog && (
                            <div className="mt-3">
                                <label style={fieldLabelStyle}>{t("app.automation.entryChannelScope")}</label>
                                <Select
                                    mode="multiple"
                                    value={entryChannelUuids}
                                    onChange={(values) => setEntryChannelUuids(values)}
                                    options={channelOptions(catalog).map((o) => ({ value: o.value, label: o.label }))}
                                    showSearch
                                    optionFilterProp="label"
                                    allowClear
                                    placeholder={t("app.automation.allChannels")}
                                    className="w-full"
                                />
                                <div className="mt-1.5" style={{ fontSize: 11, color: T.TEXT_HINT }}>
                                    {entryChannelUuids.length === 0
                                        ? t("app.automation.entryChannelScopeAll")
                                        : t("app.automation.entryChannelScopeSome")}
                                </div>
                                {entryChannelUuids.length > 0 && (
                                    <label className="flex items-center gap-2 mt-2" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                        <input
                                            type="checkbox"
                                            checked={entryIncludeDescendants}
                                            onChange={(e) => setEntryIncludeDescendants(e.target.checked)}
                                        />
                                        {t("app.automation.includeSubChannels")}
                                    </label>
                                )}
                            </div>
                        )}

                        {catalog && catalog.entryRoutingEnabled === false && (trigger === "lead_entry_received" || actions.some((a) => a.action_type === "assign_lead_owner")) && (
                            <div
                                className="rounded-lg flex items-start gap-2 mt-2.5"
                                style={{ background: T.AMBER_SOFT, border: `1px solid ${T.AMBER_MID}`, padding: "10px 12px", fontSize: 12, color: T.AMBER }}
                            >
                                <span style={{ marginTop: 1 }}>
                                    <Icon name="info" size={13} />
                                </span>
                                <span>{t("app.automation.entryRoutingDisabled")}</span>
                            </div>
                        )}

                        {subjectType === "deal" && catalog && (
                            <div className="mt-3">
                                <label style={fieldLabelStyle}>{t("app.automation.pipelineScope")}</label>
                                <SearchableSelect
                                    value={pipelineId ?? undefined}
                                    onChange={(value) => setPipelineId(value ?? null)}
                                    options={catalog.pipelines.map((p) => ({ value: p.id, label: p.name }))}
                                    allowClear
                                    placeholder={t("app.automation.allPipelines")}
                                    className="w-full"
                                />
                            </div>
                        )}
                    </div>

                    <Connector />

                    {/* wait */}
                    <div className="rounded-[10px] border bg-white p-4" style={{ borderColor: T.BORDER }}>
                        <div className="mb-2.5" style={{ fontSize: 11, fontWeight: 700, letterSpacing: "0.05em", textTransform: "uppercase", color: T.TEXT_MUTED }}>
                            {t("app.automation.waitBeforeRunning")}
                        </div>
                        <div className="flex flex-col gap-2">
                            <label className="flex items-center gap-2 cursor-pointer" style={{ fontSize: 13, color: T.TEXT }}>
                                <input
                                    type="radio"
                                    name="wait-mode"
                                    checked={waitMode === "immediate"}
                                    onChange={() => setWaitMode("immediate")}
                                />
                                {t("app.automation.runImmediately")}
                            </label>
                            <label className="flex items-center gap-2 cursor-pointer flex-wrap" style={{ fontSize: 13, color: T.TEXT }}>
                                <input
                                    type="radio"
                                    name="wait-mode"
                                    checked={waitMode === "wait"}
                                    onChange={() => setWaitMode("wait")}
                                />
                                {t("app.automation.waitFor")}
                                <input
                                    type="number"
                                    min={1}
                                    max={3650}
                                    value={waitValue}
                                    onChange={(e) => {
                                        setWaitValue(e.target.value);
                                        setWaitMode("wait");
                                    }}
                                    onFocus={() => setWaitMode("wait")}
                                    className="dr-input"
                                    style={{ width: 90 }}
                                />
                                <SearchableSelect
                                    value={waitUnit}
                                    onChange={(value) => {
                                        setWaitUnit(value);
                                        setWaitMode("wait");
                                    }}
                                    options={Object.entries(catalog?.waitDurationUnits ?? {}).map(([key, label]) => ({ value: key, label }))}
                                    style={{ width: 140 }}
                                />
                                {t("app.automation.beforeRunning")}
                            </label>
                        </div>
                    </div>

                    <Connector />

                    {/* conditions */}
                    <div className="rounded-[10px] border bg-white p-4" style={{ borderColor: T.BORDER }}>
                        <div className="flex items-center justify-between mb-3">
                            <div style={{ fontSize: 11, fontWeight: 700, letterSpacing: "0.05em", textTransform: "uppercase", color: T.TEXT_MUTED }}>
                                {t("app.automation.if")}{" "}
                                <span style={{ color: T.TEXT_HINT, fontWeight: 600, textTransform: "none", letterSpacing: 0 }}>
                                    · {t("app.automation.optional")}
                                </span>
                            </div>
                            {conditions.length > 1 && (
                                <SearchableSelect
                                    value={conditionLogic}
                                    onChange={(value) => setConditionLogic((value as ConditionLogic) ?? "all")}
                                    options={[
                                        { value: "all", label: td("Match all conditions (AND)") },
                                        { value: "any", label: td("Match any condition (OR)") },
                                    ]}
                                    style={{ width: 220 }}
                                />
                            )}
                        </div>
                        {conditions.map((cond, i) => {
                            const valueType = fieldValueType(cond.field, catalog);
                            const inputType = valueType === "number" ? "number" : valueType === "date" ? "date" : "text";
                            // A deal always has a stage — "Exists" is trivially true and
                            // meaningless as a filter, so it's the one field that drops it.
                            const isStageField = cond.field === "pipeline_stage_id";
                            const operators = isStageField
                                ? operatorsForFieldType(valueType).filter((op) => op.value !== "exists")
                                : operatorsForFieldType(valueType);
                            const utm = parseUtmField(cond.field);
                            const selectOptions = isStageField
                                ? stagesForPipeline(pipelineId).map((s) => ({ value: String(s.id), label: s.name }))
                                : utm
                                  ? utmValueOptions[utm.column]
                                  : conditionValueOptions(cond.field, catalog);
                            return (
                            <div key={i} className="flex items-center gap-2 mb-2" style={{ flexWrap: "wrap" }}>
                                <SearchableSelect
                                    // The picker only lists first-touch UTM keys; an any-touch
                                    // condition shows its first-touch twin and keeps its mode
                                    // when another UTM column is picked.
                                    value={(utm ? utmFieldKey(utm.column, "first") : cond.field) || undefined}
                                    onChange={(value) => {
                                        const picked = parseUtmField(value);
                                        updateCondition(i, {
                                            field: picked && utm ? utmFieldKey(picked.column, utm.mode) : (value ?? ""),
                                        });
                                    }}
                                    options={fieldGroups}
                                    placeholder={t("app.automation.selectField")}
                                    popupMatchSelectWidth={280}
                                    style={{ flex: "1 1 200px" }}
                                />
                                {utm && (
                                    <SearchableSelect
                                        value={utm.mode}
                                        onChange={(value) => updateCondition(i, { field: utmFieldKey(utm.column, value as UtmTouchMode) })}
                                        options={[
                                            { value: "first", label: td("First touch") },
                                            { value: "any", label: td("Any touch (multi-touch)") },
                                        ]}
                                        style={{ width: 170 }}
                                    />
                                )}
                                <SearchableSelect
                                    value={cond.operator}
                                    onChange={(value) => updateCondition(i, { operator: value as DealAutomationCondition["operator"] })}
                                    options={operators}
                                    style={{ width: 150 }}
                                />
                                {cond.operator !== "exists" && cond.operator !== "changed" && (
                                    utm ? (
                                        // Pick a recorded value or type one that isn't listed yet.
                                        <SearchableSelect
                                            mode="tags"
                                            maxCount={1}
                                            value={cond.value ? [String(cond.value)] : []}
                                            onChange={(value) => updateCondition(i, { value: (value as string[]).slice(-1)[0] ?? "" })}
                                            options={selectOptions ?? []}
                                            allowClear
                                            placeholder={t("app.automation.selectValue")}
                                            style={{ flex: "1 1 160px" }}
                                        />
                                    ) : selectOptions && selectOptions.length > 0 ? (
                                        <SearchableSelect
                                            value={(cond.value as string) || undefined}
                                            onChange={(value) => updateCondition(i, { value: value ?? "" })}
                                            options={selectOptions}
                                            allowClear
                                            placeholder={t("app.automation.selectValue")}
                                            style={{ flex: "1 1 160px" }}
                                        />
                                    ) : (
                                        <input
                                            type={inputType}
                                            value={cond.value ?? ""}
                                            onChange={(e) => updateCondition(i, { value: e.target.value })}
                                            placeholder={t("app.automation.value")}
                                            className="dr-input"
                                            style={{ flex: "1 1 160px" }}
                                        />
                                    )
                                )}
                                <button
                                    type="button"
                                    aria-label={t("app.remove")}
                                    onClick={() => removeCondition(i)}
                                    className="border-0 bg-transparent cursor-pointer flex"
                                    style={{ color: T.TEXT_HINT }}
                                >
                                    <Icon name="x" size={14} />
                                </button>
                            </div>
                            );
                        })}
                        <button
                            type="button"
                            onClick={() => setConditions((prev) => [...prev, newCondition()])}
                            className="mt-1 inline-flex items-center gap-1.5 rounded-lg cursor-pointer"
                            style={{ padding: "6px 11px", border: `1px dashed ${T.NAVY_MID}`, background: "none", color: T.BLUE, fontSize: 12, fontWeight: 600 }}
                        >
                            <PlusOutlined /> {t("app.automation.addCondition")}
                        </button>
                    </div>

                    <Connector />

                    <div className="mb-2.5" style={{ fontSize: 11, fontWeight: 700, letterSpacing: "0.05em", textTransform: "uppercase", color: T.GREEN, marginLeft: 2 }}>
                        {t("app.automation.thenDoThis")}
                    </div>

                    {actions.map((step, i) => (
                        <div key={i} className="rounded-[10px] border bg-white mb-2.5" style={{ borderColor: T.BORDER, padding: "15px 16px" }}>
                            <div className="flex items-center gap-3 mb-3">
                                <span
                                    className="rounded-full flex items-center justify-center shrink-0"
                                    style={{ width: 26, height: 26, background: T.BLUE_LIGHT, color: T.BLUE_DARK, fontSize: 12, fontWeight: 700 }}
                                >
                                    {i + 1}
                                </span>
                                <span
                                    className="rounded-lg flex items-center justify-center shrink-0"
                                    style={{ width: 36, height: 36, background: T.SURFACE_2, border: `1px solid ${T.BORDER_SOFT}`, color: T.TEXT_MUTED }}
                                >
                                    <Icon name={actionTypeIcon(step.action_type)} size={16} />
                                </span>
                                <SearchableSelect
                                    value={step.action_type}
                                    onChange={(value) => {
                                        const nextType = value as DealAutomationAction["action_type"];
                                        const patch: Partial<DealAutomationAction> = { action_type: nextType };
                                        if (nextType === "send_nova_message") {
                                            const novaKeys = new Set(Object.keys(catalog?.novaRecipientTypes ?? {}));
                                            const existing = (step.recipient_types ?? []).filter((k) =>
                                                novaKeys.size > 0 ? novaKeys.has(k) : k !== "client",
                                            );
                                            patch.recipient_types =
                                                existing.length > 0 ? existing : [subjectType === "lead" ? "lead_owner" : "deal_agent"];
                                            // The Nova editor always shows its user and email inputs, and delivery reads
                                            // them only when their flag is set — so drop values whose flag was unchecked.
                                            if (!patch.recipient_types.includes("specific_user")) patch.recipient_user_ids = [];
                                            if (!patch.recipient_types.includes("custom_email")) patch.recipient_emails = "";
                                        } else if (nextType === "send_email" && (!step.recipient_types || step.recipient_types.length === 0)) {
                                            patch.recipient_types = ["client"];
                                        }
                                        updateAction(i, patch);
                                    }}
                                    options={allowedActionTypes.map((type) => ({ value: type, label: actionTypeName(t, type) }))}
                                    className="flex-1"
                                />
                                <button
                                    type="button"
                                    aria-label={t("app.remove")}
                                    onClick={() => removeAction(i)}
                                    className="rounded-[7px] border bg-white cursor-pointer flex"
                                    style={{ padding: 6, borderColor: T.BORDER, color: T.TEXT_MUTED }}
                                >
                                    <Icon name="x" size={14} />
                                </button>
                            </div>
                            <div style={{ fontSize: 12, color: T.TEXT_HINT, marginBottom: 10 }}>
                                {step.action_type === "wait" && step.wait_duration_value
                                    ? t("app.automation.waitsDurationBeforeContinuing", {
                                          value: step.wait_duration_value,
                                          unit: catalog?.waitDurationUnits[step.wait_duration_unit ?? "minutes"] ?? step.wait_duration_unit,
                                      })
                                    : actionTypeDescription(t, step.action_type)}
                            </div>

                            {step.action_type === "stage_transition" && catalog && (
                                <div className="grid grid-cols-3 gap-3">
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.targetPipeline")}</label>
                                        <SearchableSelect
                                            value={step.target_pipeline_id ?? undefined}
                                            onChange={(value) => updateAction(i, { target_pipeline_id: value ?? null })}
                                            options={catalog.pipelines.map((p) => ({ value: p.id, label: p.name }))}
                                            allowClear
                                            placeholder={t("app.automation.sameAsSource")}
                                            className="w-full"
                                        />
                                    </div>
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.targetStage")}</label>
                                        <SearchableSelect
                                            value={step.target_stage_id ?? undefined}
                                            onChange={(value) => updateAction(i, { target_stage_id: value ?? null })}
                                            options={stagesForPipeline(step.target_pipeline_id).map((s) => ({ value: s.id, label: s.name }))}
                                            allowClear
                                            placeholder={t("app.automation.selectStage")}
                                            className="w-full"
                                        />
                                    </div>
                                    <label className="flex items-center gap-2 mt-5" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                        <input
                                            type="checkbox"
                                            checked={step.forward_only}
                                            onChange={(e) => updateAction(i, { forward_only: e.target.checked })}
                                        />
                                        {t("app.automation.forwardOnly")}
                                    </label>
                                </div>
                            )}

                            {step.action_type === "set_field_value" && (
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.field")}</label>
                                        <SearchableSelect
                                            value={step.field_name ?? undefined}
                                            onChange={(value) => updateAction(i, { field_name: value ?? null, field_value: null })}
                                            options={
                                                subjectType === "deal"
                                                    ? Object.entries(DEAL_SETTABLE_FIELDS).map(([key, label]) => ({ value: key, label }))
                                                    : Object.entries(catalog?.leadSettableFields ?? {}).map(([key, label]) => ({ value: key, label }))
                                            }
                                            allowClear
                                            placeholder={t("app.automation.selectField")}
                                            className="w-full"
                                        />
                                    </div>
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.value")}</label>
                                        {(step.field_name === "discount_value" || step.field_name === "deduction_amount") && (
                                            <DealAdjustmentValueInput
                                                fieldName={step.field_name}
                                                value={step.field_value}
                                                onChange={(value) => updateAction(i, { field_value: value })}
                                            />
                                        )}
                                        {step.field_name !== "discount_value" && step.field_name !== "deduction_amount" && (() => {
                                            const options = subjectType === "lead"
                                                ? leadSetFieldValueOptions(step.field_name, catalog)
                                                : fieldValueOptions(step.field_name);
                                            if (options && subjectType === "lead" && step.field_name && LEAD_MULTI_VALUE_FIELDS.has(step.field_name)) {
                                                return (
                                                    <SearchableSelect<string[]>
                                                        mode="multiple"
                                                        value={parseIdList(step.field_value)}
                                                        onChange={(value) => updateAction(i, { field_value: value.length ? value.join(",") : null })}
                                                        options={options}
                                                        placeholder={t("app.automation.selectValue")}
                                                        className="w-full"
                                                    />
                                                );
                                            }
                                            if (options) {
                                                return (
                                                    <SearchableSelect
                                                        value={step.field_value ?? undefined}
                                                        onChange={(value) => updateAction(i, { field_value: value ?? null })}
                                                        options={options}
                                                        allowClear
                                                        placeholder={t("app.automation.selectValue")}
                                                        className="w-full"
                                                    />
                                                );
                                            }
                                            return (
                                                <input
                                                    value={step.field_value ?? ""}
                                                    onChange={(e) => updateAction(i, { field_value: e.target.value })}
                                                    className="dr-input w-full"
                                                    placeholder={t("app.automation.value")}
                                                />
                                            );
                                        })()}
                                    </div>
                                </div>
                            )}

                            {step.action_type === "lock_deal" && (
                                <div
                                    className="rounded-lg"
                                    style={{ background: T.AMBER_SOFT, border: `1px solid ${T.AMBER_MID}`, padding: "10px 12px", fontSize: 12, color: T.AMBER }}
                                >
                                    <Icon name="lock" size={13} /> {t("app.automation.lockDealHint")}
                                </div>
                            )}

                            {step.action_type === "send_email" && catalog && (
                                <div className="flex flex-col gap-3">
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.emailTemplate")}</label>
                                        <SearchableSelect
                                            value={step.email_template_id ?? undefined}
                                            onChange={(value) => updateAction(i, { email_template_id: value ?? null })}
                                            options={templates.map((tpl) => ({ value: tpl.id, label: tpl.name }))}
                                            allowClear
                                            placeholder={t("app.automation.selectTemplate")}
                                            className="w-full"
                                        />
                                    </div>
                                    <UnconnectedTagsWarning
                                        template={templates.find((tpl) => tpl.id === step.email_template_id)}
                                        validGroups={mergeGroups}
                                    />
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.sendTo")}</label>
                                        <div className="flex flex-wrap gap-3">
                                            {Object.entries(catalog.recipientTypes)
                                                .filter(([, meta]) => meta.subject === "any" || meta.subject === subjectType)
                                                .map(([key, meta]) => (
                                                    <label key={key} className="flex items-center gap-1.5" style={{ fontSize: 12, color: T.TEXT }}>
                                                        <input
                                                            type="checkbox"
                                                            checked={(step.recipient_types ?? []).includes(key)}
                                                            onChange={(e) => {
                                                                const set = new Set(step.recipient_types ?? []);
                                                                if (e.target.checked) set.add(key);
                                                                else set.delete(key);
                                                                updateAction(i, { recipient_types: Array.from(set) });
                                                            }}
                                                        />
                                                        {meta.label}
                                                    </label>
                                                ))}
                                        </div>
                                    </div>
                                    {(step.recipient_types ?? []).includes("specific_user") && (
                                        <div>
                                            <label style={fieldLabelStyle}>{t("app.automation.specificUsers")}</label>
                                            <Select
                                                mode="multiple"
                                                value={step.recipient_user_ids ?? []}
                                                onChange={(values) => updateAction(i, { recipient_user_ids: values })}
                                                options={catalog.users.map((u) => ({ value: u.id, label: userLabel(u) }))}
                                                showSearch
                                                optionFilterProp="label"
                                                placeholder={t("app.automation.specificUsers")}
                                                className="w-full"
                                            />
                                        </div>
                                    )}
                                    {(step.recipient_types ?? []).includes("custom_email") && (
                                        <div>
                                            <label style={fieldLabelStyle}>{t("app.automation.customEmails")}</label>
                                            <textarea
                                                value={step.recipient_emails ?? ""}
                                                onChange={(e) => updateAction(i, { recipient_emails: e.target.value })}
                                                className="dr-input w-full"
                                                rows={2}
                                            />
                                        </div>
                                    )}
                                </div>
                            )}

                            {step.action_type === "send_nova_message" && catalog && (() => {
                                const novaRecipients = catalog.novaRecipientTypes ?? Object.fromEntries(
                                    Object.entries(catalog.recipientTypes).filter(([k]) => k !== "client"),
                                );
                                const roleRecipients = Object.entries(novaRecipients).filter(
                                    ([key, meta]) =>
                                        key !== "specific_user" &&
                                        key !== "custom_email" &&
                                        (meta.subject === "any" || meta.subject === subjectType),
                                );
                                const hibarrUsers = catalog.users.filter((u) => isHibarrEmail(u.email));
                                const invalidEmails = invalidNovaEmailTokens(step.recipient_emails);
                                const invalidSelectedUsers = (step.recipient_user_ids ?? [])
                                    .map((uid) => catalog.users.find((u) => u.id === uid))
                                    .filter((u): u is NonNullable<typeof u> => Boolean(u) && !isHibarrEmail(u?.email));
                                const messageLength = codePointLength(step.content);
                                const previewTitle = step.title ? resolveSampleTags(step.title) : "";
                                const previewMessage = step.content ? resolveSampleTags(step.content) : "";

                                const syncRecipientTypeFlag = (flag: "specific_user" | "custom_email", enabled: boolean) => {
                                    const set = new Set(step.recipient_types ?? []);
                                    if (enabled) set.add(flag);
                                    else set.delete(flag);
                                    return Array.from(set);
                                };

                                return (
                                    <div className="flex flex-col gap-3">
                                        <div>
                                            <div className="flex items-center justify-between mb-1.5">
                                                <label style={{ ...fieldLabelStyle, marginBottom: 0 }}>
                                                    {t("app.automation.novaTitleOptional")}
                                                </label>
                                                <TagPickerButton
                                                    groups={mergeGroups}
                                                    targetRef={getFieldRef(`nova-title-${i}`)}
                                                    value={step.title ?? ""}
                                                    onChange={(next) => {
                                                        if (codePointLength(next) <= NOVA_TITLE_MAX) updateAction(i, { title: next });
                                                    }}
                                                />
                                            </div>
                                            <input
                                                ref={(el) => {
                                                    getFieldRef(`nova-title-${i}`).current = el;
                                                }}
                                                value={step.title ?? ""}
                                                onChange={(e) => updateAction(i, { title: limitInsertion(step.title ?? "", e.target.value, NOVA_TITLE_MAX) })}
                                                placeholder={t("app.automation.novaTitlePlaceholder")}
                                                className="dr-input w-full"
                                            />
                                        </div>
                                        <div>
                                            <div className="flex items-center justify-between mb-1.5">
                                                <label style={{ ...fieldLabelStyle, marginBottom: 0 }}>
                                                    {t("app.automation.novaMessage")}
                                                </label>
                                                <div className="flex items-center gap-2">
                                                    <span style={{ fontSize: 11, color: messageLength > NOVA_MESSAGE_MAX ? T.RED : T.TEXT_HINT }}>
                                                        {messageLength}/{NOVA_MESSAGE_MAX}
                                                    </span>
                                                    <TagPickerButton
                                                        groups={mergeGroups}
                                                        targetRef={getFieldRef(`nova-content-${i}`)}
                                                        value={step.content ?? ""}
                                                        onChange={(next) => {
                                                            if (codePointLength(next) <= NOVA_MESSAGE_MAX) updateAction(i, { content: next });
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                            <textarea
                                                ref={(el) => {
                                                    getFieldRef(`nova-content-${i}`).current = el;
                                                }}
                                                value={step.content ?? ""}
                                                onChange={(e) => updateAction(i, { content: limitInsertion(step.content ?? "", e.target.value, NOVA_MESSAGE_MAX) })}
                                                rows={4}
                                                placeholder={t("app.automation.novaMessagePlaceholder")}
                                                className="dr-input w-full"
                                            />
                                        </div>
                                        {(previewTitle.trim() || previewMessage.trim()) && (
                                            <div
                                                className="rounded-lg p-3"
                                                style={{ background: T.SURFACE_2, border: `1px solid ${T.BORDER}` }}
                                            >
                                                <div className="flex items-center gap-1.5 mb-2" style={{ fontSize: 11, fontWeight: 700, color: T.TEXT_HINT, textTransform: "uppercase", letterSpacing: "0.04em" }}>
                                                    <Icon name="bot" size={12} color={T.BLUE_DARK} />
                                                    <span>{t("app.automation.novaPreview")}</span>
                                                </div>
                                                <div
                                                    className="rounded-md bg-white px-3 py-2.5"
                                                    style={{
                                                        border: `1px solid ${T.BORDER_SOFT}`,
                                                        borderLeft: previewTitle.trim() ? `3px solid ${T.BLUE_DARK}` : `1px solid ${T.BORDER_SOFT}`,
                                                    }}
                                                >
                                                    {previewTitle.trim() && (
                                                        <div style={{ fontSize: 13, fontWeight: 700, color: T.NAVY, marginBottom: 4 }}>
                                                            {previewTitle}
                                                        </div>
                                                    )}
                                                    <div style={{ fontSize: 12, color: T.TEXT, whiteSpace: "pre-wrap", lineHeight: 1.5 }}>
                                                        {previewMessage || "…"}
                                                    </div>
                                                </div>
                                            </div>
                                        )}
                                        <div>
                                            <label style={fieldLabelStyle}>{t("app.automation.sendTo")}</label>
                                            <div className="flex flex-wrap gap-3">
                                                {roleRecipients.map(([key, meta]) => (
                                                    <label key={key} className="flex items-center gap-1.5" style={{ fontSize: 12, color: T.TEXT }}>
                                                        <input
                                                            type="checkbox"
                                                            checked={(step.recipient_types ?? []).includes(key)}
                                                            onChange={(e) => {
                                                                const set = new Set(step.recipient_types ?? []);
                                                                if (e.target.checked) set.add(key);
                                                                else set.delete(key);
                                                                updateAction(i, { recipient_types: Array.from(set) });
                                                            }}
                                                        />
                                                        {meta.label}
                                                    </label>
                                                ))}
                                            </div>
                                        </div>
                                        <div className="grid grid-cols-2 gap-3">
                                            <div>
                                                <label style={fieldLabelStyle}>{t("app.automation.specificUsers")} (@hibarr.de)</label>
                                                <Select
                                                    mode="multiple"
                                                    value={step.recipient_user_ids ?? []}
                                                    onChange={(values: number[]) =>
                                                        updateAction(i, {
                                                            recipient_user_ids: values,
                                                            recipient_types: syncRecipientTypeFlag("specific_user", values.length > 0),
                                                        })
                                                    }
                                                    options={hibarrUsers.map((u) => ({
                                                        value: u.id,
                                                        label: u.email ? `${userLabel(u)} (${u.email})` : userLabel(u),
                                                    }))}
                                                    showSearch
                                                    optionFilterProp="label"
                                                    allowClear
                                                    placeholder={t("app.automation.selectHibarrUsers")}
                                                    className="w-full"
                                                />
                                                {invalidSelectedUsers.length > 0 && (
                                                    <div className="mt-1" style={{ fontSize: 11, color: T.RED }}>
                                                        {t("app.automation.novaInvalidUsersError")}: {invalidSelectedUsers.map((u) => userLabel(u)).join(", ")}
                                                    </div>
                                                )}
                                            </div>
                                            <div>
                                                <label style={fieldLabelStyle}>{t("app.automation.customEmails")} (@hibarr.de)</label>
                                                <textarea
                                                    value={step.recipient_emails ?? ""}
                                                    onChange={(e) => {
                                                        const nextText = e.target.value;
                                                        updateAction(i, {
                                                            recipient_emails: nextText,
                                                            recipient_types: syncRecipientTypeFlag("custom_email", nextText.trim().length > 0),
                                                        });
                                                    }}
                                                    placeholder="user@hibarr.de (comma or newline separated)"
                                                    className="dr-input w-full"
                                                    style={invalidEmails.length > 0 ? { borderColor: T.RED } : undefined}
                                                    rows={2}
                                                />
                                                {invalidEmails.length > 0 && (
                                                    <div className="mt-1" style={{ fontSize: 11, color: T.RED }}>
                                                        {t("app.automation.novaInvalidEmailsError")}: {invalidEmails.join(", ")}
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                        <div style={{ fontSize: 11, color: T.TEXT_HINT }}>
                                            {t("app.automation.novaDomainHint")}
                                        </div>
                                    </div>
                                );
                            })()}

                            {(step.action_type === "create_task" || step.action_type === "create_note") && catalog && (
                                <div className="flex flex-col gap-3">
                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <div className="flex items-center justify-between mb-1.5">
                                                <label style={{ ...fieldLabelStyle, marginBottom: 0 }}>
                                                    {step.action_type === "create_task"
                                                        ? t("app.automation.title")
                                                        : t("app.automation.noteTitleOptional")}
                                                </label>
                                                <TagPickerButton
                                                    groups={mergeGroups}
                                                    targetRef={getFieldRef(`title-${i}`)}
                                                    value={step.title ?? ""}
                                                    onChange={(next) => updateAction(i, { title: next })}
                                                />
                                            </div>
                                            <input
                                                ref={(el) => {
                                                    getFieldRef(`title-${i}`).current = el;
                                                }}
                                                value={step.title ?? ""}
                                                onChange={(e) => updateAction(i, { title: e.target.value })}
                                                className="dr-input w-full"
                                            />
                                        </div>
                                        <div>
                                            <div className="flex items-center justify-between mb-1.5">
                                                <label style={{ ...fieldLabelStyle, marginBottom: 0 }}>
                                                    {step.action_type === "create_task" ? t("app.automation.description") : t("app.automation.content")}
                                                </label>
                                                <TagPickerButton
                                                    groups={mergeGroups}
                                                    targetRef={getFieldRef(`content-${i}`)}
                                                    value={step.content ?? ""}
                                                    onChange={(next) => updateAction(i, { content: next })}
                                                />
                                            </div>
                                            <input
                                                ref={(el) => {
                                                    getFieldRef(`content-${i}`).current = el;
                                                }}
                                                value={step.content ?? ""}
                                                onChange={(e) => updateAction(i, { content: e.target.value })}
                                                className="dr-input w-full"
                                            />
                                        </div>
                                    </div>
                                    {step.action_type === "create_task" && (
                                        <div>
                                            <label style={fieldLabelStyle}>{t("app.automation.assignTo")}</label>
                                            <div className="flex gap-2">
                                                <SearchableSelect
                                                    value={step.assignee_type ?? "lead_owner"}
                                                    onChange={(value) => updateAction(i, { assignee_type: value })}
                                                    options={Object.entries(catalog.assignmentTypes).map(([key, label]) => ({ value: key, label }))}
                                                    style={{ width: 160 }}
                                                />
                                                {step.assignee_type === "specific_user" && (
                                                    <SearchableSelect
                                                        value={step.assignee_user_id ?? undefined}
                                                        onChange={(value) => updateAction(i, { assignee_user_id: value ?? null })}
                                                        options={catalog.users.map((u) => ({ value: u.id, label: userLabel(u) }))}
                                                        allowClear
                                                        placeholder={t("app.automation.selectUser")}
                                                        className="flex-1"
                                                    />
                                                )}
                                            </div>
                                        </div>
                                    )}
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.createdBy")}</label>
                                        <div className="flex gap-2">
                                            <SearchableSelect
                                                value={step.assigner_type ?? "lead_owner"}
                                                onChange={(value) => updateAction(i, { assigner_type: value })}
                                                options={Object.entries(catalog.assignmentTypes).map(([key, label]) => ({ value: key, label }))}
                                                style={{ width: 160 }}
                                            />
                                            {step.assigner_type === "specific_user" && (
                                                <SearchableSelect
                                                    value={step.assigner_user_id ?? undefined}
                                                    onChange={(value) => updateAction(i, { assigner_user_id: value ?? null })}
                                                    options={catalog.users.map((u) => ({ value: u.id, label: userLabel(u) }))}
                                                    allowClear
                                                    placeholder={t("app.automation.selectUser")}
                                                    className="flex-1"
                                                />
                                            )}
                                        </div>
                                    </div>
                                    {step.action_type === "create_task" && (
                                        <div className="grid grid-cols-3 gap-3">
                                            <div>
                                                <label style={fieldLabelStyle}>{t("app.automation.dueIn")}</label>
                                                <input
                                                    type="number"
                                                    min={1}
                                                    max={3650}
                                                    value={step.due_date_delta_value ?? ""}
                                                    onChange={(e) => updateAction(i, { due_date_delta_value: e.target.value ? Number(e.target.value) : null })}
                                                    className="dr-input w-full"
                                                />
                                            </div>
                                            <div>
                                                <label style={fieldLabelStyle}>&nbsp;</label>
                                                <SearchableSelect
                                                    value={step.due_date_delta_unit ?? "days"}
                                                    onChange={(value) => updateAction(i, { due_date_delta_unit: value })}
                                                    options={Object.entries(catalog.dueDateDeltaUnits).map(([key, label]) => ({ value: key, label }))}
                                                    className="w-full"
                                                />
                                            </div>
                                            <div>
                                                <label style={fieldLabelStyle}>{t("app.automation.dueTime")}</label>
                                                <input
                                                    type="time"
                                                    value={step.due_time ?? ""}
                                                    onChange={(e) => updateAction(i, { due_time: e.target.value || null })}
                                                    className="dr-input w-full"
                                                />
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )}

                            {step.action_type === "meta_conversion" && catalog && (
                                <div className="grid grid-cols-3 gap-3">
                                    <div className="col-span-2">
                                        <label style={fieldLabelStyle}>{t("app.automation.eventName")}</label>
                                        <SearchableSelect
                                            value={step.meta_event_name || undefined}
                                            onChange={(value) => {
                                                const matched = metaEvents.find((ev) => ev.name === value);
                                                updateAction(i, {
                                                    meta_event_name: value ?? null,
                                                    meta_event_value: matched ? matched.value : step.meta_event_value,
                                                });
                                            }}
                                            options={metaEvents.map((ev) => ({ value: ev.name, label: ev.name }))}
                                            allowClear
                                            placeholder={t("app.automation.eventNamePlaceholder")}
                                            className="w-full"
                                        />
                                        {metaEvents.length === 0 && (
                                            <div className="mt-1.5" style={{ fontSize: 11, color: T.TEXT_HINT }}>
                                                {t("app.automation.noMetaEventsYet")}
                                            </div>
                                        )}
                                    </div>
                                    {subjectType !== "deal" && (
                                        <div>
                                            <label style={fieldLabelStyle}>{t("app.automation.eventValue")}</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min={0}
                                                value={step.meta_event_value ?? ""}
                                                onChange={(e) => updateAction(i, { meta_event_value: e.target.value ? Number(e.target.value) : null })}
                                                className="dr-input w-full"
                                            />
                                        </div>
                                    )}
                                    {subjectType === "deal" && (
                                        <div className="col-span-3">
                                            <label style={fieldLabelStyle}>{t("app.automation.eventValue")}</label>
                                            <Segmented<"fixed" | "deal_value">
                                                ariaLabel={t("app.automation.eventValue")}
                                                value={step.meta_event_value_source === "deal_value" ? "deal_value" : "fixed"}
                                                onChange={(value) => updateAction(i, { meta_event_value_source: value === "deal_value" ? "deal_value" : null })}
                                                options={[
                                                    { value: "fixed", label: t("app.automation.valueSourceFixed") },
                                                    { value: "deal_value", label: t("app.automation.valueSourceDeal") },
                                                ]}
                                            />
                                            {step.meta_event_value_source === "deal_value" ? (
                                                <div className="mt-2 flex flex-col gap-2">
                                                    <div
                                                        className="rounded-[8px] px-3 py-2"
                                                        style={{ background: T.BLUE_WASH, color: T.BLUE_DARK, fontSize: 12, fontWeight: 600 }}
                                                    >
                                                        {t("app.automation.valueSourceDealLive")}
                                                    </div>
                                                    <div
                                                        className="rounded-[8px] border px-3 py-2"
                                                        style={{ background: T.AMBER_BG, borderColor: T.AMBER_BORDER }}
                                                    >
                                                        <label style={{ ...fieldLabelStyle, color: T.AMBER_TEXT }}>{t("app.automation.valueFallbackLabel")}</label>
                                                        <input
                                                            type="number"
                                                            step="0.01"
                                                            min={0}
                                                            value={step.meta_event_value ?? ""}
                                                            onChange={(e) => updateAction(i, { meta_event_value: e.target.value ? Number(e.target.value) : null })}
                                                            className="dr-input w-full"
                                                        />
                                                        <div className="mt-1.5" style={{ fontSize: 11, color: T.AMBER_TEXT }}>
                                                            {t("app.automation.valueFallbackHint")}
                                                        </div>
                                                    </div>
                                                </div>
                                            ) : (
                                                <div className="mt-2">
                                                    <label style={fieldLabelStyle}>{t("app.automation.valueFixedLabel")}</label>
                                                    <input
                                                        type="number"
                                                        step="0.01"
                                                        min={0}
                                                        value={step.meta_event_value ?? ""}
                                                        onChange={(e) => updateAction(i, { meta_event_value: e.target.value ? Number(e.target.value) : null })}
                                                        className="dr-input w-full"
                                                    />
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}

                            {step.action_type === "assign_relationship_manager" && catalog && (
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label style={fieldLabelStyle}>{t("pages.agent_teams.auto_rm")}</label>
                                        <SearchableSelect
                                            value={step.assign_user_id ?? undefined}
                                            onChange={(value) => updateAction(i, { assign_user_id: value ?? null })}
                                            options={catalog.users.map((u) => ({ value: u.id, label: userLabel(u) }))}
                                            allowClear
                                            placeholder={t("app.automation.selectUser")}
                                            className="w-full"
                                        />
                                    </div>
                                    <label className="flex items-center gap-2 mt-5" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                        <input
                                            type="checkbox"
                                            checked={!!step.assign_can_see_commission}
                                            onChange={(e) => updateAction(i, { assign_can_see_commission: e.target.checked })}
                                        />
                                        {t("pages.agent_teams.auto_can_see_commission")}
                                    </label>
                                </div>
                            )}
                            {step.action_type === "assign_lead_owner" && catalog && (
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.assignTo")}</label>
                                        <SearchableSelect
                                            value={step.assign_strategy ?? "specific_user"}
                                            onChange={(value) => updateAction(i, { assign_strategy: value as DealAutomationAction["assign_strategy"] })}
                                            options={Object.entries(catalog.ownerStrategies ?? {}).map(([key, label]) => ({ value: key, label: td(label) }))}
                                            className="w-full"
                                        />
                                    </div>
                                    {step.assign_strategy === "round_robin" ? (
                                        <div>
                                            <label style={fieldLabelStyle}>{t("app.automation.assignPool")}</label>
                                            <SearchableSelect
                                                value={step.assign_pool_id ?? undefined}
                                                onChange={(value) => updateAction(i, { assign_pool_id: value ?? null })}
                                                options={(catalog.assignmentPools ?? []).filter((pool) => pool.active).map((pool) => ({ value: pool.id, label: pool.name }))}
                                                allowClear
                                                placeholder={t("app.automation.selectPool")}
                                                className="w-full"
                                            />
                                            {(catalog.assignmentPools ?? []).length === 0 && (
                                                <div className="mt-1.5" style={{ fontSize: 11, color: T.TEXT_HINT }}>{t("app.automation.noPoolsYet")}</div>
                                            )}
                                        </div>
                                    ) : (
                                        <div>
                                            <label style={fieldLabelStyle}>{t("app.automation.assignUser")}</label>
                                            <SearchableSelect
                                                value={step.assign_user_id ?? undefined}
                                                onChange={(value) => updateAction(i, { assign_user_id: value ?? null })}
                                                options={catalog.users.map((u) => ({ value: u.id, label: userLabel(u) }))}
                                                allowClear
                                                placeholder={t("app.automation.selectUser")}
                                                className="w-full"
                                            />
                                        </div>
                                    )}
                                    <div>
                                        <label style={fieldLabelStyle}>{t("app.automation.whenOwned")}</label>
                                        <SearchableSelect
                                            value={step.assign_when_owned ?? "skip"}
                                            onChange={(value) => updateAction(i, { assign_when_owned: value as DealAutomationAction["assign_when_owned"] })}
                                            options={Object.entries(catalog.whenOwnedOptions ?? {}).map(([key, label]) => ({ value: key, label: td(label) }))}
                                            className="w-full"
                                        />
                                    </div>
                                    <label className="flex items-center gap-2 mt-5" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                        <input
                                            type="checkbox"
                                            checked={!!step.assign_notify}
                                            onChange={(e) => updateAction(i, { assign_notify: e.target.checked })}
                                        />
                                        {t("app.automation.notifyNewOwner")}
                                    </label>
                                </div>
                            )}

                            {step.action_type === "wait" && catalog && (
                                <div className="flex flex-col gap-2">
                                    <label className="flex items-center gap-2 cursor-pointer" style={{ fontSize: 13, color: T.TEXT }}>
                                        <input
                                            type="radio"
                                            name={`wait-mode-${i}`}
                                            checked={!step.wait_duration_value}
                                            onChange={() => updateAction(i, { wait_duration_value: null })}
                                        />
                                        {t("app.automation.runImmediately")}
                                    </label>
                                    <label className="flex items-center gap-2 cursor-pointer flex-wrap" style={{ fontSize: 13, color: T.TEXT }}>
                                        <input
                                            type="radio"
                                            name={`wait-mode-${i}`}
                                            checked={!!step.wait_duration_value}
                                            onChange={() => updateAction(i, { wait_duration_value: step.wait_duration_value ?? 5 })}
                                        />
                                        {t("app.automation.waitFor")}
                                        <input
                                            type="number"
                                            min={1}
                                            max={3650}
                                            value={step.wait_duration_value ?? ""}
                                            onChange={(e) =>
                                                updateAction(i, { wait_duration_value: e.target.value ? Number(e.target.value) : null })
                                            }
                                            className="dr-input"
                                            style={{ width: 90 }}
                                        />
                                        <SearchableSelect
                                            value={step.wait_duration_unit ?? "minutes"}
                                            onChange={(value) =>
                                                updateAction(i, {
                                                    wait_duration_unit: value as DealAutomationAction["wait_duration_unit"],
                                                    wait_duration_value: step.wait_duration_value ?? 5,
                                                })
                                            }
                                            options={Object.entries(catalog.waitDurationUnits).map(([key, label]) => ({ value: key, label }))}
                                            style={{ width: 140 }}
                                        />
                                        {t("app.automation.beforeRunning")}
                                    </label>
                                </div>
                            )}
                        </div>
                    ))}

                    <button
                        type="button"
                        onClick={() => setActions((prev) => [...prev, newAction(subjectType)])}
                        className="w-full inline-flex items-center justify-center gap-1.5 rounded-lg cursor-pointer mt-0.5"
                        style={{ padding: 11, border: `1px dashed ${T.NAVY_MID}`, background: "none", color: T.BLUE, fontSize: 13, fontWeight: 600 }}
                    >
                        <PlusOutlined /> {t("app.automation.addStep")}
                    </button>
                </div>

                {/* right rail */}
                <div className="sticky top-6 flex flex-col gap-3">
                    <div className="rounded-[10px] border bg-white p-4" style={{ borderColor: T.BORDER }}>
                        <div className="mb-3" style={{ fontSize: 11, fontWeight: 700, letterSpacing: "0.05em", textTransform: "uppercase", color: T.TEXT_MUTED }}>
                            {t("app.automation.settings")}
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <div>
                                <div style={{ fontSize: 13, fontWeight: 600, color: T.TEXT }}>{t("app.automation.status")}</div>
                                <div style={{ fontSize: 12, color: T.TEXT_HINT }}>{t("app.automation.statusHint")}</div>
                            </div>
                            <Switch checked={active} onChange={() => setActive((v) => !v)} aria-label={t("app.automation.status")} />
                        </div>
                    </div>
                    <div className="rounded-[10px] p-4" style={{ background: T.SURFACE_2, border: `1px solid ${T.BORDER_SOFT}` }}>
                        <div className="mb-2.5" style={{ fontSize: 11, fontWeight: 700, letterSpacing: "0.05em", textTransform: "uppercase", color: T.TEXT_MUTED }}>
                            {t("app.automation.summary")}
                        </div>
                        <div style={{ fontSize: 13, color: T.TEXT_MUTED, lineHeight: 1.6 }}>
                            {t("app.automation.summaryText", {
                                trigger: trigger ? td(triggerLabel(trigger)) : t("app.automation.selectTrigger"),
                                count: actions.length,
                            })}
                        </div>
                        <div className="mt-2" style={{ fontSize: 12, color: T.TEXT_HINT }}>
                            {triggerSub}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
