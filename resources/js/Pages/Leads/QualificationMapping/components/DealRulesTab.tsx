import { useState } from "react";
import {
    Badge,
    Button,
    ConfirmDialog,
    EmptyState,
    Icon,
    Switch,
    REDESIGN_TOKENS as T,
} from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import type { Segment } from "@/Types/qualification";
import {
    isBuiltInDealField,
    type DealFieldOption,
    type DealMappingOptions,
} from "@/Features/Leads/QualificationMapping/mappingApi";
import {
    mappedCount,
    pipelineNames,
    timingOf,
    timingPatch,
    type DealRuleDraft,
    type RuleTiming,
} from "../dealRuleDraft";
import AddDealRuleModal from "./AddDealRuleModal";
import MappingTable from "./MappingTable";
import PipelinePicker, { type PipelineChoice } from "./PipelinePicker";

const TIMINGS: RuleTiming[] = ["call_end", "deal_create", "both"];
const K = "pages.leads.qualification_mapping";
const CARD = { background: T.SURFACE, border: `1px solid ${T.BORDER}` };

interface DealRulesTabProps {
    rules: DealRuleDraft[];
    onChange: (rules: DealRuleDraft[]) => void;
    selectedUid: string | null;
    onSelect: (uid: string | null) => void;
    options: DealMappingOptions;
    questions: Segment[];
    loading: boolean;
}

/** Which deals receive the script's answers, when, and into which fields. */
export default function DealRulesTab({
    rules,
    onChange,
    selectedUid,
    onSelect,
    options,
    questions,
    loading,
}: DealRulesTabProps) {
    const { t } = useTranslation();
    const { td } = useTd();
    const [adding, setAdding] = useState(false);
    const [removing, setRemoving] = useState(false);

    // Names the company gave are translated here once, for everything below; built-in fields and groups are fixed copy.
    const name = (text: string) => td(text, { source: "en" });
    const pipelines = options.pipelines.map((pipeline) => ({ ...pipeline, name: name(pipeline.name) }));
    const fields = options.fields.map((field) => {
        const builtIn = isBuiltInDealField(field.value);
        return {
            ...field,
            label: builtIn ? t(`${K}.fields.${field.value}`) : name(field.label),
            values: field.values.map((value) => ({ ...value, label: name(value.label) })),
            group: t(`${K}.${builtIn ? "group_details" : "group_custom"}`),
        };
    });
    const questionKeys = questions.map((segment) => segment.key);
    const rule = rules.find((item) => item.uid === selectedUid) ?? rules[0] ?? null;
    const others = rules.filter((item) => item !== rule);

    const ruleName = (item: DealRuleDraft) =>
        item.applies_to_all_pipelines ? t(`${K}.all_pipelines`) : pipelineNames(item, pipelines) || t(`${K}.no_pipeline`);

    const patch = (changes: Partial<DealRuleDraft>) => {
        if (rule) onChange(rules.map((item) => (item === rule ? { ...item, ...changes } : item)));
    };

    const addRule = (choice: PipelineChoice, copyFrom: DealRuleDraft | null) => {
        const created: DealRuleDraft = {
            ...choice,
            uid: `new-${Date.now()}`,
            is_active: true,
            ...timingPatch(copyFrom ? timingOf(copyFrom) : "both"),
            rows: copyFrom ? { ...copyFrom.rows } : {},
        };
        onChange([...rules, created]);
        onSelect(created.uid);
        setAdding(false);
    };

    const removeRule = () => {
        onChange(others);
        onSelect(others[0]?.uid ?? null);
        setRemoving(false);
    };

    /** Pipelines the open rule writes to: for "All pipelines", those without a rule of their own. */
    const covered = !rule
        ? []
        : rule.applies_to_all_pipelines
          ? pipelines.filter((pipeline) => !others.some((item) => item.pipeline_ids.includes(pipeline.id)))
          : pipelines.filter((pipeline) => rule.pipeline_ids.includes(pipeline.id));

    const hiddenWarning = (key: string | null) => {
        const field = fields.find((item) => item.value === key);
        const hidden = covered.filter((pipeline) => field?.hidden_in.includes(pipeline.id));
        return hidden.length > 0
            ? t(`${K}.hidden_warning`, { pipelines: hidden.map((pipeline) => pipeline.name).join(", ") })
            : null;
    };

    const addModal = adding ? (
        <AddDealRuleModal
            rules={rules}
            pipelines={pipelines}
            ruleName={ruleName}
            onAdd={addRule}
            onClose={() => setAdding(false)}
        />
    ) : null;

    if (!rule) {
        return (
            <div className="rounded-xl" style={CARD}>
                {loading ? (
                    <p className="m-0 px-[18px] py-5 text-[13px]" style={{ color: T.TEXT_HINT }}>
                        {t(`${K}.loading`)}
                    </p>
                ) : (
                    <EmptyState
                        title={t(`${K}.empty_title`)}
                        description={t(`${K}.empty_text`)}
                        action={{ label: t(`${K}.add_rule`), onClick: () => setAdding(true) }}
                    />
                )}
                {addModal}
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-4 lg:flex-row lg:items-start">
            <div className="w-full shrink-0 overflow-hidden rounded-xl lg:w-[240px]" style={CARD}>
                <div className="flex items-center justify-between gap-2 px-4 py-3">
                    <h2 className="m-0 text-[14px] font-bold" style={{ color: T.NAVY }}>
                        {t(`${K}.deal_rules`)}
                    </h2>
                    <Button size="sm" icon={<Icon name="plus" size={12} />} onClick={() => setAdding(true)}>
                        {t(`${K}.add_rule`)}
                    </Button>
                </div>
                {rules.map((item) => {
                    const active = item === rule;
                    return (
                        <button
                            key={item.uid}
                            type="button"
                            aria-current={active}
                            onClick={() => onSelect(item.uid)}
                            className="block w-full px-4 py-3 text-left"
                            style={{
                                border: 0,
                                borderTop: `1px solid ${T.BORDER_SOFT}`,
                                boxShadow: active ? `inset 3px 0 0 ${T.BLUE}` : undefined,
                                background: active ? T.BLUE_LIGHT : "transparent",
                                cursor: "pointer",
                            }}
                        >
                            <span className="flex items-start gap-2">
                                <span
                                    className="line-clamp-2 min-w-0 flex-1 text-[13px] font-semibold"
                                    style={{ color: T.TEXT }}
                                    title={ruleName(item)}
                                >
                                    {ruleName(item)}
                                </span>
                                {item.is_active ? null : <Badge variant="gray" style={{ padding: "1px 8px" }}>{t(`${K}.off`)}</Badge>}
                            </span>
                            <span className="mt-0.5 block text-[12px]" style={{ color: T.TEXT_MUTED }}>
                                {t(`${K}.timing_short_${timingOf(item)}`)} ·{" "}
                                {t(`${K}.mapped`, { count: mappedCount(item, questionKeys) })}
                            </span>
                        </button>
                    );
                })}
            </div>

            <div className="flex min-w-0 flex-1 flex-col gap-4">
                <div className="flex flex-col gap-4 rounded-xl px-[18px] py-4" style={CARD}>
                    <div className="flex items-center gap-3">
                        <h2 className="m-0 flex-1 text-[14px] font-bold" style={{ color: T.NAVY }}>
                            {t(`${K}.where_when`)}
                        </h2>
                        <Button size="sm" icon={<Icon name="trash" size={12} />} onClick={() => setRemoving(true)}>
                            {t(`${K}.delete_rule`)}
                        </Button>
                        <Switch
                            checked={rule.is_active}
                            onChange={() => patch({ is_active: !rule.is_active })}
                            label={t(rule.is_active ? `${K}.rule_on` : `${K}.rule_off`)}
                        />
                    </div>

                    <div className="flex flex-col gap-1.5">
                        <span className="text-[13px] font-semibold" style={{ color: T.TEXT }}>
                            {t(`${K}.pipelines`)}
                        </span>
                        <PipelinePicker value={rule} onChange={patch} pipelines={pipelines} otherRules={others} />
                        <span
                            className="text-[12px]"
                            style={{ color: covered.length === 0 ? T.AMBER_TEXT : T.TEXT_MUTED }}
                        >
                            {covered.length === 0
                                ? t(`${K}.no_pipeline_hint`)
                                : t(rule.applies_to_all_pipelines ? `${K}.all_pipelines_hint` : `${K}.pipelines_hint`)}
                        </span>
                    </div>

                    <div className="flex flex-col gap-1.5">
                        <span className="text-[13px] font-semibold" style={{ color: T.TEXT }}>
                            {t(`${K}.when_to_write`)}
                        </span>
                        <div
                            role="radiogroup"
                            aria-label={t(`${K}.when_to_write`)}
                            className="grid grid-cols-1 gap-3 md:grid-cols-3"
                        >
                            {TIMINGS.map((timing) => {
                                const checked = timingOf(rule) === timing;
                                return (
                                    <label
                                        key={timing}
                                        className="m-0 flex cursor-pointer items-start gap-2.5 rounded-lg px-3 py-2.5"
                                        style={{
                                            border: `1px solid ${checked ? T.BLUE : T.BORDER}`,
                                            background: checked ? T.BLUE_WASH : T.WHITE,
                                        }}
                                    >
                                        <input
                                            type="radio"
                                            name={`timing-${rule.uid}`}
                                            checked={checked}
                                            onChange={() => patch(timingPatch(timing))}
                                            style={{ marginTop: 3, accentColor: T.BLUE }}
                                        />
                                        <span className="min-w-0">
                                            <span className="block text-[13px] font-semibold" style={{ color: T.TEXT }}>
                                                {t(`${K}.timing_${timing}`)}
                                            </span>
                                            <span
                                                className="mt-0.5 block text-[12px] leading-snug"
                                                style={{ color: T.TEXT_MUTED }}
                                            >
                                                {t(`${K}.timing_${timing}_hint`)}
                                            </span>
                                        </span>
                                    </label>
                                );
                            })}
                        </div>
                    </div>
                </div>

                <MappingTable
                    key={rule.uid}
                    questions={questions}
                    loading={loading}
                    fields={fields}
                    localize={false}
                    writeModes={[
                        { value: "fill_empty", label: t(`${K}.write_fill_empty`) },
                        { value: "overwrite", label: t(`${K}.write_overwrite`) },
                    ]}
                    rowFor={(key) => {
                        const row = rule.rows[key];
                        return {
                            field: row?.deal_field ?? null,
                            write_mode: row?.write_mode ?? "fill_empty",
                            option_map: row?.option_map ?? {},
                        };
                    }}
                    onPatch={(key, { field, write_mode, option_map }) => {
                        const rows = { ...rule.rows };
                        const current = rows[key];
                        const next = {
                            segment_key: key,
                            deal_field: field === undefined ? (current?.deal_field ?? null) : field,
                            write_mode: write_mode ?? current?.write_mode ?? "fill_empty",
                            option_map: option_map ?? current?.option_map ?? {},
                        };
                        if (next.deal_field) rows[key] = next;
                        else delete rows[key];
                        patch({ rows });
                    }}
                    warningFor={hiddenWarning}
                    labels={{
                        field: t(`${K}.deal_field`),
                        conflict: t(`${K}.on_conflict`),
                        search: t(`${K}.search_deal_fields`),
                        // Name first, so it stays readable in the narrower column.
                        option: (field) => `${field.label} · ${field.group}`,
                        footer: t(`${K}.unmapped_footer`),
                        plain: (field) => {
                            const type = (field as DealFieldOption | null | undefined)?.type;
                            return t(
                                type === "number" || type === "date" ? `${K}.saved_as_${type}` : `${K}.saved_as_text`,
                            );
                        },
                    }}
                />
            </div>

            {addModal}
            <ConfirmDialog
                open={removing}
                danger
                title={t(`${K}.delete_title`, { name: ruleName(rule) })}
                message={t(`${K}.delete_text`)}
                confirmLabel={t(`${K}.delete_rule`)}
                onConfirm={removeRule}
                onCancel={() => setRemoving(false)}
            />
        </div>
    );
}
