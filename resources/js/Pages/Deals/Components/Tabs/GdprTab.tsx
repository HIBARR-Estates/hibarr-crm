import { Deal } from "@/Types/api/deals";
import { Tag, Empty } from "antd";
import { DataTable } from "@/Components/DataTable";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { usePage } from "@inertiajs/react";
import { v2BodyCell, v2HeaderCell } from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface Props {
    deal: Deal;
    consents: any[];
    gdprSetting: any;
}

export default function GdprTab({ deal, consents, gdprSetting }: Props) {
    const { td } = useTd();
    const tableV2 =
        (usePage().props as any).featureFlags?.["crm.tab-tables-v2"] === true;
    const legacyColumns = [
        {
            title: td("Purpose", { source: "en" }),
            dataIndex: "name",
            key: "name",
            width: "30%",
            render: (name: string) => (
                <span className="font-medium text-gray-900">{name}</span>
            ),
        },
        {
            title: td("Description", { source: "en" }),
            dataIndex: "description",
            key: "description",
            width: "40%",
            render: (description: string) => (
                <span className="text-sm text-gray-600">{description}</span>
            ),
        },
        {
            title: td("Status", { source: "en" }),
            dataIndex: "status",
            key: "status",
            width: "15%",
            render: (_: any, record: any) => {
                const hasConsent = record.lead && record.lead.length > 0;
                return (
                    <Tag color={hasConsent ? "green" : "red"}>
                        {hasConsent ? "Consented" : "Not Consented"}
                    </Tag>
                );
            },
        },
        {
            title: td("Date", { source: "en" }),
            dataIndex: "updated_at",
            key: "updated_at",
            width: "15%",
            render: (date: string, record: any) => {
                if (record.lead && record.lead.length > 0) {
                    return (
                        <span className="text-sm text-gray-600">
                            {formatCompanyDate(record.lead[0].created_at)}
                        </span>
                    );
                }
                return <span className="text-gray-400">--</span>;
            },
        },
    ];

    // Two columns that fit without sideways scrolling (crm.tab-tables-v2).
    const columnsV2 = [
        {
            title: td("Purpose", { source: "en" }),
            dataIndex: "name",
            key: "name",
            width: "62%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (name: string, record: any) => (
                <div className="min-w-0">
                    <div className="font-semibold" style={{ fontSize: 14, color: T.NAVY }}>
                        {name}
                    </div>
                    {record.description && (
                        <div className="line-clamp-2" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {record.description}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: `${td("Status", { source: "en" })} · ${td("Date", { source: "en" })}`,
            key: "status",
            width: "38%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_: any, record: any) => {
                const hasConsent = record.lead && record.lead.length > 0;
                return (
                    <div className="flex flex-col items-start gap-1">
                        <Tag color={hasConsent ? "green" : "red"} className="!mr-0">
                            {hasConsent
                                ? td("Consented", { source: "en" })
                                : td("Not Consented", { source: "en" })}
                        </Tag>
                        {hasConsent && (
                            <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                {formatCompanyDate(record.lead[0].created_at)}
                            </span>
                        )}
                    </div>
                );
            },
        },
    ];

    const columns = tableV2 ? columnsV2 : legacyColumns;

    if (!gdprSetting?.enable_gdpr) {
        return (
            <div className="p-8">
                <Empty description={td("GDPR is not enabled", { source: "en" })} />
            </div>
        );
    }

    if (consents.length === 0) {
        return (
            <div className="p-8">
                <Empty description={td("No GDPR consents found", { source: "en" })} />
            </div>
        );
    }

    return (
        <div className="p-6">
            <div className="mb-4">
                <h3 className="text-lg font-semibold text-gray-900 mb-2">
                    {td("GDPR Consent Status", { source: "en" })}
                </h3>
                <p className="text-sm text-gray-600">
                    {td("Track consent status for data processing purposes.", { source: "en" })}
                </p>
            </div>

            <DataTable
                columns={columns}
                dataSource={consents}
                containerClassName={tableV2 ? "dr-table-v2" : undefined}
                tableLayout={tableV2 ? "fixed" : undefined}
                rowKey="id"
                scroll={tableV2 ? undefined : { x: "max-content" }}
            />
        </div>
    );
}
