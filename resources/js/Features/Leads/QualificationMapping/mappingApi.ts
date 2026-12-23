import { useEffect, useRef, useState } from "react";
import axios from "axios";

export type WriteMode = "fill_empty" | "overwrite";

/** Companion values a financial assessment target carries next to the amount. */
export interface TargetOptions {
    currency?: string;
    frequency?: string;
    certainty?: string;
}

/** What the page offers for those companions (null while financial assessments are off). */
export interface FinancialMappingOptions {
    currencies: string[];
    frequencies: string[];
    certainties: string[];
    reporting_currency: string;
}

export interface FieldMappingRow {
    segment_key: string;
    lead_field: string | null;
    /** Resolved server-side so callers never decode `custom_field_<id>`. */
    lead_field_label?: string;
    write_mode: WriteMode;
    /** script option key -> lead field value (an amount, for a financial assessment target) */
    option_map: Record<string, string>;
    /** Financial assessment targets only. */
    target_options?: TargetOptions;
}

/** A deal field, with the pipelines whose deal page never shows it. */
export interface DealFieldOption extends LeadFieldOption {
    type: string;
    hidden_in: number[];
}

export interface DealMappingOptions {
    fields: DealFieldOption[];
    pipelines: Array<{ id: number; name: string }>;
}

export interface DealFieldMappingRow {
    segment_key: string;
    deal_field: string | null;
    write_mode: WriteMode;
    option_map: Record<string, string>;
}

/** Which deals a script's answers go to, when, and into which fields. */
export interface DealRule {
    /** Missing until the rule is saved. */
    id?: number;
    is_active: boolean;
    write_on_call_end: boolean;
    write_on_deal_create: boolean;
    applies_to_all_pipelines: boolean;
    pipeline_ids: number[];
    mappings: DealFieldMappingRow[];
}

export interface ScriptMapping {
    template_id: string;
    auto_write: boolean;
    /** OL webinar used by the inviteWebinar outcome when the script carries none. */
    webinar_id: string | null;
    mappings: FieldMappingRow[];
    /** Absent while deal mapping is switched off. */
    deal_rules?: DealRule[];
}

export interface LeadFieldOption {
    value: string;
    label: string;
    group: string;
    /** Empty for free-text fields — those take the answer verbatim. */
    values: Array<{ value: string; label: string }>;
    /** A financial assessment line: the answer is read as an amount. */
    amount?: boolean;
    defaults?: { frequency: string | null; certainty: string | null };
}

const normalizeDealRules = (rules: DealRule[]): DealRule[] =>
    rules.map((rule) => ({
        ...rule,
        mappings: rule.mappings.map((row) => ({
            segment_key: row.segment_key,
            deal_field: row.deal_field ?? null,
            write_mode: row.write_mode === "overwrite" ? "overwrite" : "fill_empty",
            option_map: row.option_map ?? {},
        })),
    }));

const normalize = (raw: unknown, templateId: string): ScriptMapping => {
    const data = (raw ?? {}) as Partial<ScriptMapping>;
    return {
        template_id: templateId,
        auto_write: data.auto_write !== false,
        webinar_id: data.webinar_id || null,
        mappings: (data.mappings ?? []).map((row) => ({
            segment_key: row.segment_key,
            lead_field: row.lead_field ?? null,
            lead_field_label: row.lead_field_label ?? row.lead_field ?? undefined,
            write_mode: row.write_mode === "overwrite" ? "overwrite" : "fill_empty",
            option_map: (row.option_map ?? {}) as Record<string, string>,
            target_options: (row.target_options ?? {}) as TargetOptions,
        })),
        ...(data.deal_rules ? { deal_rules: normalizeDealRules(data.deal_rules) } : {}),
    };
};

export async function fetchScriptMapping(
    templateId: string,
): Promise<ScriptMapping> {
    const response = await axios.get(
        route("qualification-field-mapping.show", { templateId }),
        { headers: { Accept: "application/json" } },
    );
    return normalize(response.data, templateId);
}

export async function saveScriptMapping(
    templateId: string,
    payload: { template_name?: string | null } & Omit<ScriptMapping, "template_id">,
): Promise<DealRule[] | null> {
    const response = await axios.put(
        route("qualification-field-mapping.update", { templateId }),
        payload,
        { headers: { Accept: "application/json" } },
    );
    // The saved deal rules come back with their ids.
    return response.data?.deal_rules ? normalizeDealRules(response.data.deal_rules) : null;
}

export interface NamedDealField {
    field: string;
    label: string;
}

/** Built-in deal fields have translated names; any other field is a custom field named by the company. */
const BUILT_IN_DEAL_FIELDS = [
    "interested_in",
    "motivation",
    "purchase_timeline",
    "budget_range",
    "message",
    "category_id",
];

export const isBuiltInDealField = (field: string) => BUILT_IN_DEAL_FIELDS.includes(field);

export interface DealSaveSummary {
    deals: Array<{
        key: number;
        /** Null when the viewer may not open the deal. */
        name: string | null;
        url: string | null;
        pipeline: string | null;
        /** Empty when the viewer may not open the deal. */
        written: NamedDealField[];
        skipped: Array<NamedDealField & { reason: string }>;
    }>;
    /** Answers the next new deal will receive, grouped by the pipelines that get the same fields. */
    waiting: Array<{ all_pipelines: boolean; pipelines: string[]; fields: NamedDealField[] }>;
    /** The viewer can save this call to at least one open deal by hand. */
    can_push: boolean;
}

export interface DealPushField extends NamedDealField {
    /** "write", "same" (already on the deal) or the reason it is skipped. */
    status: string;
    value: string | null;
    current: string | null;
}

/** An open deal of the call's lead that the viewer may edit. */
export interface DealPushTarget {
    id: number;
    name: string | null;
    pipeline: string | null;
    blocked: "locked" | "no_rule" | null;
    fields: DealPushField[];
}

export async function fetchDealPush(qualificationId: number): Promise<DealPushTarget[]> {
    const response = await axios.get(route("lead-qualifications.deal-push.preview", { qualification: qualificationId }), {
        headers: { Accept: "application/json" },
    });
    return response.data.deals;
}

export async function pushToDeals(
    qualificationId: number,
    dealIds: number[],
    replace: boolean,
): Promise<{ failedIds: number[]; summary: DealSaveSummary | null }> {
    const response = await axios.post(
        route("lead-qualifications.deal-push", { qualification: qualificationId }),
        { deal_ids: dealIds, replace },
        { headers: { Accept: "application/json" } },
    );
    return { failedIds: response.data.failed_ids, summary: response.data.deal_save };
}

/**
 * What a completed call saved to deals; null while loading or when there is nothing to show.
 * A new `refreshKey` loads it again; the returned setter takes the summary a save by hand came back with.
 */
export function useDealSave(
    qualificationId: number,
    enabled: boolean,
    refreshKey: string,
): [DealSaveSummary | null, (summary: DealSaveSummary | null) => void] {
    const [loaded, setLoaded] = useState<{ id: number; summary: DealSaveSummary | null } | null>(null);

    // Only the newest answer counts: a save by hand must not be undone by a read that started before it.
    const latest = useRef(0);

    useEffect(() => {
        if (!enabled) return;

        const request = ++latest.current;
        void axios
            .get(route("lead-qualifications.deal-save", { qualification: qualificationId }), {
                headers: { Accept: "application/json" },
            })
            .then((response) => {
                if (request === latest.current) setLoaded({ id: qualificationId, summary: response.data?.deal_save ?? null });
            })
            .catch(() => {
                // The call itself still renders without this panel.
            });

        return () => {
            latest.current++;
        };
    }, [enabled, qualificationId, refreshKey]);

    return [
        enabled && loaded?.id === qualificationId ? loaded.summary : null,
        (summary) => {
            latest.current++;
            setLoaded({ id: qualificationId, summary });
        },
    ];
}

/** Read-only mapping lookup for the qualification tab's "Written to" badges. */
export function useScriptMapping(templateId: string | null | undefined) {
    const [mapping, setMapping] = useState<ScriptMapping | null>(null);

    useEffect(() => {
        if (!templateId) {
            setMapping(null);
            return;
        }

        let cancelled = false;
        void fetchScriptMapping(templateId)
            .then((result) => {
                if (!cancelled) setMapping(result);
            })
            .catch(() => {
                // Mapping is decoration here — the answers still render without it.
                if (!cancelled) setMapping(null);
            });

        return () => {
            cancelled = true;
        };
    }, [templateId]);

    return mapping;
}
