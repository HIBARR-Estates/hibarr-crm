import React, { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import DashboardLayout from "../../Components/DashboardLayout";
import PageLayout from "../../Components/PageLayout";
import useTranslation from "@/Hooks/useTranslation";
import { Drawer, Switch, Tooltip } from "antd";
import {
    BriefcaseIcon,
    PersonIcon,
    CalendarIcon,
    CheckSquareIcon,
} from "../../Components/icons";
import {
    AuditOutlined,
    FileTextOutlined,
    BellOutlined,
    NotificationOutlined,
    ThunderboltOutlined,
    TagsOutlined,
    DollarOutlined,
    PhoneOutlined,
    TeamOutlined,
    FileDoneOutlined,
    ReloadOutlined,
    HistoryOutlined,
} from "@ant-design/icons";
import { useTd } from "@/Hooks/useDynamicTranslation";
import TaskCategoryManager from "./TaskCategoryManager";
import { usePermission, isPermissionAll } from "../../lib/permissionUtils";

interface EntitySettingCard {
    key: string;
    icon: React.ReactNode;
    iconBg: string;
    iconColor: string;
    title: string;
    description: string;
    connected: boolean;
    onOpen?: () => void;
}

export default function SettingsIndex({ pageTitle }: { pageTitle: string }) {
    const { t } = useTranslation();
    const { td } = useTd();
    const { permissions } = usePermission();
    const canManageLeadSettings = isPermissionAll(
        permissions.manage_lead_setting,
    );
    const canManageNotifications = isPermissionAll(
        permissions.manage_notification_setting,
    );
    const canManageCustomFields = isPermissionAll(
        permissions.manage_custom_field_setting,
    );
    const canManageCompanySettings = isPermissionAll(
        permissions.manage_company_setting,
    );
    const [taskCategoriesOpen, setTaskCategoriesOpen] = useState(false);
    const pageProps = usePage().props as {
        featureFlags?: Record<string, boolean>;
        auth?: { user?: { roles?: Array<{ name?: string }> } };
    };
    const isAdmin = (pageProps.auth?.user?.roles ?? []).some(
        (role) => role?.name === "admin",
    );
    const automationV2Enabled =
        pageProps.featureFlags?.["crm.automation-v2"] === true;
    const softphoneEnabled = pageProps.featureFlags?.["crm.softphone"] === true;
    const agentWorkspaceEnabled =
        pageProps.featureFlags?.["crm.agent-workspace"] === true;
    const agentTeamsEnabled = pageProps.featureFlags?.["crm.agent-teams"] === true;

    const cards: EntitySettingCard[] = [
        {
            key: "automation",
            icon: <ThunderboltOutlined />,
            iconBg: "bg-indigo-50",
            iconColor: "text-indigo-500",
            title: t("app.menu.automation"),
            description: t("app.settingsHub.automationDesc"),
            connected: true,
            onOpen: () =>
                router.visit(
                    automationV2Enabled
                        ? route("settings-automation.index")
                        : route("company-settings.deal_automations"),
                ),
        },
        {
            key: "leads",
            icon: <PersonIcon />,
            iconBg: "bg-purple-50",
            iconColor: "text-purple-500",
            title: t("app.menu.lead"),
            description: t("app.settingsHub.leadsDesc"),
            connected: canManageLeadSettings,
            onOpen: canManageLeadSettings
                ? () => router.visit(route("settings-leads.index"))
                : undefined,
        },
        {
            key: "deals",
            icon: <BriefcaseIcon />,
            iconBg: "bg-blue-50",
            iconColor: "text-blue-500",
            title: t("app.menu.deal"),
            description: t("app.settingsHub.dealsDesc"),
            connected: true,
            onOpen: () => router.visit(route("analysis-script-builder.show")),
        },
        ...(canManageCompanySettings
            ? [
                  {
                      key: "meetings",
                      icon: <CalendarIcon />,
                      iconBg: "bg-amber-50",
                      iconColor: "text-amber-500",
                      title: t("app.menu.meetings"),
                      description: t("app.settingsHub.meetingsDesc"),
                      connected: true,
                      onOpen: () =>
                          router.visit(
                              route(
                                  "meeting-attendance-confirmation-settings.index",
                              ),
                          ),
                  },
                  {
                      key: "calendly-links",
                      icon: <CalendarIcon />,
                      iconBg: "bg-sky-50",
                      iconColor: "text-sky-500",
                      title: t("pages.meetings.calendly_settings.hub_title"),
                      description: t(
                          "pages.meetings.calendly_settings.hub_description",
                      ),
                      connected: true,
                      onOpen: () =>
                          router.visit(route("calendly-meeting-links.index")),
                  },
              ]
            : []),
        {
            key: "tasks",
            icon: <CheckSquareIcon />,
            iconBg: "bg-green-50",
            iconColor: "text-green-500",
            title: t("modules.tasks.taskCategory"),
            description: t("app.settingsHub.tasksDesc"),
            connected: true,
            onOpen: () => setTaskCategoriesOpen(true),
        },
        ...(softphoneEnabled
            ? [
                  {
                      key: "softphone",
                      icon: <PhoneOutlined />,
                      iconBg: "bg-sky-50",
                      iconColor: "text-sky-600",
                      title: t("pages.call_bridge.title"),
                      description: t("pages.call_bridge.description"),
                      connected: true,
                      onOpen: () => router.visit(route("call-bridge.index")),
                  },
              ]
            : []),
        ...(canManageCustomFields
            ? [
                  {
                      key: "custom-fields",
                      icon: <TagsOutlined />,
                      iconBg: "bg-teal-50",
                      iconColor: "text-teal-600",
                      title: t("app.menu.customFields"),
                      description: td(
                          "Define extra fields per record type, group them into categories, and control when they appear.",
                          { source: "en" },
                      ),
                      connected: true,
                      onOpen: () =>
                          router.visit(route("custom-fields-settings.index")),
                  },
              ]
            : []),
        {
            key: "employees",
            icon: <TeamOutlined />,
            iconBg: "bg-slate-50",
            iconColor: "text-slate-600",
            title: t("app.menu.employees"),
            description: t("app.settingsHub.employeesDesc"),
            connected: true,
            onOpen: () => router.visit(route("settings-employees.index")),
        },
        {
            key: "audit-log",
            icon: <AuditOutlined />,
            iconBg: "bg-slate-100",
            iconColor: "text-slate-600",
            title: t("app.auditLog.title"),
            description: t("app.auditLog.cardDesc"),
            connected: true,
            onOpen: () => router.visit(route("audit-log.index")),
        },
        ...(isAdmin
            ? [
                  {
                      key: "company-dashboard-access",
                      icon: <TeamOutlined />,
                      iconBg: "bg-amber-50",
                      iconColor: "text-amber-600",
                      title: t("pages.company_dashboard_access.title"),
                      description: t("pages.company_dashboard_access.card_desc"),
                      connected: true,
                      onOpen: () =>
                          router.visit(route("company-dashboard-access.index")),
                  },
              ]
            : []),
        ...(isAdmin
            ? [
                  {
                      key: "cache-refresh",
                      icon: <ReloadOutlined />,
                      iconBg: "bg-slate-50",
                      iconColor: "text-slate-600",
                      title: t("pages.cache_refresh.title"),
                      description: t("pages.cache_refresh.card_desc"),
                      connected: true,
                      onOpen: () => router.visit(route("cache-refresh.index")),
                  },
              ]
            : []),
        ...(isAdmin && agentWorkspaceEnabled
            ? [
                  {
                      key: "agent-workspace-access",
                      icon: <TeamOutlined />,
                      iconBg: "bg-blue-50",
                      iconColor: "text-blue-600",
                      title: t("pages.agent_workspace.access.title"),
                      description: t("pages.agent_workspace.access.card_desc"),
                      connected: true,
                      onOpen: () =>
                          router.visit(route("agent-workspace-access.index")),
                  },
              ]
            : []),
        ...(isAdmin && agentTeamsEnabled
            ? [
                  {
                      key: "agent-teams",
                      icon: <TeamOutlined />,
                      iconBg: "bg-green-50",
                      iconColor: "text-green-600",
                      title: t("pages.agent_teams.title"),
                      description: t("pages.agent_teams.card_desc"),
                      connected: true,
                      onOpen: () => router.visit(route("agent-teams.page")),
                  },
              ]
            : []),
        {
            key: "notes",
            icon: <FileTextOutlined />,
            iconBg: "bg-pink-50",
            iconColor: "text-pink-500",
            title: t("app.menu.notes"),
            description: t("app.settingsHub.notesDesc"),
            connected: false,
        },
        {
            key: "reminders",
            icon: <BellOutlined />,
            iconBg: "bg-cyan-50",
            iconColor: "text-cyan-500",
            title: t("app.settingsHub.reminders"),
            description: t("app.settingsHub.remindersDesc"),
            connected: false,
        },
        ...(canManageNotifications
            ? [
                  {
                      key: "notifications",
                      icon: <NotificationOutlined />,
                      iconBg: "bg-indigo-50",
                      iconColor: "text-indigo-500",
                      title: t("app.menu.notificationSettings"),
                      description: t("app.settingsHub.notificationsDesc"),
                      connected: true,
                      onOpen: () =>
                          router.visit(
                              route("notification-settings-manager.index"),
                          ),
                  },
              ]
            : []),
        ...(canManageCompanySettings
            ? [
                  {
                      key: "packages",
                      icon: <DollarOutlined />,
                      iconBg: "bg-emerald-50",
                      iconColor: "text-emerald-500",
                      title: t("app.menu.packages"),
                      description: t("app.settingsHub.packagesDesc"),
                      connected: true,
                      onOpen: () =>
                          router.visit(route("package-settings.index")),
                  },
                  {
                      key: "payment-documents",
                      icon: <FileDoneOutlined />,
                      iconBg: "bg-teal-50",
                      iconColor: "text-teal-700",
                      title: t("pages.payment_document_settings.title"),
                      description: t("pages.payment_document_settings.card_desc"),
                      connected: true,
                      onOpen: () =>
                          router.visit(route("payment-document-settings.index")),
                  },
              ]
            : []),
    ];

    return (
        <PageLayout
            breadcrumbs={[{ name: pageTitle }]}
            config={{ showTitle: true }}
        >
            <div className="max-w-screen-2xl mx-auto w-full">
                {canManageCompanySettings && (
                    <div className="flex justify-end mb-4">
                        {/* The old settings page is server-rendered Blade, so
                            this is a plain link (full page load), not an
                            Inertia visit. */}
                        <a
                            href={route("settings.index")}
                            className="inline-flex items-center gap-2 rounded-md border border-[#e2e5ea] bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:border-[#1890ff] hover:text-[#1890ff]"
                        >
                            <HistoryOutlined />
                            {t("app.settingsHub.oldSettings")}
                        </a>
                    </div>
                )}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    {cards.map((card) => (
                        <div
                            key={card.key}
                            className={`
                            rounded-xl border bg-white p-5 flex flex-col gap-3 transition-shadow
                            ${
                                card.connected
                                    ? "border-[#1890ff] shadow-sm cursor-pointer hover:shadow-md"
                                    : "border-gray-100"
                            }
                        `}
                            onClick={card.onOpen}
                            role={card.onOpen ? "button" : undefined}
                            tabIndex={card.onOpen ? 0 : undefined}
                            onKeyDown={
                                card.onOpen
                                    ? (e) => {
                                          // Ignore keydowns bubbling up from a nested
                                          // control (e.g. the Manage button) — only
                                          // react when the card itself has focus, or
                                          // Enter/Space on Manage double-fires onOpen.
                                          if (e.target !== e.currentTarget)
                                              return;
                                          if (
                                              e.key === "Enter" ||
                                              e.key === " "
                                          ) {
                                              e.preventDefault();
                                              card.onOpen?.();
                                          }
                                      }
                                    : undefined
                            }
                        >
                            <div
                                className={`w-10 h-10 rounded-full flex items-center justify-center text-lg ${card.iconBg} ${card.iconColor}`}
                            >
                                {card.icon}
                            </div>
                            <div>
                                <div className="text-sm font-semibold text-gray-800">
                                    {card.title}
                                </div>
                                <div className="text-xs text-gray-400 mt-1 leading-relaxed">
                                    {card.description}
                                </div>
                            </div>

                            <div
                                className="flex items-center justify-between mt-auto pt-3 border-t border-gray-50"
                                onClick={(e) => e.stopPropagation()}
                            >
                                {card.connected ? (
                                    <button
                                        type="button"
                                        className="text-xs font-medium text-[#1890ff] hover:underline"
                                        onClick={card.onOpen}
                                    >
                                        {t("app.settingsHub.manage")}
                                    </button>
                                ) : (
                                    <>
                                        <span className="text-xs text-gray-300">
                                            {t("app.settingsHub.comingSoon")}
                                        </span>
                                        <Tooltip
                                            title={t(
                                                "app.settingsHub.comingSoon",
                                            )}
                                        >
                                            <Switch size="small" disabled />
                                        </Tooltip>
                                    </>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            </div>

            <Drawer
                title={t("modules.tasks.taskCategory")}
                open={taskCategoriesOpen}
                onClose={() => setTaskCategoriesOpen(false)}
                width={560}
                destroyOnClose
                maskClosable={false}
                styles={{
                    content: { boxShadow: "none" },
                    wrapper: { boxShadow: "none" },
                }}
            >
                <TaskCategoryManager />
            </Drawer>
        </PageLayout>
    );
}

SettingsIndex.layout = (page: React.ReactNode) => (
    <DashboardLayout>{page}</DashboardLayout>
);
