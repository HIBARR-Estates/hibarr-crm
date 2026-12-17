import { Link } from "@inertiajs/react";
import { Button, Dropdown, MenuProps, Tooltip } from "antd";
import { ColumnsType } from "antd/lib/table";
import { MoreOutlined, PlusOutlined } from "@ant-design/icons";
import { Lead } from "@/Types/api/leads";
import UserIndicator from "@/Components/UserIndicator";
import PageDataSorter from "@/Components/PageDataSorter";
import { formatMobileForDisplay } from "@/lib/utils";
import { formatUserDate, formatUserTime } from "@/lib/userDateTime";
import { identityTd, type TdFn } from "@/lib/dynamicTranslation";
import TagOverflow from "@/Components/Redesign/table/TagOverflow";
import {
    v2BodyCell,
    v2HeaderCell,
} from "@/Components/Redesign/table/tableCells";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import ContactSlaCell from "@/Features/Leads/ContactSla/ContactSlaCell";
import ContactRhythmStrip from "@/Components/Redesign/ContactRhythmStrip";
import type { RhythmCell } from "@/Components/Redesign/ContactRhythmStrip";
import FinancialCell from "./FinancialCell";
import LeadStatusCellV2 from "./LeadStatusCellV2";
import {
    LEAD_TEMPERATURE_STYLE,
    NEXT_ACTION_DUE,
    dueLabel,
    nextActionUrgency,
    type LeadColumnOptions,
} from "./index";

/**
 * Leads list in the v2 table style (flag crm.leads-table-v2). Eleven columns become six, so the
 * table fits the usable width (1132 px on a 1440 laptop with the menu open) with no sideways scroll:
 *
 *   Lead (name + temperature, email, phone) · Next step (+ time to contact) ·
 *   Category · Source · Status · Owner · ⋮
 *
 * The Created date moves to the hover title on the lead and the sort control; "Available now" shows
 * under the phone when the financial feature is on. Widths are percentages on a fixed table layout,
 * so the columns share whatever width there is instead of forcing a scrollbar.
 */
/** One lead's entry of the deferred `lastContacts` prop (LeadLastContactService::forLeads). */
export interface LeadLastContact {
    at: string | null;
    rhythm: RhythmCell[];
    /** Whole days since the last contact in the server's timezone, so the chip agrees with the cells. */
    age_days?: number | null;
    /** Calendar date (YYYY-MM-DD, server timezone) of the first rhythm cell; lets a cell ask what happened that day. */
    rhythm_from?: string;
}

export interface LeadColumnOptionsV2 extends LeadColumnOptions {
    /** Shows the Last contacted column (flag crm.lead-last-contacted). */
    showLastContacted?: boolean;
    /** Last contact of each row, keyed by lead id; undefined while it is still loading. */
    lastContacts?: Record<number, LeadLastContact> | null;
    /** The logged-in user: an owner who is them reads "You". */
    currentUserId?: number | null;
}

export const LEAD_TABLE_COLUMNS_V2 = (
    options: LeadColumnOptionsV2 = {},
    t: (key: string) => string = (key) => key,
    td: TdFn = identityTd,
): ColumnsType<Lead> => {
    const translate = options.t ?? t;
    const translateDynamic = options.td ?? td;
    const {
        actionItems,
        onScheduleNextStep,
        onOpenNextAction,
        contactSlas,
        contactCtaActions,
        canPlaceCall = false,
        showContactSla = false,
        showFinancial = false,
        showLastContacted = false,
        lastContacts,
        currentUserId,
    } = options;
    const isMe = (ownerId?: number | null) =>
        currentUserId != null && ownerId != null && ownerId === currentUserId;
    const youLabel = translateDynamic("You", { source: "en" });

    const sortHeader = (label: string, field: string) => (
        <span className="flex items-center">
            {label}
            <PageDataSorter field={field} routeName="lead-contact.index" />
        </span>
    );

    return [
        {
            title: (
                <span className="flex items-center flex-wrap">
                    {translateDynamic("Lead", { source: "en" })}
                    <PageDataSorter field="client_name" routeName="lead-contact.index" />
                    <span className="mx-1">·</span>
                    {translateDynamic("Added", { source: "en" })}
                    <PageDataSorter field="created_at" routeName="lead-contact.index" />
                </span>
            ),
            key: "name",
            width: showLastContacted ? "19%" : "22%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const email = record.client_email;
                const mobile = formatMobileForDisplay(record.mobile);
                const temperature = record.temperature as string | undefined;
                const temp = temperature ? LEAD_TEMPERATURE_STYLE[temperature] : null;

                return (
                    <Link
                        href={route("lead-contact.show", record.id)}
                        className="leads-lead-link block min-w-0"
                        title={
                            record.created_at
                                ? `${translateDynamic("Added", { source: "en" })} ${formatUserDate(record.created_at)} · ${formatUserTime(record.created_at)}`
                                : undefined
                        }
                    >
                        <div className="flex items-start gap-2 min-w-0">
                            <Tooltip title={record.client_name} mouseEnterDelay={0.6}>
                                <div
                                    className="leads-lead-name line-clamp-2 min-w-0 flex-1 font-semibold"
                                    style={{ fontSize: 14, color: T.NAVY, lineHeight: 1.3 }}
                                >
                                    {record.client_name}
                                </div>
                            </Tooltip>
                            {temp && temperature && (
                                <span
                                    className="inline-flex items-center gap-1 rounded-full flex-none"
                                    style={{
                                        padding: "1px 8px",
                                        fontSize: 12,
                                        fontWeight: 600,
                                        background: temp.bg,
                                        color: temp.fg,
                                        border: `1px solid ${temp.bd}`,
                                    }}
                                >
                                    <span
                                        className="rounded-full"
                                        style={{ width: 6, height: 6, background: temp.fg }}
                                    />
                                    {translateDynamic(
                                        temperature.charAt(0).toUpperCase() + temperature.slice(1),
                                        { source: "en" },
                                    )}
                                </span>
                            )}
                        </div>
                        {email && (
                            <div
                                className="truncate mt-0.5"
                                style={{ fontSize: 12, color: T.TEXT_MUTED }}
                                title={email}
                            >
                                {email}
                            </div>
                        )}
                        {mobile && (
                            <div
                                className="truncate"
                                style={{ fontSize: 12, color: T.TEXT_MUTED }}
                            >
                                {mobile}
                            </div>
                        )}
                        {!email && !mobile && (
                            <span style={{ fontSize: 12, color: T.TEXT_HINT }}>—</span>
                        )}
                        {showFinancial && record.financial_summary && (
                            <div className="mt-1">
                                <FinancialCell
                                    summary={record.financial_summary}
                                    td={translateDynamic}
                                />
                            </div>
                        )}
                    </Link>
                );
            },
        },
        {
            title: sortHeader(
                translateDynamic("Next step", { source: "en" }),
                "next_action",
            ),
            key: "next_action",
            width: showLastContacted ? "21%" : "24%",
            onHeaderCell: () => v2HeaderCell({ color: T.NAVY }),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const action = record.next_action;
                const slaLine = showContactSla ? (
                    <div className="mt-1.5">
                        <ContactSlaCell
                            lead={record}
                            sla={contactSlas?.[record.id]}
                            loaded={contactSlas != null}
                            actions={contactCtaActions}
                            canCall={canPlaceCall}
                        />
                    </div>
                ) : null;

                if (!action?.due_at) {
                    return (
                        <div className="min-w-0">
                            <button
                                type="button"
                                onClick={() => onScheduleNextStep?.(record)}
                                disabled={!onScheduleNextStep}
                                className="inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-sm font-semibold cursor-pointer disabled:cursor-default"
                                style={{
                                    border: `1px dashed ${T.NAVY_MID}`,
                                    background: T.WHITE,
                                    color: T.BLUE,
                                }}
                            >
                                <PlusOutlined style={{ fontSize: 12 }} />
                                {translateDynamic("Schedule next step", { source: "en" })}
                            </button>
                            {slaLine}
                        </div>
                    );
                }

                const urgency = nextActionUrgency(action.due_at);
                const due = NEXT_ACTION_DUE[urgency];

                return (
                    <div className="min-w-0">
                        <button
                            type="button"
                            onClick={() =>
                                onOpenNextAction?.({ type: action.type, id: action.id })
                            }
                            disabled={!onOpenNextAction}
                            className="leads-next-action-btn block w-full min-w-0 text-left bg-transparent border-none p-0 cursor-pointer disabled:cursor-default"
                        >
                            <div
                                className="leads-next-action-title line-clamp-2"
                                style={{
                                    fontSize: 14,
                                    fontWeight: 600,
                                    color: T.TEXT,
                                    lineHeight: 1.3,
                                }}
                            >
                                {action.title}
                            </div>
                            <div
                                className="truncate"
                                style={{
                                    fontSize: 12,
                                    fontWeight: urgency === "overdue" ? 600 : 400,
                                    color:
                                        urgency === "overdue" || urgency === "today"
                                            ? due.fg
                                            : T.TEXT_MUTED,
                                }}
                            >
                                {translateDynamic(dueLabel(action.due_at, urgency), {
                                    source: "en",
                                })}
                            </div>
                        </button>
                        {slaLine}
                    </div>
                );
            },
        },
        {
            title: (
                <span className="flex items-center flex-wrap">
                    {translateDynamic("Category", { source: "en" })}
                    <PageDataSorter field="category" routeName="lead-contact.index" />
                    <span className="mx-1">·</span>
                    {translateDynamic("Source", { source: "en" })}
                    <PageDataSorter field="source_id" routeName="lead-contact.index" />
                </span>
            ),
            key: "category_source",
            width: showLastContacted ? "15%" : "17%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                // The primary category (leads.category_id) comes first: it is what the Category sort orders by.
                const ordered = Array.isArray(record.categories)
                    ? [...record.categories].sort(
                          (x, y) =>
                              Number(y.id === record.category_id) -
                              Number(x.id === record.category_id),
                      )
                    : [];
                const names =
                    ordered.length
                        ? ordered.map((c) => c.category_name).filter(Boolean)
                        : record.category?.category_name
                          ? [record.category.category_name]
                          : [];
                const labels = names.map((n) => translateDynamic(n));
                const source = record.lead_source
                    ? translateDynamic(record.lead_source.type)
                    : null;

                return (
                    <div className="min-w-0">
                        <TagOverflow
                            labels={labels}
                            popoverTitle={translateDynamic("Categories", { source: "en" })}
                        />
                        <div
                            className="truncate mt-1"
                            style={{ fontSize: 13, color: source ? T.TEXT : T.TEXT_HINT }}
                            title={source ?? undefined}
                        >
                            {source ?? "—"}
                        </div>
                    </div>
                );
            },
        },
        ...(showLastContacted
            ? [
                  {
                      title: translateDynamic("Last contacted", { source: "en" }),
                      key: "last_contacted",
                      width: "13%",
                      onHeaderCell: () => v2HeaderCell(),
                      onCell: () => v2BodyCell(),
                      render: (_: unknown, record: Lead) => {
                          const last = lastContacts?.[record.id];
                          if (!last) {
                              // Absent until the deferred prop (or the refetch for new rows) lands.
                              return <span style={{ color: T.TEXT_HINT }}>…</span>;
                          }
                          const key = (record.lead_lifecycle_status as { key?: string } | null)?.key;

                          return (
                              <div className="leads-rhythm">
                                  <ContactRhythmStrip
                                      rhythm={last.rhythm}
                                      lastContactedAt={last.at}
                                      ageDays={last.age_days}
                                      leadId={record.id}
                                      rhythmFrom={last.rhythm_from}
                                      closed={key === "lost" || key === "not_fit"}
                                  />
                              </div>
                          );
                      },
                  },
              ]
            : []),
        {
            title: translateDynamic("Status", { source: "en" }),
            key: "lead_lifecycle_status",
            width: showLastContacted ? "12%" : "14%",
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => (
                <div className="min-w-0">
                    <LeadStatusCellV2 record={record} />
                    {/* Below 1024 px the Owner column folds under Status. */}
                    {record.lead_owner && (
                        <div
                            className="lg:hidden truncate"
                            style={{ fontSize: 12, color: T.TEXT_MUTED }}
                        >
                            {isMe(record.lead_owner.id) ? youLabel : record.lead_owner.name}
                        </div>
                    )}
                </div>
            ),
        },
        {
            title: sortHeader(
                translate("pages.leads.contacts_table.columns.lead_owner"),
                "lead_owner",
            ),
            key: "lead_owner",
            width: showLastContacted ? "11%" : "13%",
            responsive: ["lg"],
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell(),
            render: (_, record) => {
                const via =
                    record.visible_via === "team"
                        ? (
                              translate as (
                                  key: string,
                                  params?: Record<string, unknown>,
                              ) => string
                          )("pages.agent_teams.row_via_team", {
                              team: record.visible_team ?? "",
                          })
                        : record.visible_via === "rm"
                          ? translate("pages.agent_teams.row_via_rm")
                          : record.visible_via === "referral"
                            ? translate("pages.agent_teams.row_via_referral")
                            : null;

                if (!record.lead_owner && !via)
                    return <span style={{ color: T.TEXT_HINT }}>—</span>;

                return (
                    <div className="min-w-0">
                        {record.lead_owner ? (
                            isMe(record.lead_owner.id) ? (
                                <div className="flex items-center gap-1.5 min-w-0">
                                    <UserIndicator
                                        data={{
                                            image_url: record.lead_owner.image_url,
                                            name: record.lead_owner.name,
                                        }}
                                        size="sm"
                                        showName={false}
                                    />
                                    <span
                                        className="truncate font-semibold"
                                        style={{ fontSize: 12, color: T.TEXT }}
                                    >
                                        {youLabel}
                                    </span>
                                </div>
                            ) : (
                                <UserIndicator
                                    data={{
                                        image_url: record.lead_owner.image_url,
                                        name: record.lead_owner.name,
                                    }}
                                    size="sm"
                                    maxNameLength={14}
                                />
                            )
                        ) : (
                            <span style={{ color: T.TEXT_HINT }}>—</span>
                        )}
                        {via && (
                            <div style={{ fontSize: 12, color: T.BLUE_DARK, marginTop: 2 }}>
                                {via}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            title: (
                <span className="sr-only">
                    {translate("pages.leads.contacts_table.columns.actions")}
                </span>
            ),
            key: "actions",
            width: 48,
            fixed: false,
            onHeaderCell: () => v2HeaderCell(),
            onCell: () => v2BodyCell({ textAlign: "center", padding: "10px 4px" }),
            render: (_, record) => (
                <Dropdown
                    menu={{ items: actionItems?.(record) as MenuProps["items"] }}
                    trigger={["click"]}
                    placement="bottomRight"
                >
                    <Button
                        type="text"
                        aria-label={translate("pages.leads.contacts_table.columns.actions")}
                        icon={<MoreOutlined style={{ color: T.TEXT_MUTED }} />}
                    />
                </Dropdown>
            ),
        },
    ];
};
