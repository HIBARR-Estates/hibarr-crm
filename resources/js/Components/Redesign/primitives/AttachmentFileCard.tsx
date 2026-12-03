import { useEffect, useRef, useState } from "react";
import useTranslation from "@/Hooks/useTranslation";
import Icon from "./Icon";
import Button from "./Button";
import { REDESIGN_TOKENS as T } from "../tokens";

interface AttachmentFileCardProps {
    name: string;
    sizeLabel: string;
    /** Relative time already formatted, e.g. "2 hours ago". */
    uploadedLabel: string;
    /** Prefix before the relative time, e.g. "Uploaded". */
    uploadedPrefix: string;
    iconName: string;
    downloadLabel: string;
    deleteLabel: string;
    onDownload: () => void;
    onDelete?: () => void;
    /**
     * Renames the file's display label within the CRM (the stored file
     * itself is untouched) — omit to hide the rename action entirely.
     */
    onRename?: (label: string) => void | Promise<void>;
    renameLabel?: string;
    renameSaveLabel?: string;
    renameCancelLabel?: string;
    renamePlaceholder?: string;
    renaming?: boolean;
    /**
     * Swaps the stored file's content in place (same row, new upload) —
     * omit to hide the replace action entirely.
     */
    onReplace?: (file: File) => void | Promise<void>;
    replaceLabel?: string;
    replacing?: boolean;
}

/** Shared loose-attachment row used on lead + deal Files tabs. */
export default function AttachmentFileCard({
    name,
    sizeLabel,
    uploadedLabel,
    uploadedPrefix,
    iconName,
    downloadLabel,
    deleteLabel,
    onDownload,
    onDelete,
    onRename,
    renameLabel: renameLabelProp,
    renameSaveLabel: renameSaveLabelProp,
    renameCancelLabel: renameCancelLabelProp,
    renamePlaceholder,
    renaming = false,
    onReplace,
    replaceLabel: replaceLabelProp,
    replacing = false,
}: AttachmentFileCardProps) {
    const { t } = useTranslation();
    const renameLabel = renameLabelProp ?? t("pages.redesign_ui.rename");
    const renameSaveLabel = renameSaveLabelProp ?? t("pages.redesign_ui.save");
    const renameCancelLabel = renameCancelLabelProp ?? t("pages.redesign_ui.cancel");
    const replaceLabel = replaceLabelProp ?? t("pages.redesign_ui.replace");
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState(name);
    const replaceInputRef = useRef<HTMLInputElement>(null);

    // The name prop can change under an in-progress edit (e.g. a sibling
    // list refresh) — only resync while not actively editing, so a save
    // doesn't get its own optimistic input value stomped mid-flight.
    useEffect(() => {
        if (!editing) setDraft(name);
    }, [name, editing]);

    const startEditing = () => {
        setDraft(name);
        setEditing(true);
    };

    // Stays in edit mode until the rename actually lands: closing optimistically
    // would drop the user's text on a failed request, with the row silently
    // reverting to the old name. The caller surfaces the error message; this
    // just keeps the draft editable so it can be retried.
    const save = async () => {
        const trimmed = draft.trim();
        if (!trimmed || trimmed === name) {
            setEditing(false);
            return;
        }

        try {
            await onRename?.(trimmed);
            setEditing(false);
        } catch {
            // keep `editing` and `draft` as-is for a retry
        }
    };

    if (editing) {
        return (
            <article className="mb-2 flex items-center gap-3 rounded-lg border border-dr-border bg-white px-3.5 py-2.5 last:mb-0">
                <div
                    className="flex h-9 w-9 shrink-0 items-center justify-center rounded-md"
                    style={{ background: T.GRAY }}
                >
                    <Icon name={iconName} size={17} color={T.GRAY_DARKER} />
                </div>

                <input
                    className="dr-input min-w-0 flex-1"
                    style={{ padding: "6px 10px", fontSize: 13 }}
                    value={draft}
                    placeholder={renamePlaceholder}
                    autoFocus
                    disabled={renaming}
                    onChange={(e) => setDraft(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === "Enter") void save();
                        if (e.key === "Escape") setEditing(false);
                    }}
                />

                <div className="flex shrink-0 gap-1.5">
                    <Button variant="ghost" size="sm" onClick={() => setEditing(false)} disabled={renaming}>
                        {renameCancelLabel}
                    </Button>
                    <Button variant="primary" size="sm" onClick={() => void save()} loading={renaming} disabled={!draft.trim()}>
                        {renameSaveLabel}
                    </Button>
                </div>
            </article>
        );
    }

    return (
        <article className="mb-2 flex items-center gap-3 rounded-lg border border-dr-border bg-white px-3.5 py-2.5 last:mb-0">
            <div
                className="flex h-9 w-9 shrink-0 items-center justify-center rounded-md"
                style={{ background: T.GRAY }}
            >
                <Icon name={iconName} size={17} color={T.GRAY_DARKER} />
            </div>

            <div className="min-w-0 flex-1">
                <div className="truncate text-[13px] font-medium text-dr-text">
                    {name}
                </div>
                <div className="truncate text-[12px] text-dr-text-hint">
                    {sizeLabel} · {uploadedPrefix} {uploadedLabel}
                </div>
            </div>

            <div className="flex shrink-0 gap-1.5">
                {onRename ? (
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={startEditing}
                        title={renameLabel}
                        aria-label={renameLabel}
                    >
                        <Icon name="edit" size={13} />
                        <span>{renameLabel}</span>
                    </Button>
                ) : null}
                {onReplace ? (
                    <>
                        <input
                            ref={replaceInputRef}
                            type="file"
                            className="hidden"
                            onChange={(event) => {
                                const file = event.target.files?.[0];
                                if (file) onReplace(file);
                                event.target.value = "";
                            }}
                        />
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => replaceInputRef.current?.click()}
                            loading={replacing}
                            title={replaceLabel}
                            aria-label={replaceLabel}
                        >
                            <Icon name="refresh" size={13} />
                            <span>{replaceLabel}</span>
                        </Button>
                    </>
                ) : null}
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={onDownload}
                    title={downloadLabel}
                    aria-label={downloadLabel}
                >
                    <Icon name="external-link" size={13} />
                </Button>
                {onDelete ? (
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={onDelete}
                        title={deleteLabel}
                        aria-label={deleteLabel}
                    >
                        <Icon name="trash" size={13} color={T.RED} />
                    </Button>
                ) : null}
            </div>
        </article>
    );
}
