import { useState, type CSSProperties } from "react";
import { Popover } from "antd";
import { usePage } from "@inertiajs/react";
import { Deal } from "@/Types/api/deals";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import { isDealEffectivelyLocked } from "@/lib/dealOutcome";
import {
    isStageRequirementMet,
    type StageRequirementCondition,
} from "../../adapters/stageRequirementEvaluator";
import { useDealWorkspace } from "../../context/DealWorkspaceContext";
import useDealPipeline from "../../hooks/useDealPipeline";
import useHScroll from "../../hooks/useHScroll";
import type { DealInfoCoreSectionId, DealInfoSectionId } from "../../types";
import {
    DEAL_INFO_CATEGORY_SECTION_MAP,
    toCategorySectionId,
} from "../../config/dealInfoSections";
import Button from "@/Components/Redesign/primitives/Button";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import Icon from "@/Components/Redesign/primitives/Icon";
import { DealModal } from "../primitives/DealModal";
import ScrollArrow from "@/Components/Redesign/primitives/ScrollArrow";
import {
    REDESIGN_RADIUS as R,
    REDESIGN_TOKENS as T,
    REDESIGN_TYPE as TYPE,
} from "@/Components/Redesign/tokens";

interface DealPipelineStepperProps {
    deal: Deal;
    permissions: Record<string, string>;
    /** Jump to Deal info so the user can complete a required field. */
    onGoToField?: (target: {
        section: DealInfoSectionId;
        fieldKey: string;
    }) => void;
    /**
     * "chips" (default): the deal page's stage pills in a card. "ramp": the
     * agent workspace's segmented bar, navy for stages behind, blue for the
     * current one (canvas L7-10). Both move stages and show requirements the
     * same way; the ramp lists requirements in the "Stage requirements" dialog.
     */
    variant?: "chips" | "ramp";
    /**
     * Ramp only: show the "Stage requirements" button under the bars. The
     * agent contact page lists the next stage's conditions in its own panel
     * (canvas L7-10) and turns this off.
     */
    showProgression?: boolean;
}

const HIBARR_FIELD_SECTION: Partial<Record<string, DealInfoCoreSectionId>> = {
    purchase_timeline: "preftimeline",
    motivation: "preftimeline",
    strategy_meeting_booked: "preftimeline",
    downpayment_paid: "preftimeline",
    inspection_trip_date: "preftimeline",
    interested_in: "preftimeline",
    budget_range: "preftimeline",
    deposit_confirmation: "funding",
    reservation_agreement: "funding",
    sales_contract: "funding",
    message: "support",
    value: "general",
    name: "general",
    close_date: "general",
    category_id: "general",
};

export function resolveSectionForField(
    field: string,
    customFields: Array<{
        id: number;
        custom_field_category_id?: number | string;
    }>,
): DealInfoSectionId | null {
    const base = field.includes(".")
        ? field.slice(field.lastIndexOf(".") + 1)
        : field;

    if (base.startsWith("custom_field_")) {
        const id = Number(base.replace("custom_field_", ""));
        const def = customFields.find((f) => Number(f.id) === id);
        const categoryId =
            def?.custom_field_category_id != null
                ? Number(def.custom_field_category_id)
                : null;
        if (categoryId != null && categoryId > 0) {
            // Mapped categories land under a core section; unmapped get category-N.
            const mappedCore = DEAL_INFO_CATEGORY_SECTION_MAP[categoryId];
            if (mappedCore) return mappedCore;
            return toCategorySectionId(categoryId);
        }
        // Prefer later/general surfaces over a dead-end.
        return "general";
    }

    return HIBARR_FIELD_SECTION[base] ?? null;
}

/** Normalize condition field keys so highlight selectors can match anchors. */
export function normalizeFieldKey(field: string): string {
    const base = field.includes(".")
        ? field.slice(field.lastIndexOf(".") + 1)
        : field;
    // Automation stores custom fields as custom_field_{id}; Deal info
    // also anchors field_{id} — highlight tries both client-side, this is
    // the primary key passed upstream.
    return base;
}

function hasAllPermission(permissions: Record<string, string>, key: string) {
    return permissions?.[key] === "all";
}

const OPERATOR_LABEL_KEYS: Record<string, string> = {
    "=": "pages.deals.view.op.is",
    ">": "pages.deals.view.op.more_than",
    "<": "pages.deals.view.op.less_than",
    contains: "pages.deals.view.op.contains",
    exists: "pages.deals.view.op.exists",
    changed: "pages.deals.view.op.changed",
};

function humanizeField(field: string) {
    const last = field.split(".").pop() ?? field;
    return last
        .replace(/[_-]+/g, " ")
        .replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function formatConditionValue(value: unknown): string {
    if (Array.isArray(value)) {
        return value.map(formatConditionValue).join(", ");
    }
    return String(value ?? "");
}

function RequirementConditionRows({
    deal,
    requirements,
    onOpenField,
    openFieldLabel = "Open",
    doneLabel = "Done",
}: {
    deal: Deal;
    requirements: StageRequirementCondition[];
    onOpenField?: (field: string) => void;
    openFieldLabel?: string;
    doneLabel?: string;
}) {
    const { td } = useTd();
    const { t } = useTranslation();

    return (
        <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
            {requirements.map((condition, i) => {
                const rawLabel =
                    condition.label?.trim() || humanizeField(condition.field);
                const label = td(rawLabel, { source: "en" });
                const opKey = OPERATOR_LABEL_KEYS[condition.operator];
                const opLabel = opKey ? t(opKey) : condition.operator;
                const showValue =
                    condition.operator !== "exists" &&
                    condition.operator !== "changed";
                const valueText = showValue
                    ? formatConditionValue(condition.value)
                    : "";
                const canJump = Boolean(onOpenField);
                const isMet = isStageRequirementMet(deal, condition);

                return (
                    <button
                        key={i}
                        type="button"
                        onClick={() => onOpenField?.(condition.field)}
                        disabled={!canJump}
                        aria-label={
                            isMet
                                ? `${label}: ${doneLabel}`
                                : undefined
                        }
                        style={{
                            display: "flex",
                            flexDirection: "column",
                            gap: 3,
                            padding: "8px 10px",
                            background: isMet ? T.GREEN_LIGHT : T.SURFACE_2,
                            border: `1px solid ${
                                isMet ? T.GREEN_MID : T.BORDER_SOFT
                            }`,
                            borderRadius: R.SM,
                            textAlign: "left",
                            cursor: canJump ? "pointer" : "default",
                            fontFamily: "inherit",
                            width: "100%",
                        }}
                    >
                        <span
                            style={{
                                fontSize: TYPE.CAPTION,
                                fontWeight: 600,
                                color: isMet ? T.GREEN : T.TEXT_MUTED,
                                letterSpacing: "0.02em",
                                lineHeight: 1.3,
                                display: "flex",
                                alignItems: "center",
                                justifyContent: "space-between",
                                gap: 8,
                            }}
                        >
                            <span
                                style={{
                                    display: "inline-flex",
                                    alignItems: "center",
                                    gap: 6,
                                    minWidth: 0,
                                }}
                            >
                                {isMet ? (
                                    <span
                                        aria-hidden="true"
                                        style={{
                                            width: 16,
                                            height: 16,
                                            borderRadius: "50%",
                                            flexShrink: 0,
                                            background: T.GREEN,
                                            color: T.WHITE,
                                            display: "inline-flex",
                                            alignItems: "center",
                                            justifyContent: "center",
                                        }}
                                    >
                                        <Icon
                                            name="check"
                                            size={10}
                                            color="currentColor"
                                        />
                                    </span>
                                ) : null}
                                <span
                                    style={{
                                        textDecoration: isMet
                                            ? "line-through"
                                            : undefined,
                                        opacity: isMet ? 0.85 : 1,
                                    }}
                                >
                                    {label}
                                </span>
                            </span>
                            {isMet ? (
                                <span
                                    style={{
                                        color: T.GREEN,
                                        fontWeight: 700,
                                        whiteSpace: "nowrap",
                                    }}
                                >
                                    {doneLabel}
                                </span>
                            ) : canJump ? (
                                <span
                                    style={{
                                        color: T.BLUE,
                                        fontWeight: 700,
                                        whiteSpace: "nowrap",
                                    }}
                                >
                                    {openFieldLabel} →
                                </span>
                            ) : null}
                        </span>
                        <span
                            style={{
                                fontSize: TYPE.BODY,
                                lineHeight: 1.35,
                                color: isMet ? T.GREEN : T.TEXT,
                                opacity: isMet ? 0.9 : 1,
                            }}
                        >
                            <span
                                style={{
                                    color: isMet ? T.GREEN : T.TEXT_HINT,
                                    fontWeight: 500,
                                }}
                            >
                                {opLabel}
                            </span>
                            {showValue && valueText !== "" ? (
                                <>
                                    {" "}
                                    <span
                                        style={{
                                            fontWeight: 700,
                                            color: isMet ? T.GREEN : T.NAVY,
                                        }}
                                    >
                                        {valueText}
                                    </span>
                                </>
                            ) : null}
                        </span>
                    </button>
                );
            })}
        </div>
    );
}

function StageRequirementsPopup({
    deal,
    stageName,
    requirementsLabel,
    requirements,
    onOpenField,
    openFieldLabel,
    doneLabel,
}: {
    deal: Deal;
    stageName: string;
    requirementsLabel: string;
    requirements: StageRequirementCondition[];
    onOpenField?: (field: string) => void;
    openFieldLabel: string;
    doneLabel: string;
}) {
    const metCount = requirements.filter((c) =>
        isStageRequirementMet(deal, c),
    ).length;
    const allMet =
        requirements.length > 0 && metCount === requirements.length;

    return (
        <div style={{ width: 280, maxWidth: "calc(100vw - 32px)" }}>
            <div
                style={{
                    fontSize: TYPE.BODY,
                    fontWeight: 700,
                    color: T.TEXT,
                    lineHeight: 1.3,
                }}
            >
                {stageName}
            </div>
            <div
                style={{
                    marginTop: 4,
                    marginBottom: 10,
                    fontSize: TYPE.CAPTION,
                    color: allMet ? T.GREEN : T.TEXT_MUTED,
                    lineHeight: 1.3,
                    display: "flex",
                    alignItems: "center",
                    justifyContent: "space-between",
                    gap: 8,
                }}
            >
                <span>{requirementsLabel}</span>
                {requirements.length > 0 ? (
                    <span style={{ fontWeight: 600, whiteSpace: "nowrap" }}>
                        {metCount}/{requirements.length}
                    </span>
                ) : null}
            </div>
            <RequirementConditionRows
                deal={deal}
                requirements={requirements}
                onOpenField={onOpenField}
                openFieldLabel={openFieldLabel}
                doneLabel={doneLabel}
            />
        </div>
    );
}

/** Ported from v2.2's Stepper card (deal-v2-2.jsx:1137-1189). */
export default function DealPipelineStepper({
    deal: dealProp,
    permissions,
    onGoToField,
    variant = "chips",
    showProgression = true,
}: DealPipelineStepperProps) {
    const { td } = useTd();
    const { t } = useTranslation();
    // Prefer workspace deal so requirement "done" state updates after inline edits.
    const { deal: workspaceDeal } = useDealWorkspace();
    const deal = workspaceDeal ?? dealProp;
    const canChangeStages = hasAllPermission(permissions, "change_deal_stages");
    const pipeline = useDealPipeline(deal, canChangeStages);
    const page = usePage<any>().props;
    const stageRequirements = page.stageAutomationRequirements as
        | Record<number, StageRequirementCondition[]>
        | undefined;
    const customFields = (page.fields ?? []) as Array<{
        id: number;
        custom_field_category_id?: number | string;
    }>;
    const scroll = useHScroll();
    const hasOverflow = scroll.overflow.left || scroll.overflow.right;
    const [pendingStageId, setPendingStageId] = useState<number | null>(null);
    const [progressionOpen, setProgressionOpen] = useState(false);
    /** Controlled so "Open field" can dismiss the stage-requirements popover. */
    const [openRequirementsStageId, setOpenRequirementsStageId] = useState<
        number | null
    >(null);

    const currentIdx = pipeline.stages.findIndex(
        (stage) => stage.id === pipeline.currentStageId,
    );
    const dealLocked = isDealEffectivelyLocked(deal);
    const hasAnyRequirements = Object.values(stageRequirements ?? {}).some(
        (conditions) => !!conditions?.length,
    );

    const handleOpenField = (field: string) => {
        const section = resolveSectionForField(field, customFields);
        if (!section || !onGoToField) return;
        // Close any open requirements surface (popover hover/click or full modal).
        setOpenRequirementsStageId(null);
        setProgressionOpen(false);
        onGoToField({ section, fieldKey: normalizeFieldKey(field) });
    };

    const handleClick = (
        stage: (typeof pipeline.stages)[number],
        index: number,
    ) => {
        if (index === currentIdx || !canChangeStages || dealLocked) return;
        const isJump = Math.abs(index - currentIdx) > 1 || index < currentIdx;
        if (isJump) setPendingStageId(stage.id);
        else pipeline.updateStage(stage.id);
    };

    const pendingStage = pipeline.stages.find(
        (stage) => stage.id === pendingStageId,
    );

    const openFieldLabel = t("pages.deals.header.pipeline.open_field");
    const doneLabel = t("pages.deals.header.pipeline.requirement_done");

    const dialogs = (
        <>
                <ConfirmDialog
                    open={pendingStage != null}
                    title={t("pages.deals.stage_jump_confirm_title")}
                    message={t("pages.deals.stage_jump_confirm_message", {
                        stage: pendingStage ? td(pendingStage.name, { source: "en" }) : "",
                    })}
                    confirmLabel={t("pages.deals.stage_jump_confirm_action")}
                    onCancel={() => setPendingStageId(null)}
                    onConfirm={() => {
                        if (pendingStage) pipeline.updateStage(pendingStage.id);
                        setPendingStageId(null);
                    }}
                />

                <DealModal
                    open={progressionOpen}
                    title={t("pages.deals.header.pipeline.progression_title")}
                    onClose={() => setProgressionOpen(false)}
                >
                    <p
                        style={{
                            margin: "0 0 16px",
                            fontSize: TYPE.BODY,
                            color: T.TEXT_MUTED,
                            lineHeight: 1.45,
                        }}
                    >
                        {t("pages.deals.header.pipeline.progression_intro")}
                    </p>
                    <div style={{ display: "flex", flexDirection: "column", gap: 12 }}>
                        {pipeline.stages.map((stage, index) => {
                            const isActive = stage.id === pipeline.currentStageId;
                            const accent = stage.label_color || T.BLUE;
                            const requirements = stageRequirements?.[stage.id] ?? [];
                            const hasRequirements = requirements.length > 0;

                            return (
                                <div
                                    key={stage.id}
                                    style={{
                                        border: `1px solid ${
                                            isActive ? accent : T.BORDER
                                        }`,
                                        borderRadius: R.MD,
                                        padding: 12,
                                        background: isActive
                                            ? `${accent}12`
                                            : T.SURFACE,
                                    }}
                                >
                                    <div
                                        style={{
                                            display: "flex",
                                            alignItems: "center",
                                            gap: 8,
                                            marginBottom: hasRequirements ? 10 : 0,
                                        }}
                                    >
                                        <span
                                            aria-hidden="true"
                                            style={{
                                                width: 8,
                                                height: 8,
                                                borderRadius: "50%",
                                                flexShrink: 0,
                                                background: accent,
                                            }}
                                        />
                                        <span
                                            style={{
                                                fontSize: TYPE.BODY,
                                                fontWeight: 700,
                                                color: T.TEXT,
                                                lineHeight: 1.3,
                                            }}
                                        >
                                            {td(stage.name, { source: "en" })}
                                        </span>
                                        {isActive ? (
                                            <span
                                                style={{
                                                    marginLeft: "auto",
                                                    fontSize: TYPE.CAPTION,
                                                    fontWeight: 600,
                                                    color: accent,
                                                }}
                                            >
                                                {t(
                                                    "pages.deals.header.pipeline.progression_current",
                                                )}
                                            </span>
                                        ) : (
                                            <span
                                                style={{
                                                    marginLeft: "auto",
                                                    fontSize: TYPE.CAPTION,
                                                    color: T.TEXT_HINT,
                                                }}
                                            >
                                                {t(
                                                    "pages.deals.header.pipeline.progression_step",
                                                    { n: index + 1 },
                                                )}
                                            </span>
                                        )}
                                    </div>
                                    {hasRequirements ? (
                                        <>
                                            <div
                                                style={{
                                                    marginBottom: 8,
                                                    fontSize: TYPE.CAPTION,
                                                    color: T.TEXT_MUTED,
                                                }}
                                            >
                                                {t(
                                                    "pages.deals.header.pipeline.requirements_label",
                                                )}
                                            </div>
                                            <RequirementConditionRows
                                                deal={deal}
                                                requirements={requirements}
                                                onOpenField={
                                                    onGoToField
                                                        ? handleOpenField
                                                        : undefined
                                                }
                                                openFieldLabel={openFieldLabel}
                                                doneLabel={doneLabel}
                                            />
                                        </>
                                    ) : (
                                        <div
                                            style={{
                                                fontSize: TYPE.CAPTION,
                                                color: T.TEXT_HINT,
                                            }}
                                        >
                                            {t(
                                                "pages.deals.header.pipeline.progression_none",
                                            )}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </DealModal>
        </>
    );

    if (variant === "ramp") {
        const locked = !canChangeStages || dealLocked || pipeline.isUpdating;
        return (
            <div className="dr-stage-ramp" data-tour="deal-stage-requirements">
                <ol className="dr-stage-ramp__steps" style={{ "--dr-stage-count": Math.max(1, pipeline.stages.length) } as CSSProperties}>
                    {pipeline.stages.map((stage, index) => {
                        const state = index < currentIdx ? "done" : index === currentIdx ? "current" : "ahead";
                        const name = td(stage.name, { source: "en" });
                        return (
                            <li key={stage.id} className={`dr-stage-ramp__step dr-stage-ramp__step--${state}`}>
                                <button
                                    type="button"
                                    className="dr-stage-ramp__button"
                                    onClick={() => handleClick(stage, index)}
                                    aria-current={state === "current" ? "step" : undefined}
                                    disabled={locked}
                                    title={name}
                                >
                                    <span className="dr-stage-ramp__bar" aria-hidden="true" />
                                    <span className="dr-stage-ramp__name">
                                        {name}
                                        {state === "current" ? (
                                            <span className="dr-stage-ramp__tag"> · {t("pages.deals.header.pipeline.now")}</span>
                                        ) : index === currentIdx + 1 ? (
                                            <span className="dr-stage-ramp__tag"> · {t("pages.deals.header.pipeline.next")}</span>
                                        ) : null}
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                </ol>
                <div className="dr-stage-ramp__foot">
                    {showProgression ? (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setProgressionOpen(true)}
                            icon={<Icon name="info" size={12} color="currentColor" />}
                            aria-label={t("pages.deals.header.pipeline.progression_open")}
                            data-tour="deal-stage-progression"
                        >
                            {t("pages.deals.header.pipeline.progression_button")}
                        </Button>
                    ) : null}
                    {pipeline.isUpdating ? (
                        <span
                            aria-hidden="true"
                            className="animate-spin rounded-full border-2 border-solid border-current border-t-transparent"
                            style={{ width: 10, height: 10, color: T.TEXT_MUTED }}
                        />
                    ) : null}
                </div>
                {dialogs}
            </div>
        );
    }

    return (
        <div
            data-tour={
                // Fallback tour target when no stage currently exposes an
                // info icon (deferred requirements not loaded yet, or none
                // configured). The first real icon steals this attribute.
                hasAnyRequirements ? undefined : "deal-stage-requirements"
            }
            style={{
                background: T.SURFACE,
                border: `1px solid ${T.BORDER}`,
                borderRadius: 12,
                padding: "12px 16px",
            }}
        >
            <div
                style={{
                    marginBottom: 10,
                    display: "flex",
                    alignItems: "center",
                    gap: 6,
                }}
            >
                <span
                    style={{
                        fontSize: TYPE.HEADING,
                        fontWeight: 700,
                        color: T.TEXT,
                        lineHeight: 1.25,
                    }}
                >
                    {deal.pipeline?.name
                        ? td(deal.pipeline.name, { source: "en" })
                        : t("app.menu.pipeline")}
                </span>
                {pipeline.isUpdating && (
                    <span
                        aria-hidden="true"
                        className="animate-spin rounded-full border-2 border-solid border-current border-t-transparent"
                        style={{ width: 10, height: 10, color: T.TEXT_MUTED }}
                    />
                )}
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => setProgressionOpen(true)}
                    icon={<Icon name="info" size={12} color="currentColor" />}
                    style={{ marginLeft: "auto", color: T.TEXT_MUTED }}
                    aria-label={t(
                        "pages.deals.header.pipeline.progression_open",
                    )}
                    data-tour="deal-stage-progression"
                >
                    {t("pages.deals.header.pipeline.progression_button")}
                </Button>
            </div>
            <div style={{ display: "flex", alignItems: "center" }}>
                {hasOverflow && (
                    <ScrollArrow
                        dir="left"
                        enabled={scroll.overflow.left}
                        onClick={() => scroll.nudge(-1)}
                        label={t("pages.deals.header.pipeline.scroll_left")}
                    />
                )}
                <div
                    ref={scroll.ref}
                    onScroll={scroll.update}
                    className="dr-hscroll"
                    style={{
                        display: "flex",
                        alignItems: "center",
                        flex: 1,
                        minWidth: 0,
                        overflowX: "auto",
                    }}
                >
                    {pipeline.stages.map((stage, index) => {
                        const isDone = index < currentIdx;
                        const isActive = index === currentIdx;
                        const accent = stage.label_color || T.BLUE;
                        const requirements = stageRequirements?.[stage.id];
                        const hasRequirements = !!requirements?.length;
                        const requirementsMet =
                            hasRequirements &&
                            requirements!.every((c) =>
                                isStageRequirementMet(deal, c),
                            );
                        const isTourTarget =
                            hasRequirements &&
                            !pipeline.stages
                                .slice(0, index)
                                .some((s) => !!stageRequirements?.[s.id]?.length);

                        // Past stages stay grey (not stage accent) so the
                        // active step is the only colored pill.
                        const pillColor = isActive
                            ? T.WHITE
                            : isDone
                              ? T.TEXT_HINT
                              : T.TEXT_MUTED;
                        const pillBackground = isActive
                            ? accent
                            : isDone
                              ? T.GRAY
                              : T.BG;
                        const pillBorder = `1px solid ${
                            isActive ? accent : T.BORDER
                        }`;
                        const pillOpacity = pipeline.isUpdating ? 0.6 : 1;

                        return (
                            <div
                                key={stage.id}
                                style={{ display: "flex", alignItems: "center" }}
                            >
                                <div
                                    style={{
                                        display: "inline-flex",
                                        alignItems: "center",
                                        gap: 6,
                                        padding: hasRequirements
                                            ? "5px 8px 5px 13px"
                                            : "7px 13px",
                                        borderRadius: 20,
                                        whiteSpace: "nowrap",
                                        minHeight: 28,
                                        opacity: pillOpacity,
                                        background: pillBackground,
                                        color: pillColor,
                                        border: pillBorder,
                                    }}
                                >
                                    <button
                                        type="button"
                                        onClick={() => handleClick(stage, index)}
                                        aria-current={isActive ? "step" : undefined}
                                        title={td(stage.name, { source: "en" })}
                                        disabled={
                                            !canChangeStages ||
                                            dealLocked ||
                                            pipeline.isUpdating
                                        }
                                        style={{
                                            fontFamily: "inherit",
                                            fontSize: 12,
                                            padding: 0,
                                            margin: 0,
                                            border: "none",
                                            background: "transparent",
                                            color: "inherit",
                                            display: "inline-flex",
                                            alignItems: "center",
                                            gap: 6,
                                            fontWeight: isActive ? 700 : 500,
                                            cursor:
                                                !canChangeStages ||
                                                dealLocked ||
                                                pipeline.isUpdating
                                                    ? "default"
                                                    : "pointer",
                                            lineHeight: 1,
                                        }}
                                    >
                                        <span
                                            aria-hidden="true"
                                            style={{
                                                width: 6,
                                                height: 6,
                                                borderRadius: "50%",
                                                display: "inline-block",
                                                flexShrink: 0,
                                                background: isActive
                                                    ? T.WHITE
                                                    : isDone
                                                      ? T.TEXT_HINT
                                                      : T.BORDER,
                                            }}
                                        />
                                        {td(stage.name, { source: "en" })}
                                    </button>
                                    {hasRequirements ? (
                                        <Popover
                                            trigger={["hover", "click"]}
                                            placement="bottomLeft"
                                            arrow={false}
                                            mouseEnterDelay={0.2}
                                            mouseLeaveDelay={0.15}
                                            open={
                                                openRequirementsStageId ===
                                                stage.id
                                            }
                                            onOpenChange={(open) =>
                                                setOpenRequirementsStageId(
                                                    open ? stage.id : null,
                                                )
                                            }
                                            styles={{
                                                body: {
                                                    padding: 12,
                                                    borderRadius: R.MD,
                                                    border: `1px solid ${T.BORDER}`,
                                                    boxShadow:
                                                        "0 8px 24px rgba(22, 41, 77, 0.12)",
                                                },
                                            }}
                                            content={
                                                <StageRequirementsPopup
                                                    deal={deal}
                                                    stageName={td(stage.name, { source: "en" })}
                                                    requirementsLabel={t(
                                                        "pages.deals.header.pipeline.requirements_label",
                                                    )}
                                                    requirements={requirements!}
                                                    onOpenField={
                                                        onGoToField
                                                            ? handleOpenField
                                                            : undefined
                                                    }
                                                    openFieldLabel={openFieldLabel}
                                                    doneLabel={doneLabel}
                                                />
                                            }
                                        >
                                            <button
                                                type="button"
                                                data-tour={
                                                    isTourTarget
                                                        ? "deal-stage-requirements"
                                                        : undefined
                                                }
                                                aria-label={t(
                                                    "pages.deals.header.pipeline.requirements_open",
                                                )}
                                                style={{
                                                    fontFamily: "inherit",
                                                    width: 18,
                                                    height: 18,
                                                    padding: 0,
                                                    margin: 0,
                                                    borderRadius: "50%",
                                                    display: "inline-flex",
                                                    alignItems: "center",
                                                    justifyContent: "center",
                                                    flexShrink: 0,
                                                    cursor: "pointer",
                                                    lineHeight: 0,
                                                    // Keep the icon darker than the stage
                                                    // chrome so it reads as a separate control.
                                                    // Green when every requirement is met.
                                                    background: requirementsMet
                                                        ? T.GREEN
                                                        : isActive
                                                          ? T.WHITE
                                                          : T.SURFACE,
                                                    color: requirementsMet
                                                        ? T.WHITE
                                                        : T.NAVY,
                                                    border: `1px solid ${
                                                        requirementsMet
                                                            ? T.GREEN
                                                            : isActive
                                                              ? "rgba(255,255,255,0.7)"
                                                              : T.BORDER
                                                    }`,
                                                }}
                                            >
                                                <Icon
                                                    name={
                                                        requirementsMet
                                                            ? "check"
                                                            : "info"
                                                    }
                                                    size={12}
                                                    color="currentColor"
                                                />
                                            </button>
                                        </Popover>
                                    ) : null}
                                </div>
                                {index < pipeline.stages.length - 1 && (
                                    <span
                                        aria-hidden="true"
                                        style={{
                                            width: 12,
                                            height: 1,
                                            background: T.BORDER,
                                            flexShrink: 0,
                                        }}
                                    />
                                )}
                            </div>
                        );
                    })}
                </div>
                {hasOverflow && (
                    <ScrollArrow
                        dir="right"
                        enabled={scroll.overflow.right}
                        onClick={() => scroll.nudge(1)}
                        label={t("pages.deals.header.pipeline.scroll_right")}
                    />
                )}
            </div>

            {dialogs}
        </div>
    );
}
