import { useCallback, useDeferredValue, useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { usePage } from "@inertiajs/react";
import useTranslation from "@/Hooks/useTranslation";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { useDealPermissions } from "@/Hooks/useDealPermissions";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useDealWorkspace } from "../../context/DealWorkspaceContext";
import useAnalysisFieldSave from "../../hooks/useAnalysisFieldSave";
import type { UseDealAnalysisReturn } from "../../hooks/useDealAnalysis";
import AnalysisLeadContextPanel from "./AnalysisLeadContextPanel";
import AnalysisHeaderBar from "./AnalysisHeaderBar";
import AnalysisScrollPanel, { type ScrollPanelHandle } from "./AnalysisScrollPanel";
import AnalysisRightRail, { type AnalysisRailTab } from "./AnalysisRightRail";
import AnalysisAnswersPanel from "./AnalysisAnswersPanel";
import AgentAnalysisScreen from "./agent/AgentAnalysisScreen";
import AgentAnalysisFacts from "./agent/AgentAnalysisFacts";
import useDealHeaderData from "../../hooks/useDealHeaderData";
import FlowPanelHeader from "@/Components/Redesign/agent/flow/FlowPanelHeader";
import FlowSideTabs from "@/Components/Redesign/agent/flow/FlowSideTabs";
import FlowStepList, { type FlowStep } from "@/Components/Redesign/agent/flow/FlowStepList";
import useUnderDock, { flowOverlayClass } from "@/Components/Redesign/agent/flow/useUnderDock";
import { buildRailGroups } from "./analysisRailItems";
import { buildScriptItems, computeAnalysisProgress } from "./analysisProgress";
import type { AnalysisScriptItem } from "./types/analysisTypes";

interface Props {
    analysis: UseDealAnalysisReturn;
    dealInfoCategories: any[];
    fields: any[];
    // ponytail: kept for parent compat, not used here (pipeline scope filtering is server-side)
    visibleLeadFieldKeys?: string[] | null;
    analysisScript?: { items: AnalysisScriptItem[] } | null;
    /**
     * "under-dock" on the agent workspace: the analysis opens below the dock
     * (canvas L7-12), steps on the left and the lead's context on the right.
     * The classic deal page keeps the centred modal.
     */
    placement?: "center" | "under-dock";
}

const FOCUSABLE =
    'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/** Stable identity so an absent prop doesn't invalidate memos every render. */
const EMPTY_FIELDS: any[] = [];

/** Text-entry controls where Left/Right must move the caret, never the section. */
const TEXT_ENTRY_TYPES = new Set([
    "text", "search", "url", "tel", "email", "password", "number", "date", "datetime-local", "month", "week", "time",
]);

function isTextEntryFocused(): boolean {
    const el = document.activeElement as HTMLElement | null;
    if (!el) return false;
    if (el.isContentEditable) return true;
    const tag = el.tagName;
    if (tag === "TEXTAREA") return true;
    if (tag === "INPUT") {
        const type = (el as HTMLInputElement).type;
        return TEXT_ENTRY_TYPES.has(type);
    }
    return false;
}

export default function DealAnalysisModal({
    analysis,
    dealInfoCategories,
    fields,
    analysisScript,
    placement,
}: Props) {
    const { deal, setDeal } = useDealWorkspace();
    const dealHeader = useDealHeaderData(deal);
    const { props } = usePage<any>();
    const { t } = useTranslation();
    const { td } = useTd();
    const { save, failedKeys, retry, dismissError, flushAll, subscribeSaving } = useAnalysisFieldSave(deal.id);
    const { canEdit: baseCanEdit, isWatcherOnly } = useDealPermissions(deal);
    // Pure watchers are view-only on analysis (same as tasks/meetings/notes).
    const canEdit = baseCanEdit && !isWatcherOnly;
    const panelRef = useRef<HTMLDivElement>(null);
    const scrollPanelRef = useRef<ScrollPanelHandle>(null);
    const titleId = "analysis-modal-title";
    const underDock = placement === "under-dock";
    useUnderDock(analysis.isOpen && underDock);

    const [railTab, setRailTab] = useState<AnalysisRailTab>("steps");
    /** Focus mode hides both side rails so only the form column is left. */
    const [focusMode, setFocusMode] = useState(false);

    /** Required steps the customer wouldn't answer — persisted on the deal so the
     *  mark survives a reopen. Questions answered in this session are tracked
     *  alongside them: a question's answer is a note, so there is nothing on the
     *  deal to read it back from. */
    const [unanswered, setUnanswered] = useState<Record<string, unknown>>(() => {
        // Absent on a deal payload built before this column existed, and `[]` when
        // the json column is empty — normalise both to a plain object.
        const stored = (deal as any).analysis_unanswered;
        return stored && typeof stored === "object" ? { ...stored } : {};
    });
    const [answeredQuestions, setAnsweredQuestions] = useState<ReadonlySet<string>>(
        () => new Set<string>(),
    );
    const resolvedSteps = useMemo(() => {
        const set = new Set<string>(Object.keys(unanswered));
        answeredQuestions.forEach((k) => set.add(k));
        return set;
    }, [unanswered, answeredQuestions]);
    // Which action raised the missing-information warning. Closing and completing
    // share the same overlay — only the confirming button differs.
    const [confirmIntent, setConfirmIntent] = useState<null | "complete" | "close" | "required">(null);
    // Stepped flow: the centre panel reveals one question at a time. Everything past
    // the current step stays locked until the footer's Next button advances it.
    //
    // Tracked by step key rather than index: conditional fields appear and vanish as
    // answers land, and an index would silently come to point at a different question.
    const [currentKey, setCurrentKey] = useState<string | null>(null);
    const lastIndex = useRef(0);
    const hasSeeded = useRef(false);

    // flushAll() dispatches pending writes right away and minimize() defers the
    // deal reload until they land, so closing never loses an edit.
    const doClose = useCallback(() => {
        analysis.minimize(flushAll());
    }, [flushAll, analysis]);

    // Single flat value store for all custom fields (deal + lead), keyed as field_${id}.
    // IDs are globally unique across the custom_fields table so no collision.
    const [localValues, setLocalValues] = useState<Record<string, any>>(() => ({
        ...(deal.custom_fields_data ?? {}),
        ...((props.leadCustomFieldsData as Record<string, any>) ?? {}),
    }));

    useEffect(() => {
        setLocalValues((prev) => ({
            ...prev,
            ...(deal.custom_fields_data ?? {}),
        }));
    }, [deal.custom_fields_data]);

    useEffect(() => {
        if (props.leadCustomFieldsData) {
            setLocalValues((prev) => ({
                ...prev,
                ...(props.leadCustomFieldsData as Record<string, any>),
            }));
        }
    }, [props.leadCustomFieldsData]);

    const handleFieldChange = useCallback((fieldId: number, value: any) => {
        setLocalValues((prev) => ({ ...prev, [`field_${fieldId}`]: value }));
    }, []);

    // EMPTY_FIELDS, not a fresh `[]`: an inline literal is a new identity every
    // render, which would invalidate every memo below it on each keystroke.
    const leadCustomFields: any[] =
        (props.leadCustomFields as any[] | null | undefined) ?? EMPTY_FIELDS;

    const scriptItems: AnalysisScriptItem[] = useMemo(
        () => buildScriptItems(analysisScript, dealInfoCategories),
        [analysisScript, dealInfoCategories],
    );

    // Sections, the flat step list and progress — all in one pass, shared with the
    // deal-view status card so both use the same denominator.
    const { sections, steps, sectionProgress, totalFilled, totalFields, requiredMissing, filledSteps } = useMemo(
        () => computeAnalysisProgress(scriptItems, fields, localValues, deal, leadCustomFields, resolvedSteps),
        [scriptItems, fields, localValues, deal, leadCustomFields, resolvedSteps],
    );

    // An answer supersedes a "no answer provided" mark: drop it the moment one
    // lands, in state and on the deal, so the footer and the stored record can't
    // disagree. Re-runs harmlessly — clearing empties the list it reads.
    useEffect(() => {
        const stale = Object.keys(unanswered).filter(
            (key) => filledSteps.has(key) || answeredQuestions.has(key),
        );
        if (stale.length === 0) return;

        setUnanswered((prev) => {
            const next = { ...prev };
            stale.forEach((key) => delete next[key]);
            return next;
        });
        stale.forEach((key) => save(`unanswered:${key}`, null));
    }, [filledSteps, answeredQuestions, unanswered, save]);

    const unfilledCount = totalFields - totalFilled;
    const allFilled = totalFields > 0 && unfilledCount === 0;

    // Where the tracked key sits in the current step list. If that step has just
    // been hidden by another answer's show-rules, hold the position it occupied.
    const currentStep = useMemo(() => {
        if (steps.length === 0) return 0;
        const found = currentKey ? steps.findIndex((s) => s.key === currentKey) : -1;
        return found >= 0 ? found : Math.min(lastIndex.current, steps.length - 1);
    }, [steps, currentKey]);

    useEffect(() => {
        lastIndex.current = currentStep;
    }, [currentStep]);

    const activeStep = steps[currentStep];
    const activeStepKey = activeStep?.key ?? null;
    const activeSection = activeStep?.sectionId ?? "";

    // Re-anchor onto whatever now occupies the position, so the next advance moves
    // from where the agent actually is.
    useEffect(() => {
        if (activeStepKey && activeStepKey !== currentKey) setCurrentKey(activeStepKey);
    }, [activeStepKey, currentKey]);

    // Only the current step and the ones already asked are rendered.
    const visibleSteps = useMemo(
        () => steps.slice(0, currentStep + 1),
        [steps, currentStep],
    );

    /** Step keys revealed so far — what the right rail locks against. */
    const unlockedStepKeys = useMemo(
        () => new Set((underDock ? steps : visibleSteps).map((s) => s.key)),
        [underDock, steps, visibleSteps],
    );

    const goToStep = useCallback((index: number) => {
        if (steps.length === 0) return;
        setCurrentKey(steps[Math.max(0, Math.min(index, steps.length - 1))].key);
    }, [steps]);

    // Under the agent dock the script runs one section at a time: opening a
    // section lands on its first question.
    const goToSection = useCallback(
        (sectionId: string) => {
            const first = steps.find((s) => s.sectionId === sectionId);
            if (first) setCurrentKey(first.key);
        },
        [steps],
    );

    // On open, resume at the first step not settled yet, so a part-filled analysis
    // is not walked through from the beginning again.
    useEffect(() => {
        // Not before the real script lands: the category fallback below it has a
        // different step list, and seeding against that would strand the agent.
        if (hasSeeded.current || steps.length === 0 || analysisScript === undefined) return;
        hasSeeded.current = true;
        let lastSettled = -1;
        steps.forEach((s, i) => {
            if (filledSteps.has(s.key) || resolvedSteps.has(s.key)) lastSettled = i;
        });
        setCurrentKey(steps[Math.min(lastSettled + 1, steps.length - 1)].key);
    }, [steps, filledSteps, resolvedSteps, analysisScript]);

    // Fire-and-forget save for lead custom fields
    const handleLeadFieldSave = useCallback((fieldId: number, value: any) => {
        save(`lead_field_${fieldId}`, value);
    }, [save]);

    // Script item field save — routes by updateType (custom_field, details,
    // hibarr_field, contact). Also mirrors the value onto the workspace deal so the
    // Deal Info tab reflects the edit while the modal is still open.
    const handleScriptFieldSave = useCallback((fieldKey: string, value: any, updateType: string) => {
        let key: string;
        if (updateType === "hibarr_field") key = `hibarr:${fieldKey}`;
        else if (updateType === "contact") key = `contact:${fieldKey}`;
        else key = fieldKey;
        save(key, value);

        // Lead custom fields have no home on the deal object — their value already
        // lives in localValues via onFieldChange, so patching the deal here would
        // just graft a stray `lead_field_N` key onto it.
        if (updateType === "lead_custom_field") return;

        setDeal((prev: any) => {
            if (updateType === "hibarr_field") {
                return { ...prev, hibarrFields: { ...(prev.hibarrFields ?? {}), [fieldKey]: value } };
            }
            if (updateType === "contact") {
                return { ...prev, contact: { ...(prev.contact ?? {}), [fieldKey]: value } };
            }
            if (updateType === "custom_field") {
                // fieldKey arrives prefixed (deal_field_12); custom_fields_data is keyed field_12
                const id = fieldKey.replace(/^deal_field_/, "");
                return {
                    ...prev,
                    custom_fields_data: { ...(prev.custom_fields_data ?? {}), [`field_${id}`]: value },
                };
            }
            return { ...prev, [fieldKey]: value };
        });
    }, [save, setDeal]);

    // Core contact field save (Personal Info editable rows)
    const handleContactFieldSave = useCallback((fieldKey: string, value: any) => {
        save(`contact:${fieldKey}`, value);
        setDeal((prev: any) => ({
            ...prev,
            contact: { ...(prev.contact ?? {}), [fieldKey]: value },
        }));
    }, [save, setDeal]);

    /** Mark / unmark a step as one the customer wouldn't answer. Goes through the
     *  same debounced writer as every field edit, so it retries and flushes with them. */
    const toggleUnanswered = useCallback((stepKey: string, on: boolean) => {
        setUnanswered((prev) => {
            const next = { ...prev };
            if (on) next[stepKey] = true;
            else delete next[stepKey];
            return next;
        });
        save(`unanswered:${stepKey}`, on ? true : null);
    }, [save]);

    const handleQuestionAnswered = useCallback((stepKey: string) => {
        setAnsweredQuestions((prev) => new Set(prev).add(stepKey));
    }, []);

    const handleQuestionCleared = useCallback((stepKey: string) => {
        setAnsweredQuestions((prev) => {
            const next = new Set(prev);
            next.delete(stepKey);
            return next;
        });
    }, []);

    const handleCompleteClick = useCallback(() => {
        // Required steps are a hard gate — unlike the empty-field warning, there is
        // no "finish anyway" past them.
        if (requiredMissing > 0) {
            setConfirmIntent("required");
            return;
        }
        if (allFilled) {
            analysis.complete("auto", 0, flushAll());
        } else {
            setConfirmIntent("complete");
        }
    }, [allFilled, analysis, flushAll, requiredMissing]);

    // Closing raises the same missing-information warning as completing does.
    const requestClose = useCallback(() => {
        if (unfilledCount > 0) setConfirmIntent("close");
        else doClose();
    }, [unfilledCount, doClose]);

    const handleJump = useCallback(
        (id: string) => {
            if (underDock) {
                goToSection(id);
                return;
            }
            // A section no step has reached yet is not rendered — ignore the jump.
            if (!visibleSteps.some((s) => s.sectionId === id)) return;
            scrollPanelRef.current?.scrollToSection(id);
        },
        [underDock, goToSection, visibleSteps],
    );

    const handleKeyDown = useCallback(
        (e: React.KeyboardEvent) => {
            if (e.key === "Escape") {
                if (confirmIntent) {
                    setConfirmIntent(null);
                } else {
                    requestClose();
                }
                return;
            }

            // Left/Right step between sections — but never when the caret is in a
            // text field, and never inside a checkbox/radio group, where the group
            // owns those keys for moving between its own options.
            if (e.key === "ArrowLeft" || e.key === "ArrowRight") {
                if (confirmIntent) return;
                if (isTextEntryFocused()) return;
                const active = document.activeElement as HTMLElement | null;
                if (active?.closest("[data-option-group]")) return;
                e.preventDefault();
                if (underDock) {
                    const ids = steps.map((s) => s.sectionId).filter((id, i, all) => all.indexOf(id) === i);
                    const target = ids[ids.indexOf(activeSection) + (e.key === "ArrowRight" ? 1 : -1)];
                    if (target) goToSection(target);
                } else {
                    goToStep(currentStep + (e.key === "ArrowRight" ? 1 : -1));
                }
                return;
            }

            if (e.key !== "Tab") return;
            const panel = panelRef.current;
            if (!panel) return;
            const focusable = Array.from(panel.querySelectorAll<HTMLElement>(FOCUSABLE));
            if (!focusable.length) return;
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (e.shiftKey) {
                if (document.activeElement === first) { e.preventDefault(); last.focus(); }
            } else {
                if (document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        },
        [confirmIntent, requestClose, goToStep, currentStep, underDock, steps, activeSection, goToSection],
    );

    useEffect(() => {
        if (analysis.isOpen) {
            const panel = panelRef.current;
            // Under the agent dock the cursor goes to the question, not the close button.
            const first =
                (underDock && panel?.querySelector<HTMLElement>(".agent-an input:not([disabled]), .agent-an textarea:not([disabled]), .agent-an button")) ||
                panel?.querySelector<HTMLElement>(FOCUSABLE);
            first?.focus({ preventScroll: true });
        }
    }, [analysis.isOpen, underDock]);

    const leadName = (deal as any).client_name || deal.contact?.client_name || "";

    // Per-step rows for the right rail, resolved the same way the centre renders them.
    //
    // Built off a deferred copy of the value store: the rail can be 100+ rows and
    // rebuilding/re-rendering it on every keystroke is what made typing feel heavy.
    // React keeps the input responsive and repaints the rail at lower priority —
    // it trails by a frame or two, which is invisible for a read-only summary.
    const deferredValues = useDeferredValue(localValues);
    const railGroups = useMemo(
        () => buildRailGroups(sections, fields, leadCustomFields, deferredValues, deal, unlockedStepKeys, t),
        [sections, fields, leadCustomFields, deferredValues, deal, unlockedStepKeys, t],
    );

    if (!analysis.isOpen || typeof document === "undefined") return null;

    const flowTitle = t("pages.agent_workspace.flow.analysis_title", {
        name: [leadName, deal.name].filter(Boolean).join(" · "),
    });

    // The script prop is synchronous, so `undefined` means genuinely not loaded —
    // show the shell as its own loading state rather than the category fallback,
    // which would render a structure the real script is about to replace.
    if (analysisScript === undefined) {
        return createPortal(
            <div className={flowOverlayClass(underDock)}>
                <div
                    className="analysis-modal-panel"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby={titleId}
                >
                    {underDock ? (
                        <FlowPanelHeader
                            titleId={titleId}
                            name={leadName}
                            title={flowTitle}
                            subtitle={t("pages.agent_workspace.flow.saves")}
                            onClose={doClose}
                        />
                    ) : (
                        <>
                            <AnalysisHeaderBar
                                leadName={leadName}
                                isCompleted={false}
                                totalFilled={0}
                                totalFields={0}
                                onMinimize={doClose}
                            />
                            <span id={titleId} className="sr-only">
                                {t("pages.deals.view.analysis.sr_title", { name: leadName })}
                            </span>
                        </>
                    )}
                    <div className="flex flex-1 min-h-0 items-center justify-center bg-dr-surface-2">
                        <div className="text-center px-6">
                            <div
                                className="mx-auto mb-3 h-8 w-8 animate-spin rounded-full border-2 border-slate-300 border-t-slate-700"
                                aria-hidden
                            />
                            <p className="m-0 text-sm text-dr-text-muted">{td("Loading analysis script…", { source: "en" })}</p>
                        </div>
                    </div>
                </div>
            </div>,
            document.body,
        );
    }

    // Derive per-deal and per-lead slices of localValues for downstream components
    const dealFieldValues = localValues;
    const leadFieldValues = localValues;

    const flowSteps: FlowStep[] = railGroups.map((group) => ({
        key: group.sectionId,
        label: String(td(group.sectionTitle, { source: "en" })),
        state:
            group.sectionId === activeSection
                ? "current"
                : // Questions never count as filled in the rail; an answered or
                  // "no answer" question is settled all the same.
                  group.steps.length > 0 &&
                    group.steps.every((step) => step.filled || resolvedSteps.has(step.stepKey))
                  ? "done"
                  : "todo",
        locked: group.locked,
    }));
    const leadContext = (
        <AnalysisLeadContextPanel
            leadCustomFields={leadCustomFields}
            leadCustomFieldsData={leadFieldValues}
            onLeadCustomFieldSave={handleLeadFieldSave}
            onLeadCustomFieldChange={handleFieldChange}
            onContactFieldSave={handleContactFieldSave}
            canEdit={canEdit}
            showProfile={!underDock}
        />
    );

    return createPortal(
        <div className={flowOverlayClass(underDock)}>
            <div
                ref={panelRef}
                className={`analysis-modal-panel${focusMode ? " analysis-focus" : ""}`}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                onKeyDown={handleKeyDown}
                onScroll={(e) => {
                    // The panel must never scroll. It's overflow:hidden, so a stray
                    // focus/scrollIntoView would strand the header off-screen with no
                    // scrollbar to recover. (target check: only self, never children.)
                    if (e.target !== e.currentTarget) return;
                    const el = e.currentTarget;
                    el.scrollTop = 0;
                    el.scrollLeft = 0;
                }}
            >
                {underDock ? (
                    <FlowPanelHeader
                        titleId={titleId}
                        name={leadName}
                        title={flowTitle}
                        subtitle={[
                            // Counted in sections, as the steps on the left are.
                            flowSteps.length > 0
                                ? t("pages.agent_workspace.flow.answered_of", {
                                      done: flowSteps.filter((step) => step.state === "done").length,
                                      total: flowSteps.length,
                                  })
                                : "",
                            t("pages.agent_workspace.flow.saves"),
                        ]
                            .filter(Boolean)
                            .join(" · ")}
                        subscribeSaving={subscribeSaving}
                        leadId={deal.lead_id ?? deal.contact?.id}
                        onClose={requestClose}
                    />
                ) : (
                    /* Navy header */
                    <AnalysisHeaderBar
                        leadName={leadName}
                        isCompleted={analysis.isCompleted}
                        totalFilled={totalFilled}
                        totalFields={totalFields}
                        subscribeSaving={subscribeSaving}
                        onMinimize={requestClose}
                        trailingActions={
                            <FocusModeButton active={focusMode} onToggle={() => setFocusMode((v) => !v)} />
                        }
                    />
                )}

                {/* 3-column body; under the dock: steps | form | lead context and answers */}
                <div className={underDock ? "agent-flow__body" : "analysis-3col-body"}>
                    {underDock ? (
                        <div className="agent-flow__left">
                            <FlowStepList steps={flowSteps} onJump={handleJump} />
                        </div>
                    ) : (
                        /* Left — lead context */
                        <div className="analysis-3col-left">{leadContext}</div>
                    )}

                    {/* Center — scroll panel with all sections */}
                    <div className="analysis-3col-center">
                        {underDock ? (
                            <AgentAnalysisScreen
                                sections={sections}
                                steps={steps}
                                activeSection={activeSection}
                                onGoToSection={goToSection}
                                values={dealFieldValues}
                                canEdit={canEdit}
                                unanswered={unanswered}
                                filledSteps={filledSteps}
                                answeredQuestions={answeredQuestions}
                                onFieldUpdate={handleScriptFieldSave}
                                onFieldChange={handleFieldChange}
                                onToggleUnanswered={toggleUnanswered}
                                onQuestionAnswered={handleQuestionAnswered}
                                onQuestionCleared={handleQuestionCleared}
                                subscribeSaving={subscribeSaving}
                                hasFailedSaves={failedKeys.length > 0}
                                requiredMissing={requiredMissing}
                                totalMissing={unfilledCount}
                                isCompleting={analysis.isCompleting}
                                onComplete={handleCompleteClick}
                            />
                        ) : (
                        <AnalysisScrollPanel
                            ref={scrollPanelRef}
                            sections={sections}
                            visibleSteps={visibleSteps}
                            currentKey={activeStepKey}
                            currentStep={currentStep}
                            stepCount={steps.length}
                            onPrevStep={() => goToStep(currentStep - 1)}
                            onNextStep={() => goToStep(currentStep + 1)}
                            onComplete={handleCompleteClick}
                            requiredMissing={requiredMissing}
                            isCompleting={analysis.isCompleting}
                            totalMissing={unfilledCount}
                            localDealFieldValues={dealFieldValues}
                            canEdit={canEdit}
                            sectionProgress={sectionProgress}
                            totalFilled={totalFilled}
                            totalFields={totalFields}
                            onFieldUpdate={handleScriptFieldSave}
                            onFieldChange={handleFieldChange}
                            unanswered={unanswered}
                            filledSteps={filledSteps}
                            answeredQuestions={answeredQuestions}
                            onToggleUnanswered={toggleUnanswered}
                            onQuestionAnswered={handleQuestionAnswered}
                            onQuestionCleared={handleQuestionCleared}
                        />
                        )}
                    </div>

                    {underDock ? (
                        <div className="agent-flow__right">
                            <FlowSideTabs
                                tabs={[
                                    {
                                        key: "context",
                                        label: t("pages.agent_workspace.flow.lead_context"),
                                        content: (
                                            <AgentAnalysisFacts
                                                deal={deal}
                                                railGroups={railGroups}
                                                valueText={deal.value != null || deal.value_breakdown?.final_value != null ? dealHeader.value : ""}
                                                onJump={handleJump}
                                            />
                                        ),
                                    },
                                    {
                                        key: "answers",
                                        label: t("pages.agent_workspace.flow.steps_tab"),
                                        content: (
                                            <AnalysisAnswersPanel
                                                groups={railGroups}
                                                activeSection={activeSection}
                                                activeStepKey={activeStepKey}
                                                onJump={handleJump}
                                            />
                                        ),
                                    },
                                ]}
                            />
                        </div>
                    ) : (
                    /* Right — script steps / captured answers + Complete */
                    <div className="analysis-3col-right analysis-3col-right--wide">
                        <AnalysisRightRail
                            groups={railGroups}
                            activeSection={activeSection}
                            activeStepKey={activeStepKey}
                            onJump={handleJump}
                            totalFilled={totalFilled}
                            totalFields={totalFields}
                            allFilled={allFilled}
                            requiredMissing={requiredMissing}
                            reachedEnd={currentStep >= steps.length - 1}
                            isCompleting={analysis.isCompleting}
                            onComplete={handleCompleteClick}
                            tab={railTab}
                            onTabChange={setRailTab}
                        />
                    </div>
                    )}
                </div>

                {/* Failed-save retry banner */}
                {failedKeys.length > 0 && (
                    <div
                        style={{
                            position: "absolute",
                            bottom: 12,
                            left: "50%",
                            transform: "translateX(-50%)",
                            background: "#fff",
                            border: "1px solid #fca5a5",
                            borderRadius: 8,
                            padding: "8px 14px",
                            display: "flex",
                            alignItems: "center",
                            gap: 10,
                            boxShadow: "0 4px 12px rgba(0,0,0,0.1)",
                            zIndex: 40,
                            maxWidth: 380,
                        }}
                    >
                        <svg className="w-4 h-4 text-red-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                            <path strokeLinecap="round" strokeLinejoin="round" d="M12 9v2m0 4h.01M21 12A9 9 0 113 12a9 9 0 0118 0z" />
                        </svg>
                        <span className="text-sm text-dr-gray-darker flex-1">
                            {t(failedKeys.length === 1 ? "pages.deals.view.analysis.save_failed_one" : "pages.deals.view.analysis.save_failed_other", { count: failedKeys.length })} —{" "}
                            <button
                                type="button"
                                className="underline font-medium text-dr-text"
                                onClick={() => failedKeys.forEach((f) => retry(f.key))}
                            >
                                {t("pages.deals.view.analysis.retry")}
                            </button>
                        </span>
                        <button
                            type="button"
                            className="text-dr-text-hint hover:text-dr-text-muted"
                            onClick={() => failedKeys.forEach((f) => dismissError(f.key))}
                            aria-label={t("pages.deals.common.dismiss")}
                        >
                            <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                                <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                )}

                {/* Missing-information warning — raised by both Complete and Close */}
                {confirmIntent && (
                    <div
                        style={{
                            position: "absolute",
                            inset: 0,
                            background: "rgba(255,255,255,0.97)",
                            zIndex: 50,
                            borderRadius: 14,
                            display: "flex",
                            alignItems: "center",
                            justifyContent: "center",
                            padding: "40px 32px",
                        }}
                    >
                        <div style={{ textAlign: "center", maxWidth: 380 }}>
                            <div style={{ fontSize: 44, marginBottom: 16 }}>⚠️</div>
                            <h3
                                style={{
                                    fontSize: 20,
                                    fontWeight: 700,
                                    color: T.TEXT,
                                    marginBottom: 10,
                                    lineHeight: 1.3,
                                }}
                            >
                                {confirmIntent === "required"
                                    ? t("pages.deals.view.analysis.required_open_title")
                                    : t("pages.deals.view.analysis.missing_info_title")}
                            </h3>
                            <p
                                style={{
                                    fontSize: 14,
                                    color: T.TEXT_MUTED,
                                    marginBottom: 28,
                                    lineHeight: 1.6,
                                }}
                            >
                                {confirmIntent === "required" ? (
                                    <>
                                        <strong style={{ color: T.TEXT }}>
                                            {t(
                                                requiredMissing === 1 ? "pages.deals.view.analysis.required_step_one" : "pages.deals.view.analysis.required_step_other",
                                                { count: requiredMissing },
                                            )}
                                        </strong>{" "}
                                        {t(
                                            requiredMissing === 1
                                                ? "pages.deals.view.analysis.required_hint_one"
                                                : "pages.deals.view.analysis.required_hint_other",
                                        )}
                                    </>
                                ) : (
                                    <>
                                        <strong style={{ color: T.TEXT }}>
                                            {t(
                                                unfilledCount === 1
                                                    ? "pages.deals.view.analysis.empty_field_one"
                                                    : "pages.deals.view.analysis.empty_field_other",
                                                { count: unfilledCount },
                                            )}
                                        </strong>
                                        .{" "}
                                        {confirmIntent === "complete"
                                            ? t("pages.deals.view.analysis.complete_warning")
                                            : t("pages.deals.view.analysis.close_warning")}
                                    </>
                                )}
                            </p>
                            <div style={{ display: "flex", gap: 12, justifyContent: "center", flexWrap: "wrap" }}>
                                <button
                                    type="button"
                                    className="dr-btn dr-btn-ghost"
                                    onClick={() => setConfirmIntent(null)}
                                >
                                    {confirmIntent === "required"
                                        ? t("pages.deals.view.analysis.back_to_script")
                                        : t("pages.deals.view.analysis.go_back_fill")}
                                </button>
                                {/* No escape hatch for required steps — that is the point of them. */}
                                {confirmIntent !== "required" && (
                                    <button
                                        type="button"
                                        className="dr-btn dr-btn-primary"
                                        disabled={analysis.isCompleting}
                                        style={{ background: T.NAVY }}
                                        onClick={() => {
                                            const intent = confirmIntent;
                                            setConfirmIntent(null);
                                            if (intent === "complete") analysis.complete("manual", unfilledCount, flushAll());
                                            else doClose();
                                        }}
                                    >
                                        {confirmIntent === "complete" ? t("pages.deals.view.analysis.finish_anyway") : t("pages.deals.view.analysis.close_anyway")}
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>
                )}

            </div>
        </div>,
        document.body,
    );
}

/** Header toggle for focus mode — labelled, since it changes the whole layout. */
function FocusModeButton({ active, onToggle }: { active: boolean; onToggle: () => void }) {
    const { t } = useTranslation();

    return (
        <button
            type="button"
            aria-pressed={active}
            title={
                active
                    ? t("pages.deals.view.analysis.focus_restore")
                    : t("pages.deals.view.analysis.focus_hide")
            }
            onClick={onToggle}
            className="inline-flex items-center gap-1.5 h-8 px-2.5 rounded-md text-xs font-semibold whitespace-nowrap transition-colors"
            style={{
                color: active ? "#fff" : "rgba(255,255,255,0.7)",
                backgroundColor: active ? "rgba(255,255,255,0.16)" : "rgba(255,255,255,0.08)",
            }}
            onMouseEnter={(e) => {
                (e.currentTarget as HTMLElement).style.backgroundColor = "rgba(255,255,255,0.24)";
                (e.currentTarget as HTMLElement).style.color = "#fff";
            }}
            onMouseLeave={(e) => {
                (e.currentTarget as HTMLElement).style.backgroundColor = active
                    ? "rgba(255,255,255,0.16)"
                    : "rgba(255,255,255,0.08)";
                (e.currentTarget as HTMLElement).style.color = active ? "#fff" : "rgba(255,255,255,0.7)";
            }}
        >
            <svg className="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                {active ? (
                    // Arrows pointing out — click to bring the panels back
                    <path strokeLinecap="round" strokeLinejoin="round" d="M9 20H4v-5m0 5l6-6m5-9h5v5m0-5l-6 6" />
                ) : (
                    // Arrows pointing in — click to collapse the panels
                    <path strokeLinecap="round" strokeLinejoin="round" d="M4 14h5v5m-5 0l6-6m10-4h-5V4m5 0l-6 6" />
                )}
            </svg>
            {active ? t("pages.deals.view.analysis.focus_exit") : t("pages.deals.view.analysis.focus_enter")}
        </button>
    );
}
