import { useMemo, useState } from "react";
import { Button, Icon, MenuSelect, Modal, REDESIGN_TOKENS as T } from "@/Components/Redesign";
import type { MenuOption } from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { stripHtmlTags } from "@/Pages/Leads/Components/Qualification/qualificationUtils";
import type { Segment } from "@/Types/qualification";
import type { LeadFieldOption } from "@/Features/Leads/QualificationMapping/mappingApi";
import { SELECT_TRIGGER, expandOptionMap } from "../mappingTableUtils";

const LEAVE_EMPTY = "__empty__";

export default function OptionMapModal({
    segment,
    field,
    localize,
    fallbackHeading,
    optionMap,
    onSave,
    onClose,
}: {
    segment: Segment;
    field: LeadFieldOption | null;
    /** False when the field name is already translated. */
    localize: boolean;
    /** Column title while the field is unknown. */
    fallbackHeading: string;
    optionMap: Record<string, string>;
    onSave: (optionMap: Record<string, string>) => void;
    onClose: () => void;
}) {
    const { td } = useTd();
    const fieldName = field && (localize ? td(field.label, { source: "en" }) : field.label);
    // Collapse the stored key+id map back to one entry per option.
    const [local, setLocal] = useState<Record<string, string>>(() => {
        const byKey: Record<string, string> = {};
        for (const option of segment.options ?? []) {
            const target = optionMap[option.key] ?? optionMap[option.id];
            if (target) byKey[option.key] = target;
        }
        return byKey;
    });

    const valueOptions = useMemo<MenuOption[]>(
        () => [
            { value: LEAVE_EMPTY, label: td("Leave empty", { source: "en" }) },
            ...(field?.values ?? []).map((value) => ({
                value: value.value,
                label: value.label,
            })),
        ],
        [field, td],
    );

    const mapped = Object.values(local).filter(Boolean).length;
    const total = segment.options?.length ?? 0;

    return (
        <Modal
            open
            title={stripHtmlTags(segment.label) || segment.key}
            subtitle={
                field
                    ? `${td("Answers write into", { source: "en" })} ${fieldName}`
                    : undefined
            }
            headerTone="sunken"
            onClose={onClose}
            maxWidth={720}
            footer={
                <div className="flex items-center gap-2.5 w-full">
                    <span
                        className="text-[12px]"
                        style={{ color: T.TEXT_MUTED }}
                    >
                        {mapped}/{total} {td("options mapped", { source: "en" })}
                    </span>
                    <span className="flex-1" />
                    <Button onClick={onClose}>
                        {td("Cancel", { source: "en" })}
                    </Button>
                    <Button
                        variant="primary"
                        icon={<Icon name="check" size={13} />}
                        onClick={() => onSave(expandOptionMap(segment, local))}
                    >
                        {td("Save option mapping", { source: "en" })}
                    </Button>
                </div>
            }
        >
            <div className="flex flex-col gap-3">
                <div
                    className="grid gap-4 text-[12px] font-bold uppercase tracking-wider"
                    style={{
                        gridTemplateColumns: "minmax(0, 1fr) 250px",
                        color: T.TEXT_MUTED,
                    }}
                >
                    <span>{td("Script option", { source: "en" })}</span>
                    <span>{fieldName ?? fallbackHeading}</span>
                </div>

                {(segment.options ?? []).map((option) => (
                    <div
                        key={option.key}
                        className="grid gap-4 items-center pb-3"
                        style={{
                            gridTemplateColumns: "minmax(0, 1fr) 250px",
                            borderBottom: `1px solid ${T.BORDER_SOFT}`,
                        }}
                    >
                        <span
                            className="text-[14px] leading-relaxed"
                            style={{ color: T.TEXT }}
                        >
                            {stripHtmlTags(option.label)}
                        </span>
                        {field?.amount ? (
                            <input
                                className="dr-input"
                                inputMode="decimal"
                                aria-label={`${td("Amount for", { source: "en" })} ${stripHtmlTags(option.label)}`}
                                placeholder={td("Amount", { source: "en" })}
                                value={local[option.key] ?? ""}
                                onChange={(event) => {
                                    const text = event.target.value;
                                    setLocal((prev) => {
                                        const next = { ...prev };
                                        if (text.trim() === "") {
                                            delete next[option.key];
                                        } else {
                                            next[option.key] = text;
                                        }
                                        return next;
                                    });
                                }}
                            />
                        ) : (
                            <MenuSelect
                                size="sm"
                                value={local[option.key] || LEAVE_EMPTY}
                                options={valueOptions}
                                onChange={(value) =>
                                    setLocal((prev) => {
                                        const next = { ...prev };
                                        if (value === LEAVE_EMPTY) {
                                            delete next[option.key];
                                        } else {
                                            next[option.key] = String(value);
                                        }
                                        return next;
                                    })
                                }
                                searchable={valueOptions.length > 8}
                                searchPlaceholder={td("Search values…", {
                                    source: "en",
                                })}
                                fullWidth
                                triggerStyle={SELECT_TRIGGER}
                            />
                        )}
                    </div>
                ))}

                <p
                    className="m-0 text-[12px] leading-relaxed"
                    style={{ color: T.TEXT_HINT }}
                >
                    {td(
                        'An option left on "Leave empty" is captured on the call but written nowhere.',
                        { source: "en" },
                    )}
                </p>
            </div>
        </Modal>
    );
}
