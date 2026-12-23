import {
    useCallback,
    useEffect,
    useMemo,
    useState,
    type ReactNode,
} from "react";
import { isAxiosError } from "axios";
import { message } from "antd";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import {
    Badge,
    Button,
    Icon,
    MenuSelect,
    Segmented,
    Switch,
    REDESIGN_TOKENS as T,
} from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import { getQualificationTemplateService } from "@/Services/QualificationTemplateService";
import type {
    PublishedTemplate,
    TemplateTree,
} from "@/Types/qualification";
import {
    fetchScriptMapping,
    saveScriptMapping,
    type DealMappingOptions,
    type FieldMappingRow,
    type FinancialMappingOptions,
    type LeadFieldOption,
    type WriteMode,
} from "@/Features/Leads/QualificationMapping/mappingApi";
import DealRulesTab from "./components/DealRulesTab";
import MappingTable from "./components/MappingTable";
import { mappedCount, toDraft, toPayload, type DealRuleDraft } from "./dealRuleDraft";
import { SELECT_TRIGGER, needsOptions } from "./mappingTableUtils";
// dr-btn / dr-menu / .modal-panel live here — without this the Redesign
// primitives render completely unstyled on this page.
import "@/Components/Redesign/redesign.css";

interface Props extends PageProps {
    pageTitle: string;
    leadFields: LeadFieldOption[];
    writeModes: Array<{ value: WriteMode; label: string }>;
    financialOptions?: FinancialMappingOptions | null;
    /** Null while deal mapping is switched off. */
    dealMapping?: DealMappingOptions | null;
}

/** Rows are keyed by segment; the form only ever holds one script's mapping. */
type Draft = Record<string, FieldMappingRow>;

const emptyRow = (segmentKey: string): FieldMappingRow => ({
    segment_key: segmentKey,
    lead_field: null,
    write_mode: "fill_empty",
    option_map: {},
    target_options: {},
});

const QualificationMappingIndex = ({ leadFields, writeModes, financialOptions, dealMapping }: Props) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const templateService = useMemo(() => getQualificationTemplateService(), []);

    const [templates, setTemplates] = useState<PublishedTemplate[]>([]);
    const [templateId, setTemplateId] = useState<string | null>(null);
    const [tree, setTree] = useState<TemplateTree | null>(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    /** The script whose questions and mapping are on screen; null after a failed load. */
    const [loadedId, setLoadedId] = useState<string | null>(null);

    const [autoWrite, setAutoWrite] = useState(true);
    const [webinarId, setWebinarId] = useState("");
    const [draft, setDraft] = useState<Draft>({});
    const [saved, setSaved] = useState<{
        autoWrite: boolean;
        webinarId: string;
        draft: Draft;
        dealRules: DealRuleDraft[];
    }>({
        autoWrite: true,
        webinarId: "",
        draft: {},
        dealRules: [],
    });
    const [tab, setTab] = useState<"lead" | "deal">("lead");
    const [dealRules, setDealRules] = useState<DealRuleDraft[]>([]);
    const [selectedRule, setSelectedRule] = useState<string | null>(null);

    const template = templates.find((item) => item.id === templateId) ?? null;

    // Scripts live in OL, so the picker is populated client-side.
    useEffect(() => {
        let cancelled = false;
        void templateService
            .getPublishedTemplates()
            .then((response) => {
                if (cancelled) return;
                const list = response.data ?? [];
                setTemplates(list);
                setTemplateId((prev) => prev ?? list[0]?.id ?? null);
            })
            .catch(() => {
                if (!cancelled) message.error(td("Failed to load qualification scripts", { source: "en" }));
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
    }, [templateService]);

    // Tree (the questions) and saved mapping load together — the table needs both.
    useEffect(() => {
        if (!templateId) return;
        let cancelled = false;
        setLoading(true);
        setTree(null);
        setLoadedId(null);

        void Promise.all([
            templateService.getTemplateTree(templateId),
            fetchScriptMapping(templateId),
        ])
            .then(([treeResponse, mapping]) => {
                if (cancelled) return;
                setTree(treeResponse.data);
                setLoadedId(templateId);
                const next: Draft = {};
                for (const row of mapping.mappings) {
                    next[row.segment_key] = row;
                }
                setDraft(next);
                setAutoWrite(mapping.auto_write);
                setWebinarId(mapping.webinar_id ?? "");
                const nextRules = (mapping.deal_rules ?? []).map(toDraft);
                setDealRules(nextRules);
                setSelectedRule(nextRules[0]?.uid ?? null);
                setSaved({
                    autoWrite: mapping.auto_write,
                    webinarId: mapping.webinar_id ?? "",
                    draft: next,
                    dealRules: nextRules,
                });
            })
            .catch(() => {
                if (cancelled) return;
                // Don't leave the previous script's rules under this script's name.
                setDealRules([]);
                setSaved((prev) => ({ ...prev, dealRules: [] }));
                message.error(td("Failed to load the script mapping", { source: "en" }));
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });

        return () => {
            cancelled = true;
        };
    }, [templateId, templateService]);

    const questions = useMemo(
        () =>
            (tree?.segments ?? [])
                .filter((segment) => segment.type === "question")
                .sort((a, b) => a.sortOrder - b.sortOrder),
        [tree],
    );

    const fieldsByKey = useMemo(
        () => new Map(leadFields.map((field) => [field.value, field])),
        [leadFields],
    );

    const rowFor = useCallback(
        (segmentKey: string) => draft[segmentKey] ?? emptyRow(segmentKey),
        [draft],
    );

    const patchRow = useCallback(
        (segmentKey: string, patch: Partial<FieldMappingRow>) => {
            setDraft((prev) => ({
                ...prev,
                [segmentKey]: {
                    ...(prev[segmentKey] ?? emptyRow(segmentKey)),
                    ...patch,
                },
            }));
        },
        [],
    );

    const incompleteCount = questions.filter((segment) => {
        const row = rowFor(segment.key);
        return needsOptions(segment, row.lead_field ? fieldsByKey.get(row.lead_field) : null, row.option_map);
    }).length;

    const questionKeys = questions.map((segment) => segment.key);

    const dirty =
        autoWrite !== saved.autoWrite ||
        webinarId.trim() !== saved.webinarId ||
        JSON.stringify(draft) !== JSON.stringify(saved.draft) ||
        JSON.stringify(dealRules) !== JSON.stringify(saved.dealRules);

    const handleSave = async () => {
        // Saving mid-load, or after a failed load, would post an empty question
        // list and the previous script's rules over this script's mapping.
        if (!templateId || saving || loadedId !== templateId) return;
        setSaving(true);
        try {
            const mappings = questions.map((segment) => rowFor(segment.key));
            const trimmedWebinarId = webinarId.trim();
            const savedRules = await saveScriptMapping(templateId, {
                template_name: template?.name ?? null,
                auto_write: autoWrite,
                webinar_id: trimmedWebinarId || null,
                mappings,
                ...(dealMapping ? { deal_rules: dealRules.map((rule) => toPayload(rule, questionKeys)) } : {}),
            });
            const next: Draft = {};
            for (const row of mappings) {
                if (row.lead_field) next[row.segment_key] = row;
            }
            setDraft(next);
            setWebinarId(trimmedWebinarId);
            // Same order as sent, so the open rule stays open once it has its id.
            const nextRules = savedRules ? savedRules.map(toDraft) : dealRules;
            setDealRules(nextRules);
            setSelectedRule(nextRules[dealRules.findIndex((rule) => rule.uid === selectedRule)]?.uid ?? null);
            setSaved({ autoWrite, webinarId: trimmedWebinarId, draft: next, dealRules: nextRules });
            message.success(td("Mapping saved", { source: "en" }));
        } catch (error) {
            // A refused rule says why (e.g. a pipeline that is already in another rule).
            const reason = isAxiosError(error) && error.response?.status === 422 ? error.response.data?.message : null;
            message.error(reason || td("Failed to save the mapping", { source: "en" }));
        } finally {
            setSaving(false);
        }
    };

    const handleDiscard = () => {
        setDraft(saved.draft);
        setAutoWrite(saved.autoWrite);
        setWebinarId(saved.webinarId);
        setDealRules(saved.dealRules);
        setSelectedRule((current) =>
            saved.dealRules.some((rule) => rule.uid === current) ? current : (saved.dealRules[0]?.uid ?? null),
        );
    };

    return (
        <PageLayout
            title={td("Qualification script field mapping", { source: "en" })}
            breadcrumbs={[
                { name: td("Leads", { source: "en" }), url: route("lead-contact.index") },
                { name: td("Qualification script field mapping", { source: "en" }) },
            ]}
        >
            <div
                className="max-w-[1200px] mx-auto flex flex-col gap-4"
                style={{ fontFamily: "inherit" }}
            >
                <div className="flex items-start gap-3.5 flex-wrap">
                    <div className="flex-1 min-w-0">
                        <div
                            className="text-[12px]"
                            style={{ color: T.TEXT_MUTED }}
                        >
                            {td("Qualification scripts", { source: "en" })}
                            {template
                                ? ` · ${template.name} · v${template.version}`
                                : ""}
                        </div>
                        <h1
                            className="mt-1.5 mb-0 text-[19px] font-bold"
                            style={{ color: T.NAVY }}
                        >
                            {td("Qualification script field mapping", { source: "en" })}
                        </h1>
                        <p
                            className="mt-1.5 mb-0 text-[13px] leading-relaxed max-w-[640px]"
                            style={{ color: T.TEXT_MUTED }}
                        >
                            {dealMapping
                                ? t("pages.leads.qualification_mapping.intro")
                                : td(
                                "What an agent captures on the call can write straight into the lead. Map each question to a field, then map its options to that field's values.",
                                { source: "en" },
                            )}
                        </p>
                    </div>
                    <div className="flex items-center gap-2.5">
                        <div style={{ width: 260 }}>
                            <MenuSelect
                                value={templateId}
                                options={templates.map((item) => ({
                                    value: item.id,
                                    label: item.name,
                                }))}
                                onChange={(value) => {
                                    if (!saving) setTemplateId(String(value));
                                }}
                                // The save response belongs to the script on screen.
                                disabled={saving}
                                placeholder={td("Select a script", {
                                    source: "en",
                                })}
                                fullWidth
                                triggerStyle={SELECT_TRIGGER}
                            />
                        </div>
                        <Button
                            size="sm"
                            disabled={!dirty || saving}
                            onClick={handleDiscard}
                        >
                            {td("Discard", { source: "en" })}
                        </Button>
                        <Button
                            size="sm"
                            variant="primary"
                            icon={<Icon name="check" size={13} />}
                            loading={saving}
                            disabled={!templateId || !dirty || loadedId !== templateId}
                            onClick={() => void handleSave()}
                        >
                            {td("Save mapping", { source: "en" })}
                        </Button>
                    </div>
                </div>

                {dealMapping ? (
                    <div>
                        <Segmented
                            variant="raised"
                            ariaLabel={t("pages.leads.qualification_mapping.tabs")}
                            value={tab}
                            onChange={setTab}
                            options={[
                                {
                                    value: "lead",
                                    label: t("pages.leads.qualification_mapping.tab_lead"),
                                    count: questionKeys.filter((key) => draft[key]?.lead_field).length,
                                },
                                {
                                    value: "deal",
                                    label: t("pages.leads.qualification_mapping.tab_deal"),
                                    count: dealRules.reduce((sum, rule) => sum + mappedCount(rule, questionKeys), 0),
                                },
                            ]}
                        />
                    </div>
                ) : null}

                {/* Locked while saving: the response replaces what is on screen. Menus opened
                    before the save are portaled out of here, so their changes are refused too. */}
                <div className="flex flex-col gap-4" inert={saving}>
                {dealMapping && tab === "deal" ? (
                    <DealRulesTab
                        rules={dealRules}
                        onChange={(rules) => {
                            if (!saving) setDealRules(rules);
                        }}
                        selectedUid={selectedRule}
                        onSelect={setSelectedRule}
                        options={dealMapping}
                        questions={questions}
                        loading={loading}
                    />
                ) : (
                    <>
                <div
                    className="flex items-center gap-3.5 px-4.5 py-3.5 rounded-xl flex-wrap"
                    style={{
                        background: T.SURFACE,
                        border: `1px solid ${T.BORDER}`,
                        padding: "14px 18px",
                    }}
                >
                    <Switch
                        checked={autoWrite}
                        onChange={() => setAutoWrite((prev) => !prev)}
                        aria-label={td(
                            "Write answers into the lead when the call ends",
                            { source: "en" },
                        )}
                    />
                    <div className="min-w-0">
                        <div
                            className="text-[14px] font-semibold"
                            style={{ color: T.TEXT }}
                        >
                            {td("Write answers into the lead when the call ends", {
                                source: "en",
                            })}
                        </div>
                        <div
                            className="text-[12px]"
                            style={{ color: T.TEXT_MUTED }}
                        >
                            {td(
                                "Off: answers stay on the call only and never touch lead fields.",
                                { source: "en" },
                            )}
                        </div>
                    </div>
                    <span className="flex-1" />
                    {incompleteCount > 0 ? (
                        <Badge variant="amber">
                            {incompleteCount}{" "}
                            {incompleteCount === 1
                                ? td("question needs options", { source: "en" })
                                : td("questions need options", { source: "en" })}
                        </Badge>
                    ) : null}
                </div>

                <div
                    className="flex items-center gap-3.5 rounded-xl flex-wrap"
                    style={{
                        background: T.SURFACE,
                        border: `1px solid ${T.BORDER}`,
                        padding: "14px 18px",
                    }}
                >
                    <div className="min-w-0 flex-1">
                        <div
                            className="text-[14px] font-semibold"
                            style={{ color: T.TEXT }}
                        >
                            {td("Webinar for this script", { source: "en" })}
                        </div>
                        <div
                            className="text-[12px]"
                            style={{ color: T.TEXT_MUTED }}
                        >
                            {td(
                                "OL webinar id used when the agent picks the webinar invite outcome. Leave empty if the script already carries its own webinar.",
                                { source: "en" },
                            )}
                        </div>
                    </div>
                    <input
                        value={webinarId}
                        onChange={(event) => setWebinarId(event.target.value)}
                        placeholder={td("e.g. test-updated-webinar", {
                            source: "en",
                        })}
                        maxLength={255}
                        disabled={!templateId || loading}
                        style={{
                            ...SELECT_TRIGGER,
                            width: 260,
                            borderRadius: 8,
                            border: `1px solid ${T.BORDER}`,
                            color: T.TEXT,
                            background: "#fff",
                        }}
                    />
                </div>

                <MappingTable
                    questions={questions}
                    loading={loading}
                    fields={leadFields}
                    writeModes={writeModes.map(({ value }) => ({
                        value,
                        label: t(`pages.leads.qualification_mapping.write_${value}`),
                    }))}
                    rowFor={(key) => {
                        const { lead_field, ...row } = rowFor(key);
                        return { ...row, field: lead_field };
                    }}
                    onPatch={(key, { field, ...patch }) => {
                        if (!saving) patchRow(key, field === undefined ? patch : { ...patch, lead_field: field });
                    }}
                    labels={{
                        field: td("Lead field", { source: "en" }),
                        conflict: t("pages.leads.qualification_mapping.on_conflict"),
                        search: td("Search lead fields…", { source: "en" }),
                        footer: td("Unmapped questions still show on the call — they just never touch the lead.", {
                            source: "en",
                        }),
                        plain: () => td("Answer written as text", { source: "en" }),
                    }}
                    financialOptions={financialOptions}
                />
                    </>
                )}
                </div>
            </div>
        </PageLayout>
    );
};

QualificationMappingIndex.layout = (page: ReactNode) => (
    <DashboardLayout>{page}</DashboardLayout>
);

export default QualificationMappingIndex;
