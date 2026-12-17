# Agent guidance (HIBARR CRM)

This file supplements [CLAUDE.md](./CLAUDE.md) with rules agents should follow consistently.

## Translations

The frontend uses two complementary mechanisms:

### Static / fixed UI copy → lang files + `t()`

- Add strings to `resources/lang/{eng,de,tr,ru}/*.php` (nested keys become dot paths, e.g. `pages.dashboard.personal.queue.overdue` → `t("pages.dashboard.personal.queue.overdue")`).
- In React, use `useTranslation()` and `t("pages....")`.
- Prefer this for labels, buttons, panel titles, empty states, and any copy that is known at build time.
- When a shared component would otherwise run `td()` on text you already resolved with `t()`, pass **`localize={false}`** (e.g. `DashboardPanel`, `StatTile`, `MultiStatTile`, `SegmentedControl`).

### Dynamic / server- or user-generated English → `td()`

- Use `useDynamicTranslation()` / `td(text, { source: "en" })` for arbitrary English from the server, config, or user input (pipeline names, event type names, meeting platform labels, ad-hoc toasts, etc.).
- Do not add lang-file keys for one-off or unbounded vocabulary.

### Cache busting

- After adding or changing lang-file keys consumed by the Vite app, bump **`I18N_DICT_VERSION`** in `resources/js/lib/i18n.ts` so clients reload the dictionary.

### Do not double-translate

If the caller used `t()`, downstream components must receive final strings and `localize={false}` where applicable. Mixing `t()` and automatic `td()` on the same string produces wrong or duplicated translations.

## What's New (user-facing feature log)

Every new or changed feature a CRM user can see ships with a **What's New entry in the same change**. Users read about it, learn how to use it, and start its guided tour from **What's New** at the bottom of the sidebar.

- **Use the skill**: `.claude/skills/whats-new-entry/SKILL.md`. It covers what qualifies, the questions to ask, `php artisan make:whats-new`, the copy and the tour link.
- **Entries are written by migrations** through `App\Support\WhatsNew\FeatureAnnouncements::upsert()`. Never insert rows by hand or from the UI. Copy lives in `resources/lang/{eng,de,tr,ru}/whats_new.php` under `entries.<slug>`; write all four locales and bump `I18N_DICT_VERSION`.
- **Ask the developer before writing the entry**:
  - the release date;
  - for a new sidebar item, the date its "New" badge ends (suggest two weeks after release);
  - whether the default 14-day "new" window should change.
- **Guided tours**: every `ProductTour` `tourId` is listed in `resources/js/Components/ProductTour/tour-registry.json` and linked from an entry. What's New starts tours with `?tour=<tourId>`; don't add another way.
- **Not logged**: refactors, performance work, invisible fixes. Those go in `CHANGELOG.md` only, which is still updated for everything.
- **Enforced by tests**:
  - `tests/Feature/WhatsNew/WhatsNewLangTest.php`: missing or TODO copy;
  - `tests/Feature/WhatsNew/TourRegistryTest.php`: unregistered or unannounced tours.

## Tables

**Every new or changed list table uses the v2 table style.** The full rules are in `.claude/briefs/table-style.md`; read them before touching or creating any table. In short:

- **Never scroll sideways.** Columns must fit 1,132 px (a 1,440 px laptop with the menu open): fixed layout with percentage widths, no `scroll.x: "max-content"`.
- **Related facts share a column** (name + contact, stage + source, due + created); several tags show the first plus a "+N" popover (`TagOverflow`); numbers are right-aligned; names wrap to two lines then truncate.
- **One main action per row is a real button**; the rest lives in the ⋮ menu. Status is an inline dropdown; agent and assignees are plain text with a small edit pencil (`RowEditButton`) that saves in place with an Undo toast (no reload).
- **Reuse** `Components/Redesign/table/` (`tableCells`, `TagOverflow`, `RowEditButton`); add new shared table pieces there, not inside a page. Reference implementation: `Features/Leads/Columns/v2.tsx`.
- **Ship behind a feature flag** (`crm.<table>-table-v2` in `config/features.php`) and add a What's New entry. Old look stays until the flag is on.

## Record visibility (leads, deals, tasks, meetings, calls)

Who may see or edit a record is decided in one place. Do not hand-roll `lead_owner` / agent checks.

- Leads: pass `['owned' => 'lead_owner']` to `PermissionService::checkAccess/applyScope`, or call `LeadAccess::applyOwned()` / `LeadAccess::allows()`. The `'lead_owner'` rule means owner **or** relationship manager (RM) **or** team grant.
- Deals: `Deal::isVisibleToUser()` / `hasTeamMemberAccess()` for a record, `DealAccess::applyOwned()` for a list query.
- Tasks: `TaskAccess`. Meetings: `FollowUpAccess` + `MeetingVisibilityService::scopeAccessibleToUser()`.
- Team and RM tables are read only by `App\Services\Visibility\RecordVisibility`. Grants never override a role permission, never apply to `Ability::Owner` (delete), never let a relationship manager transfer ownership, and let a team lead reassign only within their own team (`ReassignmentGuard`, `LeadAccess::mayTransferOwnership`), and are inert unless `crm.agent-teams` / `crm.lead-relationship-managers` are on.
- Personal numbers ("mine": dashboards, commission) stay on the owner's own id.
- **What the UI offers** (edit / delete / transfer, and why a record is visible) comes from the server: `RecordAccessPresenter` builds a per-record `access` object from the same gates the endpoints enforce, and the pages read it through `useRecordAccess` (`crm.record-access-ui`). Never re-derive it from the role scope string in React. Task edits go through `TaskAccess::canEdit`; meeting edits through `FollowUpAccess::ownsOrManages`.
- **Mine / Team / All pills** on the lists use `RecordScope` (`crm.record-scope-pills`): the page controller calls `RecordScope::forPage()` (tasks: `forTasksPage()`), which merges `record_scope` into the request; the query layer reads it with `RecordScope::requested()`, so callers that never send one stay unfiltered. Pills only narrow, "Team" never repeats the viewer's own records, the last pill is remembered per page in a `hibarr_scope_<page>` cookie (listed in `EncryptCookies`). Use `useRecordScope` + `RecordScopePills` on the client; add the lang keys under `pages.record_scope`.
- `tests/Unit/Visibility/NoHandRolledLeadOwnerRuleTest.php` fails if a new hand-rolled rule appears.
