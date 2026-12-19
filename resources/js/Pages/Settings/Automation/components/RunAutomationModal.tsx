import { useEffect, useRef, useState } from "react";
import { message } from "antd";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import { Modal, ModalField } from "@/Components/Redesign/primitives/Modal";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useDebounce } from "@/Hooks/useDebounce";
import useTranslation from "@/Hooks/useTranslation";
import { Automation } from "../types";
import useManualAutomationRun, { ManualRunRecord, searchManualRunRecords } from "../hooks/useManualAutomationRun";

interface RunAutomationModalProps {
    /** The automation to run; null keeps the dialog closed. */
    automation: Automation | null;
    onClose: () => void;
    /** Called after a run was accepted, so a screen showing run data can refetch it. */
    onRan?: () => void;
}

/**
 * "Run now": pick one lead (or deal) and run the automation on it immediately, skipping its trigger.
 * Conditions, wait and steps still apply server-side (DealAutomationService::runManual()), so a
 * refusal comes back as a sentence and stays in the dialog for the admin to pick another record.
 */
export default function RunAutomationModal({ automation, onClose, onRan }: RunAutomationModalProps) {
    const { t } = useTranslation();
    const { run, running } = useManualAutomationRun();
    const [record, setRecord] = useState<ManualRunRecord | null>(null);
    const [error, setError] = useState<string | null>(null);

    /** Bumped whenever the dialog closes or switches automation, so a late response can't touch the next one. */
    const session = useRef(0);

    // A fresh dialog every time: no leftover record or error from the last automation.
    useEffect(() => {
        session.current += 1;
        setRecord(null);
        setError(null);
    }, [automation?.id]);

    if (!automation) return null;

    const close = () => {
        session.current += 1;
        onClose();
    };

    const isLead = automation.subject_type === "lead";

    const submit = async () => {
        if (!record) return;
        setError(null);
        const started = session.current;
        const result = await run(automation.id, record.id);
        if (result.ok) {
            message.success(result.message || t("app.automation.manualRun.outcomes.ran"));
            onRan?.();
        }
        // The dialog was closed (or reopened for another automation) while this ran: its result is no longer ours to show.
        if (started !== session.current) return;
        if (result.ok) {
            close();
            return;
        }
        setError(result.message || t("app.automation.manualRun.failed"));
    };

    return (
        <Modal
            open
            title={t("app.automation.manualRun.title")}
            subtitle={automation.name}
            onClose={close}
            footer={
                <>
                    <Button variant="ghost" onClick={close}>
                        {t("app.cancel")}
                    </Button>
                    <Button
                        variant="primary"
                        icon={<Icon name="play" size={13} color={T.WHITE} />}
                        onClick={() => void submit()}
                        loading={running}
                        disabled={!record || !automation.active}
                    >
                        {t("app.automation.manualRun.confirm")}
                    </Button>
                </>
            }
        >
            <p className="mt-0 mb-3" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                {isLead ? t("app.automation.manualRun.hintLead") : t("app.automation.manualRun.hintDeal")}
            </p>

            {!automation.active && (
                <p className="mt-0 mb-3" role="alert" style={{ fontSize: 12, fontWeight: 600, color: T.RED }}>
                    {t("app.automation.manualRun.paused")}
                </p>
            )}

            <ModalField label={isLead ? t("app.automation.manualRun.leadLabel") : t("app.automation.manualRun.dealLabel")}>
                <RecordPicker
                    automationId={automation.id}
                    value={record}
                    onChange={(next) => {
                        setRecord(next);
                        setError(null);
                    }}
                    placeholder={isLead ? t("app.automation.manualRun.searchLead") : t("app.automation.manualRun.searchDeal")}
                />
            </ModalField>

            {error && (
                <p className="mt-0 mb-0" role="alert" style={{ fontSize: 12, fontWeight: 600, color: T.RED }}>
                    {error}
                </p>
            )}
        </Modal>
    );
}

interface RecordPickerProps {
    automationId: number;
    value: ManualRunRecord | null;
    onChange: (record: ManualRunRecord | null) => void;
    placeholder: string;
}

/** Remote-search picker: queries as you type, collapses to a chip once a record is chosen. */
function RecordPicker({ automationId, value, onChange, placeholder }: RecordPickerProps) {
    const { t } = useTranslation();
    const [query, setQuery] = useState("");
    const [open, setOpen] = useState(false);
    const [results, setResults] = useState<ManualRunRecord[]>([]);
    const [loading, setLoading] = useState(false);
    const debounced = useDebounce(query.trim(), 300);
    const containerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open || debounced === "") {
            setResults([]);
            setLoading(false);
            return;
        }

        const controller = new AbortController();
        setLoading(true);
        searchManualRunRecords(automationId, debounced, controller.signal)
            .then((records) => setResults(records))
            .catch(() => {
                if (!controller.signal.aborted) setResults([]);
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });

        return () => controller.abort();
    }, [automationId, debounced, open]);

    useEffect(() => {
        if (!open) return;

        const onDown = (e: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(e.target as Node)) setOpen(false);
        };
        document.addEventListener("mousedown", onDown);
        return () => document.removeEventListener("mousedown", onDown);
    }, [open]);

    if (value) {
        return (
            <div className="dr-input w-full flex items-center justify-between gap-2" style={{ cursor: "default" }}>
                <span className="truncate" style={{ fontSize: 13 }}>
                    {value.label}
                    {value.sublabel && <span style={{ color: T.TEXT_MUTED }}> · {value.sublabel}</span>}
                </span>
                <button
                    type="button"
                    onClick={() => {
                        onChange(null);
                        setQuery("");
                    }}
                    aria-label={t("app.automation.manualRun.clear")}
                    style={{ color: T.TEXT_MUTED, flexShrink: 0, fontSize: 16, lineHeight: 1 }}
                >
                    ×
                </button>
            </div>
        );
    }

    return (
        <div ref={containerRef} style={{ position: "relative" }}>
            <input
                className="dr-input w-full"
                type="search"
                autoFocus
                value={query}
                onChange={(e) => {
                    setQuery(e.target.value);
                    setOpen(true);
                }}
                onFocus={() => setOpen(true)}
                placeholder={placeholder}
                aria-label={placeholder}
            />
            {open && query.trim() && (
                <div
                    style={{
                        position: "absolute",
                        top: "100%",
                        left: 0,
                        right: 0,
                        zIndex: 20,
                        background: "#fff",
                        border: `1px solid ${T.BORDER}`,
                        borderRadius: 8,
                        marginTop: 4,
                        maxHeight: 220,
                        overflowY: "auto",
                        boxShadow: "0 4px 12px rgba(0,0,0,0.08)",
                    }}
                >
                    {loading || query.trim() !== debounced ? (
                        <div className="px-3 py-2 text-xs italic" style={{ color: T.TEXT_MUTED }}>
                            {t("app.automation.manualRun.searching")}
                        </div>
                    ) : results.length === 0 ? (
                        <div className="px-3 py-2 text-xs italic" style={{ color: T.TEXT_MUTED }}>
                            {t("app.automation.manualRun.noMatches")}
                        </div>
                    ) : (
                        results.map((r) => (
                            <button
                                key={r.id}
                                type="button"
                                className="dr-menu-item"
                                style={{ width: "100%", textAlign: "left", padding: "8px 12px" }}
                                onClick={() => {
                                    onChange(r);
                                    setOpen(false);
                                    setQuery("");
                                }}
                            >
                                <span style={{ display: "block", fontSize: 13 }}>{r.label}</span>
                                {r.sublabel && (
                                    <span style={{ display: "block", fontSize: 12, color: T.TEXT_MUTED }}>{r.sublabel}</span>
                                )}
                            </button>
                        ))
                    )}
                </div>
            )}
        </div>
    );
}
