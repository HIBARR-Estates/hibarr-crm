import type {
    DealFieldMappingRow,
    DealMappingOptions,
    DealRule,
} from "@/Features/Leads/QualificationMapping/mappingApi";

/** A deal rule while it is edited: rows keyed by question, and a key that exists before the first save. */
export interface DealRuleDraft extends Omit<DealRule, "mappings"> {
    uid: string;
    rows: Record<string, DealFieldMappingRow>;
}

/** `both` writes at either moment. */
export type RuleTiming = "call_end" | "deal_create" | "both";

export const timingOf = (rule: Pick<DealRule, "write_on_call_end" | "write_on_deal_create">): RuleTiming =>
    rule.write_on_call_end && rule.write_on_deal_create ? "both" : rule.write_on_call_end ? "call_end" : "deal_create";

export const timingPatch = (timing: RuleTiming) => ({
    write_on_call_end: timing !== "deal_create",
    write_on_deal_create: timing !== "call_end",
});

export const toDraft = (rule: DealRule): DealRuleDraft => {
    const { mappings, ...rest } = rule;
    return {
        ...rest,
        uid: `rule-${rule.id}`,
        rows: Object.fromEntries(mappings.map((row) => [row.segment_key, row])),
    };
};

/** `questionKeys` drops rows of questions the script no longer has, as the lead mapping does. */
export const toPayload = (rule: DealRuleDraft, questionKeys: string[]): DealRule => {
    const { uid: _uid, rows, ...rest } = rule;
    return {
        ...rest,
        mappings: questionKeys.map((key) => rows[key]).filter((row) => Boolean(row?.deal_field)),
    };
};

export const mappedCount = (rule: DealRuleDraft, questionKeys: string[]): number =>
    questionKeys.filter((key) => rule.rows[key]?.deal_field).length;

export const pipelineNames = (rule: DealRuleDraft, pipelines: DealMappingOptions["pipelines"]): string =>
    pipelines
        .filter((pipeline) => rule.pipeline_ids.includes(pipeline.id))
        .map((pipeline) => pipeline.name)
        .join(", ");
