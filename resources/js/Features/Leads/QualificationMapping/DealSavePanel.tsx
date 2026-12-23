import { Icon, REDESIGN_TOKENS as T } from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import type { DealSaveSummary } from "./mappingApi";

const K = "pages.leads.qualification_mapping";

/** What a completed call saved to deals, what it left alone and why, and what waits for a new deal. */
export default function DealSavePanel({ summary }: { summary: DealSaveSummary }) {
    const { t } = useTranslation();
    const { td } = useTd();
    // Field and pipeline names are server data, so they go through the dynamic translation.
    const names = (items: string[]) => items.map((item) => td(item, { source: "en" })).join(", ");
    const { deals, waiting } = summary;

    return (
        <section
            className="rounded-xl px-5 py-4"
            style={{ background: T.SURFACE, border: `1px solid ${T.BORDER}` }}
        >
            <h3 className="m-0 text-[13px] font-semibold" style={{ color: T.TEXT_MUTED }}>
                {t(`${K}.saved_title`)}
            </h3>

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
                        <div style={{ color: T.TEXT }}>
                            {deal.written.length > 0 ? names(deal.written) : t(`${K}.saved_nothing`)}
                        </div>
                        {deal.skipped.map((skip) => (
                            <div key={skip.label} className="text-[12px]" style={{ color: T.TEXT_MUTED }}>
                                {names([skip.label])}: {t(`${K}.skip_${skip.reason}`)}
                            </div>
                        ))}
                    </div>
                </div>
            ))}

            {waiting ? (
                <div className="mt-3 flex items-start gap-2.5">
                    <Icon name="clock" size={14} color={T.AMBER_TEXT} />
                    <div className="min-w-0 flex-1 text-[13px] leading-relaxed">
                        <div className="font-semibold" style={{ color: T.AMBER_TEXT }}>
                            {t(`${K}.waiting`)}
                        </div>
                        <div style={{ color: T.TEXT }}>{names(waiting.fields)}</div>
                        <div className="text-[12px]" style={{ color: T.TEXT_MUTED }}>
                            {waiting.all_pipelines
                                ? t(`${K}.waiting_all`)
                                : t(`${K}.waiting_in`, { pipelines: names(waiting.pipelines) })}
                        </div>
                    </div>
                </div>
            ) : null}
        </section>
    );
}
