import ConfirmationModal from "@/Components/Common/ConfirmationModal";
import { IModalProps } from "@/Types/common";
import { router } from "@inertiajs/react";
import { message } from "antd";
import { DeleteOutlined } from "@ant-design/icons";
import { pluralOrSingular } from "@/lib/utils";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { useBulkRunner } from "@/Features/BulkActions/useBulkRunner";
import useTranslation from "@/Hooks/useTranslation";

interface Props extends IModalProps {
    ids: number[];
}

/** Every delete also removes files, so many in one request run into the time limit. */
const PROPERTY_RUN_OPTIONS = {
    resolve: false,
    rowsPayload: (ids: number[]) => ({ property_ids: ids }),
};

const BulkDeleteProperties: React.FC<Props> = ({ open, onClose, ids }) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const { run, running, withProgress, describeFailure } = useBulkRunner(
        route("properties.bulk_action"),
        PROPERTY_RUN_OPTIONS,
    );

    const handleBulkDelete = async () => {
        const result = await run(
            { mode: "ids", ids, count: ids.length },
            { action_type: "delete" },
        );
        if (!result) return;

        if (result.error) {
            message.error(
                describeFailure(result, td("Failed to delete properties", { source: "en" })),
                10,
            );
            if (result.processed === 0) return;
        } else {
            message.success(td("Properties deleted successfully", { source: "en" }));
        }

        onClose(true);
        router.reload();
    };

    return (
        <ConfirmationModal
            open={open}
            onClose={onClose}
            onSubmit={{
                fn: handleBulkDelete,
                loading: running,
            }}
            title={td("Delete Selected Properties", { source: "en" })}
            description={`Are you sure you want to delete ${pluralOrSingular(
                ids.length,
                "this property",
                "properties"
            )} ? This action cannot be undone.`}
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

export default BulkDeleteProperties;
