import { createElement, useCallback, useRef, useState } from "react";
import axios from "axios";
import { message, notification } from "antd";
import useTranslation from "@/Hooks/useTranslation";
import { Automation } from "../types";
import { useAutomationWorkspace } from "../context/AutomationWorkspaceContext";
import { describeAutomationError } from "../adapters/automationErrors";

type PendingKey = number | "new";

/** Track each in-flight mutation independently so one finish does not clear others. */
function usePendingKeys() {
    const pendingRef = useRef<Set<PendingKey>>(new Set());
    const [, bump] = useState(0);

    const add = useCallback((key: PendingKey) => {
        pendingRef.current.add(key);
        bump((n) => n + 1);
    }, []);

    const remove = useCallback((key: PendingKey) => {
        pendingRef.current.delete(key);
        bump((n) => n + 1);
    }, []);

    const isPending = useCallback((key: PendingKey) => pendingRef.current.has(key), []);

    return { add, remove, isPending };
}

/**
 * Automation create/update/delete/toggle-status mutations, wired to the
 * DealAutomationController JSON endpoints (see AutomationSettingController's
 * docblock — same validation/model code as the classic Blade builder).
 */
export default function useAutomationMutations() {
    const { t } = useTranslation();
    const { setAutomations } = useAutomationWorkspace();
    const { add, remove, isPending } = usePendingKeys();

    /**
     * A rejected save lists every reason the server gave (each names its step and
     * what to do) in a toast that stays up long enough to read; anything else
     * falls back to the server's message or the generic one.
     */
    const notifyError = useCallback(
        (error: unknown) => {
            const { lines, isValidation } = describeAutomationError(error, t("messages.somethingWentWrong"));

            if (!isValidation) {
                message.error(lines[0]);
                return;
            }

            notification.error({
                message: t("app.automation.couldNotSave"),
                description: createElement(
                    "div",
                    null,
                    createElement("div", { style: { marginBottom: 6 } }, t("app.automation.fixToSave")),
                    createElement(
                        "ul",
                        { style: { margin: 0, paddingLeft: 18 } },
                        lines.map((line) => createElement("li", { key: line }, line)),
                    ),
                ),
                duration: 12,
                placement: "topRight",
            });
        },
        [t],
    );

    const createAutomation = useCallback(
        async (payload: Record<string, unknown>): Promise<Automation | null> => {
            const key: PendingKey = "new";
            add(key);
            try {
                const res = await axios.post(route("deal-automations.store"), payload, {
                    headers: { Accept: "application/json" },
                });
                if (res.data?.status === "success" && res.data?.data) {
                    const created = res.data.data as Automation;
                    setAutomations((prev) => [...prev, created]);
                    message.success(res.data.message || t("messages.recordSaved"));
                    return created;
                }
                message.error(res.data?.message || t("messages.somethingWentWrong"));
                return null;
            } catch (error: any) {
                notifyError(error);
                return null;
            } finally {
                remove(key);
            }
        },
        [add, remove, setAutomations, t, notifyError],
    );

    const updateAutomation = useCallback(
        async (id: number, payload: Record<string, unknown>): Promise<Automation | null> => {
            add(id);
            try {
                const res = await axios.put(route("deal-automations.update", id), payload, {
                    headers: { Accept: "application/json" },
                });
                if (res.data?.status === "success" && res.data?.data) {
                    const updated = res.data.data as Automation;
                    setAutomations((prev) => prev.map((a) => (a.id === id ? updated : a)));
                    message.success(res.data.message || t("messages.updateSuccess"));
                    return updated;
                }
                message.error(res.data?.message || t("messages.somethingWentWrong"));
                return null;
            } catch (error: any) {
                notifyError(error);
                return null;
            } finally {
                remove(id);
            }
        },
        [add, remove, setAutomations, t, notifyError],
    );

    const deleteAutomation = useCallback(
        async (id: number): Promise<boolean> => {
            add(id);
            try {
                const res = await axios.delete(route("deal-automations.destroy", id), {
                    headers: { Accept: "application/json" },
                });
                if (res.data?.status === "success") {
                    setAutomations((prev) => prev.filter((a) => a.id !== id));
                    message.success(res.data.message || t("messages.deleteSuccess"));
                    return true;
                }
                message.error(res.data?.message || t("messages.somethingWentWrong"));
                return false;
            } catch (error: any) {
                notifyError(error);
                return false;
            } finally {
                remove(id);
            }
        },
        [add, remove, setAutomations, t, notifyError],
    );

    const toggleStatus = useCallback(
        async (id: number, nextActive: boolean): Promise<boolean> => {
            add(id);
            try {
                const res = await axios.post(
                    route("deal-automations.change-status"),
                    { id, status: nextActive ? "active" : "inactive" },
                    { headers: { Accept: "application/json" } },
                );
                if (res.data?.status === "success") {
                    setAutomations((prev) =>
                        prev.map((a) => (a.id === id ? { ...a, active: nextActive } : a)),
                    );
                    return true;
                }
                message.error(res.data?.message || t("messages.somethingWentWrong"));
                return false;
            } catch (error: any) {
                notifyError(error);
                return false;
            } finally {
                remove(id);
            }
        },
        [add, remove, setAutomations, t, notifyError],
    );

    const savingId = isPending("new") ? "new" : null;

    return {
        createAutomation,
        updateAutomation,
        deleteAutomation,
        toggleStatus,
        isSaving: isPending,
        savingId,
    };
}
