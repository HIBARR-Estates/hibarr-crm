import React, { useState } from "react";
import { Select, Spin } from "antd";
import { useDebounce } from "@/Hooks/useDebounce";
import { useFormData } from "@/Hooks/useFormData";
import { useTranslation } from "@/Hooks/useTranslation";

/** A lead as the form-data API (and a deal's `contact`) returns it. */
export interface LeadSearchOption {
    id: number;
    client_name?: string | null;
    client_name_salutation?: string | null;
    client_email?: string | null;
    company_name?: string | null;
    /** The user id, or the owner itself where the API loads the relation. */
    lead_owner?: number | { id: number } | null;
    [key: string]: any;
}

interface LeadSearchSelectProps {
    /** Form.Item passes `id`, `value` and `onChange`. */
    id?: string;
    value?: number | null;
    onChange?: (leadId: number | undefined) => void;
    /** The picked lead itself, or undefined when the box is cleared. */
    onLeadChange?: (lead: LeadSearchOption | undefined) => void;
    /** The lead behind `value` when it was set by the form, so its name shows before any search. */
    currentLead?: LeadSearchOption | null;
    placeholder?: string;
    disabled?: boolean;
    allowClear?: boolean;
    className?: string;
}

/** Leads listed per search. Not 50: useFormData leaves that out and the server then sends 15. */
const RESULT_LIMIT = 30;
const SEARCH_DELAY_MS = 300;

const leadName = (lead: LeadSearchOption): string =>
    lead.client_name_salutation || lead.client_name || `#${lead.id}`;

/**
 * Lead picker that searches on the server (name, email, phone, company), so it finds any lead
 * the user may see and not only the first batch it opens with.
 */
const LeadSearchSelect: React.FC<LeadSearchSelectProps> = ({
    id,
    value,
    onChange,
    onLeadChange,
    currentLead,
    placeholder,
    disabled = false,
    allowClear = true,
    className,
}) => {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState("");
    const [pickedLead, setPickedLead] = useState<LeadSearchOption>();

    const search = query.trim();
    const debouncedSearch = useDebounce(search, SEARCH_DELAY_MS);

    // Results are cached per search term, so a slow older answer never replaces a newer one.
    const { data, loading, error } = useFormData<LeadSearchOption>("leads", {
        search: debouncedSearch,
        per_page: RESULT_LIMIT,
        paginate: false,
        enabled: open,
    });
    const searching = loading || search !== debouncedSearch;
    const leads: LeadSearchOption[] = searching ? [] : data;

    const selectedLead = [pickedLead, currentLead, ...leads].find(
        (lead) => lead != null && lead.id === value,
    );

    const handleOpenChange = (nextOpen: boolean) => {
        setOpen(nextOpen);
        if (!nextOpen) setQuery("");
    };

    const handleChange = (next?: { value: number }) => {
        const lead = leads.find((item) => item.id === next?.value);
        setPickedLead(lead);
        onChange?.(next?.value);
        onLeadChange?.(lead);
    };

    const emptyContent = () => {
        if (searching) {
            return (
                <div className="flex items-center gap-2 py-2">
                    <Spin size="small" />
                    {t("pages.deals.lead_search.searching")}
                </div>
            );
        }

        return error
            ? t("pages.deals.lead_search.failed")
            : t("pages.deals.lead_search.no_results");
    };

    return (
        <Select
            id={id}
            className={className}
            // The value carries its own name: the lead may not be among the listed results.
            labelInValue
            value={
                value != null
                    ? {
                          value,
                          label: selectedLead
                              ? leadName(selectedLead)
                              : `#${value}`,
                      }
                    : undefined
            }
            onChange={handleChange}
            onOpenChange={handleOpenChange}
            showSearch
            searchValue={query}
            onSearch={setQuery}
            // The server already matched them, also on fields the label does not show.
            filterOption={false}
            options={leads.map((lead) => ({
                value: lead.id,
                label: leadName(lead),
                details: [lead.client_email, lead.company_name]
                    .filter(Boolean)
                    .join(" · "),
            }))}
            optionRender={(option) => (
                <div className="min-w-0">
                    <div className="truncate">{option.label}</div>
                    {option.data.details && (
                        <div className="truncate text-xs text-gray-500">
                            {option.data.details}
                        </div>
                    )}
                </div>
            )}
            notFoundContent={emptyContent()}
            placeholder={placeholder ?? t("pages.deals.lead_search.placeholder")}
            allowClear={allowClear}
            disabled={disabled}
        />
    );
};

export default LeadSearchSelect;
