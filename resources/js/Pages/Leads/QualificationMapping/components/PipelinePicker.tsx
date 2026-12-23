import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { Icon, SelectCheckbox, REDESIGN_TOKENS as T, useFloatingMenuPosition } from "@/Components/Redesign";
import useFloatingMenuFocus from "@/Components/Redesign/hooks/useFloatingMenuFocus";
import useTranslation from "@/Hooks/useTranslation";
import type { DealMappingOptions } from "@/Features/Leads/QualificationMapping/mappingApi";
import type { DealRuleDraft } from "../dealRuleDraft";

export interface PipelineChoice {
    applies_to_all_pipelines: boolean;
    pipeline_ids: number[];
}

interface PipelinePickerProps {
    value: PipelineChoice;
    onChange: (value: PipelineChoice) => void;
    pipelines: DealMappingOptions["pipelines"];
    /** The script's other rules: their pipelines cannot be picked again. */
    otherRules: DealRuleDraft[];
}

/** Multi-select of pipelines with "All pipelines" on top. A pipeline belongs to one rule only. */
export default function PipelinePicker({ value, onChange, pipelines, otherRules }: PipelinePickerProps) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const menuRef = useRef<HTMLDivElement>(null);
    const menuStyle = useFloatingMenuPosition(open, triggerRef, { maxHeight: 300 });
    const onMenuKeyDown = useFloatingMenuFocus(open && menuStyle !== null, triggerRef, menuRef, () => setOpen(false));

    useEffect(() => {
        if (!open) return undefined;
        const onDown = (event: MouseEvent) => {
            const target = event.target as Node;
            if (!triggerRef.current?.contains(target) && !menuRef.current?.contains(target)) setOpen(false);
        };
        const onKey = (event: KeyboardEvent) => {
            if (event.key !== "Escape") return;
            // Closes the menu only, not a modal around it (which listens on window).
            event.stopPropagation();
            setOpen(false);
        };
        document.addEventListener("mousedown", onDown);
        document.addEventListener("keydown", onKey);
        return () => {
            document.removeEventListener("mousedown", onDown);
            document.removeEventListener("keydown", onKey);
        };
    }, [open]);

    const allTaken = otherRules.some((rule) => rule.applies_to_all_pipelines);
    const taken = new Set(otherRules.flatMap((rule) => (rule.applies_to_all_pipelines ? [] : rule.pipeline_ids)));
    const chosen = pipelines.filter((pipeline) => value.pipeline_ids.includes(pipeline.id));
    const allLabel = t("pages.leads.qualification_mapping.all_pipelines");
    const summary = value.applies_to_all_pipelines ? allLabel : chosen.map((pipeline) => pipeline.name).join(", ");

    const togglePipeline = (id: number) =>
        onChange({
            applies_to_all_pipelines: false,
            pipeline_ids: value.pipeline_ids.includes(id)
                ? value.pipeline_ids.filter((item) => item !== id)
                : [...value.pipeline_ids, id],
        });

    const option = (key: string, label: string, checked: boolean, disabled: boolean, onToggle: () => void) => (
        <div
            key={key}
            className="flex items-center gap-2.5 rounded-md px-2.5 py-2 text-[13px]"
            style={{ color: disabled ? T.TEXT_HINT : T.TEXT, cursor: disabled ? "not-allowed" : "pointer" }}
            onClick={disabled ? undefined : onToggle}
        >
            {disabled ? (
                <Icon name="lock" size={14} color={T.TEXT_HINT} />
            ) : (
                <SelectCheckbox checked={checked} onChange={onToggle} label={label} />
            )}
            <span className="min-w-0 flex-1 break-words">{label}</span>
            {disabled ? (
                <span className="shrink-0 text-[12px]">{t("pages.leads.qualification_mapping.in_another_rule")}</span>
            ) : null}
        </div>
    );

    return (
        <>
            <button
                ref={triggerRef}
                type="button"
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-label={`${t("pages.leads.qualification_mapping.pipelines")}: ${summary || t("pages.leads.qualification_mapping.choose_pipelines")}`}
                onClick={() => setOpen((current) => !current)}
                className="flex w-full items-center gap-2 text-left text-[13px]"
                style={{
                    minHeight: 40,
                    padding: "8px 12px",
                    borderRadius: 8,
                    border: `1px solid ${T.BORDER}`,
                    background: T.WHITE,
                    color: summary ? T.TEXT : T.TEXT_MUTED,
                    cursor: "pointer",
                }}
            >
                <span className="min-w-0 flex-1 break-words">
                    {summary || t("pages.leads.qualification_mapping.choose_pipelines")}
                </span>
                <Icon name={open ? "chevron-up" : "chevron-down"} size={12} color={T.TEXT_MUTED} />
            </button>
            {open && menuStyle
                ? createPortal(
                      <div
                          ref={menuRef}
                          className="dr-menu"
                          role="group"
                          aria-label={t("pages.leads.qualification_mapping.pipelines")}
                          onKeyDown={onMenuKeyDown}
                          style={{ ...menuStyle, minWidth: triggerRef.current?.offsetWidth, overflowY: "auto" }}
                      >
                          {option("all", allLabel, value.applies_to_all_pipelines, allTaken, () =>
                              onChange({ applies_to_all_pipelines: !value.applies_to_all_pipelines, pipeline_ids: [] }),
                          )}
                          <div style={{ height: 1, margin: "4px 0", background: T.BORDER_SOFT }} />
                          {pipelines.map((pipeline) =>
                              option(
                                  String(pipeline.id),
                                  pipeline.name,
                                  value.pipeline_ids.includes(pipeline.id),
                                  taken.has(pipeline.id),
                                  () => togglePipeline(pipeline.id),
                              ),
                          )}
                      </div>,
                      document.body,
                  )
                : null}
        </>
    );
}
