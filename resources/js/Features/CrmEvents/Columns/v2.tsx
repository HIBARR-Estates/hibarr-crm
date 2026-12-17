import type { ReactNode } from "react";
import { Tag, Tooltip } from "antd";
import type { TableColumnsType } from "antd";
import dayjs from "dayjs";
import type {
    CrmEvent,
    CrmEventDirection,
    CrmEventStatus,
} from "@/Types/api/crm-event";
import { onBehalfOfName } from "@/Components/CrmEvents/onBehalfOf";
import { formatCompanyDateTime } from "@/lib/companyDateTime";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

interface BadgeConfig {
    label: string;
    icon: ReactNode;
    color: string;
}

interface CrmEventColumnsV2Options {
    generationConfig: Record<string, BadgeConfig>;
    statusConfig: Record<CrmEventStatus, { labelKey: string; icon: ReactNode; color: string }>;
    directionConfig: Record<CrmEventDirection, BadgeConfig>;
    t: (key: string, params?: Record<string, any>) => string;
    td?: TdFn;
}

/**
 * CRM events log in the v2 table style (flag crm.crm-events-table-v2). Nine columns become five, none of them
 * needing a sideways scroll: the event name reads with its message, Origin with Source, Direction with Status
 * and User with the record it touched.
 *
 *   Event (+ message) · Origin · Source · Direction · Status · User · Model · Occurred
 */
export const CRM_EVENT_COLUMNS_V2 = ({
    generationConfig,
    statusConfig,
    directionConfig,
    t,
    td = identityTd,
}: CrmEventColumnsV2Options): TableColumnsType<CrmEvent> => {
    const label = (text: string) => td(text, { source: "en" });
    const dash = <span style={{ color: T.TEXT_HINT }}>—</span>;

    return [
        {
            title: label("Event"),
            key: "event",
            width: "28%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const message = record.metadata?.comment as string | undefined;
                const category = record.event_type?.category?.name;
                return (
                    <div className="min-w-0">
                        <div
                            className="font-semibold line-clamp-2"
                            style={{ fontSize: 14, color: T.NAVY }}
                        >
                            {label(record.event_type?.name ?? "Unknown")}
                            {category && (
                                <span
                                    className="ml-2 font-normal"
                                    style={{ fontSize: 12, color: T.TEXT_HINT }}
                                >
                                    {label(category)}
                                </span>
                            )}
                        </div>
                        {message && (
                            <Tooltip title={message}>
                                <div
                                    className="line-clamp-2"
                                    style={{ fontSize: 12, color: T.TEXT_MUTED }}
                                >
                                    {message}
                                </div>
                            </Tooltip>
                        )}
                    </div>
                );
            },
        },
        {
            title: `${label("Origin")} · ${label("Source")}`,
            key: "generation_type",
            width: "17%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const cfg = generationConfig[record.generation_type];
                return (
                    <div className="min-w-0">
                        {cfg ? (
                            <Tag icon={cfg.icon} color={cfg.color} className="!mr-0">
                                {cfg.label}
                            </Tag>
                        ) : (
                            record.generation_type
                        )}
                        {record.source && (
                            <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                {record.source}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: `${label("Direction")} · ${label("Status")}`,
            key: "status",
            width: "17%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const dir = record.direction ? directionConfig[record.direction] : null;
                const st = statusConfig[record.status];
                return (
                    <div className="flex flex-col items-start gap-1">
                        {dir ? (
                            <Tag icon={dir.icon} color={dir.color} className="!mr-0">
                                {dir.label}
                            </Tag>
                        ) : (
                            dash
                        )}
                        {st ? (
                            <Tag icon={st.icon} color={st.color} className="!mr-0">
                                {t(st.labelKey)}
                            </Tag>
                        ) : (
                            <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>{record.status ?? "—"}</span>
                        )}
                    </div>
                );
            },
        },
        {
            title: `${label("User")} · ${label("Model")}`,
            key: "user",
            width: "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const behalfName = onBehalfOfName(record.metadata);
                return (
                    <div className="min-w-0">
                        <div className="truncate" style={{ fontSize: 13, color: T.TEXT }}>
                            {record.user
                                ? behalfName
                                    ? t("app.impersonation.onBehalfOf", {
                                          admin: record.user.name,
                                          name: behalfName,
                                      })
                                    : record.user.name
                                : dash}
                        </div>
                        {record.model_type && (
                            <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                {record.model_type}
                                {record.model_id ? ` #${record.model_id}` : ""}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: label("Occurred"),
            key: "occurred_at",
            dataIndex: "occurred_at",
            width: "16%",
            sorter: true,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (val: string) => (
                <Tooltip title={formatCompanyDateTime(val, { separator: " " })}>
                    <div>
                        <div style={{ fontSize: 13, color: T.TEXT }}>{dayjs(val).fromNow()}</div>
                        <div className="truncate" style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                            {formatCompanyDateTime(val, { separator: " " })}
                        </div>
                    </div>
                </Tooltip>
            ),
        },
    ];
};
