import { useState } from "react";
import { Button, MenuSelect, Modal, REDESIGN_TOKENS as T } from "@/Components/Redesign";
import useTranslation from "@/Hooks/useTranslation";
import type { DealMappingOptions } from "@/Features/Leads/QualificationMapping/mappingApi";
import type { DealRuleDraft } from "../dealRuleDraft";
import PipelinePicker, { type PipelineChoice } from "./PipelinePicker";

const START_EMPTY = "__empty__";

interface AddDealRuleModalProps {
    rules: DealRuleDraft[];
    pipelines: DealMappingOptions["pipelines"];
    ruleName: (rule: DealRuleDraft) => string;
    /** `copyFrom` is the rule whose field mapping the new one starts with. */
    onAdd: (choice: PipelineChoice, copyFrom: DealRuleDraft | null) => void;
    onClose: () => void;
}

export default function AddDealRuleModal({ rules, pipelines, ruleName, onAdd, onClose }: AddDealRuleModalProps) {
    const { t } = useTranslation();
    const [choice, setChoice] = useState<PipelineChoice>({ applies_to_all_pipelines: false, pipeline_ids: [] });
    const [copyFrom, setCopyFrom] = useState<string>(START_EMPTY);

    return (
        <Modal
            open
            title={t("pages.leads.qualification_mapping.add_rule")}
            onClose={onClose}
            dirty={choice.applies_to_all_pipelines || choice.pipeline_ids.length > 0}
            footer={
                <>
                    <Button onClick={onClose}>{t("pages.redesign_ui.cancel")}</Button>
                    <Button
                        variant="primary"
                        disabled={!choice.applies_to_all_pipelines && choice.pipeline_ids.length === 0}
                        onClick={() => onAdd(choice, rules.find((rule) => rule.uid === copyFrom) ?? null)}
                    >
                        {t("pages.leads.qualification_mapping.add_rule")}
                    </Button>
                </>
            }
        >
            <div className="flex flex-col gap-4">
                <div className="flex flex-col gap-1.5">
                    <span className="text-[13px] font-semibold" style={{ color: T.TEXT }}>
                        {t("pages.leads.qualification_mapping.pipelines")}
                    </span>
                    <PipelinePicker value={choice} onChange={setChoice} pipelines={pipelines} otherRules={rules} />
                    <span className="text-[12px]" style={{ color: T.TEXT_MUTED }}>
                        {t("pages.leads.qualification_mapping.pipelines_hint")}
                    </span>
                </div>
                {rules.length > 0 ? (
                    <div className="flex flex-col gap-1.5">
                        <span className="text-[13px] font-semibold" style={{ color: T.TEXT }}>
                            {t("pages.leads.qualification_mapping.start_from")}
                        </span>
                        <MenuSelect
                            fullWidth
                            value={copyFrom}
                            onChange={(value) => setCopyFrom(String(value))}
                            options={[
                                { value: START_EMPTY, label: t("pages.leads.qualification_mapping.start_empty") },
                                ...rules.map((rule) => ({
                                    value: rule.uid,
                                    label: t("pages.leads.qualification_mapping.copy_of", { name: ruleName(rule) }),
                                })),
                            ]}
                        />
                    </div>
                ) : null}
            </div>
        </Modal>
    );
}
