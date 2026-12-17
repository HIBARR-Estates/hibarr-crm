import {
    useMemo,
    useCallback,
    useEffect,
    useState,
    useRef,
    type ReactNode,
} from "react";
import DashboardLayout, { PageProps } from "@/Components/DashboardLayout";
import PageLayout from "@/Components/PageLayout";
import ProductTour, {
} from "@/Components/ProductTour/ProductTour";
import BulkLeadActionSelector from "@/Features/Leads/BulkActions/BulkLeadActionSelector";
import { LEAD_TABLE_COLUMNS } from "@/Features/Leads/Columns";
import useCanPlaceCall from "@/Features/Leads/ContactSla/useCanPlaceCall";
import useLeadContactSlas from "@/Features/Leads/ContactSla/useLeadContactSlas";
import type { ContactCtaActions } from "@/Features/Leads/ContactSla/contactCta";
import type { ContactSla } from "@/Pages/Leads/Redesign/adapters/contactSla";
// dr-btn / dr-pill / modal-panel — the toolbar buttons and Schedule-next-step
// modals render unstyled without this (page-scoped, like QualificationMapping).
import "@/Components/Redesign/redesign.css";
import "@/Features/Leads/leadsTable.css";

import SaveLeadModal from "@/Features/Leads/SaveLead/SaveLeadModal";
import MarketingLeadModal from "@/Features/Leads/MarketingIntake/MarketingLeadModal";
import ImportLeads from "@/Features/Leads/ImportLeads";
import DeleteLead from "@/Features/Leads/DeleteLead";
import { useGenericEntityAction } from "@/Hooks/useGenericEntityAction";
import useGenericTableRowSelection from "@/Hooks/useGenericTableRowSelection";

import { Lead } from "@/Types/api/leads";
import { PaginatedLeadResponse } from "@/Types/api/leads";

import {
    UserOutlined,
    PlusOutlined,
    EditOutlined,
    EyeOutlined,
    DeleteOutlined,
    ImportOutlined,
    ReloadOutlined,
    MergeCellsOutlined,
    SettingOutlined,
    ClockCircleOutlined,
} from "@ant-design/icons";
import { Deferred, Link, router, usePage } from "@inertiajs/react";
import { MenuProps } from "antd";
import { DataTable, withMobileResponsiveColumns } from "@/Components/DataTable";
import {
    LEAD_TABLE_COLUMNS_V2,
    type LeadLastContact,
} from "@/Features/Leads/Columns/v2";
import useMobileResponsiveLayoutFlag from "@/Hooks/useMobileResponsiveLayoutFlag";
import ChangeToClient from "@/Features/Leads/ChangeToClient";
import useTranslation from "@/Hooks/useTranslation";
import { useUserDateTime } from "@/Hooks/useUserDateTime";
import { useTd } from "@/Hooks/useDynamicTranslation";
import UniversalSearchBox from "@/Components/UniversalSearchBox";
import usePageSearchAndFilter from "@/Hooks/usePageSearchAndFilter";
import { createLeadFilterConfig, type FinancialFilterOptions } from "@/configs/leadFilterConfig";
import LeadFilterModal from "@/Features/Filters/EntityFilterModal";
import ActiveFilterSentence from "@/Features/Filters/ActiveFilterSentence";
import RecordScopePills from "@/Components/Redesign/primitives/RecordScopePills";
import { useRecordScope, type RecordScopeProp } from "@/Hooks/useRecordScope";
import BulkActionSummary, {
    type BulkActionSummaryData,
} from "@/Features/BulkActions/BulkActionSummary";
import { describeFilters } from "@/Features/Filters/filterSummary";
import UniversalFilterDrawer from "@/Components/UniversalFilterDrawer";
import ContextualActiveFilters from "@/Components/ContextualActiveFilters";
import { mergeQueryParams } from "@/lib/inertiaQuery";
import { FormDataType, useFormDataBatch } from "@/Hooks/useFormData";
import usePageRefresh from "@/Hooks/usePageRefresh";
import usePersistedPageSize from "@/Hooks/usePersistedPageSize";
import FindDuplicatesModal from "@/Features/Leads/Merge/FindDuplicatesModal";
import useLeadMergeAccess from "@/Features/Leads/Merge/useLeadMergeAccess";
import ScheduleNextStepFlow from "@/Features/Leads/NextAction/ScheduleNextStepFlow";
import NextActionDetailFlow, {
    type NextActionRef,
} from "@/Features/Leads/NextAction/NextActionDetailFlow";
import type { TaskboardColumn } from "@/Features/Dashboard/Components/TaskStatusDropdownPill";
import {
    REDESIGN_TOKENS as T,
    REDESIGN_FONT_STACK,
} from "@/Components/Redesign/tokens";
import EntityListHeader, {
    FiltersButton,
} from "@/Components/Redesign/primitives/EntityListHeader";
import {
    buildLeadListTourSteps,
    LEADS_LIST_TOUR_ID,
    LEADS_LIST_TOUR_LABELS,
} from "./config/leadListTourSteps";

/** Rows-per-page preference, remembered per browser across visits. */
const LEADS_PER_PAGE_STORAGE_KEY = "hibarr_leads_per_page";

export interface IndexProps extends Omit<PageProps, "filters"> {
    pageTitle: string;
    leads: PaginatedLeadResponse;
    filters?: Record<string, string | undefined>;
    leadLifecycleStatuses?: Array<{
        id: number;
        label: string;
        key: string;
        label_color?: string;
    }>;
    meetingTypes?: Array<{ id: number; name: string; color?: string }>;
    nextActionDueThisWeekCount?: number;
    nextActionOverdueCount?: number;
    hotLeadsCount?: number;
    taskBoardColumns?: TaskboardColumn[];
    preferredContactTimes?: Array<{ value: string; label: string }>;
    /** The contact clock of each row, keyed by lead id (deferred). */
    contactSlas?: Record<number, ContactSla>;
    /** What the button beside the clock does per recommended method. */
    contactCtaActions?: Partial<ContactCtaActions>;
    /** The contact-clock feature is on, so the column shows. */
    contactSlaEnabled?: boolean;
    /** Line types / certainties for the Financial filters; absent unless the viewer may see financials. */
    financialFilterOptions?: FinancialFilterOptions;
    /** Feature on and the viewer holds view_lead_financials: shows the Available now column. */
    canViewFinancials?: boolean;
    /** Mine / Team / All pills; null while crm.record-scope-pills is off. */
    recordScope?: RecordScopeProp | null;
}

const EMPTY_LIFECYCLE_STATUSES: NonNullable<
    IndexProps["leadLifecycleStatuses"]
> = [];
const EMPTY_MEETING_TYPES: NonNullable<IndexProps["meetingTypes"]> = [];
const EMPTY_TASK_BOARD_COLUMNS: TaskboardColumn[] = [];
const EMPTY_PREFERRED_CONTACT_TIMES: NonNullable<
    IndexProps["preferredContactTimes"]
> = [];

const Index = ({
    pageTitle,
    leads,
    leadLifecycleStatuses = EMPTY_LIFECYCLE_STATUSES,
    meetingTypes = EMPTY_MEETING_TYPES,
    nextActionDueThisWeekCount,
    nextActionOverdueCount,
    hotLeadsCount,
    taskBoardColumns = EMPTY_TASK_BOARD_COLUMNS,
    preferredContactTimes = EMPTY_PREFERRED_CONTACT_TIMES,
    contactSlas,
    contactCtaActions,
    contactSlaEnabled = false,
    financialFilterOptions,
    canViewFinancials = false,
    recordScope = null,
}: IndexProps) => {
    const { t } = useTranslation();
    const canPlaceCall = useCanPlaceCall();
    const scopePills = useRecordScope("leads", recordScope, {
        only: [
            "leads",
            // Last contacted strips of the new rows (absent unless crm.lead-last-contacted is on).
            "lastContacts",
            "recordScope",
            "nextActionDueThisWeekCount",
            "nextActionOverdueCount",
            "hotLeadsCount",
        ],
    });
    const { td } = useTd();
    const { timezone: viewerTimezone } = useUserDateTime();
    // Contact clocks follow the rows on every partial reload, not only on a full page load.
    const rowContactSlas = useLeadContactSlas(
        leads.data,
        contactSlas,
        contactSlaEnabled,
    );

    // Header stats line — each piece is deferred server-side, so the line
    // only appears once every count has actually arrived; no partial or
    // placeholder line for a value that isn't computed yet.
    const headline = useMemo(() => {
        if (
            nextActionOverdueCount == null ||
            nextActionDueThisWeekCount == null ||
            hotLeadsCount == null
        ) {
            return null;
        }

        return `${leads.total.toLocaleString()} ${td("leads")} · ${nextActionOverdueCount.toLocaleString()} ${td("next actions overdue")} · ${nextActionDueThisWeekCount.toLocaleString()} ${td("due this week")} · ${hotLeadsCount.toLocaleString()} ${td("hot leads")}`;
    }, [
        leads.total,
        nextActionOverdueCount,
        nextActionDueThisWeekCount,
        hotLeadsCount,
        td,
    ]);
    const { props: pageProps } = usePage<PageProps>();
    // Six-column table that fits without sideways scrolling (crm.leads-table-v2).
    const tableV2 = pageProps.featureFlags?.["crm.leads-table-v2"] === true;
    // Last contacted column (crm.lead-last-contacted): the server sends `lastContacts` for the rows of the
    // current page only, so every reload that changes the rows asks for it again alongside `leads`.
    const showLastContacted =
        tableV2 &&
        pageProps.featureFlags?.["crm.lead-last-contacted"] === true;
    const lastContacts = (
        pageProps as { lastContacts?: Record<number, LeadLastContact> }
    ).lastContacts;
    const leadsOnly = showLastContacted ? ["leads", "lastContacts"] : ["leads"];
    // Safety net for any reload that changes the rows without asking for `lastContacts` (search, filters,
    // saving a lead): when a row has no entry once the first load has landed, fetch it for the current
    // rows. One request at a time; a response for older rows can overwrite the map, so after each one the
    // check runs again (at most 3 tries per set of rows, so a failing request cannot loop).
    const [lastContactsCheck, setLastContactsCheck] = useState(0);
    const lastContactsAsk = useRef({ signature: "", tries: 0, inFlight: false });
    useEffect(() => {
        if (!showLastContacted || !lastContacts) return;
        if (!leads.data.some((row) => !lastContacts[row.id])) return;
        const ask = lastContactsAsk.current;
        if (ask.inFlight) return;
        const signature = leads.data.map((row) => row.id).join(",");
        if (ask.signature !== signature) {
            ask.signature = signature;
            ask.tries = 0;
        }
        if (ask.tries >= 3) return;
        ask.tries += 1;
        ask.inFlight = true;
        router.reload({
            only: ["lastContacts"],
            onFinish: () => {
                ask.inFlight = false;
                // The map may have been replaced by an older response: look again.
                setLastContactsCheck((n) => n + 1);
            },
        });
    }, [showLastContacted, lastContacts, leads.data, lastContactsCheck]);
    const useFilterV2 =
        pageProps.featureFlags?.["crm.leads-filter-v2"] === true;
    const showProductTour =
        pageProps.featureFlags?.["crm.list-product-tours"] === true;
    const showFinancial = canViewFinancials;
    // Members of the departments picked in Lead settings get the marketing
    // lead flow; everyone else never sees the button.
    const canUseMarketingIntake = pageProps.marketingLeadIntake === true;
    const [marketingOpen, setMarketingOpen] = useState(false);
    const marketingSavedRef = useRef(0);

    const leadListTourSteps = useMemo(() => buildLeadListTourSteps(), []);

    const {
        handleAction,
        handleClose,
        action,
        selected: lead,
    } = useGenericEntityAction<Lead>();

    // Memoize the types array to ensure referential stability
    const formDataTypes = useMemo(
        () => [
            "sources",
            "categories",
            "employees",
            "countries",
            "languages",
            "genders",
            "age-ranges",
            "temperatures",
            "lead-agents",
            "lead-utm-sources",
            "lead-utm-mediums",
            "lead-utm-campaigns",
            "lead-utm-contents",
            "lead-utm-terms",
            "lead-utm-audiences",
            "lead-custom-fields",
            "lead-origins",
        ],
        [],
    );

    const { data: formData, loading: formDataLoading } = useFormDataBatch(
        formDataTypes as FormDataType[],
    );

    // Memoize configs to prevent unnecessary re-renders and filter resets
    const filterConfig = useMemo(
        () =>
            createLeadFilterConfig({
                sources: formData.sources || [],
                origins: formData["lead-origins"] || [],
                categories: formData.categories || [],
                employees: formData.employees || [],
                leadAgents: formData["lead-agents"] || [],
                countries: formData.countries || [],
                languages: formData.languages || [],
                genders: formData.genders || [],
                ageRanges: formData["age-ranges"] || [],
                temperatures: formData.temperatures || [],
                preferredContactTimes,
                utmSources: formData["lead-utm-sources"] || [],
                utmMediums: formData["lead-utm-mediums"] || [],
                utmCampaigns: formData["lead-utm-campaigns"] || [],
                utmContents: formData["lead-utm-contents"] || [],
                utmTerms: formData["lead-utm-terms"] || [],
                utmAudiences: formData["lead-utm-audiences"] || [],
                customFields: formData["lead-custom-fields"] || [],
                leadLifecycleStatuses:
                    leadLifecycleStatuses.length > 0
                        ? leadLifecycleStatuses
                        : formData["lead-lifecycle-statuses"] || [],
                financial: financialFilterOptions,
                filterV2: useFilterV2,
                relationshipManagersEnabled:
                    pageProps.featureFlags?.["crm.lead-relationship-managers"] === true,
                excludeFields: ["search"],
            }),
        [
            formData,
            leadLifecycleStatuses,
            preferredContactTimes,
            financialFilterOptions,
            useFilterV2,
            pageProps.featureFlags,
        ],
    );

    // Post-action receipt: survives the toast so the operator can read it.
    const [bulkSummary, setBulkSummary] =
        useState<BulkActionSummaryData | null>(null);

    // Stable identity: the bulk modal resets its draft when the field list
    // changes, and the field list is derived from these options.
    const bulkUpdateOptions = useMemo(
        () => ({
            categories: formData.categories || [],
            sources: formData.sources || [],
            origins: formData["lead-origins"] || [],
            originSearchPlaceholder: t("pages.lead_settings.origins.search"),
            employees: formData.employees || [],
            temperatures: formData.temperatures || [],
            leadAgents: formData["lead-agents"] || [],
            leadLifecycleStatuses,
        }),
        [formData, leadLifecycleStatuses, t],
    );

    // Setup search and filter contexts
    const { filter } = usePageSearchAndFilter({
        filterConfig,
    });

    // Extract commonly used values
    const { openDrawer } = filter;
    // Count clauses, not raw keys, so the badge matches the filter sentence
    // (a date range is two keys but reads as one filter).
    const activeFilterCount = useMemo(
        () => describeFilters(filter.config, filter.filters).length,
        [filter.config, filter.filters],
    );

    // "Due this week" pill → next_action=week. filter.setFilter() only
    // writes draft state; filter.applyFilters() reads draftFilters from its
    // OWN closure, so calling both in the same tick would apply the filter
    // from before this click. Deferring the apply to the render after the
    // draft update picks up applyFilters as it looks once the draft is set.
    const [applyWeekFilterPending, setApplyWeekFilterPending] = useState(false);
    useEffect(() => {
        if (!applyWeekFilterPending) return;
        filter.applyFilters();
        setApplyWeekFilterPending(false);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [applyWeekFilterPending]);

    const handleDueThisWeekClick = useCallback(() => {
        filter.setFilter("next_action", "week", "Next action", "Due this week");
        setApplyWeekFilterPending(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Table row selection (pageData keeps selections when paging)
    const [selectAllMatching, setSelectAllMatching] = useState(false);
    const exitSelectAllMatching = useCallback(
        () => setSelectAllMatching(false),
        [],
    );
    const {
        selectedEntities,
        rowSelection,
        clearSelected: clearRowSelection,
    } = useGenericTableRowSelection<Lead>({
        pageData: leads.data,
        selectAllMatching,
        onExitSelectAllMatching: exitSelectAllMatching,
    });

    const clearSelected = useCallback(() => {
        setSelectAllMatching(false);
        clearRowSelection();
    }, [clearRowSelection]);

    const handleSelectAllMatching = useCallback(() => {
        setSelectAllMatching(true);
    }, []);

    // Result set size changed (new filters/search) — drop "all matching".
    useEffect(() => {
        setSelectAllMatching(false);
    }, [leads.total]);

    const { persistPageSize } = usePersistedPageSize({
        storageKey: LEADS_PER_PAGE_STORAGE_KEY,
        currentPerPage: leads.per_page,
        onRestore: (perPage) =>
            router.get(
                route("lead-contact.index"),
                mergeQueryParams({ page: 1, per_page: perPage }),
                {
                    only: leadsOnly,
                    preserveState: true,
                    preserveScroll: true,
                    // Restoring the saved page size on load isn't a user
                    // navigation — don't leave an identical entry behind it.
                    replace: true,
                },
            ),
    });

    const canMergeLeads = useLeadMergeAccess();
    // Same scopes LeadContactController::create/store accept.
    const canAddLead =
        pageProps.auth?.permissions?.add_lead === "all" ||
        pageProps.auth?.permissions?.add_lead === "added";
    // Mirrors QualificationFieldMappingController::assertCanManage.
    const canManageQualificationMapping =
        pageProps.auth?.permissions?.manage_qualification_mapping === "all";
    const [findDuplicatesLead, setFindDuplicatesLead] = useState<Lead | null>(
        null,
    );
    const [scheduleNextStepLead, setScheduleNextStepLead] =
        useState<Lead | null>(null);
    const [openNextAction, setOpenNextAction] = useState<NextActionRef | null>(
        null,
    );

    // Handle create lead
    const handleCreateLead = useCallback(() => {
        handleAction("add");
    }, [handleAction]);

    // Handle edit lead
    const handleEditLead = useCallback(
        (lead: Lead) => {
            handleAction("edit", lead);
        },
        [handleAction],
    );

    // Handle import leads
    const handleImportLeads = useCallback(() => {
        handleAction("import");
    }, [handleAction]);

    // Action dropdown for each row
    const getActionItems = useCallback(
        (record: Lead): MenuProps["items"] => {
            // A lead the viewer sees only through a team or RM link: the server says what they may do.
            const rowCanEdit = record.row_access?.can_edit !== false;
            const rowCanDelete = record.row_access?.can_delete !== false;

            return [
            {
                key: "view",
                label: (
                    <Link href={route("lead-contact.show", record.id)}>
                        <EyeOutlined className="mr-2" />
                        {t("app.view")}
                    </Link>
                ),
            },
            ...(rowCanEdit
                ? [
            {
                key: "edit",
                label: (
                    <span>
                        <EditOutlined className="mr-2" />
                        {t("app.edit")}
                    </span>
                ),
                onClick: () => {
                    handleEditLead(record);
                },
            },
            {
                key: "change_to_client",
                label: (
                    <span>
                        <UserOutlined className="mr-2" />
                        {t("app.leads.actions.change_to_client")}
                    </span>
                ),
                onClick: () => {
                    handleAction("change_to_client", record);
                },
            },
                  ]
                : []),
            ...(canMergeLeads
                ? [
                      {
                          key: "find_duplicates",
                          label: (
                              <span>
                                  <MergeCellsOutlined className="mr-2" />
                                  {td("Find Duplicates", { source: "en" })}
                              </span>
                          ),
                          onClick: () => {
                              setFindDuplicatesLead(record);
                          },
                      },
                  ]
                : []),
            ...(rowCanDelete
                ? [
            {
                type: "divider" as const,
            },
            {
                key: "delete",
                label: (
                    <span className="text-red-600">
                        <DeleteOutlined className="mr-2" />
                        {t("app.delete")}
                    </span>
                ),
                onClick: () => {
                    handleAction("delete", record);
                },
            },
                  ]
                : []),
            ];
        },
        [handleEditLead, handleAction, t, td, canMergeLeads],
    );

    const isMobileResponsive = useMobileResponsiveLayoutFlag();


    const columns = useMemo(
        () =>
            withMobileResponsiveColumns(
                (tableV2 ? LEAD_TABLE_COLUMNS_V2 : LEAD_TABLE_COLUMNS)({
                    actionItems: getActionItems,
                    t,
                    td,
                    onScheduleNextStep: setScheduleNextStepLead,
                    onOpenNextAction: setOpenNextAction,
                    contactSlas: rowContactSlas,
                    showLastContacted,
                    lastContacts,
                    contactCtaActions,
                    canPlaceCall,
                    showContactSla: contactSlaEnabled,
                    showFinancial,
                    currentUserId: pageProps.auth?.user?.id,
                }),
                tableV2
                    ? []
                    : ["category", "source", "temperature", "created_at"],
                isMobileResponsive,
            ),
        [
            tableV2,
            showLastContacted,
            lastContacts,
            getActionItems,
            t,
            td,
            isMobileResponsive,
            pageProps.auth?.user?.id,
            viewerTimezone,
            showFinancial,
            rowContactSlas,
            contactCtaActions,
            canPlaceCall,
            contactSlaEnabled,
        ],
    );

    // ── Page-level refresh ──────────────────────────────────────────
    // X2: refresh only the leads list (lifecycle statuses/filters are stable)
    const { refresh, isRefreshing } = usePageRefresh({
        onRefresh: async () => {
            await new Promise<void>((resolve, reject) => {
                router.reload({
                    only: leadsOnly,
                    onSuccess: () => resolve(),
                    onError: (errors) => reject(errors),
                });
            });
        },
    });

    return (
        <>
            <PageLayout
                title={t("app.menu.lead")}
                breadcrumbs={[{ name: t("app.menu.lead") }]}
                searchComp={
                    <div data-tour="leads-list-search">
                        <UniversalSearchBox
                            placeholder={t("app.leads.search_placeholder")}
                            className="w-full"
                        />
                    </div>
                }
                filterSection={
                    useFilterV2 ? undefined : <ContextualActiveFilters />
                }
                mainContentClassName="p-0"
            >
                {showProductTour && (
                    <ProductTour
                        tourId={LEADS_LIST_TOUR_ID}
                        steps={leadListTourSteps}
                        labels={LEADS_LIST_TOUR_LABELS}
                    />
                )}
                <EntityListHeader
                    title={t("app.menu.lead")}
                    titleTourTarget="leads-list-header"
                    subtitle={
                        <Deferred
                            data={[
                                "nextActionOverdueCount",
                                "nextActionDueThisWeekCount",
                                "hotLeadsCount",
                            ]}
                            fallback={
                                <span
                                    className="inline-block rounded"
                                    style={{
                                        width: 420,
                                        height: 15,
                                        background: T.SKELETON,
                                    }}
                                    aria-hidden
                                />
                            }
                        >
                            {headline}
                        </Deferred>
                    }
                    leadingActions={
                        <Deferred
                            data="nextActionDueThisWeekCount"
                            fallback={
                                <span
                                    className="inline-block rounded-md"
                                    style={{
                                        width: 168,
                                        height: 36,
                                        background: T.SKELETON,
                                    }}
                                    aria-hidden
                                />
                            }
                        >
                            {typeof nextActionDueThisWeekCount === "number" &&
                                nextActionDueThisWeekCount > 0 && (
                                    <button
                                        type="button"
                                        onClick={handleDueThisWeekClick}
                                        data-tour="leads-list-due-this-week"
                                        className="inline-flex items-center rounded-md font-semibold cursor-pointer"
                                        style={{
                                            gap: 7,
                                            padding: "9px 14px",
                                            fontSize: 14,
                                            border: `1px solid ${T.NAVY_MID}`,
                                            background: T.NAVY_SOFT,
                                            color: T.NAVY,
                                        }}
                                    >
                                        <ClockCircleOutlined
                                            style={{ fontSize: 14 }}
                                        />
                                        {td("Due this week", { source: "en" })}{" "}
                                        · {nextActionDueThisWeekCount}
                                    </button>
                                )}
                        </Deferred>
                    }
                    actions={
                        <>
                            {canManageQualificationMapping && (
                                <Link
                                    href={route(
                                        "qualification-field-mapping.index",
                                    )}
                                    className="dr-btn dr-btn-ghost"
                                    title={td(
                                        "Qualification script field mapping",
                                        { source: "en" },
                                    )}
                                    aria-label={td(
                                        "Qualification script field mapping",
                                        { source: "en" },
                                    )}
                                >
                                    <SettingOutlined style={{ fontSize: 13 }} />
                                </Link>
                            )}
                            <button
                                type="button"
                                className="dr-btn dr-btn-ghost"
                                data-tour="leads-list-import"
                                onClick={handleImportLeads}
                            >
                                <ImportOutlined style={{ fontSize: 13 }} />
                                {t("app.import")}
                            </button>
                            <button
                                type="button"
                                className="dr-btn dr-btn-ghost"
                                onClick={refresh}
                                disabled={isRefreshing}
                            >
                                <ReloadOutlined
                                    spin={isRefreshing}
                                    style={{ fontSize: 13 }}
                                />
                                {td("Refresh", { source: "en" })}
                            </button>
                            {/* Leads has no second toolbar row (no pipeline
                                selector/quick filters), so Filters sits with
                                the other actions instead of alone on its own
                                line. */}
                            <FiltersButton
                                count={activeFilterCount}
                                onClick={openDrawer}
                                label={t("app.filter")}
                                tourTarget="leads-list-filters"
                            />
                            {canUseMarketingIntake && (
                                <button
                                    type="button"
                                    className="dr-btn dr-btn-ghost"
                                    onClick={() => setMarketingOpen(true)}
                                >
                                    <PlusOutlined style={{ fontSize: 13 }} />
                                    {t("pages.marketing_leads.open_button")}
                                </button>
                            )}
                            {canAddLead && (
                                <button
                                    type="button"
                                    className="dr-btn dr-btn-primary"
                                    data-tour="leads-list-add"
                                    onClick={handleCreateLead}
                                >
                                    <PlusOutlined style={{ fontSize: 13 }} />
                                    {t("app.leads.actions.add")}
                                </button>
                            )}
                        </>
                    }
                    filterSentence={
                        useFilterV2 ? (
                            <ActiveFilterSentence
                                count={leads.total}
                                onOpenFilters={openDrawer}
                            />
                        ) : undefined
                    }
                    filterSentenceTourTarget={
                        useFilterV2 ? "leads-list-filter-sentence" : undefined
                    }
                    // maxWidth={1560}
                />

                <div
                    className="max-w-screen-2xl mx-auto space-y-4 px-6 py-6"
                    style={{ fontFamily: REDESIGN_FONT_STACK }}
                >
                    <RecordScopePills
                        entity="leads"
                        scope={scopePills.scope}
                        onChange={scopePills.change}
                    />

                    {/* Bulk actions — appear once a row is selected, full-width
                        below the toolbar. "Select all matching" lives inside it. */}
                    {(selectAllMatching || selectedEntities.length > 0) && (
                        <BulkLeadActionSelector
                            selectedEntityIds={selectedEntities.map(
                                ({ id }) => id,
                            )}
                            matchingTotal={leads.total}
                            selectAllMatching={selectAllMatching}
                            onSelectAllMatching={handleSelectAllMatching}
                            clearSelected={clearSelected}
                            optionsLoading={formDataLoading}
                            onCompleted={setBulkSummary}
                            updateOptions={bulkUpdateOptions}
                        />
                    )}

                    {bulkSummary && (
                        <BulkActionSummary
                            summary={bulkSummary}
                            onDismiss={() => setBulkSummary(null)}
                        />
                    )}

                    {/* Properties Table */}
                    <div data-tour="leads-list-table">
                        <DataTable<Lead>
                            columns={columns}
                            dataSource={leads.data}
                            rowKey="id"
                            rowSelection={rowSelection}
                            stripe={false}
                            containerClassName={tableV2 ? "leads-table leads-table-v2" : "leads-table"}
                            paginationData={{
                                current_page: leads.current_page,
                                last_page: leads.last_page,
                                per_page: leads.per_page,
                                total: leads.total,
                                from: leads.from,
                                to: leads.to,
                            }}
                            onPageChange={(page) => {
                                // X2: pagination only needs the leads list
                                router.get(
                                    route("lead-contact.index"),
                                    mergeQueryParams({
                                        page,
                                        per_page: leads.per_page,
                                    }),
                                    {
                                        only: leadsOnly,
                                        preserveState: true,
                                        preserveScroll: true,
                                    },
                                );
                            }}
                            onPageSizeChange={(pageSize) => {
                                persistPageSize(pageSize);
                                router.get(
                                    route("lead-contact.index"),
                                    mergeQueryParams({
                                        page: 1,
                                        per_page: pageSize,
                                    }),
                                    {
                                        only: leadsOnly,
                                        preserveState: true,
                                        preserveScroll: true,
                                    },
                                );
                            }}
                            scroll={
                                tableV2
                                    ? { y: "calc(100vh - 220px)" }
                                    : {
                                          x: "max-content",
                                          y: "calc(100vh - 220px)",
                                      }
                            }
                            tableLayout={tableV2 ? "fixed" : undefined}
                            stickyActionsColumn={!tableV2}
                            size="small"
                        />
                    </div>
                </div>
            </PageLayout>

            {/* Save Lead Modal */}
            <SaveLeadModal
                open={["add", "edit"].includes(action ?? "")}
                onClose={handleClose}
                reloadKeys={leadsOnly}
                lead={lead}
                setLead={(lead) => {
                    if (lead) handleEditLead(lead);
                }}
            />

            {/* Import Leads Modal */}
            <ImportLeads
                open={action === "import"}
                onClose={() => handleClose()}
            />

            <DeleteLead
                open={action === "delete"}
                onClose={() => handleClose()}
                lead={lead}
            />
            <ChangeToClient
                open={action === "change_to_client"}
                onClose={() => handleClose()}
                lead={lead}
            />

            {canMergeLeads && (
                <FindDuplicatesModal
                    open={Boolean(findDuplicatesLead)}
                    onClose={() => setFindDuplicatesLead(null)}
                    leadId={findDuplicatesLead?.id ?? 0}
                    leadName={findDuplicatesLead?.client_name}
                />
            )}

            <ScheduleNextStepFlow
                lead={scheduleNextStepLead}
                onClose={() => setScheduleNextStepLead(null)}
                meetingTypes={meetingTypes}
            />

            {canUseMarketingIntake && (
                <MarketingLeadModal
                    open={marketingOpen}
                    onSaved={() => {
                        marketingSavedRef.current += 1;
                    }}
                    onClose={() => {
                        setMarketingOpen(false);
                        // One partial reload after the run, not one per lead saved.
                        if (marketingSavedRef.current > 0) {
                            marketingSavedRef.current = 0;
                            router.reload({ only: leadsOnly });
                        }
                    }}
                />
            )}

            <NextActionDetailFlow
                action={openNextAction}
                onClose={() => setOpenNextAction(null)}
                taskBoardColumns={taskBoardColumns}
            />

            {/* Filter UI — v2 two-pane workbench behind crm.leads-filter-v2,
                otherwise the shared universal filter modal. */}
            <Deferred
                data="preferredContactTimes"
                fallback={
                    useFilterV2 ? (
                        <LeadFilterModal config={filterConfig} optionsLoading />
                    ) : (
                        <UniversalFilterDrawer
                            config={filterConfig}
                            loading
                            width={960}
                        />
                    )
                }
            >
                {useFilterV2 ? (
                    <LeadFilterModal
                        config={filterConfig}
                        optionsLoading={formDataLoading}
                    />
                ) : (
                    <UniversalFilterDrawer
                        config={filterConfig}
                        loading={formDataLoading}
                        width={960}
                    />
                )}
            </Deferred>
        </>
    );
};

Index.layout = (page: ReactNode) => <DashboardLayout>{page}</DashboardLayout>;

export default Index;
