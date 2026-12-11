import { useMemo, useState } from "react";
import { App } from "antd";
import { EditOutlined, LockOutlined, PlusOutlined, UndoOutlined } from "@ant-design/icons";
import Badge from "@/Components/Redesign/primitives/Badge";
import Button from "@/Components/Redesign/primitives/Button";
import ConfirmDialog from "@/Components/Redesign/primitives/ConfirmDialog";
import EmptyState from "@/Components/Redesign/primitives/EmptyState";
import MenuSelect from "@/Components/Redesign/primitives/MenuSelect";
import { Modal, ModalField } from "@/Components/Redesign/primitives/Modal";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import useTranslation from "@/Hooks/useTranslation";
import { mergeAudioSettings } from "@/lib/softphone/audioConfig";
import type { SoftphoneAudioLine, SoftphoneAudioOverrides } from "@/Types/api/softphone";
import SoftphoneAudioSettingsForm from "./components/SoftphoneAudioSettingsForm";
import SoftphoneAudioTestCard, { type AudioTestScope } from "./components/SoftphoneAudioTestCard";
import { formatGain, formatSettingValue } from "./config/softphoneAudio";
import useSoftphoneAudioConfigs from "./hooks/useSoftphoneAudioConfigs";

import "@/Components/Redesign/redesign.css";
import "./CallBridgeSettings.css";

const TABLE_COLUMNS = "minmax(0, 1.2fr) minmax(0, 1.2fr) minmax(0, 1fr) 130px 84px";
const NESTED_MODAL_Z_INDEX = 1400;

/** A line override being edited; `lineId` is null while the admin still has to pick the line. */
interface LineDraft {
    lineId: number | null;
    overrides: SoftphoneAudioOverrides;
    /** A new override picks among the lines that have none; an existing one is fixed to its line. */
    isNew: boolean;
}

/**
 * Call audio for every call: set here by call managers, never by agents.
 * An "All lines" form, per-line overrides on top of it, and a test recording
 * that runs the values currently on screen.
 */
export default function SoftphoneAudioManager() {
    const { t } = useTranslation();
    const { message } = App.useApp();
    const { payload, loading, failed, saving, save, resetLine } = useSoftphoneAudioConfigs();

    // Unsaved edits; null means "what the server holds".
    const [allLinesDraft, setAllLinesDraft] = useState<SoftphoneAudioOverrides | null>(null);
    const [lineDraft, setLineDraft] = useState<LineDraft | null>(null);
    const [resetTarget, setResetTarget] = useState<SoftphoneAudioLine | null>(null);

    const defaults = payload?.defaults;
    const allLinesOverrides = allLinesDraft ?? payload?.all_lines.overrides ?? {};
    const allLinesConfig = useMemo(() => mergeAudioSettings(allLinesOverrides), [allLinesOverrides]);

    const lines = payload?.lines ?? [];
    const draftLine = lines.find((line) => line.id === lineDraft?.lineId) ?? null;

    const testScopes = useMemo<AudioTestScope[]>(
        () => [
            { value: "all", label: t("pages.call_bridge.audio.all_lines_title"), config: allLinesConfig },
            ...lines.map((line) => ({
                value: line.id,
                label: line.label,
                config: mergeAudioSettings(allLinesOverrides, line.overrides),
            })),
        ],
        [allLinesConfig, allLinesOverrides, lines, t],
    );

    if (loading) {
        return <div className="cb-empty">{t("pages.call_bridge.audio.loading")}</div>;
    }
    if (failed || !payload || !defaults) {
        return <div className="cb-empty">{t("pages.call_bridge.audio.load_failed")}</div>;
    }

    const run = async (action: () => Promise<void>, doneKey: string) => {
        try {
            await action();
            message.success(t(doneKey));
        } catch {
            message.error(t("pages.call_bridge.audio.save_failed"));
        }
    };

    const saveAllLines = () =>
        run(async () => {
            await save("all", allLinesOverrides);
            setAllLinesDraft(null);
        }, "pages.call_bridge.audio.saved");

    const saveLine = () =>
        lineDraft?.lineId != null &&
        run(async () => {
            await save(lineDraft.lineId!, lineDraft.overrides);
            setLineDraft(null);
        }, "pages.call_bridge.audio.saved");

    const confirmReset = () =>
        resetTarget &&
        run(async () => {
            await resetLine(resetTarget.id);
            setResetTarget(null);
        }, "pages.call_bridge.audio.line_reset_done");

    const linesWithoutOverride = lines.filter((line) => line.overrides === null);
    const lineConfig = mergeAudioSettings(allLinesOverrides, lineDraft?.overrides);

    return (
        <div className="flex flex-col gap-4">
            <div className="grid gap-4 lg:grid-cols-2">
                <section className="cb-card" style={{ padding: 20 }}>
                    <h3 className="m-0 text-base font-semibold" style={{ color: T.TEXT }}>
                        {t("pages.call_bridge.audio.all_lines_title")}
                    </h3>
                    <p className="mb-4 mt-1 text-sm" style={{ color: T.TEXT_MUTED }}>
                        {t("pages.call_bridge.audio.all_lines_subtitle")}
                    </p>

                    <SoftphoneAudioSettingsForm
                        overrides={allLinesOverrides}
                        inherited={mergeAudioSettings()}
                        inheritedFrom="default"
                        onChange={setAllLinesDraft}
                        disabled={saving}
                    />

                    <EffectiveLine config={allLinesConfig} />

                    <div className="mt-4 flex items-start justify-between gap-3">
                        <p className="m-0 flex items-start gap-2 text-xs" style={{ color: T.TEXT_MUTED }}>
                            <LockOutlined className="mt-0.5" />
                            {t("pages.call_bridge.audio.locked_note")}
                        </p>
                        <Button
                            variant="primary"
                            loading={saving}
                            disabled={allLinesDraft === null}
                            onClick={() => void saveAllLines()}
                        >
                            {t("pages.call_bridge.audio.save")}
                        </Button>
                    </div>
                </section>

                <section className="cb-card" style={{ padding: 20 }}>
                    <div className="flex items-start justify-between gap-3">
                        <h3 className="m-0 text-base font-semibold" style={{ color: T.TEXT }}>
                            {t("pages.call_bridge.audio.overrides_title")}
                        </h3>
                        <Button
                            size="sm"
                            icon={<PlusOutlined />}
                            disabled={linesWithoutOverride.length === 0}
                            onClick={() => setLineDraft({ lineId: null, overrides: {}, isNew: true })}
                        >
                            {t("pages.call_bridge.audio.override_line")}
                        </Button>
                    </div>

                    {lines.length === 0 ? (
                        <div className="mt-4">
                            <EmptyState title={t("pages.call_bridge.audio.no_lines")} />
                        </div>
                    ) : (
                        <div className="cb-table mt-4" style={{ ["--cols" as string]: TABLE_COLUMNS }}>
                            <div className="cb-grid-row cb-grid-row--head">
                                <span>{t("pages.call_bridge.audio.col_line")}</span>
                                <span>{t("pages.call_bridge.audio.col_profile")}</span>
                                <span>{t("pages.call_bridge.audio.col_gain")}</span>
                                <span>{t("pages.call_bridge.audio.col_source")}</span>
                                <span aria-hidden="true" />
                            </div>
                            {lines.map((line) => (
                                <LineRow
                                    key={line.id}
                                    line={line}
                                    onEdit={() =>
                                        setLineDraft({ lineId: line.id, overrides: line.overrides ?? {}, isNew: false })
                                    }
                                    onReset={() => setResetTarget(line)}
                                />
                            ))}
                        </div>
                    )}
                </section>
            </div>

            <SoftphoneAudioTestCard scopes={testScopes} />

            <Modal
                open={lineDraft !== null}
                zIndex={NESTED_MODAL_Z_INDEX}
                title={t("pages.call_bridge.audio.line_modal_title", { line: draftLine?.label ?? "" })}
                onClose={() => setLineDraft(null)}
                dirty
                footer={
                    <>
                        <Button variant="ghost" onClick={() => setLineDraft(null)} disabled={saving}>
                            {t("pages.call_bridge.audio.cancel")}
                        </Button>
                        <Button
                            variant="primary"
                            loading={saving}
                            disabled={draftLine === null}
                            onClick={() => void saveLine()}
                        >
                            {t("pages.call_bridge.audio.save")}
                        </Button>
                    </>
                }
            >
                {lineDraft && (
                    <>
                        <ModalField label={t("pages.call_bridge.audio.col_line")}>
                            <MenuSelect
                                value={lineDraft.lineId}
                                disabled={!lineDraft.isNew}
                                fullWidth
                                placeholder={t("pages.call_bridge.audio.choose_line")}
                                options={(lineDraft.isNew ? linesWithoutOverride : lines).map((line) => ({
                                    value: line.id,
                                    label: line.label,
                                }))}
                                onChange={(value) => setLineDraft({ ...lineDraft, lineId: Number(value) })}
                            />
                        </ModalField>
                        <SoftphoneAudioSettingsForm
                            overrides={lineDraft.overrides}
                            inherited={allLinesConfig}
                            inheritedFrom="all_lines"
                            onChange={(overrides) => setLineDraft({ ...lineDraft, overrides })}
                            disabled={saving || draftLine === null}
                        />
                        <EffectiveLine config={lineConfig} />
                    </>
                )}
            </Modal>

            <ConfirmDialog
                open={resetTarget !== null}
                zIndex={NESTED_MODAL_Z_INDEX}
                title={t("pages.call_bridge.audio.line_reset_title")}
                message={t("pages.call_bridge.audio.line_reset_message", { line: resetTarget?.label ?? "" })}
                confirmLabel={t("pages.call_bridge.audio.line_reset")}
                cancelLabel={t("pages.call_bridge.audio.cancel")}
                confirmLoading={saving}
                onConfirm={() => void confirmReset()}
                onCancel={() => setResetTarget(null)}
            />
        </div>
    );
}

function LineRow({
    line,
    onEdit,
    onReset,
}: {
    line: SoftphoneAudioLine;
    onEdit: () => void;
    onReset: () => void;
}) {
    const { t } = useTranslation();
    const { settings } = line.effective;
    const overrideCount = Object.keys(line.overrides ?? {}).length;

    return (
        <div className="cb-grid-row">
            <span className="min-w-0 truncate font-medium" title={line.label}>
                {line.label}
            </span>
            <span>{formatSettingValue("mic_profile", settings, t)}</span>
            <span>{formatGain(settings.mic_gain)}</span>
            <span>
                {overrideCount > 0 ? (
                    <Badge variant="blue">
                        {t("pages.call_bridge.audio.source_custom", { count: overrideCount })}
                    </Badge>
                ) : (
                    <Badge variant="gray">{t("pages.call_bridge.audio.source_all_lines")}</Badge>
                )}
            </span>
            <span className="flex items-center justify-end gap-1">
                <Button
                    variant="ghost"
                    size="sm"
                    icon={<EditOutlined />}
                    aria-label={t("pages.call_bridge.audio.edit")}
                    onClick={onEdit}
                />
                {overrideCount > 0 && (
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={<UndoOutlined />}
                        aria-label={t("pages.call_bridge.audio.line_reset")}
                        title={t("pages.call_bridge.audio.line_reset")}
                        onClick={onReset}
                    />
                )}
            </span>
        </div>
    );
}

/** One line summing up what calls will actually use with the values on screen. */
function EffectiveLine({ config }: { config: ReturnType<typeof mergeAudioSettings> }) {
    const { t } = useTranslation();
    const parts = [
        formatSettingValue("mic_profile", config, t),
        formatGain(config.mic_gain),
        `${t("pages.call_bridge.audio.field_rnnoise")} ${formatSettingValue("rnnoise", config, t)}`,
        formatSettingValue("codec_order", config, t),
    ];
    return (
        <p className="mb-0 mt-4 text-xs" style={{ color: T.TEXT_MUTED }}>
            <strong>{t("pages.call_bridge.audio.effective")}</strong> {parts.join(" · ")}
        </p>
    );
}
