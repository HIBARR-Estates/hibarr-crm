import ConfirmationModal from "@/Components/Common/ConfirmationModal";
import { IModalProps } from "@/Types/common";
import { router } from "@inertiajs/react";
import { message } from "antd";
import { DeleteOutlined } from "@ant-design/icons";
import { pluralOrSingular } from "@/lib/utils";
import type { BulkTarget } from "@/Features/BulkActions/bulkTarget";
import type { BulkActionSummaryData } from "@/Features/BulkActions/BulkActionSummary";
import { useBulkRunner } from "@/Features/BulkActions/useBulkRunner";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";

interface Props extends IModalProps {
    target: BulkTarget;
    /** Receipt for the list view once the delete lands. */
    onCompleted?: (summary: BulkActionSummaryData) => void;
}

const BulkDeleteDeals: React.FC<Props> = ({
    open,
    onClose,
    target,
    onCompleted,
}) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { run, running, withProgress, describeFailure } = useBulkRunner(
        route("deals.apply_quick_action"),
    );

    const handleBulkDelete = async () => {
        const result = await run(target, { action_type: "delete" });
        if (!result) return;

        if (result.error) {
            message.error(
                describeFailure(
                    result,
                    td("Failed to delete deals", { source: "en" }),
                ),
                10,
            );
            if (result.processed === 0) return;
        } else {
            message.success(td("Deals deleted successfully", { source: "en" }));
        }

        onCompleted?.({
            verb: td("deleted", { source: "en" }),
            entityLabel: "deals",
            count: result.affected,
            skipped: result.skipped,
        });
        onClose(true);
        // X2: bulk actions render in table view only — refresh deals list
        router.reload({ only: ["deals"] });
    };

    return (
        <ConfirmationModal
            open={open}
            onClose={onClose}
            onSubmit={{
                fn: handleBulkDelete,
                loading: running,
            }}
            title={td("Delete Selected Deals", { source: "en" })}
            description={`Are you sure you want to delete ${pluralOrSingular(
                target.count,
                "this deal",
                "deals",
            )}? This action cannot be undone.`}
            icon={<DeleteOutlined className="text-red-500 text-3xl" />}
            confirmText={
                running
                    ? withProgress(t("pages.bulk_actions.deleting"))
                    : td("Yes, Delete All", { source: "en" })
            }
            cancelText={td("Cancel", { source: "en" })}
            confirmType="primary"
            confirmDanger={true}
        />
    );
};

export default BulkDeleteDeals;
