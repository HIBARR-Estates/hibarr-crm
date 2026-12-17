import { Button, Dropdown, MenuProps, Tag } from "antd";
import { ColumnsType } from "antd/lib/table";
import { MoreOutlined } from "@ant-design/icons";
import { Agent } from "@/Types/api/agents";
import { formatCompanyDate } from "@/lib/companyDateTime";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import UserIndicator from "@/Components/UserIndicator";
import PageDataSorter from "@/Components/PageDataSorter";
import TagOverflow from "@/Components/Redesign/table/TagOverflow";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";

/**
 * Agents list in the v2 table style (flag crm.agents-table-v2). Seven columns become five plus the menu:
 * the contact details join the name, as on the lead, and the category uses the first-tag and +N pattern.
 *
 *   Agent (name, email, phone) · Category · Status · Deals · Created · ⋮
 */
export const AGENT_TABLE_COLUMNS_V2 = (
    actionItems?: (item: Agent) => MenuProps["items"],
    td: TdFn = identityTd,
): ColumnsType<Agent> => {
    const label = (text: string) => td(text, { source: "en" });

    return [
        {
            title: (
                <span className="flex items-center">
                    {label("Agent")}
                    <PageDataSorter field="created_at" routeName="agents.index" />
                </span>
            ),
            key: "name",
            width: "34%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                if (!record.user)
                    return <span style={{ color: T.TEXT_HINT }}>—</span>;
                const email = record.user.email;
                const mobile = record.user.mobile_with_phone_code;
                return (
                    <div className="min-w-0">
                        <UserIndicator
                            data={{
                                image_url: record.user.image_url,
                                name: record.user.name,
                            }}
                            size="sm"
                            maxNameLength={28}
                        />
                        {email && (
                            <a
                                href={`mailto:${email}`}
                                className="block truncate hover:underline"
                                title={email}
                                style={{ fontSize: 12, color: T.TEXT_MUTED }}
                            >
                                {email}
                            </a>
                        )}
                        {mobile && (
                            <div
                                className="truncate"
                                style={{ fontSize: 12, color: T.TEXT_MUTED }}
                            >
                                {mobile}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: label("Category"),
            key: "category",
            width: "20%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <TagOverflow
                    labels={
                        record.category?.category_name
                            ? [td(record.category.category_name)]
                            : []
                    }
                    popoverTitle={label("Categories")}
                />
            ),
        },
        {
            title: label("Status"),
            key: "status",
            width: "13%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <Tag color={record.status === "enabled" ? "green" : "red"} className="!mr-0">
                    {record.status === "enabled" ? label("Active") : label("Disabled")}
                </Tag>
            ),
        },
        {
            title: <span className="flex items-center justify-end">{label("Deals")}</span>,
            key: "deals_count",
            width: "10%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_, record) => (
                <span
                    className="font-semibold tabular-nums"
                    style={{ fontSize: 14, color: T.TEXT }}
                >
                    {record.deals_count ?? 0}
                </span>
            ),
        },
        {
            title: (
                <span className="flex items-center">
                    {label("Created")}
                    <PageDataSorter field="created_at" routeName="agents.index" />
                </span>
            ),
            key: "created_at",
            width: "15%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) =>
                record.created_at ? (
                    <span style={{ fontSize: 13, color: T.TEXT }}>
                        {formatCompanyDate(record.created_at)}
                    </span>
                ) : (
                    <span style={{ color: T.TEXT_HINT }}>—</span>
                ),
        },
        {
            title: <span className="sr-only">{label("Actions")}</span>,
            key: "actions",
            width: 56,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
            render: (_, record) => (
                <Dropdown
                    menu={{ items: actionItems?.(record) }}
                    trigger={["click"]}
                    placement="bottomRight"
                >
                    <Button
                        type="text"
                        aria-label={label("Actions")}
                        icon={<MoreOutlined style={{ color: T.TEXT_MUTED }} />}
                    />
                </Dropdown>
            ),
        },
    ];
};
