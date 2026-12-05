# Agent teams — follow-up audit & implementation plan

Status: **plan only, nothing implemented.** Everything below comes from reading the code on
`feat/lead-relationship-manager-filter` (= develop + the merged agent-teams work). Nothing could be run in
the planning environment (no vendor dir), so every "root cause" is from static reading and phase 0 exists to
confirm it against a real account before anything else is built.

Reported problems:

1. A team **View** level doesn't visibly restrict a lead — it can still be edited/deleted from the modal and the lead page.
2. The leads list needs a **My leads / Team leads · {team name} / All leads** scope (like Tasks); the same for meetings, tasks, calls. The team name must show wherever it explains *why* a record is visible.
3. **Deals, meetings, tasks**: changing View/Manage in team settings changes nothing.

---

## 1. Audit — what the code does today

### A. The pages decide "can edit / delete" from the *role*, not from the record (problem 1)
The server is the source of truth (`LeadAccess::allows(..., Manage)` → edit 403s at View level; delete is
`Ability::Owner`, never granted). The **UI never asks the server per record**; it mirrors the role scope string:

| Surface | Gate today | Effect |
| --- | --- | --- |
| `Leads/Redesign/LeadViewRedesign.tsx:722` | `canDelete = deleteLeadPermission !== "none"` | Delete shown on every visible lead |
| same, `canEditOwner = editLeadPermission !== "none"` | role only | Owner picker shown to View-level members |
| `Leads/Redesign/adapters/leadEditAccess.ts` | owner/added only | **Opposite bug:** RMs / team-Manage users get *no* edit UI even though the server allows it |
| `Leads/Components/LeadInfoSection.tsx:378` | `canEdit/canDelete = role ∈ {all,added,owned,both}` | Edit mode + delete in the legacy lead-info card for any visible lead |
| Leads list row actions / edit modal | role scope (I made the Edit action grant-aware, Delete/modal not) | same |
| `Hooks/useDealPermissions.ts` | admin / `edit_deals=all` / creator / agent / participant only | Team **Manage** and RM never get Edit; delete by role scope |
| `Tasks/Redesign/adapters/taskPermissions.ts` `canEditTask` | role scope + assignee | Team Manage never enables edit in UI |
| Meeting modals (`LeadMeetingDetailModal`, `MeetingsTab`) | `edit_lead_follow_up` all/added + creator | Team Manage not reflected |

So with a View-level grant the user *sees* Edit/Delete (and if their **role** is `edit_lead = all`/`delete_lead = all`
the server really lets them — grants never lower a role, D1). Two different complaints are probably mixed:
(a) UI offers what the server will 403; (b) the tester's role is broader than the team level. Phase 0 separates them.

### B. Tasks — grants are not applied to the main list (problem 3)
- `TaskController::filteredTasksQuery()` (the redesigned workspace list, bulk "select all", counts) scopes non-`all`
  roles with `TaskVisibilityService::scopeVisibleToUser()` → `Task::scopeVisibleToUser()`, which is **purely personal**
  (added_by / created_by / assignee). `TaskAccess::applyOwned()` is only used by the DataTables, board and calendar.
  → Team members' tasks and RM-lead tasks never appear in the main list, whatever the team level is. **Confirmed root cause.**
- `applyTasksQuickFilter()` has no team notion; `agentIndex` has a `team` scope but it means "role = all" and is unrelated.
- Many write endpoints are hard-coded `abort_403(edit_tasks != 'all')` (bulk edit/status/delete: lines 876, 921, 971, 980, 1037).
  Acceptable for bulk, but single-task edits must go through `Task::hasPermission($perm, $ability)` — an
  audit of every caller that omits `$ability` (then `TaskAccess` is skipped) is needed.

### C. Meetings — View works in the list, Manage is never consulted (problem 3)
- Lists/calendar/summary use `MeetingVisibilityService::scopeAccessibleToUser()` → widened by `FollowUpAccess::addedByIds()`
  (View). So **View should work** for meetings created by / including teammates, *if* `meetings_level ≠ hidden` on the viewer's
  team/member row. (Cannot confirm at runtime — phase 0.)
- Edit/reschedule/summary writes check `edit_lead_follow_up` = `all` or (`added` and `added_by == me`)
  (`MeetingsController::authorizeSummaryWrite`, etc.). `meetings_level = manage` is **never read** → "Manage changes nothing".
- The list ignores the role scope `view_lead_follow_up` entirely (only `none` blocks), so there is no "all meetings" concept today.

### D. Deals — server mostly right, UI blind, and role interplay hides the effect
- List/board/show/edit: `DealAccess::applyOwned` / `Deal::hasTeamMemberAccess` / `isVisibleToUser` are team-aware, **but only when the
  role scope is `owned` or `both`** (via `PermissionService::applyScope`). `all`, `added`, `none` ignore grants (by design, D1).
- `useDealPermissions` (see A) ignores team/RM, so a Manage grant never produces an Edit button and a View-only teammate can open
  the deal but is shown as role `none` (`canView = hasAnyRole…`) — verify what the page does.
- Static reading found **no server bug** in the deals list; the most likely reason the setting "does nothing" is (a) role scope is
  `all`/`added`, (b) the UI blindness above, (c) the level being left on `hidden` because the per-member override (`null = inherit`)
  or the team default was not what the tester assumed. Nothing in the settings screen tells the admin any of this.

### E. Calls — nothing enforced
`calls_level` is stored and shown but no code reads it. The Calls menu is gated by `CallAccess::canManageCalls`
(admin / `manage_calls = all`); recordings by `canPlayRecording` (own calls or managers). A lead's Calls tab follows lead access.

### F. No place shows *which team* or *how*
`RecordVisibility::teamOf()` returns no team name; the only shared Inertia prop is `hasAgentTeam: bool`; the lead page prop
`accessVia` is `'rm'|'team'|null` with no name/level. No list row says why a record is visible.

### G. List scopes today
- Tasks: quick pills `all / mine / byme / open / today / overdue / mentioned` (server `applyTasksQuickFilter`, counts in `TaskFilterCountsService`).
- Leads: no scope control (filters only). Deals: filters only. Meetings: Upcoming/Past/All *time* tabs. Calls: manager-only page, user filter.

---

## 2. Decisions (settled)

| # | Decision |
| --- | --- |
| D20 | **Team** = records of *other* team members only — **never my own** (Mine and Team are disjoint; "everything I can see" = Mine + Team + RM leads). Shown only when the user is in a team and the entity level ≥ view (a team lead always). Pill label `Team leads · {team name}`. |
| D21 | Leads where I am a relationship manager count as **Mine** (RM chip on the row). |
| D22 | **All** shown only when the role scope is `all` (or admin) — and the meetings list must follow the **same role-scope rules as every other entity** (see Phase 1.2): today it ignores `view_lead_follow_up` entirely, which is the inconsistency being fixed. |
| D23 | **Default pill = Mine** on leads, meetings and tasks. The last pill chosen is **remembered per user and page** and restored on return (cookie, so the server renders the right scope on first paint — same pattern as `hibarr_meetings_per_page_hint`). Precedence: explicit `?scope=` > applied saved view > remembered pill > Mine. A remembered scope that is no longer available (left the team, role changed) falls back to Mine. Deals and calls get the same pills and persistence but keep today's default (widest scope the user already has) — not requested, change if you want Mine there too. |
| D24 | Meetings **Manage**: edit / reschedule / summary / attendance on a teammate's meeting. **Delete** stays creator (+ role `all`). |
| D25 | Tasks **Manage**: edit / status / comment on tasks assigned to a teammate. Delete stays role-based. Bulk actions stay `all`-only. |
| D26 | Calls: `calls_level ≥ view` gives a **Team calls** page (+ recordings of teammates' calls playable); non-managers get the Calls menu only when their team has calls ≥ view. |
| D27 | **Bulk update can assign relationship managers** (leads list workbench): add / remove / replace. See Phase 1.6. |

---

## Implementation status

**Branch `feat/agent-teams-record-access-server` (Phase 0 + 1, server side):** tasks list team scope (`TaskVisibilityService::scopeListable`) and task Manage grants on the inline edit/status gates; meeting Manage grants (`FollowUpAccess::ownsOrManages`) and the role-scoped list (`crm.meetings-role-scoped-list`); team calls (`crm.team-calls`: `CallAccess::teamCallUserIds/resolveUserScope`, `scope=mine|team|all` on the call log, recordings, sidebar prop `canViewTeamCalls`); bulk relationship managers (`crm.lead-bulk-relationship-managers`: field with Add/Remove/Replace modes, `LeadRelationshipManagerService::bulkApply`, one digest notification); Phase 0 role-effect hints in team settings. **Branch `feat/agent-teams-record-access-ui` (Phase 2, on top of the above):** `RecordAccessPresenter` (lead / deal / task / meeting), `access` prop on the lead page, deal page and task payloads, `useRecordAccess` + lead header/dossier/info tab, deal permissions hook and task `canEditTask/canDeleteTask` now read it, lead header badge names the team and level (`crm.record-access-ui`). **Not yet built:** per-row `access` on the leads list (row menu / edit modal), meeting modals using `forFollowUp`, Phase 3 (scope pills, cookie, default Mine), Phase 4 (team name badges), What's New, `crm.record-*` flags are registered but unused. Nothing has been run (no vendor dir / build here).

---

## 3. Plan

Order matters: **0 → 1 → 2 → 3 → 4 → 5**. Each phase is shippable on its own behind the existing flags.

### Phase 0 — Prove it, and make the settings self-explanatory (small, do first)
1. `AgentTeamService::effectiveness(AgentTeam)` → for each member × entity: role scope (`view_lead`, `view_deals`, `view_tasks`,
   `view_lead_follow_up`, `manage_calls`) and whether the team level can take effect (`owned|both` ⇒ yes; `all` ⇒ "already sees everything";
   `added|none` ⇒ "role blocks this"). Return it in `present()`.
2. `TeamLevelsEditor`: under each entity row, a one-line hint: *"3 of 8 members' roles already see all deals; 2 can't be widened (role limits them to records they added)."* + a link to the role settings. Keys in all 4 langs, bump `I18N_DICT_VERSION`.
3. Extend `AccessExplainer` to tasks and meetings (`explainTask`, `explainMeeting`) and expose them in the existing `ExplainAccessModal`, so an admin can paste a record and a user and see the grant path — this is how to confirm B/C/D on staging.
4. Staging repro script for the three reports (role scopes + levels + record), recorded in this file.

### Phase 1 — Server: make every list and write honour the grants
1. **Tasks:** replace `scopeVisibleToUser` in `filteredTasksQuery()` / `agentIndex` / counts with a new `TaskVisibilityService::scopeListable($q, $user)` = `added_by|created_by|assignee` **OR** `TaskAccess::applyOwned(View)` (only when role ∈ added/owned/both and flag on). Same for `TaskFilterCountsService` so pill counts match.
2. **Meetings:** make the list follow the role scope like deals/leads/tasks (D22). Replace `scopeAccessibleToUser()` with a role-aware version:
   - `none` → nothing; `all` (or admin) → every meeting of the company;
   - any other scope (meetings only have `all` / `added` / `none`, so `added` is the normal one) → today's set: creator **or participant**, plus teammates' meetings at the viewer's meetings level. Nobody loses a meeting they see now.
   Then `FollowUpAccess::allows(DealFollowUp, User, Ability)` (creator, participant, teammate-created/participating at the viewer's level) wired into `authorizeSummaryWrite` and the update/reschedule/attendance/status endpoints (grep `edit_lead_follow_up` in `MeetingsController`, `DealController`, `LeadContactController`); delete stays creator-only (D24). **Behaviour change** for roles with `view_lead_follow_up = all` — and `all` is the default for new roles (`PermissionRole`) — who now see every meeting (shipped dark behind `crm.meetings-role-scoped-list`) — call out in What's New; verify against the real role matrix before shipping.
3. **Tasks writes:** grep every `hasPermission(` / `hasOwnedPermission(` / `hasBothPermission(` / `checkAccess(…'edit_tasks'` call missing an `Ability` argument and add it (D25).
4. **Calls:** `CallAccess::canViewTeamCalls($user)` (calls_level ≥ view or team lead) and `teamCallUserIds($user)`; `TelephonyCallLogController` accepts `scope=team` (filters `user_id IN team`), recordings: `canPlayRecording` also true for a teammate's call at `view` (D26).
5. Deals/leads: no query change; verify `DealAccess::allows` honours `view` vs `manage` for show vs edit gates (it does), add a regression test per role scope (`all/added/owned/both/none`) × level (`hidden/view/manage`).

6. **Bulk relationship-manager assignment (D27)** — leads list "Bulk update" workbench (`Features/Leads/BulkActions/bulkUpdateConfig.ts`, `LeadContactController::applyQuickAction` → `applyBulkUpdateFields`):
   - **UI:** new field `relationship_managers`, section "Assignment", control `checklist` (multi-select of employees, same list as Lead owner), only when `featureFlags['crm.lead-relationship-managers']`. The workbench has no notion of *mode*, so extend `BulkUpdateFieldDef` with an optional `modes: {value,label}[]` + default (rendered as a small `Segmented` above the checklist): **Add** (default) / **Remove** / **Replace all**. `toPayload` → `{ relationship_manager_ids: number[], relationship_manager_mode: 'add'|'remove'|'replace' }`. `confirmNote` per mode: *Add* "They get the same access as the lead owner and are notified once."; *Remove* "They lose access to these leads unless they have it another way."; *Replace* "All current relationship managers on these leads are removed first." (use `{{name}}`-style placeholders only if rendered by i18next).
   - **Server:** new `case 'relationship_managers'` in `applyBulkUpdateFields`. **Never a query-builder write** — loop `LeadRelationshipManagerService::assign()/remove()` per lead so each row is audited, the owner is skipped, inactive/cross-company users are refused and timeline events are written. Per lead, authorise with the same gate as the single-lead endpoint (`LeadRelationshipManagerController::authorizeManage`: admin, lead owner or `manage_lead_relationship_managers`) on top of the `edit_lead` filter in `resolveBulkLeadIds`; leads that fail are counted as skipped with reason. Validate every id up front (same checks as `rejectedCandidates`) so a bad id never leaves a half-applied bulk.
   - **Notifications:** one digest per RM per bulk run ("added to N leads"), not N separate notifications — add `LeadRelationshipManagerAssigned` bulk variant / `notifyBulk()` on the service; `assign()` gains a `notify: false` parameter for the loop.
   - **Summary:** `successWithData` already returns `summary.skipped[]`; add reasons *"you can't manage relationship managers on these"*, *"already the owner"*, *"already a relationship manager"* (add) / *"wasn't a relationship manager"* (remove).
   - **Deals/tasks bulk:** not included — RMs belong to the lead (a deal's RMs are its lead's).
   - **Tests:** extend the leads bulk-update tests: add / remove / replace, owner skipped, no manage permission skipped, flag off ⇒ field rejected, audit rows written, one digest notification.

### Phase 2 — Per-record access object, used by the UI (fixes problem 1 and the "no edit for RM/Manage" opposite bug)
1. Backend `RecordAccessPresenter::for(Entity, Model, User): array` →
   `{can_view, can_edit, can_delete, can_transfer, via: 'owner'|'added'|'role'|'admin'|'rm'|'team', team: {id,name,level}|null}`.
   Built only from `LeadAccess/DealAccess/TaskAccess/FollowUpAccess` + the role scope (**one implementation**, no second copy of the rules).
2. Attach as a prop `access` on: lead show (`LeadContactController@show`, replaces the bare `accessVia`), deal show, task detail/modal payload, meeting detail payload.
3. List rows: add a compact `access_via` (`null | 'rm' | 'team'`) + `team_name` computed **in memory** from the sets the scope query already uses (`teammateIds`, `managedLeadIdList`) — no extra query per row.
4. Frontend: new `Hooks/useRecordAccess.ts` (reads `props.access`); replace the role-mirror gates:
   `LeadViewRedesign` (canDelete / canEditOwner / canEdit / canUploadPhoto / dossier), `LeadInfoSection`, leads list row menu + edit modal,
   `useDealPermissions` (merge `access.can_edit/can_delete`; keep the creator/agent/watcher roles for display only), `taskPermissions.canEditTask`,
   meeting modals. View-level ⇒ read-only state: edit controls hidden, owner picker disabled with tooltip *"View only — shared by {team name}"*.
5. Keep server 403s unchanged (defence in depth).

### Phase 3 — Scope pills (My / Team · name / All) on leads, tasks, meetings, calls (problem 2)
1. Backend `App\Services\Visibility\RecordScope` (enum `mine|team|all`) + `RecordScopeOptions::for(User, Entity): list<{key,label_key,team_name?,available,count?}>`:
   `mine` always (leads: owner **or RM**); `team` iff in a team and entity level ≥ view (or team lead) — carries `team_name`, applies to **teammates only, never my own** (D20); `all` iff role scope `all`/admin (D22).
   `RecordScopeOptions::apply(Builder, Entity, scope, User)` per entity (leads: `lead_owner = me OR RM` / `lead_owner IN teammate ids` ; tasks: assignee; meetings: creator/participant; deals: agent/participant; calls: `user_id`). Unavailable/unknown scope ⇒ falls back to the default, never widens.
2. Shared prop `recordScopes` (lazy) with the options per entity so every page renders the same pills; counts via the existing facet/count services (`LeadFilterFacetsService`, `TaskFilterCountsService`, meetings tab counts, call summary).
3. Frontend: `Components/Redesign/primitives/RecordScopePills.tsx` (wraps `Segmented`, label `Team leads · Sales Berlin`, count badge, hidden when only one option) + `Hooks/useRecordScope.ts` (`?scope=` via `history.replaceState`; selection written to a `hibarr_scope_{page}` cookie on change — D23 — and read server-side on the next visit so the first response is already scoped; no client-side refetch flicker).
4. Wire per page:
   - **Leads** `Pages/Leads/Index.tsx` + `LeadService::FILTER_KEYS` (`scope`) — next to the saved-view bar; included in `ActiveFilters`/saved views.
   - **Tasks** `TasksFilterBar` — add `team` pill to `QuickFilterKey` after "Assigned to me" (`Team tasks · {name}`), `applyTasksQuickFilter('team')`, `QuickFilterCounts.team`.
   - **Meetings** `MeetingsHeader` — scope pills in addition to the Upcoming/Past/All time tabs (`MeetingVisibilityService::scopeForScope`).
   - **Calls** `Pages/Calls/Index.tsx` — scope pills; page opens for team calls viewers (sidebar `canViewCalls` + server gate updated, D26).
   - **Deals** (not requested but same pattern, cheap): `Mine / Team / All` on the deals list and board.
5. Saved views store `scope` inside their filter payload (no schema change) and win over the remembered pill when applied; a saved/remembered `team` or `all` for a user who no longer has it falls back to `mine`. **Default changes** (D23): tasks' default quick pill moves from "All tasks" to "Assigned to me"; leads and meetings default to Mine — note it in What's New.

### Phase 4 — Show the team name wherever access is explained
- Extend the shared `accessVia` into `access.via/team` and render one `AccessViaBadge` (shared Redesign primitive): *"Shared by team Sales Berlin · View only"*, *"You're a relationship manager"*.
- Places: lead header (replace current badge), deal header, task detail modal, meeting detail modal, list rows (small chip in the owner column, tooltip with team + level), `ExplainAccessModal`, notifications for team events, saved-view share option (already says "my team": add the name).
- `HandleInertiaRequests`: `agentTeam: {id,name,role}|null` replaces the `hasAgentTeam` boolean (keep the boolean one release).

### Phase 5 — Tests, i18n, release
- Tests (written, **not runnable here**): `RecordScopeOptionsTest`, `TaskListTeamScopeTest` (regression for the confirmed bug), `MeetingManageGateTest`, `RecordAccessPresenterTest` (role scope × level matrix), `CallTeamScopeTest`, extend `LeadFilterExclusionTest`-style harness for the `scope` filter.
- i18n: all new keys in `eng/de/tr/ru`; bump `I18N_DICT_VERSION`; use `{{name}}` (not `:name`) for any value rendered by the frontend.
- What's New entry (needs a release date from the developer): "Team scopes on leads, tasks, meetings and calls" + "Team settings now show who it affects". Tour registry only if a tour is added.
- Update `.claude/briefs/agent-teams-and-lead-rms.md` decision table (D20–D26) and `AGENTS.md` "Record visibility" (UI must consume `access`, never mirror role scopes).

### Feature flags & gating (every change ships dark)

Rule: **flag off ⇒ byte-for-byte today's behaviour** (queries, props, UI, defaults). New flags are *children*: each is only effective when its parent is also on, enforced in one place (`FeatureFlags::enabled($child) && FeatureFlags::enabled($parent)`), never re-derived per call site. Add each to `config/features.php` → `known_flags` in the PR that first uses it; share the same flag name with the `featureFlags` Inertia prop (frontend reads `pageProps.featureFlags[...]`).

| Flag | Parent | Gates | Off means |
| --- | --- | --- | --- |
| `crm.agent-teams` *(exists)* | — | Phase 0 hints; Phase 1.1 tasks-list team scope, 1.3 task write abilities, 1.5 deal/lead regression fixes; Manage gates on meetings (1.2 Manage half) | no team grants anywhere (today) |
| `crm.lead-relationship-managers` *(exists)* | — | RM access, RM chip, RM counted as Mine | no RM access |
| `crm.record-access-ui` | `crm.agent-teams` **or** `crm.lead-relationship-managers` | Phase 2: `access` prop on lead/deal/task/meeting + UI gates (`useRecordAccess`), View-only read-only state, RM/Manage edit buttons | UI keeps today's role-mirror gates and the bare `accessVia` badge |
| `crm.record-scope-pills` | `crm.agent-teams` | Phase 3–4: Mine/Team/All pills, persisted pill cookie, **default = Mine**, team-name badges and rows | no pills; lists keep today's default and scope |
| `crm.meetings-role-scoped-list` | `crm.agent-teams` | D22: meetings list/calendar/summary follow `view_lead_follow_up` role scope (`all` ⇒ everything) | creator/participant (+ team View) list as today |
| `crm.team-calls` | `crm.agent-teams` | D26: Team calls page/menu, teammate recordings, `scope=team` on the call log | Calls stay manager-only; `calls_level` stored, unused |
| `crm.lead-bulk-relationship-managers` | `crm.lead-relationship-managers` | D27: bulk-update field + server `case 'relationship_managers'` (server **rejects** the field when off — never trust the UI flag alone) | field hidden and refused |

Gating checklist per change: (1) backend branch behind the flag helper, with a **flag-off equivalence test** (same query/SQL as before — see `VisibilityMatrixTest` pattern with `SetsFeatureFlags`); (2) any new endpoint/route returns 404 when off; (3) frontend reads the flag from `featureFlags` and renders nothing / the old control; (4) the cookie from D23 is ignored when `crm.record-scope-pills` is off; (5) What's New entry only visible when its flag is on (`FeatureAnnouncements::upsert` supports a flag key — see the existing agent-teams migration for the pattern).

Rollout order: `crm.agent-teams` → `crm.record-access-ui` → `crm.lead-bulk-relationship-managers` → `crm.record-scope-pills` → `crm.team-calls` → `crm.meetings-role-scoped-list` (last: it is the only one that widens what a non-team user sees). Rollback = switch the flag off; no data migration is involved (tables and cookies are inert).

Unleash import file for the five new flags: generated alongside this brief (development, enabled) — see the PR description.

### Suggested PR split
1. Phase 0 + 1 (server fixes, regression tests) — smallest, fixes "nothing changes".
2. Phase 2 (access object + gates) — fixes edit/delete visibility.
3. Phases 3–4 (scope pills + team names).

### Risks
- Changing `filteredTasksQuery` widens the task list/bulk "select all" for team members — intended, but bulk actions are `all`-only so no new write power.
- Meetings list becoming role-aware (D22) lets `view_lead_follow_up = all` roles see every meeting, and the Mine default (D23) narrows what `all` users see first on leads/tasks/meetings — both call-outs for What's New; the remembered-pill cookie softens the second.
- Bulk RM assignment loops per lead (audit + timeline per row): cap the bulk size to the existing bulk limit and run in the request only up to that cap.
- Per-row access in lists must stay query-free (performance guard: add the query-count test from T17).
- Role-vs-grant confusion is the single most likely "it doesn't work" report; Phase 0 hints are not optional.


### Status after Phase 3 and 4 (branch `feat/agent-teams-record-access-ui`)

- Phase 3 built behind `crm.record-scope-pills`: `RecordScope` (options, remembered pill in the `hibarr_scope_<page>` cookie, default Mine; calls keep today's default, managers `all`), `useRecordScope` + `RecordScopePills`, wired on leads, deals (table, board columns, stats), meetings (list, tab counts, calendar), calls and the tasks quick filters (Team pill after "Assigned to me", with count). The team name is on the Team pill.
- Phase 4 (partial): leads list rows show "Team · name" / "Managed by me" when the viewer sees the lead only through a team or RM link (`crm.record-access-ui`).
- Tests: `RecordScopeTest`. Nothing has been built or run.
- Still open: What's New entry (needs the release date), row-level team chips on the deals / tasks / meetings lists, per-row `access` for the leads list row menu and edit modal, meeting modals reading `forFollowUp`.
