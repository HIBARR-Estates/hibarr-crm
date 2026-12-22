import React from "react";
import ConfirmationModal from "@/Components/Common/ConfirmationModal";
import { IModalProps } from "@/Types/common";
import { router } from "@inertiajs/react";
import { message } from "antd";
import { DeleteOutlined } from "@ant-design/icons";
import { pluralOrSingular } from "@/lib/utils";
import type { BulkTarget } from "@/Features/BulkActions/bulkTarget";
import { BULK_BATCH_SIZE, useBulkRunner } from "@/Features/BulkActions/useBulkRunner";
import { fmt } from "@/Features/Filters/controls";
import type { BulkActionSummaryData } from "@/Features/BulkActions/BulkActionSummary";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";

interface Props extends IModalProps {
    target: BulkTarget;
    /** Receipt for the list view once the delete lands. */
    onCompleted?: (summary: BulkActionSummaryData) => void;
}

const BulkDeleteLeads: React.FC<Props> = ({ open, onClose, target, onCompleted }) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { run, running: loading, progress } = useBulkRunner(
        route("lead-contact.apply_quick_action"),
        { batched: true },
    );

    const handleBulkDelete = async () => {
        const result = await run(target, { action_type: "delete" });
        if (!result) return;

        if (result.error) {
            const detail =
                result.error.message ||
                td("Failed to delete leads", { source: "en" });

            if (result.processed === 0) {
                message.error(detail);
                return;
            }

            message.error(
                `${detail} ${td(
                    `Stopped after ${fmt(result.processed)} of ${fmt(result.total)} leads. Select the rest and delete them again.`,
                    { source: "en" },
                )}`,
                10,
            );
        } else {
            message.success(td("Leads deleted successfully", { source: "en" }));
        }

        onCompleted?.({
            verb: "deleted",
            entityLabel: "leads",
            count: result.affected,
            skipped: result.skipped,
        });
        onClose(true);
        router.reload({ only: ["leads"] });
    };

    const count = target.count;

    return (
        <ConfirmationModal
            open={open}
            onClose={onClose}
            onSubmit={{
                fn: handleBulkDelete,
                loading: loading,
            }}
            title={td("Delete Selected Contacts", { source: "en" })}
            description={`Are you sure you want to delete ${
                target.mode === "all_matching"
                    ? `all ${fmt(count)} matching contacts`
                    : pluralOrSingular(count, "this contact", `${fmt(count)} contacts`)
            }? This action cannot be undone.`}
            icon={<DeleteOutlined className="text-red-500 text-3xl" />}
            confirmText={
                progress && progress.total > BULK_BATCH_SIZE
                    ? `${t("pages.bulk_actions.deleting")} ${fmt(progress.processed)} / ${fmt(progress.total)}`
                    : td("Yes, Delete All", { source: "en" })
            }
            cancelText={td("Cancel", { source: "en" })}
            confirmType="primary"
            confirmDanger={true}
        />
    );
};

export default BulkDeleteLeads;
