import type { FormDataType } from "@/Hooks/useFormData";

export type AnalysisFieldType =
    | 'text'
    | 'date'
    | 'textarea'
    | 'boolean'
    | 'number'
    | 'phone'
    | 'country'
    | 'select'
    | 'radio'
    | 'multiselect'
    | 'currency_range';

export type AnalysisUpdateType = 'details' | 'hibarr_field' | 'contact';
export type AnalysisFieldSource = 'deal' | 'hibarrFields' | 'contact';

export interface AnalysisFieldMeta {
    label: string;
    fieldType: AnalysisFieldType;
    updateType: AnalysisUpdateType;
    source: AnalysisFieldSource;
    /** Choices for select/radio types, so stored values render as their label. */
    options?: Array<{ value: string; label: string; labelKey?: string }>;
    /**
     * For FK columns: the /form-data endpoint the choices come from. Without it a
     * `select` falls back to `options`, and an FK would be a free-text box writing
     * arbitrary strings into an id column.
     */
    formDataType?: FormDataType;
}

export const GENDER_OPTIONS = [
    { value: "male", label: "Male", labelKey: "pages.leads.info.fields.gender_male" },
    { value: "female", label: "Female", labelKey: "pages.leads.info.fields.gender_female" },
    { value: "other", label: "Other", labelKey: "pages.deals.view.analysis.gender_other" },
];

type Translate = (key: string) => string;

/** Lang keys for ANALYSIS_FIELD_META labels — the English `label` stays as the fallback. */
export const ANALYSIS_FIELD_LABEL_KEYS: Record<string, string> = {
    name: "pages.deals.info.fields.deal_name",
    close_date: "pages.deals.info.fields.close_date",
    value: "pages.deals.info.fields.deal_value",
    category_id: "pages.deals.info.fields.deal_category",
    interested_in: "pages.deals.info.fields.interested_in",
    motivation: "pages.deals.info.fields.motivation",
    purchase_timeline: "pages.deals.info.fields.purchase_timeline",
    budget_range: "pages.deals.info.fields.budget_range",
    inspection_trip_date: "pages.deals.info.fields.inspection_trip_date",
    strategy_meeting_booked: "pages.deals.info.fields.strategy_meeting_booked",
    downpayment_paid: "pages.deals.info.fields.downpayment_paid",
    client_name: "pages.deals.view.analysis.full_name",
    client_email: "pages.deals.view.analysis.email",
    mobile: "pages.deals.info.fields.mobile",
    cell: "pages.deals.view.analysis.cell",
    office: "pages.leads.info.fields.office_phone",
    company_name: "pages.deals.view.analysis.company",
    address: "pages.deals.view.analysis.address",
    city: "pages.deals.view.analysis.city",
    state: "pages.deals.view.analysis.state",
    country: "pages.deals.view.analysis.country",
    postal_code: "pages.deals.view.analysis.postal_code",
    gender: "pages.deals.view.analysis.gender",
    date_of_birth: "pages.deals.view.analysis.date_of_birth",
    age: "pages.deals.view.analysis.age",
    nationality: "pages.deals.view.analysis.nationality",
    occupation: "pages.deals.view.analysis.occupation",
    languages: "pages.deals.view.analysis.languages",
};

/** Localised label for a native/hibarr/contact analysis field, or undefined when unknown. */
export function analysisFieldLabel(itemKey: string, t?: Translate): string | undefined {
    const meta = ANALYSIS_FIELD_META[itemKey];
    if (!meta) return undefined;
    const key = ANALYSIS_FIELD_LABEL_KEYS[itemKey];
    return t && key ? t(key) : meta.label;
}

/** Swaps option labels for their lang-key translation where one is set. */
export function localizeOptions<O extends { label: string; labelKey?: string }>(
    options: O[] | undefined,
    t?: Translate,
): O[] | undefined {
    if (!options || !t) return options;
    return options.map((option) =>
        option.labelKey ? { ...option, label: t(option.labelKey) } : option,
    );
}

export const ANALYSIS_FIELD_META: Record<string, AnalysisFieldMeta> = {
    // Native deal fields
    name:              { label: 'Deal Name',          fieldType: 'text',       updateType: 'details',      source: 'deal' },
    close_date:        { label: 'Close Date',          fieldType: 'date',       updateType: 'details',      source: 'deal' },
    // Numeric: the server only writes manual_value when is_numeric() passes, so a
    // text box would silently discard "250,000".
    value:             { label: 'Deal Value',          fieldType: 'number',     updateType: 'details',      source: 'deal' },
    // FK column — must be a picker, not free text (Deal Info uses the same source).
    category_id:       { label: 'Deal Category',       fieldType: 'select',     updateType: 'details',      source: 'deal', formDataType: 'categories' },

    // Hibarr fields
    interested_in:            { label: 'Interested In',           fieldType: 'text',     updateType: 'hibarr_field', source: 'hibarrFields' },
    motivation:               { label: 'Motivation',              fieldType: 'textarea', updateType: 'hibarr_field', source: 'hibarrFields' },
    purchase_timeline:        { label: 'Purchase Timeline',       fieldType: 'text',     updateType: 'hibarr_field', source: 'hibarrFields' },
    // Stored as JSON {min,max,currency} — same widget the Deal Info tab uses.
    budget_range:             { label: 'Budget Range',            fieldType: 'currency_range', updateType: 'hibarr_field', source: 'hibarrFields' },
    inspection_trip_date:     { label: 'Inspection Trip Date',    fieldType: 'date',     updateType: 'hibarr_field', source: 'hibarrFields' },
    strategy_meeting_booked:  { label: 'Strategy Meeting Booked', fieldType: 'boolean',  updateType: 'hibarr_field', source: 'hibarrFields' },
    downpayment_paid:         { label: 'Downpayment Paid',        fieldType: 'boolean',  updateType: 'hibarr_field', source: 'hibarrFields' },

    // Lead / contact fields
    client_name:   { label: 'Full Name',     fieldType: 'text',       updateType: 'contact', source: 'contact' },
    client_email:  { label: 'Email',         fieldType: 'text',       updateType: 'contact', source: 'contact' },
    mobile:        { label: 'Mobile',        fieldType: 'phone',      updateType: 'contact', source: 'contact' },
    cell:          { label: 'Cell',          fieldType: 'phone',      updateType: 'contact', source: 'contact' },
    office:        { label: 'Office Phone',  fieldType: 'phone',      updateType: 'contact', source: 'contact' },
    company_name:  { label: 'Company',       fieldType: 'text',       updateType: 'contact', source: 'contact' },
    address:       { label: 'Address',       fieldType: 'text',       updateType: 'contact', source: 'contact' },
    city:          { label: 'City',          fieldType: 'text',       updateType: 'contact', source: 'contact' },
    state:         { label: 'State',         fieldType: 'text',       updateType: 'contact', source: 'contact' },
    country:       { label: 'Country',       fieldType: 'country',    updateType: 'contact', source: 'contact' },
    postal_code:   { label: 'Postal Code',   fieldType: 'text',       updateType: 'contact', source: 'contact' },

    // Promoted core contact fields — editable
    gender:        { label: 'Gender',         fieldType: 'select',     updateType: 'contact', source: 'contact', options: GENDER_OPTIONS },
    date_of_birth: { label: 'Date of Birth',  fieldType: 'date',       updateType: 'contact', source: 'contact' },
    age:           { label: 'Age',            fieldType: 'number',     updateType: 'contact', source: 'contact' },
    nationality:   { label: 'Nationality',    fieldType: 'country',    updateType: 'contact', source: 'contact' },
    occupation:    { label: 'Occupation',     fieldType: 'text',       updateType: 'contact', source: 'contact' },
    languages:     { label: 'Languages',      fieldType: 'multiselect',updateType: 'contact', source: 'contact' },
};

// Core contact fields shown in Personal Info (in display order).
// Read-only keys have no edit type in ANALYSIS_FIELD_META (relation lookups).
export const PERSONAL_INFO_KEYS = [
    'client_name',
    'client_email',
    'mobile',
    'cell',
    'office',
    'gender',
    'date_of_birth',
    'age',
    'nationality',
    'occupation',
    'languages',
    'company_name',
    'address',
    'city',
    'state',
    'country',
    'postal_code',
] as const;

// Relation fields rendered in Personal Info but NOT editable here.
export const READ_ONLY_CONTACT_KEYS = new Set([
    'leadSource',
    'category',
    'leadOwner',
    'lifecycleStatus',
]);
