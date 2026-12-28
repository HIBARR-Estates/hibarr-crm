# Hibarr Worksuite CRM - Changelog

All notable changes to the Hibarr Worksuite CRM codebase will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed
- **"You" for your own name in the v2 tables.** When the agent or owner is the logged-in user, the Leads owner column, the Deals agent, the Tasks assignees and assigner, and the saved summaries author read "You" instead of the name. Only with `crm.leads-table-v2`, `crm.deals-table-v2`, `crm.tasks-table-v2` or `crm.reports-table-v2` on.

### Added
- **Softphone: minimise the live call (HIB-2217).** The active call popup gets a minimise button that turns it into a slim bar (name, call state or timer, mute, end; a second call still shows its answer and decline choices above it). The last-used view is kept in the browser (`localStorage` `softphone.dock.minimized`) and applies to the next call; a ringing incoming call always opens in full. The agent workspace keeps its own call card. What's New entry `softphone-call-bar` (`2026_12_28_160000`) in en/de/tr/ru. `I18N_DICT_VERSION` 239.
- **Qualification answers into deals (HIB-2191, flag `crm.qualification-deal-mapping`, off by default).** The qualification script field mapping page gets a **Deal fields** tab: rules per script for one, several or all pipelines, each saving when the call ends (all open, unlocked deals of the lead that a rule covers), when a deal is created, or both. A pipeline's own rule beats "All pipelines", even while it is off. Existing values are kept unless the row says replace; hidden fields, locked deals and answers that do not fit the field type are skipped with a reason. A call is saved to a deal automatically once (`qualification_deal_writes`); **Save to deals** on a finished call saves it again to the open deals the agent picks, with a preview and an option to replace existing values (`lead-qualifications/{id}/deal-push`). The call on the lead's Qualification tab shows what was saved to deals and what waits for a new one (`GET lead-qualifications/{id}/deal-save`). New deals are filled from the deal form, the deal API (`DealCreationService`), gathering and communication activities; imports and the public form are not. Deal value, products and packages are not mappable.
- **What's New entry** `qualification-deal-mapping`, behind `crm.qualification-deal-mapping`, for all staff, with the "Save to deals" steps first, in en/de/tr/ru. `I18N_DICT_VERSION` 237.
- **Automations: run one by hand ("Run now", flag `crm.automation-v2`).** The ⋮ menu of an automation and its detail page get **Run now**: pick a lead (lead automations) or deal (deal automations) and the automation runs once for it immediately (`POST deal-automations/{id}/manual-run`, `DealAutomationService::runManual()`). Only the trigger is skipped: the automation must be active, the deal in its pipeline and not locked or paid, its conditions must hold, a configured wait is honoured (queued), and a double click is deduplicated. The run lands in Run history like any other. New **Manual** trigger (`manual`, both subject types) for automations that should only ever run on demand. What's New entry `automation-manual-run`; `I18N_DICT_VERSION` 222.
- **Automations list: stable order and accurate run counts.** The list (server and client, `DealAutomation::scopeListOrder()` / `adapters/automationSort.ts`) is always highest priority first (the order they run in), then name, then id, however a create, edit or toggle patched it. The Runs column counted one per log row, so a three-step automation read as three runs; it now counts executions (`DealAutomationLog::runStats()`, distinct `run_id`) like the detail page and Overview, and updates after a manual run.
- **What's New banner (flag `crm.whats-new-banner`, needs `crm.whats-new`, off by default).** A slim, flush navy strip (full width, no margins or rounded corners) at the very top of every page, above the page's own top bar (classic layout and agent workspace; darker navy with a line below on the agent workspace) announces the newest What's New entry that is new for the user, with a **See what's new** button that opens What's New with that entry's details open, and a close button that hides it for good. Closing is not reading: the entry stays new in the sidebar count and on the page. One banner at a time (a newer release replaces it; "+N more new" when several are new), hidden on the What's New page and while a guided tour runs, shorter on tablets, stacked with a full-width button on phones. Dismissal is saved per user in `user_feature_announcements.banner_dismissed_at` through `POST whats-new/{slug}/banner-dismissed`; the entry comes from `WhatsNewService::banner()` inside the cached summary (`banner` in the shared `whatsNew` prop). Component `Components/WhatsNew/WhatsNewBanner.tsx`, mounted in `DashboardLayout` and `AgentWorkspaceLayout`. What's New entry `whats-new-banner` (`2026_12_19_090100`), copy in en/de/tr/ru. `I18N_DICT_VERSION` 221.
- **Contact rhythm moves to the top of the lead sidebar, with a real loading state (flag `crm.lead-last-contacted`).** The card now sits under the quick actions in the right-hand sidebar (under them at the top of the main column on narrow screens) instead of under the AI summary. While it loads, the frame, title, start/end labels and legend show and only the age, the count and the 30 day cells are skeletons (the old blank grey box is gone). The sidebar scrolls on its own when it is taller than the window.
- **Zoom meetings created from the CRM (HIB-2168, needs `integrations.zoho-calendar-sync` and OL `ol.zoom-crm-meeting-sync`).** Behind the CRM flag `crm.zoom-meeting-sync` (with `integrations.zoho-calendar-sync`); off, a Zoom meeting needs a pasted link as before. The Zoom link is optional only when the host has Zoom connected (OL `GET /crm/events/integrations/{crmUserId}`, which lists the person's connection to every platform); the form then shows a note that the meeting is created in their Zoom account and added to their Zoho Calendar if set up. Without Zoom connected, the link is required, on the form and on save. Leave the Zoom link empty and OL creates the meeting in the organizer's connected Zoom account (`POST /crm/events/zoom`), invites the guests and the Join link is saved with `meeting_provider = zoom` (new column, `2026_12_18_120000`). A pasted or imported Zoom link keeps the Zoho Calendar flow; with calendar sync off a Zoom link is still required. Cancelling removes the Zoom meeting (`CleanupCancelledZoomMeetingJob`, which waits for a creation still in progress and clears the event uid only after OL confirms). What's New entry `zoom-meetings-from-crm` (`2026_12_18_120100`) in en/de/tr/ru. `I18N_DICT_VERSION` 221.
- **Lead page: your own leads show "You".** The Lead owner chip in the lead header reads "You" instead of your name when you are the owner (translated in en/de/tr/ru). The tables are handled separately. `I18N_DICT_VERSION` 220.
- **Last contacted: hover a day to see what happened (flag `crm.lead-last-contacted`).** Hovering a day in the rhythm card or the Leads list strip opens a popover with that day's calls (answered or not), emails, WhatsApp messages and meetings, each with its time and whether we reached out or they did. Only time, channel and outcome, never content; loaded on first hover through `GET lead-contact/{id}/last-contact/{date}` (`LeadLastContactService::dayEvents`, same sources and visibility as the cells). `I18N_DICT_VERSION` 219.
- **Last contacted counts email (flag `crm.lead-last-contacted`).** Emails sent from or received in the CRM Email module now count as contact on the lead page rhythm card and the Leads list column, read from the mail linked to the lead and its deals (only time and direction, never subject or body; copies still in review do not count). Needs the Email module for the viewer (`crm.email` and pilot). Contact is now shown to everyone who can open the lead, including calls, emails and meetings logged on its deals (time, direction and channel only), no longer limited by the viewer's deal access. No `email_sent` CRM event is written on send, on purpose: it would also end first-contact SLA clocks and fire automations.
- **MLM tables v2 (flag `crm.mlm-tables-v2`, off by default).** Admin: commission ledger (7 columns to 5), agent metrics, cycles (and enrolments), levels (with a menu for Rules, Edit and Delete), level rules, level history and top agents on the dashboard. Agent: My commissions (7 to 5), My deals (6 to 5), My network deals (5 to 4) and invitations (5 to 3), and level history (4 to 3). No sideways scroll, shared header and flat style, old tables unchanged while the flag is off.
- **Deal, lead and agent tab tables v2 (flag `crm.tab-tables-v2`, off by default).** Deal Follow-ups (6 columns to 3), Proposals (6 to 4), History (3 to 2), GDPR (4 to 2), Recommendations (9 to 4 plus the Add button, rank badge, match bar, first factor plus +N), Offers (4 to 2); lead Follow-ups (6 to 4) and Deals (6 to 4); agent Deals (5 to 4). No sideways scroll, shared header and flat style, old tables unchanged while the flag is off.
- **Requests v2 fix.** The property title in the request queues is plain text (no link to `/account/properties/undefined`) when the property is missing.
- **What's New entry** `tab-tables-v2` (`2026_12_17_180000`), behind `crm.tab-tables-v2`, in en/de/tr/ru. `I18N_DICT_VERSION` 210.
- **Request queues v2 table (flag `crm.requests-table-v2`, off by default).** Availability, edit access and publish requests: seven columns become four plus the action buttons (shared `REQUEST_TABLE_COLUMNS_V2`). The agents share one cell (requesting → responsible, or agent and reviewer for publish), status and date share one, Approve and Deny/Reject stay buttons on answerable rows, View details moves into the ⋮ menu.
- **CRM events v2 table (flag `crm.crm-events-table-v2`, off by default).** Nine columns become five: the event reads with its message, Origin with Source, Direction with Status, User with the record it touched; sorting by Occurred is kept.
- **Saved summaries and project locations v2 tables (flag `crm.reports-table-v2`, off by default).** Saved AI summaries: five columns become three plus the menu. Project locations: seven become three plus the menu, Country keeps its own column and the attraction, infrastructure and airport counts sit under the location name.
- **What's New entries** `requests-table-v2`, `crm-events-table-v2` and `reports-table-v2` (`2026_12_17_170000`, `170100`, `170200`), behind their flags, in en/de/tr/ru. `I18N_DICT_VERSION` 209.
- **Offers list v2 table (flag `crm.offers-table-v2`, off by default).** Nine columns become five plus the menu: **Offer** (developer under the name), **Type** (with value and cap), **Usage** (unit types and applications), **Date range**, **Active** (switch). View, edit and delete move into the ⋮ menu. Old table unchanged while the flag is off.
- **Developers area v2 tables (flag `crm.developers-table-v2`, off by default).** The Construction Projects list on Properties (eight columns become four plus the menu), a developer's projects table (five become four) and its offers table (five become three) fit a 1,132 px screen with no sideways scroll. Not covered yet: the project price list and the asset library.
- **What's New entries** `offers-table-v2` and `developers-table-v2` (`2026_12_17_160000`, `2026_12_17_160100`), behind their flags, in en/de/tr/ru. `I18N_DICT_VERSION` 208.
- **Properties list v2 table (flag `crm.properties-table-v2`, off by default; list view only, the grid is unchanged).** Ten columns become six plus the menu, so the list fits a 1,132 px screen with no sideways scroll: **Property** (title over two lines, reference, project or unit-type badge, completeness dot), **Type with Sale type**, **Location**, **Price** (right-aligned), **Status with Visibility**, **Created**. Unit-type rows keep their View link. The price text is now shared (`formatPropertyPrice`). Old table unchanged while the flag is off.
- **Agents list v2 table (flag `crm.agents-table-v2`, off by default).** Seven columns become five plus the menu: the agent's email and phone join the name, the category uses the first-tag and +N pattern, Deals is right-aligned. Old table unchanged while the flag is off.
- **What's New entries** `properties-table-v2` and `agents-table-v2` (`2026_12_17_150000`, `2026_12_17_150100`), behind their flags, in en/de/tr/ru. `I18N_DICT_VERSION` 207.
- **Tasks list v2 table (flag `crm.tasks-table-v2`, off by default; classic list view only).** Seven columns become four plus the menu, so the list fits a 1,132 px screen with no sideways scroll: **Task** (title over two lines, priority, labels with a +N button, lead or deal), **Status** (the coloured inline dropdown, saves in place with an Undo toast), **Due with Created**, **Assignees with Assigner**. The assignees change from the row (new shared `RowPeopleEdit`: pencil, search, tick boxes, Cancel/Done, Undo toast) through the new narrow endpoint `POST tasks/{id}/assignees` (`tasks.assignees`, `TaskController@updateAssignees`, same `canEditTask` check as reschedule; `TaskService::syncAssignees` writes the activity log, notification and reminder sync, a task keeps at least one assignee). Rows update from the answers (`useTaskRowChanges`), no `router.reload`. The pencil only shows to people who may edit the task. The ⋮ menu and edit/delete permission checks are shared with the old table (`taskActionItems`, `canEditTaskRow`). Old table unchanged while the flag is off.
- **Row edit review fixes (#1595 / #1596 review).** `RowAgentEdit` allows one save at a time (a second pick or an Undo click during a save is ignored) and the popover can be closed while saving. `TaskService::syncAssignees` writes the pivot and the activity entry in one transaction and reloads `users` before notifying. The v2 Tasks list disables the status dropdown without `change_status`, and prefers the server's per-row `access` (crm.record-access-ui) for the pencil and ⋮ items.
- **What's New entry** `tasks-table-v2` (`2026_12_17_140000`), behind `crm.tasks-table-v2`, three guide steps in en/de/tr/ru. `I18N_DICT_VERSION` 206.
- **Deals list v2 table (flag `crm.deals-table-v2`, off by default).** Eight columns become five plus the menu, so the list fits a 1,132 px screen with no sideways scroll: **Deal** (name over two lines, contact with company, phone, email on hover), **Stage with Source**, **Value** (right-aligned), **Agent with Watchers**, **Updated with Created**. The agent is plain text with a pencil (new shared `RowAgentEdit`, `AgentPicker` now ticks the current agent): pick an agent or Unassigned, it saves through `deals.change_agent`, the row updates in place (`useDealRowAgent`, no `router.reload`) and an Undo toast appears (shared `showUndoToast`). The pencil only shows to people who may edit the deal, never on locked or commission-locked deals. The deals list query also eager-loads `dealWatchers` (one extra query per page). Shared `.dr-table-v2` CSS carries the header recipe for later tables. Old table unchanged while the flag is off.
- **What's New entry** `deals-table-v2` (`2026_12_17_130000`), behind `crm.deals-table-v2`, three guide steps in en/de/tr/ru. `I18N_DICT_VERSION` 205.
- **Leads list v2 table (flag `crm.leads-table-v2`, off by default).** Eleven columns become six so the list fits a 1,132 px screen with no sideways scroll: **Lead** (name wrapping to two lines, temperature beside it, email above phone, "Available now" under it when on), **Next step** (title, due time, and the time-to-contact clock with its Call button as a third line), **Category · Source** (first category plus a "+N" popover, source underneath, both sortable), **Status** (inline select), **Owner** (folds under Status below 1,024 px) and the ⋮ menu. Created moves to the hover title and a sort control beside Lead. With `crm.lead-last-contacted` on, a **Last contacted** column shows the 14-day rhythm strip with its age chip (`ContactRhythmStrip`, data from the deferred `lastContacts` prop, requested again with `leads` on every reload that changes the rows). Fixed table layout with percentage widths; no `scroll.x`. New shared pieces in `Components/Redesign/table/` (`tableCells`, `TagOverflow`, `RowEditButton` + `.dr-row-edit`); columns in `Features/Leads/Columns/v2.tsx`.
- **Table style rule for every future table**: `.claude/briefs/table-style.md`, summarised under "Tables" in `CLAUDE.md` and `AGENTS.md`. New or changed tables follow it and ship behind their own flag.
- **What's New entry** `leads-table-v2` (`2026_12_17_120000`), behind `crm.leads-table-v2`, three guide steps in en/de/tr/ru. `I18N_DICT_VERSION` 204.

### Fixed
- **Lead page: quick actions stay visible on short screens (HIB-2217).** The quick actions card was squashed when the window was too short; it now keeps its height. With `crm.lead-last-contacted` on and a window at least 961px wide, every sidebar card keeps its height and the sidebar scrolls.
- **Frontend API settings are read at runtime (HIB-2215).** The Docker/Vite image is built without an `.env`, so calls from the browser to the OL API (qualification templates, file uploads, agent invitations, flight itinerary scan, consultation booking) had no API key and AI descriptions were off. Laravel now prints the `MIX_*` browser settings into the page for logged-in users (`App\Support\BrowserApiConfig`, `config/services.php` `browser_api`); build-time values stay as the fallback. These values are visible to any logged-in user, so they must not reuse the server's `OL_API_KEY`.
- **Deal API pushes no longer blank budget range, motivation and message.** `DealCreationService` writes only the fields the request contains.
- **Deal forms: the lead box finds every lead you can see (HIB-2190).** Creating or editing a deal loaded 100 leads and typing only filtered those by name. The box still opens on a short first batch, but typing now searches on the server by name, email, phone or company (new shared `Components/LeadSearchSelect.tsx`). The edit form shows the deal's current lead by name even when it is not in the list. `LeadService::getDropdownLeads()` (form-data batch) now follows the `view_lead` permission; it listed every lead in the company. Changing the lead in the edit form now saves (`DealController::update()` ignored it), and is refused before anything is written when the user cannot see the new lead. What's New entry `deal-lead-search`. `I18N_DICT_VERSION` 231.
- **Large bulk actions run in batches (HIB-2188).** Bulk update and delete on leads, deals and tasks, the Tasks bar's status and reassign actions, property delete, and agent role change and delete go out in requests of 50 (`useBulkRunner`), one after the other, with a progress count; the page must stay open. For leads, deals and tasks the records are fixed first (`resolve_ids`), and a run sends one relationship manager notice, or one completion email for the task and deal actions that send one (`BulkRunBuffer`; `finish_bulk_run` when it stops early, and the email then says so). Task reassign and the deal bulk update send no email, as before. Finished batches stay saved if a later one fails. `I18N_DICT_VERSION` 230.
- **Tasks "all matching" bulk actions use the filters on screen.** The new status or priority no longer replaces the list filter of the same name when the tasks are chosen, and the default quick filter is respected.
- **Relationship manager notifications are sent again.** `LeadRelationshipManagerAssigned` called a missing `resolveCompany()`, so they always failed.
- **Last contacted (`crm.lead-last-contacted`): review fixes.** Shared CRM event types (company_id NULL) are no longer dropped by the company scope, which would have shown every lead as "Never contacted"; the lead's deals only count when the viewer may see them (`view_deals`, same rule as the Deals tab); the lead-page card re-fetches `lastContact` when the tab regains focus and after the email composer closes; the card's "N touches" label is now "N days with contact" (it counted days); finished status-strip steps use the status colour for their label so the text meets 4.5:1 contrast on the pale tint. Sent emails are still not recorded as events, so email-only leads show no contact (open question). `I18N_DICT_VERSION` 205.
- **Leads list v2 table follow-ups (review of #1589, flag `crm.leads-table-v2`).** The Actions header no longer shows its text in the narrow menu column (visually hidden instead of `font-size: 0`, which the table header rule overrode). The first category tag is now the lead's primary category, the one the Category sort orders by. The status dropdown saves in place with an Undo toast and no `router.reload()` (`LeadStatusCellV2`; the legacy cell is unchanged). The Last contacted fallback fetch now retries up to three times per set of rows and re-checks after each response, so an older response or a failed request cannot leave rows at the loading placeholder.
- **Leads list: "Time to contact" no longer needs a page refresh.** Paging, sorting, search, filters, scope pills and the refresh button reload only `leads`, so the deferred `contactSlas` prop kept the first page's clocks and new rows showed none until a full reload. The list now fetches the clocks for its current rows in the background from `GET lead-contact/contact-slas?ids[]=` (`LeadContactController@contactSlas`: at most 200 ids, only leads the viewer may list) through `useLeadContactSlas`, and shows the column's loading state until they arrive. The rows still paint first, and the leads query isn't run a second time.
- **Automation step names are translated.** The step type dropdown, the automations list and the automation detail view showed step names ("Send email", "Send Nova message", …) in English in every language, because they went through `td()` without `source: "en"`. They now come from `app.automation.actionTypes.*` in en/de/tr/ru via `actionTypeName()`, and the one-line description under each builder step from `app.automation.actionTypeDescriptions.*` via `actionTypeDescription()` (`shared.ts`). `I18N_DICT_VERSION` 191.
- **Automations: "Send Nova message" steps could not be saved (HIB-2089 follow-up).** `send_nova_message` was missing from `AutomationFieldCatalog::ACTION_FIELDS` and `config/actionFields.ts`, so its title, content and recipients were stripped before validation. Also: a message of `"0"` is no longer treated as empty (`renderPlainTemplateText()`); a later step in the same run now uses the new lead owner after `set_field_value` changes it; switching a step to Nova clears user/email values whose recipient box was unchecked; merge-tag inserts can't push the title or message past 255 / 5000 characters. Nova composer copy is now in de/tr/ru (`I18N_DICT_VERSION` 189). The Nova title and message limits count code points, like the server.
- **Automations: saving a step list with a "Meta conversion" (or any other) step failed with no reason.** The builder keeps every field a step has ever had — a new step starts with `assign_strategy = specific_user` and no user — so the cross-field rule `assign_user_id required_if assign_strategy,specific_user` fired on steps that have nothing to do with assigning, and `Handler::invalidJson` only returned "The given data was invalid.". Actions are now reduced to the fields their type owns (`AutomationFieldCatalog::ACTION_FIELDS` / `normalizeAction()`) both in the builder (`config/actionFields.ts`) and in `DealAutomationController::validateAutomationRequest()` before validation. A stage-move step's "forward only" off is no longer saved as on (`isset()` on a JSON `false`).
- **Automation save errors are actionable.** Every rejection names its step and what to do (`validation.automation.*`, en/de/tr/ru, `:position` = step number) and the toast lists all of them (`adapters/automationErrors.ts`, `useAutomationMutations`) instead of the generic message.

### Added
- **Lead page: "Last contacted" (flag `crm.lead-last-contacted`).** A 30-day contact rhythm card under the AI summary (age text, touches, one block per day: navy = we reached out, blue = they replied) and a shared `ContactRhythmStrip` (`Components/Redesign`) for the Leads list's 14-day strip + age chip. Computed live from `crm_events` by `LeadLastContactService` (no migration, no backfill): calls, WhatsApp messages and emails on the lead or its deals; notes, tasks, follow-ups, status edits and system events never count. Unanswered calls count as a try (they move "we reached out", not the reply clock). Deferred props `lastContact` (lead page) and `lastContacts` (Leads list). What's New entry `lead-last-contacted`.
- **Lead page: status strip and next best step (flag `crm.lead-status-strip`).** The status dropdown in the title becomes a horizontal strip (New, Contacted, Qualifying, Qualified, Converted; the other statuses under "Other"), coloured by status, and the lifecycle banner becomes one "next best step" bar (Start/Resume qualification, Create deal, Open deal, Reactivate…) wired to the same handlers. What's New entry `lead-status-strip`. New tokens `PINK_MID`, `ORANGE_MID`, `PURPLE_MID`; `I18N_DICT_VERSION` 204.
- **What's New entry** `automation-nova-message` (`2026_12_12_150000`) for the Send Nova message automation step, behind `crm.automation-v2`, staff with `manage_company_setting`, five guide steps in en/de/tr/ru.
- **Automation categories**: free-text `deal_automations.category` (migration `2026_12_05_000001`), set in the builder next to Priority (existing categories are suggested) and used as a filter row under Active / Paused in the automations list.
- **Automations table is paginated** (shared `Pagination` primitive, 15 per page by default) and **every screen has its own URL** under `/account/settings/automation` (`/automations`, `/automations/page/2`, `/automations/new`, `/automations/12`, `/automations/12/edit`, `/templates[/new|/5/edit]`, `/meta-events`, `/pools`, `/run-history`) instead of `?screen=`. Old `?screen=` links are rewritten on load. Screen changes stay client-side (`history.replaceState`).
- **Lead "Set field value" step** offers 21 lead fields instead of 4 (status, temperature, primary category, **Add Lead Categories** and **Set Lead Categories** — multi-select, since a lead has many categories in `lead_lead_category`; setting the primary category now also adds it to that list — source, origin, owner, referring agent, contact type, salutation, gender, age range, occupation, company, website, city, state, postal code, address, note). Enum- and lookup-backed fields are picked from dropdowns by name — no ids — and the server rejects a value that is not in the list (`DealAutomationController::validateLeadSetFieldActions()`).
- **What's New entry** `automation-categories-pages-errors` (`2026_12_05_000002`), behind `crm.automation-v2`, three guide steps in en/de/tr/ru. `I18N_DICT_VERSION` 184.

- **Softphone call audio is admin-set (HIB-2101).** Mic profile, gain, RNNoise, echo/noise/auto-gain constraints and the codec order now live in `softphone_audio_configs` (migration `2026_12_11_000001`; one row for all lines, one optional row per line, only overridden keys stored) and are merged defaults <- all lines <- line by `SoftphoneAudioSettings::resolve()` (one query, never cached). `GET telephony/softphone/devices/{id}/audio-config` (`no-store`) is fetched per call, outbound in parallel with the capacity reservation and inbound on accept; failures fall back to `DEFAULT_AUDIO_CONFIG` (`lib/softphone/audioConfig.ts`, mirrors `SoftphoneAudioSettings::DEFAULTS`). Call managers edit it on the new **Settings, Call Bridge, Audio** tab (`audio-configs` endpoints), with a test recording (`useAudioTestRecording`, shared with the mic diagnostics) that runs the on-screen values. The agent-side gain/profile/RNNoise controls and their `softphone.mic_*` / `softphone.rnnoise_enabled` localStorage keys are removed (cleared once on load); only `softphone.input_device_id` stays local.
- **What's New entry** `call-audio-settings` (`2026_12_11_092255`), behind `crm.softphone` and `manage_calls`, three guide steps in en/de/tr/ru. `I18N_DICT_VERSION` 186.
### Changed
- **Settings hub and Employees page link back to the old pages.** The settings hub (`/account/settings/overview`, only for staff with `manage_company_setting`) has an "Old settings page" link to `settings.index`, and the Employees page has an "Old employees page" link to `employees.index`. They are plain links (a full page load) because the old pages are Blade. Strings are in `app.settingsHub.oldSettings` and `app.impersonation.oldEmployees` (en/de/tr/ru), `I18N_DICT_VERSION` 201. No What's New entry: it is a transitional navigation link, not a feature.
- **What's New page**: the Guided tours list has a maximum height and scrolls instead of growing the panel. "New for you" shows 6 cards and "Earlier" 10 rows at a time, each with a "Show more" button; filters and search still cover every entry and reset to the first page. `I18N_DICT_VERSION` 176.

### Added
- **Lead financial assessments** (feature flag `crm.lead-financial-assessments`, off by default; guide: `docs/LEAD_FINANCIAL_ASSESSMENTS.md`): dated, append-only snapshots of a lead's income, assets, funding and commitments, with admin-configurable kinds and types, a Financials tab and Overview card on the lead page, fiat (ECB) and crypto (CoinGecko / CoinMarketCap, keys in `COINGECKO_API_KEY` / `COINMARKETCAP_API_KEY`) conversion with rates frozen at finalise, and a read model per lead. Finalising and verifying are always manual; the API, imports and qualification only write drafts.
  - **API and mappings**: assessment fields in the `GET api/lead-fields` catalog and writable through `lead_fields`; qualification mappings and custom-field "map & migrate" can target assessment lines; read API `GET api/v1/leads/{id}/financial-assessments[/current|/{id}]` with its own token scopes.
  - **Automations** (`crm.automation-v2`): condition-only `lead_financial_*` fields (a lead never assessed matches no amount comparison), and triggers "Financial Assessment Finalised", "Verified" and "Stale" (daily `financial-assessments:process-stale`, once per assessment).
  - **Leads list**: filters, an "Available now" column and sort, and export columns, for people who hold the new permission.
  - **Permissions**: `view_lead_financials`, `edit_lead_financials`, `finalise_lead_financials` (Role Permissions > Leads), checked on top of the lead permissions. Existing access is carried over: whoever can view leads can view financials, and whoever can edit leads can edit and finalise them (company admins get all three); new employee roles start the same way. Custom-field migration only ever creates drafts.
  - **Merge, erasure and timeline**: assessments follow the surviving lead on merge; deleting a lead erases them; finalise, verify and override appear on the timeline without figures.
  - **What's New entry** (`2026_12_03_100100_announce_lead_financial_assessments`): shown only with the feature flag on and to people who hold `view_lead_financials`; copy in all four locales, six guide steps, no guided tour yet. `I18N_DICT_VERSION` is 179.
- **What's New entries for agent teams and relationship managers** (`2026_12_02_000003_announce_agent_teams_and_relationship_managers`): two entries with how-to guides in en/de/tr/ru. `agent-teams` (category Settings, `crm.agent-teams`, needs `manage_agent_teams`, opens `/agent-teams-settings`) and `lead-relationship-managers` (category Leads, `crm.lead-relationship-managers`, needs `manage_lead_relationship_managers`). Both publish when the migration runs; neither has a guided tour or sidebar badge. `I18N_DICT_VERSION` 175.
- **What's New** (`crm.whats-new`, off until enabled):
  - **Where users find it:** at the bottom of the sidebar, with a pulsing count of features the user hasn't opened yet, and beside the bell in the agent workspace.
  - **The page** (`/account/whats-new`): "New for you" at the top, with the highlighted feature as a large card, then "Earlier" grouped by month. Filter by area of the CRM or search. A "Guided tours" panel starts or replays any tour in the CRM.
  - **Each feature** opens a modal with what it is, numbered how-to steps and **Start guided tour**. The open feature is in the URL (`?entry=`), so it can be linked to.
  - **Starting a tour** visits its page with `?tour=<tourId>`, which `useProductTour` now honours even for a tour already seen. Deal and lead page tours open the user's most recently updated deal or lead they can view.
  - **Per-user tracking:** a feature is new for 14 days after release (each entry can change this) unless it shipped before the user's account existed. It stops being new once opened, once its tour is started from What's New, or if the tour was already finished.
  - **Nav "New" badges:** sidebar items an entry names show "New" until a set date in the company's timezone, for everyone. The What's New item's own badge runs two weeks from release.
  - **Who sees an entry:** each can be limited by feature flag, permission (a missing permission counts as no access) and audience (staff / partner / all).
  - **Storage:** new tables `feature_announcements` and `user_feature_announcements`. Entries are written only by migrations via `FeatureAnnouncements::upsert()`. Copy is in the new `resources/lang/*/whats_new.php` (added to the i18n bundle; `I18N_DICT_VERSION` 168). Every tour is listed in `ProductTour/tour-registry.json`.
  - **Backfill:** a migration adds What's New itself (new for everyone) and the nine shipped tours, dated when they shipped.
  - **For agents and developers:** `php artisan make:whats-new` scaffolds an entry. The rule is in AGENTS.md / CLAUDE.md, with the skill in `.claude/skills/whats-new-entry`.
  - **Sidebar fixes:** a badge count of 0 no longer renders "0"; menu items are no longer nested links (groups are buttons, children sit beside them); the menu is no longer mutated while rendering; Cmd/Ctrl-click opens a menu link in a new tab.
- **Native lead fields can be written through the contact API, and listed live** (`GET /lead-fields`, `lead_fields` on `POST /contact/create`): the lead fields the website capture flow can fill are no longer a fixed list. `LeadFieldCatalog` reads the `leads` table itself (`SHOW COLUMNS`; Doctrine is avoided because it throws on the table's `enum` columns), so a column added by a future migration is offered with no code change. System and identity columns (ids and every `*_id` / `*_by`, hash, client email, timestamps, owner, follow-up and the like) are never offered; only plain types are (text, long text, whole number, number, yes/no, date, enum), and enum values come from the model cast or the database. `lead_fields` takes `{ "<column>": value }` or `{ "<column>": { "value": ..., "mode": "fill|overwrite|append" } }`: `fill` (default) writes only when the lead has no value, `overwrite` replaces a different value, `append` (long-text columns only) adds the value on a new line once and never repeats it. Anything the catalog does not offer, a mode the field does not support, or a value of the wrong type or too long is skipped, logged and returned in `skipped_lead_fields`; it never fails contact creation, so a mapping that has gone stale on the backend side is harmless. Changes appear on the lead timeline like other API writes. The catalog is cached for 5 minutes. Sent by hibarr-backend from the backoffice CRM Lookups "Lead field" mappings (today the available-liquidity answer from `/capture/services`).
- **Lead summary prompt brought in line with the live config** (`lead-summary-agent-prompt.md`): reads only what is on file and never treats the lead type, source or campaign as intent; knows HIBARR's North Cyprus offerings and packages (from hibarr.de) so it names banking, company formation, residency and asset-protection enquiries correctly without assuming them; names the lead in the header only; a second worked example (a non-property enquiry); the rich example no longer teaches "ready to buy" or an invented cause. The CRM sends the same input as before, so nothing changes until the prompt on the AI config is updated (`PATCH /v1/ai/configs/lead-summary` or the backoffice). See "What changed after v2" in the prompt file.
- **Lead AI summary now summarises what we know about the lead**: the summary used to report record health (contactability, profile completeness, qualification status), which the page already shows. It now reads the qualification-call answers (question + answer), the lead's custom fields, full notes (600 characters, was 200), the initial message and the buying intent captured on linked deals, and returns a written summary instead of chips and bullets: a one-sentence takeaway shown large, a 3–4 sentence paragraph (new `summary` key) with key facts highlighted blue and the one open item amber, and a row of icon + value facts (new `facts` key). Regenerate moves into the card's header row. New components `EntityAiSummaryProse` and `EntityAiSummaryFacts`; new `pages.entity_summary` lang keys (`regenerate`, `facts_label`, `fact_kind.*`). Older stored lead summaries and deal summaries still render as chips and bullets. The prompt (`lead-summary-agent-prompt.md`, now `v2`) and the input it describes are kept in step by a test. Stored summaries show as out of date until refreshed.
- **Lead summary runs a saved AI config instead of sending its own prompt**: it now calls `POST /ai/execute/lead-summary` (the slug is `AI_LEAD_SUMMARY_SLUG`, default `lead-summary`) with only the lead data. The prompt, provider, model and token limit are on that config in the AI service (hibarr-backend seeder `20261104000001-seed-lead-summary-ai-config`) and change with a `PATCH` rather than a CRM deploy. **Run the backend seeder before releasing this**, or lead summaries get a 404 and show the fallback. New `EntitySummaryAgentInterface::executeAgentBySlug()`; `prompt_version` now records the slug. Deal summaries are unchanged. The AI service no longer records which CRM user asked for a lead summary (the slug route has no user field).
- **Lead AI summary names the lead without the model ever knowing the name**: the model writes replacement tokens (`{{lead_first_name}}`, `{{lead_full_name}}`) and the card fills in the real name when it renders, in the takeaway, paragraph, facts, next step and collapsed header. Substitution happens after translation, so the name is not sent to the translation service, and the stored summary holds tokens, not the name. A lead with no name shows "the lead"; unknown tokens are deleted server-side (`LeadSummaryTokens`). `LeadSummaryTokensTest` keeps the prompt, the server list and the card's list in step. Both lead pages now pass `lead.client_name` to the card (new `leadName` prop).
- **Lead summary generates itself on page load, only when needed**: opening a lead with no summary, or one marked out of date (the lead changed since it was written), generates one automatically. A summary that is current is never regenerated automatically, however old it is, and neither is a current fallback summary. The page asks with `POST …/ai-summary/regenerate` `if_needed=1`, and the server checks again under the generation lock, so two tabs opening the same lead produce one generation. It runs once per lead per page load: a failed attempt shows the error with Retry rather than retrying, a lookup that fails (so what is stored is unknown) generates nothing, and a "busy" or rate-limited answer is silent. Deal summaries stay manual. **Expect a burst of generations after release**: the input hash changed with the new summary payload, so each lead with an older summary counts as out of date the first time it is opened.
- **The lead workspace keeps its gap below the AI summary when the quick-stats strip is hidden**: the strip's own margin was the only space between them; the summary wrapper now owns it.
- **Lead AI summary header and text width**: the takeaway and paragraph use the full width of the card; the risk badge is gone from the lead summary header; the generated time is part of the label ("AI LEAD SUMMARY · 2 minutes ago"); the confidence badge, Regenerate and the accordion arrow sit on the right with the arrow furthest right, as the keyboard-accessible toggle. New `pages.entity_summary` keys `confidence_badge`, `expand_summary`, `collapse_summary` (eng/de/tr/ru); `I18N_DICT_VERSION` is 49.
- **No personal identifiers go to the lead-summary model**: name, email, phone numbers, date of birth, address, company, tracking ids and deal names are no longer sent; free text is redacted (`LeadSummaryRedactor`) and contact channels are reduced to which ones exist.
- **Qualification answers keep a readable snapshot** (`lead_qualification_answers.question_label`, `answer_labels`; new migration): the script text lives in OL and was only ever loaded in the browser, so the CRM could not tell what an answer meant. Written on every save from now on; older answers have no snapshot.
- **Salutation on the deal / contact API**: `POST` deal-create and contact-create now accept an optional `salutation` (a value of the `Salutation` enum: mr, mrs, miss, dr, sir, madam; anything else fails validation). It is applied to a new contact, and to an existing one only when a non-empty valid value is sent, so an empty field never wipes a salutation. Sent by the website consultation forms through the backend.
- **Salutations shown in the lead's own language**: the salutation is still stored as a language-neutral code, but `Salutation::label()` now takes an optional locale and a lead's `client_name_salutation` uses the lead's own language when it has one (so a German lead is "Herr Schmidt" to any staff member); leads with no language keep the viewer's locale as before. Added `mr`/`mrs`/`miss`/`dr`/`sir`/`madam`/`herr`/`frau` to the `de`, `tr` and `ru` `app.php` language files (previously only `eng` had them). The deal/contact API now also reads the single `language` field the website/backend send and uses it to fill an **empty** `languages` list (it never replaces existing languages; an explicit `languages` list wins). Note: the lead's `languages` also drives `LeadLocaleResolver`, i.e. the locale of emails and notifications sent to the lead.
- **Meta Purchase automation**: `deal_payment_received` trigger (fires once per confirmed payment, and — unlike other deal triggers — also for already-paid deals) and an optional "Deal value" source on the `meta_conversion` action (new nullable `deal_automation_actions.meta_event_value_source`; existing actions keep sending their fixed value). Automation v2 only. See `docs/META_EVENT_FUNNEL.md`.
- **Meeting Attended automation trigger** (`meeting_attended`, available for both deal and lead automations — a deal meeting runs the deal automations, a lead-only meeting the lead ones): fires when a meeting's attendance outcome changes into *Attended* (confirmation prompt or the meeting's edit form). Intended for sending the Meta `Contact` conversion via a `meta_conversion` action. Automation v2 only. See `docs/META_EVENT_FUNNEL.md`. The trigger can optionally be limited to selected meeting types (`deal_automations.meeting_type_ids`; empty = all types).
- **Meta Conversions API Integration**: Automatic tracking of deal stage changes as Meta (Facebook) conversion events
  - **MetaConversionTrigger Model**: Configurable model to map pipeline stages to Meta event names
  - **Queued Job Processing**: Background job (`SendMetaConversionEventJob`) for reliable event delivery without blocking deal updates
  - **MetaConversionsService**: Dedicated service class for Meta Conversions API communication
  - **DealObserver Enhancement**: Automatic detection of deal stage changes and trigger lookup
  - **Data Privacy**: SHA256 hashing of user email and phone data before sending to Meta
  - **Detailed Logging**: Comprehensive logging of all Meta API interactions including full request/response payloads
  - **Multi-tenant Support**: Company-scoped triggers ensuring data isolation
  - **Configuration**: Environment-based configuration for Meta Pixel ID and Access Token
  - **Error Handling**: Graceful failure handling - Meta API failures do not block deal updates
  - **Retry Logic**: Automatic retry mechanism with backoff for transient failures
- **External Communications Module**: New module for tracking external communications across multiple channels
  - **Communication Activity Tracking**: Created comprehensive system to track external communications via email, WhatsApp, Instagram, and Telegram
  - **Database Schema**: Added `communication_activities` table with fields for channel type, message content, sender info, timestamp, and metadata
  - **API Integration**: Created RESTful API endpoints for creating and retrieving communication activities
  - **Permission-Based Access**: Implemented access control based on user permissions for deals and leads
  - **Email Notifications**: Automatic email notifications sent to assigned agents when new communications are recorded
  - **DataTable Integration**: Created DataTable for displaying communication activities with filtering and pagination
  - **Model Relationships**: Added relationships between CommunicationActivity and Deal/Lead models
  - **Factory and Seeder**: Created factory for generating test data and seeder for populating sample communications
  - **Web Routes**: Added routes for viewing communication activities in web interface
  - **Validation**: Comprehensive form validation for communication activity creation
  - **Channel Support**: Support for email, WhatsApp, Instagram, and Telegram channels with distinct styling
  - **Metadata Storage**: Flexible JSON metadata storage for platform-specific information
  - **Timestamp Tracking**: Accurate timestamp tracking for communication activities
  - **Sender Information**: Structured sender information storage with name and contact details
- Initial codebase documentation and indexing
- Comprehensive system architecture documentation
- Module and feature inventory
- **Tailwind CSS Integration**: Added Tailwind CSS framework with `tw-` prefix to avoid conflicts with Bootstrap
  - Installed Tailwind CSS v3.4.0 with PostCSS and Autoprefixer
  - Configured Tailwind with custom prefix `tw-` for class isolation
  - Added Tailwind CSS to main layout files (`app.blade.php` and `public.blade.php`)
  - Created test view (`tailwind-test.blade.php`) to demonstrate usage
  - Updated lead contact form with Tailwind classes as example
  - Configured webpack.mix.js to compile Tailwind CSS alongside existing styles
  - Added comprehensive documentation for Tailwind CSS usage in Laravel application
- **Lead Contact Modal Enhancement**: Added custom field categories display in modal header
  - **Custom Field Categories Integration**: Enhanced lead contact create modal with custom field categories
    - Added custom field categories binding in `LeadContactController::create()` method
    - Implemented dynamic category loading for Lead module using `CustomFieldGroup` and `CustomFieldCategory` models
    - Added proper model imports (`CustomFieldGroup`, `CustomFieldCategory`) to controller
    - Enhanced modal header with category buttons using Tailwind inline styles
    - Reduced header padding from `p-5` to `p-4` for better alignment with modal content
    - Added conditional rendering for categories when they exist
    - Implemented responsive button styling with hover and focus states
    - Added `data-category-id` attributes for future JavaScript functionality
  - **General Information Tab**: Added default tab for when no category is selected
    - Added "General Information" tab that appears first and is selected by default
    - Implemented `data-active="true"` attribute for the default tab
    - Added translation key `generalInformation` in English language file
    - Updated tab styling to be more modern with improved visual hierarchy
    - Enhanced button styling with better spacing, shadows, and hover effects
    - Used blue primary color for active state and gray for inactive states
    - Improved button spacing from `space-x-2` to `space-x-1` for tighter layout
    - Added `data-category-id="general"` for the default tab to distinguish from category tabs

### Fixed
- **Meta Conversions Service**: Fixed SSL certificate error, Guzzle HTTP client issues, and API payload structure
  - Fixed missing `new` keyword when instantiating Guzzle Client causing SSL verification options not to be applied
  - Fixed incorrect method call `$response->successful()` (Laravel HTTP facade method) replaced with proper Guzzle status code check
  - Fixed payload structure to match Meta Conversions API requirements - wrapped events in required `data` array
  - Fixed "Invalid parameter" error (code 100, subcode 2804039) by correcting invalid `action_source` value
    - Changed `action_source` from 'crm' (invalid) to 'other' (valid per Meta's API specification)
    - Meta only accepts: website, email, app, phone_call, chat, physical_store, system_generated, business_messaging, other
  - Fixed "Invalid parameter" error by ensuring `currency` field is always present when `value` is included
  - Added required `currency` field to custom_data (defaults to GBP if deal currency not set) - Meta requires this when value is present
  - Added `event_id` field for event deduplication to prevent duplicate event processing
  - Simplified custom data to use trigger-defined value instead of deal value for more flexible conversion tracking
  - Improved event payload structure to follow Meta's official API documentation format
  - Added proper SSL certificate bypass for development environments (note: production should use proper CA certificate bundle)
  - Resolved "cURL error 60: SSL certificate problem: unable to get local issuer certificate" error
- **Meta Conversions API Integration**: Enhanced trigger configuration with custom conversion values
  - **MetaConversionTrigger Model Enhancement**: Added `value` field (decimal 15,2) to allow custom conversion values per trigger
    - Added `value` field to model with default value of 0
    - Updated fillable array to include `value` field
    - Added float casting for `value` field
    - Added default attribute for `value` set to 0
    - Updated validation rules to accept nullable numeric values (min: 0)
    - Created and ran migration to add `value` column to `meta_conversion_triggers` table
    - Updated model PHPDoc annotations to include the new `value` property and `whereValue()` method
  - **SendMetaConversionEventJob**: Updated to accept and pass conversion value parameter
    - Added `value` property to job class
    - Updated constructor to accept optional `value` parameter (defaults to 0)
    - Modified `handle()` method to pass value to MetaConversionsService
    - Enhanced logging to include conversion value in all log entries
  - **MetaConversionsService**: Updated to accept conversion value parameter
    - Modified `sendEvent()` method signature to accept `value` parameter
    - Updated `buildPayload()` to use trigger-defined value instead of deal value
    - Enables flexible conversion tracking with custom values per pipeline stage
  - **DealObserver**: Enhanced to pass trigger value when dispatching conversion events
    - Updated `triggerMetaConversionEvent()` to dispatch job with trigger's value
    - Added value to Meta conversion event log entries for better tracking

### Enhanced
- **Custom Fields Module**: Extended with category management functionality
  - **New Custom Field Categories Feature**: Added comprehensive category management system for custom fields
    - Created `CustomFieldCategory` model with relationships to `CustomFieldGroup` and `CustomField`
    - Added database migrations for `custom_field_categories` table and `custom_field_category_id` column
    - Implemented full CRUD operations for category management with AJAX form submissions
    - Created dedicated categories management view with x-forms components for UI consistency
    - Added dynamic category filtering in custom field creation/editing modals
    - Implemented loading indicators and error handling for better user experience
    - Added multi-tenant company scoping for category data isolation
    - Integrated with existing custom fields workflow seamlessly
  - **Database Schema Updates**:
    - `custom_field_categories` table with fields: `id`, `name`, `custom_field_group_id`, `company_id`, `created_at`, `updated_at`
    - Added `custom_field_category_id` foreign key to `custom_fields` table
    - Proper foreign key constraints and indexes for performance
  - **New Controllers and Routes**:
    - `CustomFieldCategoryController` with full CRUD operations
    - AJAX endpoint for fetching categories by custom field group
    - Resource routes for category management
  - **Enhanced Views and UI**:
    - Categories management page with x-forms components
    - Modal dialogs for add/edit category operations
    - Dynamic category dropdowns in custom field creation/editing
    - Loading states and error handling for better UX
  - **JavaScript Enhancements**:
    - Dynamic category loading based on selected module
    - Select picker refresh and initialization
    - AJAX form submissions with proper error handling
    - Pre-selection of categories in edit mode
  - **Language Support**:
    - Added translations for "Category", "Add Category", "Edit Category" in English
    - Consistent with existing localization patterns
- **Deal Automation Triggers Optimization**: Completely refactored automation trigger system for better performance and maintainability
  - **New DealAutomationTrait**: Created reusable trait to handle all automation trigger logic with improved error handling
  - **Asynchronous Processing**: Added `DealAutomationJob` for background processing of automation triggers to prevent blocking user requests
  - **Code Deduplication**: Eliminated duplicate code between create and update automation methods
  - **Enhanced Error Handling**: Added comprehensive error handling with proper logging and graceful degradation
  - **Performance Improvements**: Added timeout and retry mechanisms for webhook calls with configurable settings
  - **Better Logging**: Improved logging with structured data for easier debugging and monitoring
  - **Configuration Validation**: Added checks for missing webhook URLs to prevent silent failures
  - **HTTP Client Optimization**: Added proper headers, timeouts, and connection settings for reliable webhook delivery

- **Leads Board Pipeline Display**: Enhanced pipeline heading to show current selected pipeline
  - **Dynamic Pipeline Heading**: Updated leads board to display the currently selected pipeline name instead of all pipelines
  - **Controller Enhancement**: Modified `LeadBoardController` to determine and pass current pipeline name to view
  - **View Updates**: Updated `leads/board/index.blade.php` to display selected pipeline name in heading
  - **JavaScript Integration**: Added `updatePipelineHeading()` function to dynamically update heading when pipeline filter changes
  - **User Experience**: Improved clarity by showing specific pipeline name rather than generic "pipelines" text
- **Deals Table Pipeline Display**: Enhanced pipeline heading to show current selected pipeline in the deals table view
  - **Dynamic Pipeline Heading**: Updated deals table view to display the currently selected pipeline name instead of all pipelines
  - **Controller Enhancement**: Modified `DealController` to determine and pass current pipeline name to view
  - **View Updates**: Updated `leads/index.blade.php` to display selected pipeline name in heading
  - **JavaScript Integration**: Added `updatePipelineHeading()` function to dynamically update heading when pipeline filter changes
  - **User Experience**: Improved clarity by showing specific pipeline name rather than generic "pipelines" text

## [Current State - 2024] - Initial Documentation

### Project Overview
- **Application Name**: Hibarr Worksuite CRM
- **Framework**: Laravel 10.x (PHP 8.1+)
- **Type**: Multi-tenant SaaS CRM system
- **Architecture**: MVC with modular design
- **Database**: MySQL with multi-tenant support

### Technology Stack
- **Backend**: Laravel 10.x, PHP 8.1+
- **Frontend**: Blade templates, SCSS/CSS, jQuery, Bootstrap
- **Database**: MySQL with multi-tenant architecture
- **Authentication**: Laravel Fortify, Multi-factor authentication
- **Payment Processing**: Stripe, PayPal, Razorpay, Mollie, Authorize.net, PayFast, PayStack
- **Real-time**: Pusher, OneSignal for notifications
- **File Storage**: Local and AWS S3
- **API**: REST API with Laravel Sanctum
- **Queue System**: Laravel Jobs for background processing
- **Caching**: Laravel Cache with Redis support
- **Internationalization**: Multi-language support with 98+ languages

### Core System Architecture

#### Multi-Tenancy
- Company-based data isolation
- Shared infrastructure with tenant separation
- Company-specific configurations
- Tenant-specific module settings

#### User Management & Authentication
- Multi-role system (Admin, Employee, Client)
- Two-factor authentication (Email, Google Authenticator)
- Social login integration (Google, Facebook, LinkedIn, Twitter)
- User invitation and approval system
- Role-based permissions with granular access control
- Session management and security

#### Database Structure
- **Core Tables**: users, companies, clients, projects, tasks, invoices, tickets, leads, employees, attendance
- **Supporting Tables**: roles, permissions, module_settings, custom_fields, notifications, file_storage
- **Multi-tenant**: All tables include company_id for data isolation
- **Audit System**: Activity logging and change tracking

### Core Modules & Features

#### 1. Client Management
- Client profiles with detailed information
- Client categories and subcategories
- Client contacts management
- Client documents and notes
- GDPR compliance features
- Client approval workflow

#### 2. Project Management
- Project creation and tracking
- Project templates for quick setup
- Project milestones and progress tracking
- Project team assignment
- Project files and discussions
- Project calendar view
- Gantt chart functionality
- Project rating system

#### 3. Task Management
- Task creation and assignment
- Task board with Kanban-style workflow
- Task categories and labels
- Sub-tasks and dependencies
- Task comments and file attachments
- Time tracking and logging
- Task templates
- Task calendar view

#### 4. Financial Management
- Invoice generation and management
- Payment processing (multiple gateways)
- Credit notes handling
- Estimates and proposals
- Expense tracking
- Bank account management
- Financial reports
- Recurring invoices

#### 5. Lead & Deal Management
- Lead capture and management
- Deal pipeline with stages
- Lead scoring and follow-ups
- Lead sources and categories
- Deal conversion tracking
- Lead custom forms
- Deal watcher functionality

#### 6. HR & Employee Management
- Employee profiles and details
- Attendance tracking with clock-in/out
- Leave management system
- Employee shifts and scheduling
- Performance tracking
- Employee documents
- Employee skills and designations
- Promotion tracking

#### 7. Communication & Support
- Ticket system for support
- Internal messaging system
- Email notifications
- Push notifications (OneSignal)
- Knowledge base management
- Notice board
- Chat system with file sharing

#### 8. Reporting & Analytics
- Dashboard widgets with customizable views
- Financial reports
- Project reports
- Time tracking reports
- Employee performance reports
- Lead conversion reports
- Custom report generation

### Key Controllers & Architecture

#### Main Controllers
- `DashboardController` - Main dashboard with role-based views
- `ClientController` - Client management
- `ProjectController` - Project management
- `TaskController` - Task management
- `InvoiceController` - Financial management
- `EmployeeController` - HR management
- `TicketController` - Support system
- `DealController` - Sales pipeline
- `SettingsController` - System configuration
- `OrderController` - Order management
- `ProductController` - Product catalog
- `ContractController` - Contract management
- `CreditNoteController` - Credit note handling
- `MessageController` - Internal messaging
- `CustomFieldController` - Custom field management

#### Data Architecture
- **Multi-tenant**: Company-based data isolation
- **Role-based permissions**: Granular access control
- **Modular design**: Feature-based modules
- **Audit trails**: Activity logging
- **File management**: Document storage system
- **Custom fields**: Extensible data model

### Security Features
- Two-factor authentication
- Role-based permissions
- Data encryption
- GDPR compliance
- Audit logging
- Session management
- CSRF protection
- XSS prevention
- SQL injection protection

### Performance & Scalability
- Database indexing
- Caching mechanisms
- File storage optimization
- API rate limiting
- Background job processing
- Queue system for heavy operations
- Image optimization
- CDN support

### Integration Capabilities
- **Payment Gateways**: Stripe, PayPal, Razorpay, Mollie, Authorize.net, PayFast, PayStack
- **Calendar**: Google Calendar sync
- **Accounting**: QuickBooks integration
- **Communication**: Email services, SMS (Twilio, MSG91)
- **Storage**: AWS S3, Local storage
- **Notifications**: OneSignal, Pusher
- **Social**: Google, Facebook, LinkedIn, Twitter OAuth

### Customization Features
- Custom fields system
- Module enable/disable
- Theme customization
- Language localization (98+ languages)
- Dashboard widget customization
- Email template customization
- Invoice template customization

### File Structure
```
hibarr-worksuite-crm/
├── app/
│   ├── Actions/           # Fortify actions
│   ├── Console/           # Artisan commands
│   ├── DataTables/        # DataTable classes
│   ├── Enums/            # Enum classes
│   ├── Events/           # Event classes
│   ├── Exceptions/       # Exception handlers
│   ├── Exports/          # Export classes
│   ├── Helper/           # Helper functions
│   ├── Http/
│   │   ├── Controllers/  # Main controllers
│   │   ├── Middleware/   # Custom middleware
│   │   └── Requests/     # Form requests
│   ├── Imports/          # Import classes
│   ├── Jobs/             # Queue jobs
│   ├── Listeners/        # Event listeners
│   ├── Mail/             # Mail classes
│   ├── Models/           # Eloquent models
│   ├── Notifications/    # Notification classes
│   ├── Observers/        # Model observers
│   ├── Providers/        # Service providers
│   ├── Scopes/           # Query scopes
│   ├── Services/         # Service classes
│   ├── Traits/           # Reusable traits
│   └── View/             # View components
├── config/               # Configuration files
├── database/
│   ├── factories/        # Model factories
│   ├── migrations/       # Database migrations
│   ├── seeders/          # Database seeders
│   └── schema/           # Database schema
├── public/               # Public assets
├── resources/
│   ├── js/              # JavaScript files
│   ├── lang/            # Language files
│   ├── scss/            # SCSS stylesheets
│   └── views/           # Blade templates
├── routes/               # Route definitions
├── storage/              # File storage
└── tests/                # Test files
```

### Module System
The application uses a modular architecture with the following core modules:

#### Client Modules
- projects, tickets, invoices, estimates, events, messages, tasks, timelogs, contracts, notices, payments, orders, knowledgebase

#### Other Modules
- clients, employees, attendance, expenses, leaves, leads, holidays, products, reports, settings, bankaccount

### Dependencies
- Laravel Framework 10.x
- Laravel Fortify for authentication
- Laravel Sanctum for API authentication
- Laravel Cashier for subscription billing
- Laravel Socialite for social login
- Laravel Notifications for multi-channel notifications
- Laravel Excel for import/export functionality
- Laravel DomPDF for PDF generation
- Laravel Modules for modular architecture
- Pusher for real-time features
- OneSignal for push notifications
- Various payment gateway SDKs

### Environment Configuration
- Multi-environment support (local, staging, production)
- Environment-specific configurations
- Database connection management
- File storage configuration
- Queue configuration
- Cache configuration

### Development Tools
- Laravel IDE Helper for development
- Laravel Debugbar for debugging
- Laravel Pint for code styling
- PHPUnit for testing
- Laravel Sail for Docker development

### Deployment
- Artisan commands for deployment
- Database migration system
- Seeder system for initial data
- Configuration caching
- Route caching
- View caching

---

## Future Changes

This section will be updated with each change made to the codebase, including:

### Added
- New features and functionality

### Changed
- Changes in existing functionality

### Deprecated
- Features that will be removed in future versions

### Removed
- Removed features

### Fixed
- Bug fixes

### Security
- Security-related changes

---

## Version History

- **Current**: Initial documentation and indexing of existing codebase
- **Next**: Track all future changes and modifications

---

*This changelog serves as the source of truth for all changes made to the Hibarr Worksuite CRM codebase. It should be updated with every modification to maintain accurate documentation of the system's evolution.* 