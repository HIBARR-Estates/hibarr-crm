import { useMemo, useState } from "react";
import { Badge, Button, Icon, MenuSelect, REDESIGN_TOKENS as T } from "@/Components/Redesign";
import type { MenuOption } from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { stripHtmlTags } from "@/Pages/Leads/Components/Qualification/qualificationUtils";
import type { Segment } from "@/Types/qualification";
import type {
    FinancialMappingOptions,
    LeadFieldOption,
    TargetOptions,
    WriteMode,
} from "@/Features/Leads/QualificationMapping/mappingApi";
import { SELECT_TRIGGER, countMappedOptions, needsOptions } from "../mappingTableUtils";
import AmountTargetOptions from "./AmountTargetOptions";
import OptionMapModal from "./OptionMapModal";

const NO_FIELD = "__none__";
const COLUMNS = "minmax(0, 1fr) minmax(0, 200px) minmax(0, 170px) minmax(0, 180px)";

/** One question's target, whichever record (lead or deal) the field belongs to. */
export interface MappingTableRow {
    field: string | null;
    write_mode: WriteMode;
    option_map: Record<string, string>;
    target_options?: TargetOptions;
}

interface MappingTableProps {
    questions: Segment[];
    loading: boolean;
    fields: LeadFieldOption[];
    /** False when the field names are already translated. */
    localize?: boolean;
    writeModes: Array<{ value: WriteMode; label: string }>;
    rowFor: (segmentKey: string) => MappingTableRow;
    onPatch: (segmentKey: string, patch: Partial<MappingTableRow>) => void;
    labels: {
        field: string;
        conflict: string;
        search: string;
        /** Name of a field in the menu; group first when left out. */
        option?: (field: LeadFieldOption) => string;
        footer: string;
        /** What happens to an answer whose field has no options to map. */
        plain: (field: LeadFieldOption | null | undefined) => string;
    };
    /** Amber line under a row, e.g. a field the pipeline hides. */
    warningFor?: (field: string | null) => string | null;
    financialOptions?: FinancialMappingOptions | null;
}

/** Question → field grid shared by the "Lead fields" and "Deal fields" tabs. */
export default function MappingTable({
    questions,
    loading,
    fields,
    localize = true,
    writeModes,
    rowFor,
    onPatch,
    labels,
    warningFor,
    financialOptions,
}: MappingTableProps) {
    const { td } = useTd();
    const [optionsFor, setOptionsFor] = useState<Segment | null>(null);

    const fieldsByKey = useMemo(() => new Map(fields.map((field) => [field.value, field])), [fields]);
    const fieldOptions = useMemo<MenuOption[]>(
        () => [
            { value: NO_FIELD, label: td("Not mapped", { source: "en" }) },
            ...fields.map((field) => ({
                value: field.value,
                label: labels.option?.(field) ?? `${field.group} · ${field.label}`,
            })),
        ],
        [fields, labels, td],
    );

    return (
        <>
            <div
                className="rounded-xl"
                style={{
                    background: T.SURFACE,
                    border: `1px solid ${T.BORDER}`,
                }}
            >
                <div
                    className="grid gap-4 px-4.5 py-2.5 text-[12px] font-bold uppercase tracking-wider rounded-t-xl"
                    style={{
                        gridTemplateColumns: COLUMNS,
                        background: T.SURFACE_2,
                        borderBottom: `1px solid ${T.BORDER}`,
                        color: T.TEXT_MUTED,
                        padding: "11px 18px",
                    }}
                >
                    <span>{td("Script question", { source: "en" })}</span>
                    <span>{labels.field}</span>
                    <span>{labels.conflict}</span>
                    <span>{td("Options", { source: "en" })}</span>
                </div>

                {loading ? (
                    <p
                        className="m-0 px-[18px] py-5 text-[13px]"
                        style={{ color: T.TEXT_HINT }}
                    >
                        {td("Loading script…", { source: "en" })}
                    </p>
                ) : questions.length === 0 ? (
                    <p
                        className="m-0 px-[18px] py-5 text-[13px]"
                        style={{ color: T.TEXT_HINT }}
                    >
                        {td("This script has no questions to map.", {
                            source: "en",
                        })}
                    </p>
                ) : (
                    questions.map((segment) => {
                        const row = rowFor(segment.key);
                        const field = row.field
                            ? fieldsByKey.get(row.field)
                            : null;
                        const mappable = Boolean(
                            (field?.values.length || field?.amount) &&
                                segment.options?.length,
                        );
                        const mapped = countMappedOptions(
                            segment,
                            row.option_map,
                        );

                        return (
                            <div
                                key={segment.key}
                                className="grid gap-4 items-center"
                                style={{
                                    gridTemplateColumns: COLUMNS,
                                    padding: "13px 18px",
                                    borderBottom: `1px solid ${T.BORDER_SOFT}`,
                                }}
                            >
                                <div className="min-w-0">
                                    <div className="flex items-center gap-2">
                                        {segment.category === "main" ||
                                        segment.isEntryQuestion ? (
                                            <Badge variant="navy">
                                                {td("Main", { source: "en" })}
                                            </Badge>
                                        ) : null}
                                        <span
                                            className="text-[14px] font-semibold leading-snug"
                                            style={{ color: T.TEXT }}
                                        >
                                            {stripHtmlTags(segment.label) ||
                                                segment.key}
                                        </span>
                                    </div>
                                    <div
                                        className="mt-1 text-[12px]"
                                        style={{ color: T.TEXT_HINT }}
                                    >
                                        {segment.answerType ?? "text"}
                                        {segment.options?.length
                                            ? ` · ${segment.options.length} ${td("options", { source: "en" })}`
                                            : ""}
                                    </div>
                                </div>

                                <MenuSelect
                                    size="sm"
                                    value={row.field ?? NO_FIELD}
                                    options={fieldOptions}
                                    onChange={(value) => {
                                        const next =
                                            value === NO_FIELD
                                                ? null
                                                : String(value);
                                        onPatch(segment.key, {
                                            field: next,
                                            // Targets differ in their value sets — a
                                            // stale option map would write garbage.
                                            option_map: {},
                                            target_options: {},
                                        });
                                    }}
                                    searchable
                                    searchPlaceholder={labels.search}
                                    fullWidth
                                    triggerStyle={SELECT_TRIGGER}
                                />

                                <MenuSelect
                                    size="sm"
                                    value={row.write_mode}
                                    options={writeModes}
                                    onChange={(value) =>
                                        onPatch(segment.key, {
                                            write_mode: value as WriteMode,
                                        })
                                    }
                                    disabled={!row.field}
                                    fullWidth
                                    triggerStyle={SELECT_TRIGGER}
                                />

                                <div className="flex items-center gap-2.5">
                                    {needsOptions(segment, field, row.option_map) ? (
                                        <Icon
                                            name="info"
                                            size={14}
                                            color={T.AMBER_TEXT}
                                        />
                                    ) : null}
                                    <span
                                        className="flex-1 min-w-0 text-[12px] leading-snug"
                                        style={{ color: T.TEXT_MUTED }}
                                    >
                                        {!row.field
                                            ? "—"
                                            : mappable
                                              ? `${mapped}/${segment.options?.length ?? 0} ${td("mapped", { source: "en" })}`
                                              : field?.amount
                                                ? td("Answer read as an amount", {
                                                      source: "en",
                                                  })
                                                : labels.plain(field)}
                                    </span>
                                    {mappable ? (
                                        <Button
                                            size="sm"
                                            onClick={() =>
                                                setOptionsFor(segment)
                                            }
                                        >
                                            {td("Map", { source: "en" })}
                                        </Button>
                                    ) : null}
                                </div>

                                {warningFor?.(row.field) ? (
                                    <p
                                        className="m-0 flex items-center gap-1.5 text-[12px]"
                                        style={{ gridColumn: "1 / -1", color: T.AMBER_TEXT }}
                                    >
                                        <Icon name="info" size={13} color={T.AMBER_TEXT} />
                                        {warningFor(row.field)}
                                    </p>
                                ) : null}

                                {field?.amount && financialOptions ? (
                                    <AmountTargetOptions
                                        field={field}
                                        options={financialOptions}
                                        value={row.target_options ?? {}}
                                        onChange={(targetOptions) =>
                                            onPatch(segment.key, {
                                                target_options: targetOptions,
                                            })
                                        }
                                    />
                                ) : null}
                            </div>
                        );
                    })
                )}

                <p
                    className="m-0 text-[12px]"
                    style={{ padding: "12px 18px", color: T.TEXT_HINT }}
                >
                    {labels.footer}
                </p>
            </div>

            {optionsFor ? (
                <OptionMapModal
                    segment={optionsFor}
                    field={fieldsByKey.get(rowFor(optionsFor.key).field ?? "") ?? null}
                    localize={localize}
                    fallbackHeading={labels.field}
                    optionMap={rowFor(optionsFor.key).option_map}
                    onSave={(optionMap) => {
                        onPatch(optionsFor.key, { option_map: optionMap });
                        setOptionsFor(null);
                    }}
                    onClose={() => setOptionsFor(null)}
                />
            ) : null}
        </>
    );
}
