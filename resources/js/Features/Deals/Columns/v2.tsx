import { Link } from "@inertiajs/react";
import { Button, Dropdown, MenuProps, Tooltip } from "antd";
import { ColumnsType } from "antd/lib/table";
import { LockOutlined, MoreOutlined } from "@ant-design/icons";
import { Deal } from "@/Types/api/deals";
import PageDataSorter from "@/Components/PageDataSorter";
import { formatMobileForDisplay } from "@/lib/utils";
import { formatUserDate, formatUserTime } from "@/lib/userDateTime";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import RowAgentEdit from "@/Components/Redesign/table/RowAgentEdit";
import AvatarStack from "@/Components/Redesign/primitives/AvatarStack";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import type { CurrencyDisplay } from "@/Pages/Leads/Redesign/adapters/currencyAdapter";

export interface DealColumnOptionsV2 {
    actionItems?: (item: Deal) => MenuProps["items"];
    /** Saves a new agent (null = unassigned); resolves false when the save failed. */
    onAgentChange?: (deal: Deal, agentId: number | null) => Promise<boolean>;
    /** Whether the viewer may reassign this deal: only they get the edit pencil. */
    canEdit?: (deal: Deal) => boolean;
    td?: TdFn;
    /** Fallback for rows whose deals.currency_id is null. */
    companyCurrency?: CurrencyDisplay;
    /** When false, the contact number is text. It is a dial link only for users who can place calls. */
    canCallPhone?: boolean;
    currentUserId?: number;
}

/**
 * Deals list in the v2 table style (flag crm.deals-table-v2). Eight columns become five plus the menu, so
 * the table fits the usable width (1132 px on a 1440 laptop with the menu open) with no sideways scroll:
 *
 *   Deal (name, contact, phone) · Stage with Source · Value · Agent with Watchers · Updated with Created · ⋮
 *
 * The agent is plain text with a pencil (`RowAgentEdit`): it changes in place with an Undo toast.
 * Widths are percentages on a fixed table layout.
 */
export const DEAL_TABLE_COLUMNS_V2 = (
    options: DealColumnOptionsV2 = {},
): ColumnsType<Deal> => {
    const {
        actionItems,
        onAgentChange,
        canEdit,
        td = identityTd,
        companyCurrency,
        canCallPhone = false,
        currentUserId,
    } = options;
    const label = (text: string) => td(text, { source: "en" });

    return [
        {
            title: (
                <span className="flex items-center">
                    {label("Deal")}
                    <PageDataSorter field="name" routeName="deals.index" />
                </span>
            ),
            key: "deal_name",
            width: "29%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const contact = record.contact;
                const salutation = contact?.salutation
                    ? contact.salutation.charAt(0).toUpperCase() +
                      contact.salutation.slice(1)
                    : null;
                const contactName = contact?.client_name
                    ? [salutation, contact.client_name].filter(Boolean).join(" ")
                    : null;
                const mobile = contact?.mobile
                    ? formatMobileForDisplay(contact.mobile)
                    : null;

                return (
                    <div className="min-w-0">
                        <Tooltip title={td(record.name)} mouseEnterDelay={0.6}>
                            <Link
                                href={route("deals.show", record.id)}
                                className="line-clamp-2 font-semibold hover:underline"
                                style={{ fontSize: 14, color: T.NAVY, lineHeight: 1.3 }}
                            >
                                {record.is_locked && (
                                    <LockOutlined
                                        className="mr-1.5"
                                        style={{ fontSize: 12, color: T.TEXT_MUTED }}
                                    />
                                )}
                                {td(record.name)}
                            </Link>
                        </Tooltip>
                        {contact ? (
                            <>
                                <div
                                    className="truncate mt-0.5"
                                    style={{ fontSize: 12, color: T.TEXT_MUTED }}
                                    title={contact.client_email || undefined}
                                >
                                    <Link
                                        href={route("lead-contact.show", contact.id)}
                                        className="hover:underline"
                                        style={{ color: "inherit" }}
                                    >
                                        {contactName}
                                    </Link>
                                    {contact.company_name && (
                                        <span style={{ color: T.TEXT_HINT }}>
                                            {" "}
                                            ({contact.company_name})
                                        </span>
                                    )}
                                </div>
                                {mobile && (
                                    <div
                                        className="truncate"
                                        style={{ fontSize: 12, color: T.TEXT_MUTED }}
                                    >
                                        {canCallPhone ? (
                                            <a
                                                href={`tel:${mobile.replace(/[^\d+]/g, "")}`}
                                                className="hover:underline"
                                                style={{ color: "inherit" }}
                                            >
                                                {mobile}
                                            </a>
                                        ) : (
                                            mobile
                                        )}
                                    </div>
                                )}
                            </>
                        ) : (
                            <div style={{ fontSize: 12, color: T.TEXT_HINT }}>
                                {label("No lead assigned")}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: (
                <span className="flex items-center flex-wrap">
                    {label("Stage")}
                    <span className="mx-1">·</span>
                    {label("Source")}
                </span>
            ),
            key: "stage_source",
            width: "17%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const source = record.contact?.lead_source?.type;
                return (
                    <div className="min-w-0">
                        {record.lead_stage ? (
                            <div className="flex items-center gap-1.5 min-w-0">
                                <span
                                    className="rounded-full flex-none"
                                    style={{
                                        width: 8,
                                        height: 8,
                                        background:
                                            record.lead_stage.label_color || T.BLUE,
                                    }}
                                />
                                <span
                                    className="truncate font-semibold"
                                    title={record.lead_stage.name}
                                    style={{ fontSize: 13, color: T.TEXT }}
                                >
                                    {td(record.lead_stage.name, { source: "en" })}
                                </span>
                            </div>
                        ) : (
                            <span style={{ color: T.TEXT_HINT }}>—</span>
                        )}
                        <div
                            className="truncate mt-0.5"
                            style={{ fontSize: 12, color: source ? T.TEXT_MUTED : T.TEXT_HINT }}
                            title={source ?? undefined}
                        >
                            {source ? td(source, { source: "en" }) : "—"}
                        </div>
                    </div>
                );
            },
        },
        {
            title: (
                <span className="flex items-center justify-end">
                    {label("Value")}
                    <PageDataSorter field="value" routeName="deals.index" />
                </span>
            ),
            key: "value",
            width: "13%",
            onHeaderCell: () => v2HeaderCell({ textAlign: "right" }),
            onCell: () => v2BodyCell({ textAlign: "right" }),
            render: (_, record) => {
                if (record.value === null || record.value === undefined)
                    return <span style={{ color: T.TEXT_HINT }}>—</span>;
                // Values are shown in the company currency; the deal's own currency is only a fallback
                // for the symbol (the amount is not converted).
                const symbol =
                    companyCurrency?.symbol ||
                    companyCurrency?.code ||
                    record.currency?.currency_symbol ||
                    "";
                return (
                    <span
                        className="font-semibold whitespace-nowrap"
                        style={{ fontSize: 14, color: T.TEXT }}
                    >
                        {symbol}
                        {record.value.toLocaleString()}
                    </span>
                );
            },
        },
        {
            title: (
                <span className="flex items-center flex-wrap">
                    {label("Agent")}
                    <span className="mx-1">·</span>
                    {label("Watchers")}
                </span>
            ),
            key: "agent_watchers",
            width: "20%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, deal) => {
                const user = deal.lead_agent?.user;
                const watchers = deal.deal_watchers ?? [];
                const watching =
                    currentUserId != null &&
                    watchers.some((watcher) => watcher.id === currentUserId);
                return (
                    <RowAgentEdit
                        toastKey={`deal-agent-${deal.id}`}
                        isYou={
                            currentUserId != null &&
                            (user?.id ?? deal.lead_agent?.user_id) === currentUserId
                        }
                        agent={
                            deal.lead_agent
                                ? {
                                      id: deal.lead_agent.id,
                                      name: user?.name ?? deal.lead_agent.name,
                                      imageUrl: user?.image_url,
                                  }
                                : null
                        }
                        editable={
                            !!onAgentChange &&
                            !deal.is_locked &&
                            !deal.commission_locked &&
                            (canEdit ? canEdit(deal) : true)
                        }
                        onSave={(agentId) =>
                            onAgentChange
                                ? onAgentChange(deal, agentId)
                                : Promise.resolve(false)
                        }
                        labels={{
                            edit: label("Change agent"),
                            unassigned: label("Unassigned"),
                            updated: label("Agent updated"),
                            undo: label("Undo"),
                            you: label("You"),
                        }}
                        below={
                            watchers.length > 0 && (
                                <div className="flex items-center gap-1.5">
                                    <AvatarStack
                                        size={20}
                                        max={3}
                                        people={watchers.map((watcher) => ({
                                            id: watcher.id,
                                            name: watcher.name,
                                            image: watcher.image_url,
                                            type: "watcher",
                                        }))}
                                    />
                                    {watching && (
                                        <span style={{ fontSize: 12, color: T.TEXT_MUTED }}>
                                            {label("watching")}
                                        </span>
                                    )}
                                </div>
                            )
                        }
                    />
                );
            },
        },
        {
            title: (
                <span className="flex items-center flex-wrap">
                    {label("Updated")}
                    <PageDataSorter field="updated_at" routeName="deals.index" />
                    <span className="mx-1">·</span>
                    {label("Created")}
                    <PageDataSorter field="created_at" routeName="deals.index" />
                </span>
            ),
            key: "updated_created",
            width: "15%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    {record.updated_at ? (
                        <div
                            className="truncate"
                            style={{ fontSize: 13, color: T.TEXT }}
                            title={formatUserTime(record.updated_at)}
                        >
                            {formatUserDate(record.updated_at)}
                        </div>
                    ) : (
                        <span style={{ color: T.TEXT_HINT }}>—</span>
                    )}
                    {record.created_at && (
                        <div
                            className="truncate"
                            style={{ fontSize: 12, color: T.TEXT_MUTED }}
                        >
                            {label("Created")} {formatUserDate(record.created_at)}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: <span className="sr-only">{label("Actions")}</span>,
            key: "actions",
            width: 48,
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
