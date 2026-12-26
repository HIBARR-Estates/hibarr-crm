<?php

return [
    'app_name' => 'crm',
    'cache_ttl' => (int) env('FEATURE_FLAGS_CACHE_TTL', 10),
    'known_flags' => [
        // Silent single sign-on (prompt=none) before the login page (HIB-1871, epic HIB-1859). Enable only after
        // logout and back-channel logout (HIB-1866) are deployed. Spec: hibarr-os docs/architecture/silent-sso.md.
        'auth.silent-sso-crm',
        'crm.lead-qualification-tab',
        'crm.deal-view-redesign',
        'crm.lead-view-redesign',
        'crm.lead-ai-summary',
        // Next meeting / open tasks / deals strip above the lead workspace tabs. It repeats what the
        // tabs and dossier already show, so it is hidden unless this flag is on.
        'crm.lead-quick-stats',
        // Last contacted on a lead: the contact-rhythm card on the lead page and the Last contacted column
        // (14-day strip) in the Leads list, read from the call / email / WhatsApp events already on the
        // timeline and from meetings logged as attended, partial or rescheduled (App\Services\LeadLastContactService). Off: nothing is computed or shown.
        'crm.lead-last-contacted',
        // Lead page status as a horizontal strip (replaces the status dropdown) with one next-best-step bar
        // in place of the lifecycle banner. Off: the dropdown and banner stay.
        'crm.lead-status-strip',
        'crm.lead-merge',
        // End-of-year Wrapped: the token-only endpoint the back office reads yearly company totals from. Off: 404.
        'crm.wrapped',
        'crm.lead-automation-engine',
        'crm.notification-service-routing',
        'crm.notification-island-alerts',
        'crm.entity-reminders',
        'crm.task-lifecycle-notifications',
        'crm.projects-filters-modal',
        'crm.projects-filters-v2',
        'crm.developer-project-visibility',
        'crm.pipeline-nav-visibility',
        'sales.ai-entity-summary',
        'sales.per-agent-commission-override',
        'sales.bulk-agent-promotion',
        'sales.crm-lead-deal-sync',
        'sally.crm-write-client',
        'crm.sally-insights-tab',
        'integrations.zoho-calendar-sync',
        'crm.unit-sold-out-badge',
        'crm.unit-sold-out-grid-diagonal-ribbon',
        'crm.leads-product-tour',
        'crm.list-product-tours',
        'crm.deal-info-count-indicator',
        'crm.flight-itinerary-extraction',
        'crm.deal-analysis',
        'crm.leads-filter-v2',
        // Leads list in the v2 table style: six columns that fit without sideways scrolling (Lead with
        // temperature, Next step with time to contact, Category · Source, Status, Owner).
        'crm.leads-table-v2',
        // Deals list in the v2 table style: five columns plus the menu, no sideways scrolling, and the agent
        // changeable from the row (pencil + popover, Undo toast).
        'crm.deals-table-v2',
        // Tasks list in the v2 table style: four columns plus the menu, no sideways scrolling, status as an inline
        // dropdown and assignees changeable from the row (pencil + popover, Undo toast). Classic list view only.
        'crm.tasks-table-v2',
        // Properties list (list view; the grid is unchanged) and Agents list in the v2 table style: six / five
        // columns plus the menu, no sideways scrolling.
        'crm.properties-table-v2',
        'crm.agents-table-v2',
        // Offers list and the Developers area (construction projects, a developer's projects and offers) in the v2
        // table style: no sideways scrolling.
        'crm.offers-table-v2',
        'crm.developers-table-v2',
        // Request queues (availability, edit access, publish), the CRM events log, saved AI summaries and project
        // locations in the v2 table style: no sideways scrolling.
        'crm.requests-table-v2',
        'crm.crm-events-table-v2',
        'crm.reports-table-v2',
        // Tables inside the deal, lead and agent pages (follow-ups, proposals, history, GDPR, recommendations, offers,
        // deals) in the v2 table style: no sideways scrolling.
        'crm.tab-tables-v2',
        // MLM admin and agent tables (commissions, levels, cycles, network, invitations) in the v2 table style: no
        // sideways scrolling.
        'crm.mlm-tables-v2',
        // Additive lead financial assessments: Financials tab, settings, automations, filters, API (plan: .claude/briefs/lead-financial-assessments.md).
        'crm.lead-financial-assessments',
        // Qualification script answers written to deals: per-pipeline rules, on call end and/or when a deal is
        // created (plan: .claude/briefs/qualification-deal-mapping.md). Off: answers only reach the lead, as before.
        'crm.qualification-deal-mapping',
        'crm.expose-share-links',
        'crm.deal-exposes-tab',
        'crm.tasks-workspace-redesign',
        'crm.automation-v2',
        // Routes a lead on the entry channel it came in through: the lead_entry_received trigger and the
        // assign_lead_owner action. Needs crm.automation-v2. Entries are stored whether or not it is on.
        'crm.lead-entry-routing',
        // Starts a first-contact clock for the assigned agent when a lead arrives through a channel that
        // sets an SLA, shows it on the lead, and logs the outcome. Entries are stored without it.
        'crm.lead-contact-sla',
        'crm.custom-fields-cross-model-optimizations',
        'crm.meeting-attendance-confirmation',
        'crm.meeting-host',
        // OL creates Zoom meetings for CRM meetings with no pasted link; needs integrations.zoho-calendar-sync too (HIB-2168).
        'crm.zoom-meeting-sync',
        'crm.notification-bypass',
        'crm.user-timezone',
        'crm.personal-dashboard',
        'crm.manager-dashboard',
        'crm.team-dashboard',
        'crm.agent-teams',
        'crm.lead-relationship-managers',
        // Agent-team / relationship-manager follow-ups (plan: .claude/briefs/agent-teams-followups.md). Each is a
        // child of the flag named and is off-by-default behaviour-identical to before it.
        // Server-driven per-record access (can edit / delete / via team) drives the lead, deal, task and meeting UI.
        'crm.record-access-ui',
        // Referrers see the leads they referred (referred_by_agent_id is their lead agent) in the Leads list
        // (under the Referred by me pill, not Mine) and on the lead page: a view-only grant on an added / owned / both view_lead scope. Off: as before.
        'crm.lead-referrer-access',
        // Mine / Team / All scope pills on the entity lists, the remembered pill and the Mine default.
        'crm.record-scope-pills',
        // Meetings list follows the view_lead_follow_up role scope (all = every meeting).
        'crm.meetings-role-scoped-list',
        // Team calls page and teammates' recordings, driven by the team calls level.
        'crm.team-calls',
        // Bulk-update field to add / remove / replace relationship managers on selected leads.
        'crm.lead-bulk-relationship-managers',
        // Company-wide dashboard (?view=leadership) and its switcher tab (HIB-1330); cleanup HIB-1952.
        'crm.company-dashboard',
        'crm.partner-flag-routing',
        'crm.partner.lead-stalled',
        'packages.online-payment',
        'crm.deal-files-grouping',
        'crm.meetings-page-redesign',
        // The Meetings page improvements, on top of the redesign: one definition of Upcoming/Past, calendar as
        // the default view with the list built only when shown, bulk actions and refresh that patch in place,
        // one empty state per screen, a lead-first schedule dialog, summaries that can be written by hand and
        // asked for again, and Call on phone meetings. Off: the page behaves as it did before them.
        'crm.meetings-page-improvements',
        'crm.deal-value-commission',
        // Partner referral share of the commission pool: a per-partner default %, a per-deal % or agreed amount
        // (capped at what the deal can carry), the referral leg in the engine, and the controls that edit them.
        // Off: deals, ledgers and partner pages behave as before the feature.
        'crm.partner-referral-commission',
        'shared.3cx-calling',
        'crm.softphone',
        'callbridge.integrations',
        'crm.mobile-responsive-layout',
        'crm.property-completeness-score',
        'crm.email',
        // Agent workspace at /agent (Today, contact page, destinations). Master switch on top of the
        // per-user access list in Settings → Agent workspace access (lead agents by default).
        'crm.agent-workspace',
        'softphone.voicemail',
        // What's New: the sidebar entry, its unread count and nav "New" badges, the /account/whats-new
        // page with every announcement and guided tour, and ?tour= links that start a tour on its page.
        'crm.whats-new',
        // What's New banner: a dismissible strip at the top of every page that announces the newest
        // feature that is new for the user. Needs crm.whats-new.
        'crm.whats-new-banner',
    ],

    /*
    | Local-only fallback when the remote flags API can't be reached (e.g. no
    | network access from a Herd/local dev box). Only ever applied in
    | local/development/codecanyon environments AND only when the API call
    | itself failed — staging and production always defer to the real remote
    | service, even on an outage, so a flag being "on" here never leaks into
    | a real environment. Flags not listed still default to off, same as before.
    */
    'local_defaults' => [
        'crm.meeting-attendance-confirmation' => true,
        'crm.mobile-responsive-layout' => true,
        'crm.email' => true,
        'crm.sally-insights-tab' => true,
        'crm.lead-view-redesign' => true,
        'crm.softphone' => true,
    ],

    /*
    | Force-enable specific flags in local-ish environments regardless of what
    | the remote flags service returns. Used for flags under active development
    | that may not be registered in the remote service yet. Never applies
    | outside local/development/codecanyon environments.
    */
    'local_overrides' => [
        'crm.sally-insights-tab' => true,
        'callbridge.integrations' => true,
        'crm.agent-workspace' => true,
        'softphone.voicemail' => true,
        'crm.softphone' => true,
        'crm.automation-v2' => true,
        'crm.deal-view-redesign' => true,
        'crm.whats-new' => true,
        'crm.whats-new-banner' => true,
        'crm.leads-table-v2' => true,
        'crm.deals-table-v2' => true,
        'crm.tasks-table-v2' => true,
        'crm.properties-table-v2' => true,
        'crm.agents-table-v2' => true,
        'crm.offers-table-v2' => true,
        'crm.developers-table-v2' => true,
        'crm.requests-table-v2' => true,
        'crm.crm-events-table-v2' => true,
        'crm.reports-table-v2' => true,
        'crm.tab-tables-v2' => true,
        'crm.mlm-tables-v2' => true,
    ],
];
