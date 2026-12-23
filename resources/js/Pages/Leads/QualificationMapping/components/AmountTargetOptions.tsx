import { MenuSelect, REDESIGN_TOKENS as T } from "@/Components/Redesign";
import type { MenuOption } from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import type {
    FinancialMappingOptions,
    LeadFieldOption,
    TargetOptions,
} from "@/Features/Leads/QualificationMapping/mappingApi";
import { SELECT_TRIGGER } from "../mappingTableUtils";

const USE_DEFAULT = "__default__";

/**
 * The currency, frequency and certainty a financial assessment target fixes for every answer it
 * writes (an answer only carries the amount). Left on "Default", the line takes the company's
 * reporting currency and the line type's own default frequency and certainty.
 */
export default function AmountTargetOptions({
    field,
    options,
    value,
    onChange,
}: {
    field: LeadFieldOption;
    options: FinancialMappingOptions;
    value: TargetOptions;
    onChange: (value: TargetOptions) => void;
}) {
    const { td } = useTd();

    const pick = (name: keyof TargetOptions) => (picked: string | number) => {
        const next = { ...value };
        if (picked === USE_DEFAULT) {
            delete next[name];
        } else {
            next[name] = String(picked);
        }
        onChange(next);
    };

    const withDefault = (label: string, items: string[]): MenuOption[] => [
        { value: USE_DEFAULT, label },
        ...items.map((item) => ({ value: item, label: item })),
    ];

    const label = (text: string) => (
        <span className="text-[11px] font-bold uppercase tracking-wider" style={{ color: T.TEXT_MUTED }}>
            {text}
        </span>
    );

    return (
        <div
            className="flex flex-wrap items-center gap-x-5 gap-y-2"
            style={{ gridColumn: "1 / -1", paddingTop: 2 }}
        >
            <div className="flex items-center gap-2">
                {label(td("Currency", { source: "en" }))}
                <MenuSelect
                    size="sm"
                    value={value.currency ?? USE_DEFAULT}
                    options={withDefault(`${td("Default", { source: "en" })} (${options.reporting_currency})`, options.currencies)}
                    onChange={pick("currency")}
                    searchable
                    width={170}
                    triggerStyle={SELECT_TRIGGER}
                />
            </div>
            <div className="flex items-center gap-2">
                {label(td("Frequency", { source: "en" }))}
                <MenuSelect
                    size="sm"
                    value={value.frequency ?? USE_DEFAULT}
                    options={withDefault(
                        `${td("Default", { source: "en" })}${field.defaults?.frequency ? ` (${field.defaults.frequency})` : ""}`,
                        options.frequencies,
                    )}
                    onChange={pick("frequency")}
                    width={170}
                    triggerStyle={SELECT_TRIGGER}
                />
            </div>
            <div className="flex items-center gap-2">
                {label(td("Certainty", { source: "en" }))}
                <MenuSelect
                    size="sm"
                    value={value.certainty ?? USE_DEFAULT}
                    options={withDefault(
                        `${td("Default", { source: "en" })}${field.defaults?.certainty ? ` (${field.defaults.certainty})` : ""}`,
                        options.certainties,
                    )}
                    onChange={pick("certainty")}
                    width={170}
                    triggerStyle={SELECT_TRIGGER}
                />
            </div>
        </div>
    );
}
