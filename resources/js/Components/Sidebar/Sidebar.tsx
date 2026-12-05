import React, { useState, useCallback, useEffect } from "react";
import { Link, router, usePage } from "@inertiajs/react";
import { Avatar, Tooltip, Dropdown } from "antd";
import type { MenuProps } from "antd";
import {
    UserOutlined,
    BankOutlined,
    SettingOutlined,
    LogoutOutlined,
    QuestionCircleOutlined,
    BugOutlined,
    BulbOutlined,
    ControlOutlined,
    BellOutlined,
    ClockCircleOutlined,
    MailOutlined,
    ApartmentOutlined,
    TeamOutlined,
    UsergroupAddOutlined,
    HistoryOutlined,
    GiftOutlined,
    AppstoreOutlined,
    PhoneOutlined,
    RocketOutlined,
} from "@ant-design/icons";
import { canManageCalls } from "@/Hooks/useSoftphone";

import {
    HouseIcon,
    PersonIcon,
    BriefcaseIcon,
    HouseDoorIcon,
    CalendarIcon,
    // GearIcon,
    CheckSquareIcon,
} from "../icons";
import { PageProps } from "../DashboardLayout";
import AgentViewSwitch from "@/Components/Redesign/agent/AgentViewSwitch";
import useTranslation from "@/Hooks/useTranslation";
import { useTd } from "@/Hooks/useDynamicTranslation";
import { isPermissionAll } from "@/lib/permissionUtils";
import useIsAdminRole from "@/Hooks/useIsAdminRole";
import useMobileResponsiveLayoutFlag from "@/Hooks/useMobileResponsiveLayoutFlag";
import { useIsDesktopViewport } from "@/Hooks/useMediaQuery";
import { useMobileSidebar } from "@/contexts/MobileSidebarContext";
import { useWhatsNewSummary } from "@/Components/WhatsNew/whatsNewSummary";

interface Pipeline {
    id: number;
    name: string;
    default: number;
}

interface NavItem {
    key: string;
    label: string;
    icon: React.ReactNode;
    href?: string;
    children?: NavItem[];
    badge?: number;
    hidden?: boolean;
    /** "New" pill while What's New lists this key in navBadges (ends on a set date). */
    isNew?: boolean;
}

interface SidebarProps {
    collapsed: boolean;
    onCollapse: (collapsed: boolean) => void;
}

/** The only nav sections a partner-only account is offered (the user menu is separate). */
const PARTNER_NAV_KEYS = new Set(["dashboard", "partner-leads", "my-mlm"]);

const Sidebar: React.FC<SidebarProps> = ({ collapsed, onCollapse }) => {
    const { props } = usePage<PageProps>();
    const { auth, company, appName, integrationsHubUrl, impersonation } = props;
    const { user } = auth;
    const pipelines = (props.pipelines || []) as Pipeline[];
    const defaultPipeline = pipelines.find((p) => p.default === 1);
    const { t, isRtl } = useTranslation();
    const { td } = useTd();
    const canManageOffers = isPermissionAll(
        props.auth?.permissions?.manage_offers,
    );
    // Calls page: call managers (admins, or manage_calls = all) while the
    // softphone feature is on. Mirrors the server gate on calls.index.
    const canViewCalls =
        props.featureFlags?.["crm.softphone"] === true &&
        (canManageCalls(props.auth?.user, props.auth?.permissions) ||
            (props as { canViewTeamCalls?: boolean }).canViewTeamCalls === true);
    const canViewPaymentRequests =
        props.featureFlags?.["packages.online-payment"] === true &&
        isPermissionAll(props.auth?.permissions?.edit_payments);
    const canManagePartnerNetwork = isPermissionAll(
        props.auth?.permissions?.manage_partner_network,
    );
    const canManagePartners = isPermissionAll(
        props.auth?.permissions?.manage_partners,
    );
    // A partner's own leads view: for anyone holding the partner dashboard
    // permission, which the migration keeps off staff accounts.
    const canViewPartnerLeads = isPermissionAll(
        props.auth?.permissions?.view_partner_dashboard,
    );
    const canManageEntityReminders =
        props.auth?.permissions?.manage_company_setting === "all";
    const isAdmin = useIsAdminRole();
    // Partner accounts get the partner surface only. The server refuses the
    // other sections too (RestrictPartnerAccounts); this just stops the links
    // being offered.
    const isPartnerOnly = props.auth?.isPartnerOnly === true;
    const isMobileResponsive = useMobileResponsiveLayoutFlag();
    const { mobileOpen, closeMobileSidebar } = useMobileSidebar();
    const isDesktopViewport = useIsDesktopViewport();
    // On mobile the sidebar is a full-width drawer; density collapsing is a
    // desktop-only affordance, so ignore `collapsed` below the lg breakpoint.
    const effectiveCollapsed =
        isMobileResponsive && !isDesktopViewport ? false : collapsed;
    const whatsNew = useWhatsNewSummary();
    const navBadges = whatsNew?.navBadges ?? [];
    const whatsNewCount = whatsNew?.unseenCount ?? 0;

    const STORAGE_KEY = "sidebar_expanded_items";

    const [expandedItems, setExpandedItems] = useState<Set<string>>(() => {
        try {
            const stored = localStorage.getItem(STORAGE_KEY);
            if (stored) {
                const parsed = JSON.parse(stored);
                // An empty array is a valid saved choice (user collapsed the
                // open group), so it must be restored rather than treated as
                // "nothing stored".
                if (Array.isArray(parsed)) {
                    return new Set(parsed);
                }
            }
        } catch {
            // ignore parse errors
        }
        // Nothing saved yet: groups start collapsed.
        return new Set<string>();
    });

    // Persist expanded state to localStorage whenever it changes
    useEffect(() => {
        try {
            localStorage.setItem(
                STORAGE_KEY,
                JSON.stringify([...expandedItems]),
            );
        } catch {
            // ignore storage errors
        }
    }, [expandedItems]);

    // Get current path and search params for active state
    const getCurrentUrl = useCallback(() => {
        if (typeof window !== "undefined") {
            return {
                pathname: window.location.pathname,
                search: window.location.search,
            };
        }
        return { pathname: "", search: "" };
    }, []);

    const { pathname: currentPath, search: currentSearch } = getCurrentUrl();

    // Check if a nav item is active
    const isActive = useCallback(
        (item: NavItem): boolean => {
            if (item.href) {
                const [itemPath, itemQuery] = item.href.split("?");
                const pathMatches = currentPath.includes(itemPath);

                // If the item has a query string, we need to match it exactly
                if (itemQuery) {
                    const itemParams = new URLSearchParams(itemQuery);
                    const currentParams = new URLSearchParams(currentSearch);

                    // Check if all item params are present in current URL
                    let allParamsMatch = true;
                    itemParams.forEach((value, key) => {
                        if (currentParams.get(key) !== value) {
                            allParamsMatch = false;
                        }
                    });

                    return pathMatches && allParamsMatch;
                }

                // For items without query params, just check if path matches
                // but make sure it's not a parent route that matches children
                return pathMatches && !item.children;
            }
            // For parent items with children, check if any child is active
            if (item.children) {
                return item.children.some((child) => isActive(child));
            }
            return false;
        },
        [currentPath, currentSearch],
    );

    // Toggle expanded state for items with children (accordion: only one open at a time)
    const toggleExpanded = useCallback((key: string) => {
        setExpandedItems((prev) => {
            if (prev.has(key)) {
                // Collapsing the currently open item
                return new Set();
            }
            // Opening a new item — close all others (accordion)
            return new Set([key]);
        });
    }, []);

    // Navigation items
    const navItems: NavItem[] = [
        {
            key: "dashboard",
            label: t("app.menu.dashboard"),
            icon: <HouseIcon />,
            href: "/account/dashboard",
        },
        {
            key: "leads",
            label: t("app.menu.lead"),
            icon: <PersonIcon />,
            href: "/account/lead-contact",
        },
        // {
        //     key: "agents",
        //     label: "Agents",
        //     icon: <TeamOutlined />,
        //     href: "/account/agents",
        // },
        {
            key: "deals",
            label: t("app.menu.deal"),
            icon: <BriefcaseIcon />,
            children:
                pipelines.length > 0
                    ? pipelines.map((pipeline) => ({
                          key: `deals-${pipeline.id}`,
                          label: td(pipeline.name, { source: "en" }),
                          icon: null,
                          href: `/account/deals?lead_pipeline_id=${pipeline.id}`,
                      }))
                    : [
                          {
                              key: "deals-all",
                              label: t("app.menu.allDeals"),
                              icon: null,
                              href: `/account/deals${
                                  defaultPipeline
                                      ? `?lead_pipeline_id=${defaultPipeline.id}`
                                      : ""
                              }`,
                          },
                      ],
        },
        {
            key: "offers",
            label: t("app.menu.offers"),
            icon: <GiftOutlined />,
            href: "/account/offers",
            hidden: !canManageOffers,
        },
        {
            key: "payment-requests",
            label: t("app.menu.payment_requests"),
            icon: <BankOutlined />,
            href: "/account/payment-requests",
            hidden: !canViewPaymentRequests,
        },
        {
            key: "partner-leads",
            label: t("app.menu.partner_leads"),
            icon: <PersonIcon />,
            href: "/account/partner/leads",
            hidden: !canViewPartnerLeads,
        },
        {
            key: "meetings",
            label: t("app.menu.meetings"),
            icon: <CalendarIcon />,
            href: "/account/meetings",
        },
        {
            key: "calls",
            label: t("app.menu.calls"),
            icon: <PhoneOutlined />,
            href: "/account/calls",
            hidden: !canViewCalls,
        },
        {
            key: "tasks",
            label: t("app.menu.tasks"),
            icon: <CheckSquareIcon />,
            href: "/account/tasks",
        },
        {
            key: "properties",
            label: t("app.menu.properties"),
            icon: <HouseDoorIcon />,
            href: "/account/properties?page=1&per_page=16&sort_by=&sort_direction=asc",
        },
        // {
        //     key: "crm-events",
        //     label: "CRM Events",
        //     icon: <HistoryOutlined />,
        //     href: "/account/crm-events",
        // },
        {
            key: "developers",
            label: t("app.menu.projects"),
            icon: <BankOutlined />,
            href: "/account/developer-projects",
        },
        {
            key: "reports",
            label: t("app.menu.reports"),
            icon: <HistoryOutlined />,
            href: "/account/agent-reports",
        },
        {
            key: "partners",
            label: t("app.menu.partners"),
            icon: <UsergroupAddOutlined />,
            href: "/account/partners",
            hidden: !canManagePartners,
        },
        {
            key: "mlm",
            label: t("app.menu.partner_network"),
            icon: <ApartmentOutlined />,
            children: [
                {
                    key: "mlm-dashboard",
                    label: t("app.menu.mlm.dashboard"),
                    icon: null,
                    href: "/account/mlm/dashboard",
                },
                {
                    key: "mlm-levels",
                    label: t("app.menu.mlm.levels"),
                    icon: null,
                    href: "/account/mlm/levels",
                },
                {
                    key: "mlm-commission-settings",
                    label: t("app.menu.mlm.commission_settings"),
                    icon: null,
                    href: "/account/mlm/commission-settings",
                },
                {
                    key: "mlm-cycle-management",
                    label: t("app.menu.mlm.cycle_management"),
                    icon: null,
                    href: "/account/mlm/cycle-management",
                },
                {
                    key: "mlm-hierarchy",
                    label: t("app.menu.mlm.agent_hierarchy"),
                    icon: null,
                    href: "/account/mlm/agent-hierarchy",
                },
                {
                    key: "mlm-ledger",
                    label: t("app.menu.mlm.commission_ledger"),
                    icon: null,
                    href: "/account/mlm/commission-ledger",
                },
                {
                    key: "mlm-metrics",
                    label: t("app.menu.mlm.agent_metrics"),
                    icon: null,
                    href: "/account/mlm/agent-metrics",
                },
                {
                    key: "mlm-history",
                    label: t("app.menu.mlm.level_history"),
                    icon: null,
                    href: "/account/mlm/level-history",
                },
            ],
            hidden: !canManagePartnerNetwork,
        },
        {
            key: "my-mlm",
            label: t("app.menu.affiliate_workspace"),
            icon: <TeamOutlined />,
            children: [
                {
                    key: "my-mlm-dashboard",
                    label: t("app.mlm.agent.dashboard"),
                    icon: null,
                    href: "/account/mlm/agent/dashboard",
                },
                {
                    key: "my-mlm-commissions",
                    label: t("app.mlm.agent.commissions"),
                    icon: null,
                    href: "/account/mlm/agent/commissions",
                },
                {
                    key: "my-mlm-network",
                    label: t("app.mlm.agent.network"),
                    icon: null,
                    href: "/account/mlm/agent/network",
                },
                // {
                //     key: "my-mlm-uplines",
                //     label: "My Uplines",
                //     icon: null,
                //     href: "/account/mlm/agent/uplines",
                // },
                // {
                //     key: "my-mlm-level",
                //     label: "My Level",
                //     icon: null,
                //     href: "/account/mlm/agent/my-level",
                // },
                // {
                //     key: "my-mlm-deals",
                //     label: "My Deals",
                //     icon: null,
                //     href: "/account/mlm/agent/deal-contributions",
                // },
            ],
        },
    ];

    // User dropdown menu items
    const userMenuItems: MenuProps["items"] = [
        {
            key: "settings",
            icon: <SettingOutlined />,
            label: t("app.menu.settings"),
            onClick: () => router.visit("/account/settings/profile"),
        },
        {
            key: "preferences",
            icon: <ControlOutlined />,
            label: t("app.menu.settings_menu.preferences"),
            onClick: () => router.visit("/account/settings/preferences"),
        },
        ...(props.emailMailbox?.settingsUrl
            ? [
                  {
                      key: "mailbox",
                      icon: <MailOutlined />,
                      label: t("app.menu.settings_menu.mailbox"),
                      onClick: () =>
                          router.visit(props.emailMailbox.settingsUrl),
                  },
              ]
            : []),
        ...(props.emailPilot?.manageUrl
            ? [
                  {
                      key: "email-pilot",
                      icon: <MailOutlined />,
                      label: t("app.menu.settings_menu.email_pilot"),
                      onClick: () =>
                          router.visit(props.emailPilot.manageUrl),
                  },
              ]
            : []),
        {
            key: "reminder-preferences",
            icon: <BellOutlined />,
            label: t("app.menu.settings_menu.reminder_preferences"),
            onClick: () =>
                router.visit("/account/settings/reminder-preferences/manage"),
        },
        ...(canManageEntityReminders
            ? [
                  {
                      key: "entity-reminder-defaults",
                      icon: <ClockCircleOutlined />,
                      label: t("app.menu.settings_menu.entity_reminder_defaults"),
                      onClick: () =>
                          router.visit(
                              "/account/settings/entity-reminder-defaults",
                          ),
                  },
                  {
                      key: "reminder-ledger",
                      icon: <BellOutlined />,
                      label: t("app.menu.settings_menu.reminder_ledger"),
                      onClick: () => {
                          window.location.href =
                              "/account/settings/reminder-ledger";
                      },
                  },
              ]
            : []),
        {
            type: "divider",
        },
        {
            key: "logout",
            icon: <LogoutOutlined />,
            label: t("app.logout"),
            danger: true,
            onClick: () => router.post("/logout"),
        },
    ];

    // Support dropdown menu items
    const supportMenuItems: MenuProps["items"] = [
        {
            key: "bugs",
            icon: <BugOutlined />,
            label: (
                <a
                    href="https://hibarr-dev.atlassian.net/jira/software/form/04cb685a-c280-4a27-a1d4-b708de106630?from=directory"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    {t("app.reportBugs")}
                </a>
            ),
        },
        {
            key: "features",
            icon: <BulbOutlined />,
            label: (
                <a
                    href="https://hibarr-dev.atlassian.net/jira/software/form/474174e9-559d-46bb-a504-d7df04eef2af?from=directory"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    {t("app.requestFeatures")}
                </a>
            ),
        },
    ];

    // Navigate to a link
    const handleNavigate = useCallback(
        (href: string, e?: React.MouseEvent) => {
            // Cmd/Ctrl/Shift-click: let the browser open the link itself.
            if (e && (e.metaKey || e.ctrlKey || e.shiftKey)) return;
            e?.preventDefault();
            router.visit(href);
            closeMobileSidebar();
        },
        [closeMobileSidebar],
    );

    // Render a navigation item. A leaf with an href is a real link (so
    // open-in-new-tab works); a group is a button. The children render
    // beside the trigger, never inside it, so links are never nested.
    const renderNavItem = useCallback(
        (item: NavItem, depth: number = 0): React.ReactNode => {
            const hasChildren = !!item.children && item.children.length > 0;
            const isItemActive = isActive(item);
            const isExpanded = expandedItems.has(item.key);
            const isNew =
                item.isNew === true ||
                (hasChildren &&
                    item.children!.some((child) => child.isNew === true));

            const className = `
                group relative flex w-full items-center gap-3 px-3 py-2.5 rounded-lg cursor-pointer text-left
                transition-all duration-200 ease-out no-underline! hover:no-underline!
                ${depth > 0 ? "ml-4 pl-4" : ""}
                ${
                    isItemActive
                        ? "bg-[#1890ff] text-white! hover:text-white!"
                        : "text-slate-300! hover:bg-[#1890ff50] hover:text-white!"
                }
            `;

            const inner = (
                <>
                    {/* Icon */}
                    {item.icon && (
                        <span
                            className={`
                                relative flex items-center justify-center w-5 h-5 text-lg
                                transition-colors duration-200
                                ${
                                    isItemActive
                                        ? "text-white"
                                        : "text-slate-400 group-hover:text-white"
                                }
                            `}
                        >
                            {item.icon}
                            {effectiveCollapsed && isNew && (
                                <span
                                    aria-hidden="true"
                                    className="absolute -top-1 -right-1 w-2 h-2 rounded-full bg-emerald-400 ring-2 ring-[#001529]"
                                />
                            )}
                        </span>
                    )}

                    {/* Label */}
                    {!effectiveCollapsed && (
                        <>
                            <span className="flex-1 text-sm font-medium truncate">
                                {item.label}
                            </span>

                            {isNew && (
                                <span className="px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide bg-emerald-500 text-white rounded-full">
                                    {t("whats_new.menu.new_badge")}
                                </span>
                            )}

                            {/* Badge (a count of 0 renders nothing, not "0") */}
                            {item.badge ? (
                                <span className="px-2 py-0.5 text-xs font-semibold bg-blue-500 text-white rounded-full">
                                    {item.badge}
                                </span>
                            ) : null}

                            {/* Expand/Collapse indicator */}
                            {hasChildren && (
                                <svg
                                    className={`w-4 h-4 transition-transform duration-200 ${
                                        isExpanded ? "rotate-180" : ""
                                    }`}
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke="currentColor"
                                    aria-hidden="true"
                                >
                                    <path
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        strokeWidth={2}
                                        d="M19 9l-7 7-7-7"
                                    />
                                </svg>
                            )}
                        </>
                    )}
                </>
            );

            const itemContent =
                !hasChildren && item.href ? (
                    <a
                        href={item.href}
                        className={className}
                        aria-current={isItemActive ? "page" : undefined}
                        aria-label={effectiveCollapsed ? item.label : undefined}
                        onClick={(e) => handleNavigate(item.href!, e)}
                    >
                        {inner}
                    </a>
                ) : (
                    <button
                        type="button"
                        className={className}
                        aria-expanded={hasChildren ? isExpanded : undefined}
                        aria-label={effectiveCollapsed ? item.label : undefined}
                        onClick={() => {
                            if (hasChildren) toggleExpanded(item.key);
                        }}
                    >
                        {inner}
                    </button>
                );

            // Wrap in tooltip when collapsed
            const wrappedContent = effectiveCollapsed ? (
                <Tooltip title={item.label} placement="right">
                    {itemContent}
                </Tooltip>
            ) : (
                itemContent
            );

            return (
                <div key={item.key} className="mb-1">
                    {wrappedContent}

                    {/* Children */}
                    {hasChildren && !effectiveCollapsed && (
                        <div
                            className={`
                                overflow-hidden transition-all duration-300 ease-out
                                ${
                                    isExpanded
                                        ? "max-h-96 opacity-100 mt-1"
                                        : "max-h-0 opacity-0"
                                }
                            `}
                        >
                            <div className="border-l-2 border-slate-700 ml-5">
                                {item.children!.map((child) =>
                                    renderNavItem(child, depth + 1),
                                )}
                            </div>
                        </div>
                    )}
                </div>
            );
        },
        [effectiveCollapsed, expandedItems, isActive, toggleExpanded, handleNavigate, t],
    );

    const isMobileDrawer = isMobileResponsive && !isDesktopViewport;
    const mobileTranslateClass = isMobileDrawer
        ? mobileOpen
            ? "translate-x-0"
            : isRtl
              ? "translate-x-full"
              : "-translate-x-full"
        : "";

    return (
        <aside
            className={`
                fixed top-0 h-screen
                flex flex-col
                bg-[#001529]
                transition-all duration-300 ease-out
                ${isMobileDrawer ? "z-50" : "z-40"}
                ${isRtl ? "right-0 border-l border-slate-700/50" : "left-0 border-r border-slate-700/50"}
                ${isMobileDrawer ? "w-full max-w-[320px]" : effectiveCollapsed ? "w-[72px]" : "w-[260px]"}
                ${mobileTranslateClass}
            `}
            style={impersonation ? { paddingTop: 44 } : undefined}
        >
            {/* Header / Brand */}
            <div
                className={`
                    flex items-center h-16 border-b border-slate-700/50
                    ${effectiveCollapsed ? "justify-center px-4" : "justify-between px-3"}
                `}
            >
                <div className="flex items-center justify-center flex-1 min-w-0">
                    {!effectiveCollapsed && company?.logo_url ? (
                        <img
                            src={company.logo_url}
                            alt={appName}
                            className="h-10 w-full max-w-full object-contain"
                        />
                    ) : (
                        <div className="w-10 h-10 flex-shrink-0 rounded-xl bg-gradient-to-br from-blue-500 to-blue-600 flex items-center justify-center shadow-lg">
                            <span className="text-white font-bold text-lg">
                                {appName?.charAt(0) || "H"}
                            </span>
                        </div>
                    )}
                </div>

                {isMobileDrawer && (
                    <button
                        type="button"
                        onClick={closeMobileSidebar}
                        aria-label={td("Close", { source: "en" })}
                        className="flex items-center justify-center w-11 h-11 -mr-1 flex-shrink-0 rounded-lg text-slate-300 hover:bg-slate-700/50 hover:text-white"
                    >
                        <svg
                            className="w-5 h-5"
                            fill="none"
                            viewBox="0 0 24 24"
                            stroke="currentColor"
                        >
                            <path
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                strokeWidth={2}
                                d="M6 18L18 6M6 6l12 12"
                            />
                        </svg>
                    </button>
                )}
            </div>

            {/* Agent | Classic switch — only for people with agent workspace access */}
            {props.agentWorkspace?.url && (
                <div
                    className={`border-b border-slate-700/50 ${
                        effectiveCollapsed ? "flex justify-center py-3" : "px-3 py-3"
                    }`}
                >
                    <AgentViewSwitch
                        current="classic"
                        tone="sidebar"
                        compact={effectiveCollapsed}
                    />
                </div>
            )}

            {/* Navigation */}
            <nav className="flex-1 overflow-y-auto px-3 py-4 scrollbar-thin scrollbar-thumb-slate-700 scrollbar-track-transparent">
                {/* Section label */}
                {/* {!effectiveCollapsed && (
                    <div className="px-3 mb-3">
                        <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">
                            Main Menu
                        </span>
                    </div>
                )} */}

                {/* Nav items */}
                {navItems
                    .filter((a) => a.hidden !== true)
                    .filter((a) => !isPartnerOnly || PARTNER_NAV_KEYS.has(a.key))
                    // Copy rather than mutate the item while rendering.
                    .map((a) => ({
                        ...a,
                        isNew: navBadges.includes(a.key),
                        children: a.children
                            ?.filter((child) => child.hidden !== true)
                            .map((child) => ({
                                ...child,
                                isNew: navBadges.includes(child.key),
                            })),
                    }))
                    .map((item) => renderNavItem(item))}
            </nav>

            {/* Footer */}
            <div className="border-t border-slate-700/50 p-3">
                {/* What's New — count of features not opened yet; "New" while its own badge is live */}
                {whatsNew && (
                    <WhatsNewSidebarLink
                        href={whatsNew.url}
                        count={whatsNewCount}
                        isNew={navBadges.includes("whats-new")}
                        collapsed={effectiveCollapsed}
                        active={currentPath.startsWith(whatsNew.url)}
                        label={t("whats_new.menu.label")}
                        newLabel={t("whats_new.menu.new_badge")}
                        countLabel={t("whats_new.menu.unseen_count", {
                            count: whatsNewCount,
                        })}
                        onNavigate={handleNavigate}
                    />
                )}

                {/* Integrations Hub */}
                {integrationsHubUrl && (
                    <div
                        onClick={() =>
                            window.open(
                                integrationsHubUrl,
                                "_blank",
                                "noopener,noreferrer",
                            )
                        }
                        className={`
                            flex items-center gap-3 px-3 py-2.5 rounded-lg cursor-pointer mb-2
                            text-slate-300 hover:bg-slate-700/50 hover:text-white
                            transition-all duration-200
                            ${effectiveCollapsed ? "justify-center" : ""}
                        `}
                    >
                        <AppstoreOutlined className="text-lg text-slate-400" />
                        {!effectiveCollapsed && (
                            <span className="text-sm font-medium">
                                {t("app.menu.integrationsHub")}
                            </span>
                        )}
                    </div>
                )}

                {/* Support button */}
                <Dropdown
                    menu={{ items: supportMenuItems }}
                    placement="topRight"
                    trigger={["click"]}
                >
                    <div
                        className={`
                            flex items-center gap-3 px-3 py-2.5 rounded-lg cursor-pointer mb-2
                            text-slate-300 hover:bg-slate-700/50 hover:text-white
                            transition-all duration-200
                            ${effectiveCollapsed ? "justify-center" : ""}
                        `}
                    >
                        <QuestionCircleOutlined className="text-lg text-slate-400" />
                        {!effectiveCollapsed && (
                            <span className="text-sm font-medium">
                                {t("app.support")}
                            </span>
                        )}
                    </div>
                </Dropdown>

                {/* App settings - admin only */}
                {isAdmin && (
                    <div
                        className={`
                            flex items-center gap-3 px-3 py-2.5 rounded-lg cursor-pointer mb-2
                            text-slate-300 hover:bg-slate-700/50 hover:text-white
                            transition-all duration-200
                            ${effectiveCollapsed ? "justify-center" : ""}
                        `}
                        onClick={() =>
                            router.visit("/account/settings/overview")
                        }
                    >
                        <SettingOutlined className="text-lg text-slate-400" />
                        {!effectiveCollapsed && (
                            <span className="text-sm font-medium">
                                {t("app.menu.settings")}
                            </span>
                        )}
                    </div>
                )}

                {/* Collapse toggle button - desktop density affordance only */}
                {!isMobileDrawer && (
                <button
                    onClick={() => onCollapse(!collapsed)}
                    className={`
                        flex items-center gap-3 w-full px-3 py-2.5 rounded-lg
                        text-slate-300 hover:bg-slate-700/50 hover:text-white
                        transition-all duration-200
                        ${collapsed ? "justify-center" : ""}
                    `}
                >
                    <svg
                        className={`w-5 h-5 transition-transform duration-200 ${
                            collapsed ? "rotate-180" : ""
                        } ${isRtl ? "rotate-180" : ""}`}
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                    >
                        <path
                            strokeLinecap="round"
                            strokeLinejoin="round"
                            strokeWidth={2}
                            d="M15 19l-7-7 7-7"
                        />
                    </svg>
                    {!collapsed && (
                        <span className="text-sm font-medium">
                            {t("app.collapse")}
                        </span>
                    )}
                </button>
                )}
            </div>
        </aside>
    );
};

interface WhatsNewSidebarLinkProps {
    href: string;
    count: number;
    isNew: boolean;
    collapsed: boolean;
    active: boolean;
    label: string;
    newLabel: string;
    countLabel: string;
    onNavigate: (href: string, e?: React.MouseEvent) => void;
}

/**
 * The What's New entry at the bottom of the sidebar. Stands out (tinted, with
 * a pulsing dot) while there are features the user hasn't opened; a quiet
 * footer link otherwise.
 */
function WhatsNewSidebarLink({
    href,
    count,
    isNew,
    collapsed,
    active,
    label,
    newLabel,
    countLabel,
    onNavigate,
}: WhatsNewSidebarLinkProps) {
    const hasUnseen = count > 0;
    const link = (
        <a
            href={href}
            data-tour="sidebar-whats-new"
            aria-current={active ? "page" : undefined}
            aria-label={hasUnseen ? `${label} (${countLabel})` : label}
            onClick={(e) => onNavigate(href, e)}
            className={`
                group relative flex items-center gap-3 px-3 py-2.5 rounded-lg cursor-pointer mb-2
                transition-all duration-200 no-underline! hover:no-underline!
                ${collapsed ? "justify-center" : ""}
                ${
                    active
                        ? "bg-[#1890ff] text-white! hover:text-white!"
                        : hasUnseen
                          ? "bg-blue-500/15 text-white! hover:text-white! ring-1 ring-blue-400/40 hover:bg-blue-500/25"
                          : "text-slate-300! hover:bg-slate-700/50 hover:text-white!"
                }
            `}
        >
            <span className="relative flex items-center justify-center">
                <RocketOutlined
                    className={`text-lg ${active || hasUnseen ? "text-white" : "text-slate-400 group-hover:text-white"}`}
                />
                {(hasUnseen || isNew) && (
                    <span
                        aria-hidden="true"
                        className="absolute -top-1 -right-1.5 flex h-2.5 w-2.5"
                    >
                        {hasUnseen && (
                            <span className="absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75 animate-ping" />
                        )}
                        <span className="relative inline-flex h-2.5 w-2.5 rounded-full bg-emerald-400 ring-2 ring-[#001529]" />
                    </span>
                )}
            </span>
            {!collapsed && (
                <>
                    <span className="flex-1 text-sm font-medium">{label}</span>
                    {hasUnseen ? (
                        <span className="min-w-[20px] px-1.5 py-0.5 text-xs font-semibold text-center bg-emerald-500 text-white rounded-full">
                            {count}
                        </span>
                    ) : isNew ? (
                        <span className="px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide bg-emerald-500 text-white rounded-full">
                            {newLabel}
                        </span>
                    ) : null}
                </>
            )}
        </a>
    );

    return collapsed ? (
        <Tooltip
            title={hasUnseen ? `${label} · ${countLabel}` : label}
            placement="right"
        >
            {link}
        </Tooltip>
    ) : (
        link
    );
}

export default Sidebar;
