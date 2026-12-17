import { message } from "antd";
import { REDESIGN_TOKENS as T } from "../tokens";

interface UndoToastOptions {
    /** One key per record, so a new change replaces the toast of the one before it. */
    key: string;
    text: string;
    undoLabel: string;
    onUndo: () => void | Promise<void>;
    /** Seconds before the toast closes on its own. */
    duration?: number;
}

/**
 * Success toast with an Undo button. Every change made from a v2 table row (status, agent, assignees)
 * saves at once and offers this, so a slip of the mouse is cheap to take back.
 */
export function showUndoToast({
    key,
    text,
    undoLabel,
    onUndo,
    duration = 5,
}: UndoToastOptions): void {
    message.open({
        key,
        type: "success",
        duration,
        content: (
            <span>
                {text}{" "}
                <button
                    type="button"
                    className="cursor-pointer font-semibold"
                    style={{
                        color: T.BLUE,
                        background: "none",
                        border: "none",
                        padding: 0,
                    }}
                    onClick={() => {
                        message.destroy(key);
                        void onUndo();
                    }}
                >
                    {undoLabel}
                </button>
            </span>
        ),
    });
}

/** Closes the Undo toast of a record, e.g. when a newer change starts saving. */
export function dismissUndoToast(key: string): void {
    message.destroy(key);
}
