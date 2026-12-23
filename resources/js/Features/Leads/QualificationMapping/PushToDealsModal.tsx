import { useEffect, useState } from "react";
import { Button, Modal, SelectCheckbox, Switch, REDESIGN_TOKENS as T } from "@/Components/Redesign";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import {
    fetchDealPush,
    isBuiltInDealField,
    pushToDeals,
    type DealPushField,
    type DealPushTarget,
    type DealSaveSummary,
} from "./mappingApi";

const K = "pages.leads.qualification_mapping";

interface PushToDealsModalProps {
    qualificationId: number;
    onSaved: (summary: DealSaveSummary | null) => void;
    onClose: () => void;
}

const willWrite = (field: DealPushField, replace: boolean) =>
    field.status === "write" || (replace && field.status === "has_value" && field.value !== null);

/** Saves a finished call's answers to the deals the agent picks, after showing what changes on each. */
export default function PushToDealsModal({ qualificationId, onSaved, onClose }: PushToDealsModalProps) {
    const { t } = useTranslation();
    const { td } = useTd();
    const [deals, setDeals] = useState<DealPushTarget[] | null>(null);
    const [picked, setPicked] = useState<number[]>([]);
    const [replace, setReplace] = useState(false);
    const [saving, setSaving] = useState(false);
    /** Nothing is left to show behind this window; the panel goes away once it is closed. */
    const [panelEmpty, setPanelEmpty] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        let cancelled = false;
        void fetchDealPush(qualificationId)
            .then((loaded) => {
                if (!cancelled) setDeals(loaded);
            })
            .catch(() => {
                if (!cancelled) setError(t(`${K}.push_load_failed`));
            });
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [qualificationId]);

    const hasChange = (deal: DealPushTarget) =>
        deal.blocked === null && deal.fields.some((field) => willWrite(field, replace));
    const available = (deals ?? []).filter(hasChange);
    // Switching "replace" off can leave a picked deal without anything to save.
    const chosen = available.filter((deal) => picked.includes(deal.id));
    const allChosen = available.length > 0 && chosen.length === available.length;
    const canReplace = (deals ?? []).some((deal) =>
        deal.fields.some((field) => field.status === "has_value" && field.value !== null),
    );

    const close = () => {
        if (saving) return;
        if (panelEmpty) onSaved(null);
        onClose();
    };

    const save = async () => {
        setSaving(true);
        setError(null);
        try {
            const result = await pushToDeals(
                qualificationId,
                chosen.map((deal) => deal.id),
                replace,
            );
            // An empty summary removes the panel and this window with it, so failures are shown first.
            const nothingLeft = result.summary === null && result.failedIds.length > 0;
            setPanelEmpty(nothingLeft);
            if (!nothingLeft) onSaved(result.summary);
            if (result.failedIds.length === 0) {
                onClose();
                return;
            }
            const failed = chosen.filter((deal) => result.failedIds.includes(deal.id)).map((deal) => deal.name);
            setError(t(`${K}.push_some_failed`, { deals: failed.join(", ") }));
            setPicked([]);
            setDeals(await fetchDealPush(qualificationId));
        } catch {
            setError((current) => current ?? t(`${K}.push_failed`));
        } finally {
            setSaving(false);
        }
    };

    const fieldLine = (field: DealPushField) => {
        const name = isBuiltInDealField(field.field)
            ? t(`${K}.fields.${field.field}`)
            : td(field.label, { source: "en" });
        const writes = willWrite(field, replace);
        const note = writes
            ? field.current !== null
                ? t(`${K}.push_replaces`, { value: field.current })
                : null
            : field.status === "same"
              ? t(`${K}.push_same`)
              : field.status === "has_value" && field.current !== null
                ? t(`${K}.push_keeps`, { value: field.current })
                : t(`${K}.skip_${field.status}`);

        return (
            <div key={field.field} className="break-words" style={{ color: writes ? T.TEXT : T.TEXT_MUTED }}>
                {name}: {writes ? <span className="font-semibold">{field.value}</span> : null}
                {note ? <span style={{ color: T.TEXT_MUTED }}> {writes ? `(${note})` : note}</span> : null}
            </div>
        );
    };

    return (
        <Modal
            open
            title={t(`${K}.push_title`)}
            subtitle={t(`${K}.push_subtitle`)}
            onClose={close}
            dirty={saving || chosen.length > 0}
            maxWidth={600}
            footer={
                <>
                    <Button onClick={close} disabled={saving}>
                        {t("pages.redesign_ui.cancel")}
                    </Button>
                    <Button
                        variant="primary"
                        loading={saving}
                        disabled={chosen.length === 0}
                        onClick={() => void save()}
                    >
                        {chosen.length > 0 ? t(`${K}.push_save`, { count: chosen.length }) : t(`${K}.push_title`)}
                    </Button>
                </>
            }
        >
            <div className="flex flex-col gap-3 text-[13px] leading-relaxed" inert={saving}>
                {error ? (
                    <p role="alert" className="m-0" style={{ color: T.RED }}>
                        {error}
                    </p>
                ) : null}
                {deals === null && !error ? (
                    <p role="status" className="m-0" style={{ color: T.TEXT_MUTED }}>
                        {t(`${K}.push_loading`)}
                    </p>
                ) : null}
                {deals?.length === 0 ? (
                    <p className="m-0" style={{ color: T.TEXT_MUTED }}>
                        {t(`${K}.push_none`)}
                    </p>
                ) : null}

                {canReplace ? (
                    <Switch
                        checked={replace}
                        onChange={() => setReplace((current) => !current)}
                        label={t(`${K}.push_replace`)}
                    />
                ) : null}

                {available.length > 1 ? (
                    <div className="flex items-center gap-2.5 px-3.5 font-semibold" style={{ color: T.TEXT }}>
                        <SelectCheckbox
                            checked={allChosen}
                            onChange={() => setPicked(allChosen ? [] : available.map((deal) => deal.id))}
                            label={t(`${K}.push_all`)}
                        />
                        <span aria-hidden>{t(`${K}.push_all`)}</span>
                    </div>
                ) : null}

                {(deals ?? []).map((deal) => {
                    const name = deal.name ?? `#${deal.id}`;
                    const selectable = hasChange(deal);
                    return (
                        <div
                            key={deal.id}
                            className="flex items-start gap-2.5 rounded-lg px-3.5 py-3"
                            style={{ border: `1px solid ${T.BORDER}`, background: selectable ? T.WHITE : T.SURFACE_2 }}
                        >
                            {selectable ? (
                                <SelectCheckbox
                                    checked={picked.includes(deal.id)}
                                    onChange={() =>
                                        setPicked((current) =>
                                            current.includes(deal.id)
                                                ? current.filter((id) => id !== deal.id)
                                                : [...current, deal.id],
                                        )
                                    }
                                    label={name}
                                />
                            ) : null}
                            <div className="min-w-0 flex-1">
                                <div className="font-semibold break-words" style={{ color: T.TEXT }}>
                                    {name}
                                    {deal.pipeline ? (
                                        <span className="font-normal" style={{ color: T.TEXT_MUTED }}>
                                            {" "}
                                            · {td(deal.pipeline, { source: "en" })}
                                        </span>
                                    ) : null}
                                </div>
                                {deal.blocked ? (
                                    <div style={{ color: T.TEXT_MUTED }}>{t(`${K}.push_blocked_${deal.blocked}`)}</div>
                                ) : deal.fields.length === 0 ? (
                                    <div style={{ color: T.TEXT_MUTED }}>{t(`${K}.push_no_answers`)}</div>
                                ) : (
                                    deal.fields.map(fieldLine)
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>
        </Modal>
    );
}
