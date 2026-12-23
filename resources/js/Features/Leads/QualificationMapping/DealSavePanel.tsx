import { useState } from "react";
import { Button, Icon, REDESIGN_TOKENS as T } from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import { isBuiltInDealField, type DealSaveSummary, type NamedDealField } from "./mappingApi";
import PushToDealsModal from "./PushToDealsModal";

const K = "pages.leads.qualification_mapping";

/** What a completed call saved to deals, what it left alone and why, and what waits for a new deal. */
export default function DealSavePanel({
    summary,
    qualificationId,
    onSaved,
}: {
    summary: DealSaveSummary;
    qualificationId: number;
    onSaved: (summary: DealSaveSummary | null) => void;
}) {
    const [pushing, setPushing] = useState(false);
    const { t } = useTranslation();
    const { td } = useTd();
    // Pipeline and custom field names are server data, so they go through the dynamic translation.
    const names = (items: string[]) => items.map((item) => td(item, { source: "en" })).join(", ");
    const fieldNames = (fields: NamedDealField[]) =>
        fields
            .map(({ field, label }) =>
                isBuiltInDealField(field) ? t(`${K}.fields.${field}`) : td(label, { source: "en" }),
            )
            .join(", ");
    const { deals, waiting } = summary;

    return (
        <section
            className="rounded-xl px-5 py-4"
            style={{ background: T.SURFACE, border: `1px solid ${T.BORDER}` }}
        >
            <div className="flex items-center gap-2.5">
                <h3 className="m-0 flex-1 text-[13px] font-semibold" style={{ color: T.TEXT_MUTED }}>
                    {t(`${K}.saved_title`)}
                </h3>
                {summary.can_push ? (
                    <Button size="sm" onClick={() => setPushing(true)}>
                        {t(`${K}.push_title`)}
                    </Button>
                ) : null}
            </div>

            {deals.length === 0 && waiting.length === 0 ? (
                <p className="mt-2 mb-0 text-[13px]" style={{ color: T.TEXT_MUTED }}>
                    {t(`${K}.push_not_saved`)}
                </p>
            ) : null}

            {deals.map((deal) => (
                <div key={deal.key} className="mt-3 flex items-start gap-2.5">
                    <Icon name="briefcase" size={14} color={T.TEXT_MUTED} />
                    <div className="min-w-0 flex-1 text-[13px] leading-relaxed">
                        <div className="font-semibold break-words" style={{ color: T.TEXT }}>
                            {deal.url ? (
                                <a href={deal.url} style={{ color: T.BLUE }}>
                                    {deal.name}
                                </a>
                            ) : (
                                t(`${K}.saved_hidden_deal`)
                            )}
                            {deal.pipeline ? (
                                <span className="font-normal" style={{ color: T.TEXT_MUTED }}>
                                    {" "}
                                    · {names([deal.pipeline])}
                                </span>
                            ) : null}
                        </div>
                        {deal.url ? (
                            <div style={{ color: T.TEXT }}>
                                {deal.written.length > 0 ? fieldNames(deal.written) : t(`${K}.saved_nothing`)}
                            </div>
                        ) : null}
                        {deal.skipped.map((skip) => (
                            <div key={skip.field} className="text-[12px]" style={{ color: T.TEXT_MUTED }}>
                                {fieldNames([skip])}: {t(`${K}.skip_${skip.reason}`)}
                            </div>
                        ))}
                    </div>
                </div>
            ))}

            {waiting.length > 0 ? (
                <div className="mt-3 flex items-start gap-2.5">
                    <Icon name="clock" size={14} color={T.AMBER_TEXT} />
                    <div className="min-w-0 flex-1 text-[13px] leading-relaxed">
                        <div className="font-semibold" style={{ color: T.AMBER_TEXT }}>
                            {t(`${K}.waiting`)}
                        </div>
                        {waiting.map((group) => (
                            <div key={group.pipelines.join()} className="mt-1 first-of-type:mt-0">
                                <div style={{ color: T.TEXT }}>{fieldNames(group.fields)}</div>
                                <div className="text-[12px]" style={{ color: T.TEXT_MUTED }}>
                                    {group.all_pipelines
                                        ? t(`${K}.waiting_all`)
                                        : t(`${K}.waiting_in`, { pipelines: names(group.pipelines) })}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            ) : null}

            {pushing ? (
                <PushToDealsModal
                    qualificationId={qualificationId}
                    onSaved={onSaved}
                    onClose={() => setPushing(false)}
                />
            ) : null}
        </section>
    );
}
