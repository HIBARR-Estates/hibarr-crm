import { usePage } from "@inertiajs/react";
import { Select, Tag, message } from "antd";
import axios from "axios";
import { useEffect, useState } from "react";
import { Lead } from "@/Types/api/leads";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import { useTd } from "@/Hooks/useDynamicTranslation";

interface StatusOption {
    id: number;
    label: string;
    label_color?: string;
}

/**
 * Inline status dropdown for the v2 Leads table. Saves the change and keeps the new value in the row
 * (no `router.reload`), and offers Undo in the toast, as the table-style rule requires. The legacy table
 * keeps its own cell (`LeadLifecycleStatusCell`) unchanged.
 */
export default function LeadStatusCellV2({ record }: { record: Lead }) {
    const { td } = useTd();
    const { props } = usePage();
    const statuses =
        (props as { leadLifecycleStatuses?: StatusOption[] })
            .leadLifecycleStatuses ?? [];
    const [value, setValue] = useState<number | undefined>(
        record.lead_lifecycle_status_id ?? undefined,
    );
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setValue(record.lead_lifecycle_status_id ?? undefined);
    }, [record.lead_lifecycle_status_id]);

    const save = async (next: number): Promise<boolean> => {
        setSaving(true);
        try {
            await axios.patch(route("lead-contact.patch", record.id), {
                lead_lifecycle_status_id: next,
            });
            return true;
        } catch {
            message.error(
                td("Failed to update lifecycle status", { source: "en" }),
            );
            return false;
        } finally {
            setSaving(false);
        }
    };

    const handleChange = async (next: number) => {
        const previous = value;
        setValue(next);
        if (!(await save(next))) {
            setValue(previous);
            return;
        }
        if (previous === undefined) return;
        const key = `lead-status-${record.id}`;
        message.open({
            key,
            type: "success",
            duration: 5,
            content: (
                <span>
                    {td("Status updated", { source: "en" })}{" "}
                    <button
                        type="button"
                        className="cursor-pointer font-semibold"
                        style={{
                            color: T.BLUE,
                            background: "none",
                            border: "none",
                            padding: 0,
                        }}
                        onClick={async () => {
                            message.destroy(key);
                            setValue(previous);
                            if (!(await save(previous))) setValue(next);
                        }}
                    >
                        {td("Undo", { source: "en" })}
                    </button>
                </span>
            ),
        });
    };

    return (
        <Select
            size="small"
            value={value}
            onChange={handleChange}
            loading={saving}
            disabled={saving}
            variant="borderless"
            className="w-full"
            popupMatchSelectWidth={false}
            placeholder={<span style={{ color: T.TEXT_HINT }}>—</span>}
            options={statuses.map((status) => ({
                value: status.id,
                label: (
                    <Tag color={status.label_color} className="!mr-0">
                        {td(status.label, { source: "en" })}
                    </Tag>
                ),
            }))}
        />
    );
}
