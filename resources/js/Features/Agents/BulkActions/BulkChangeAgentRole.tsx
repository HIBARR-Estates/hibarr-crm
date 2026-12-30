import { IModalProps } from "@/Types/common";
import { Role } from "@/Types";
import { router } from "@inertiajs/react";
import { message, Modal, Form, Select } from "antd";
import { useEffect, useState } from "react";
import { TeamOutlined } from "@ant-design/icons";
import { pluralOrSingular } from "@/lib/utils";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { useBulkRunner } from "@/Features/BulkActions/useBulkRunner";
import useTranslation from "@/Hooks/useTranslation";

interface Props extends IModalProps {
    ids: number[];
    roles?: Role[];
}

const BulkChangeAgentRole: React.FC<Props> = ({ open, onClose, ids, roles = [] }) => {
    const { td } = useTd();
    const { t } = useTranslation();
    const [roleId, setRoleId] = useState<number | null>(null);
    const [form] = Form.useForm();

    const { run, running, withProgress, describeFailure, forgetUnfinished } =
        useBulkRunner(route("agents.apply_quick_action"), { resolve: false });

    // A retry skips the agents already done, but only while this dialog stays open.
    useEffect(() => {
        if (open) forgetUnfinished();
    }, [open, forgetUnfinished]);

    const handleBulkChangeRole = async () => {
        if (!roleId) {
            message.warning(td("Please select a role", { source: "en" }));
            return;
        }

        const result = await run(
            { mode: "ids", ids, count: ids.length },
            { action_type: "change_role", role_id: roleId },
        );
        if (!result) return;

        if (result.error) {
            // The modal stays open: submitting again covers only the rest.
            message.error(
                describeFailure(
                    result,
                    td("Failed to update role", { source: "en" }),
                ),
                10,
            );
            return;
        }

        message.success(td("Role updated successfully", { source: "en" }));
        setRoleId(null);
        form.resetFields();
        onClose(true);
        router.reload();
    };

    const handleClose = () => {
        if (running) return;
        setRoleId(null);
        form.resetFields();
        onClose();
    };

    return (
        <Modal
            open={open}
            onCancel={handleClose}
            onOk={handleBulkChangeRole}
            title={
                <div className="flex items-center gap-3">
                    <TeamOutlined className="text-blue-500 text-xl" />
                    <span>{td("Change Role", { source: "en" })}</span>
                </div>
            }
            okText={
                running
                    ? withProgress(t("pages.bulk_actions.updating"))
                    : td("Update Role", { source: "en" })
            }
            cancelText={td("Cancel", { source: "en" })}
            confirmLoading={running}
        >
            <div className="py-4">
                <p className="text-gray-600 mb-4">
                    Update role for{" "}
                    {pluralOrSingular(ids.length, "this agent", "agents")}.
                </p>
                <Form form={form} layout="vertical">
                    <Form.Item label={td("Role", { source: "en" })} name="role_id">
                        <Select
                            value={roleId}
                            onChange={(value) => setRoleId(value)}
                            placeholder={td("Select a role", { source: "en" })}
                            allowClear
                            options={roles.map((r) => ({
                                label: r.display_name || r.name,
                                value: r.id,
                            }))}
                        />
                    </Form.Item>
                </Form>
            </div>
        </Modal>
    );
};

export default BulkChangeAgentRole;
