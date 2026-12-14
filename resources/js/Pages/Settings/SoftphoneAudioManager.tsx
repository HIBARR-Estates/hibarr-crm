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

/** Name, summary and source stacked, actions on the right: nothing is cut off in the narrow column. */
const LINE_LIST_COLUMNS = "minmax(0, 1fr) auto";
const NESTED_MODAL_Z_INDEX = 1400;

/** Same keys set to the same values: an explicit override never equals an inherited value. */
function sameOverrides(a: SoftphoneAudioOverrides, b: SoftphoneAudioOverrides): boolean {
    const keysA = Object.keys(a) as Array<keyof SoftphoneAudioOverrides>;
    const keysB = Object.keys(b);
    return (
        keysA.length === keysB.length &&
        keysA.every((key) => key in b && JSON.stringify(a[key]) === JSON.stringify(b[key]))
    );
}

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
    // Undoing every edit (e.g. with a field's Reset) leaves nothing to save.
    const allLinesDirty =
        allLinesDraft !== null && !sameOverrides(allLinesDraft, payload?.all_lines.overrides ?? {});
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

    return (
        <div className="flex flex-col gap-4">
            <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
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

                    <div
                        className="mt-6 flex flex-wrap items-center justify-between gap-3 pt-4"
                        style={{ borderTop: `1px solid ${T.BORDER_SOFT}` }}
                    >
                        {!allLinesDirty ? (
                            <p className="m-0 flex min-w-0 flex-1 items-start gap-2 text-xs" style={{ color: T.TEXT_MUTED }}>
                                <LockOutlined className="mt-0.5" />
                                {t("pages.call_bridge.audio.locked_note")}
                            </p>
                        ) : (
                            <p className="m-0 min-w-0 flex-1 text-xs font-semibold" style={{ color: T.TEXT }}>
                                {t("pages.call_bridge.audio.unsaved")}
                            </p>
                        )}
                        <div className="flex items-center gap-2">
                            {allLinesDirty && (
                                <Button variant="ghost" disabled={saving} onClick={() => setAllLinesDraft(null)}>
                                    {t("pages.call_bridge.audio.discard")}
                                </Button>
                            )}
                            <Button
                                variant="primary"
                                loading={saving}
                                disabled={!allLinesDirty}
                                onClick={() => void saveAllLines()}
                            >
                                {t("pages.call_bridge.audio.save")}
                            </Button>
                        </div>
                    </div>
                </section>

                <section className="cb-card" style={{ padding: 20 }}>
                    <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                            <h3 className="m-0 text-base font-semibold" style={{ color: T.TEXT }}>
                                {t("pages.call_bridge.audio.overrides_title")}
                            </h3>
                            <p className="mb-0 mt-1 text-sm" style={{ color: T.TEXT_MUTED }}>
                                {t("pages.call_bridge.audio.overrides_subtitle")}
                            </p>
                        </div>
                        <Button
                            size="sm"
                            className="shrink-0 whitespace-nowrap"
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
                        <div className="cb-table mt-4" style={{ ["--cols" as string]: LINE_LIST_COLUMNS }}>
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
            <div className="flex min-w-0 flex-col items-start gap-1">
                <div className="break-words text-sm font-semibold" style={{ color: T.TEXT }}>
                    {line.label}
                </div>
                <div className="text-xs" style={{ color: T.TEXT_MUTED }}>
                    {formatSettingValue("mic_profile", settings, t)} · {formatGain(settings.mic_gain)}
                </div>
                {overrideCount > 0 ? (
                    <Badge variant="blue">
                        {t("pages.call_bridge.audio.source_custom", { count: overrideCount })}
                    </Badge>
                ) : (
                    <Badge variant="gray">{t("pages.call_bridge.audio.source_all_lines")}</Badge>
                )}
            </div>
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
