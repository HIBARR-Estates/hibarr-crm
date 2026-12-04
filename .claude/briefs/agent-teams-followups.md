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

## 2. Decisions needed (my recommendation first)

| # | Question | Recommendation |
| --- | --- | --- |
| D20 | What does **Team** show? | Records owned/assigned to **any team member including me** (so Team ⊇ Mine). Hidden when not in a team or the entity level is `hidden`. Pill label `Team leads · {team name}`. |
| D21 | Do RM'd leads count as **Mine**? | Yes (RM = owner-equivalent), with an "RM" chip on the row. |
| D22 | **All** pill | Only when the role scope is `all` (or admin). For meetings this needs a decision: today even `view_lead_follow_up = all` doesn't list everyone's meetings — **recommend** making `all` list everything (behaviour change, behind `crm.agent-teams`) or hiding "All meetings" for now. |
| D23 | Default pill | Keep today's behaviour by default = the widest scope the user already gets (`all` for `all` roles, else `mine`+grants as now), remember last choice per user/page in `localStorage`. No surprise reduction of what people see. |
| D24 | Meetings **Manage** | Edit / reschedule / summary / attendance on a teammate's meeting. **Delete** stays creator (+ role `all`) — same as leads (`Owner` ability = no grants). |
| D25 | Tasks **Manage** | Edit / status / comment on tasks assigned to a teammate. Delete stays role-based. Bulk actions stay `all`-only. |
| D26 | Calls | `calls_level ≥ view`: team members/leads get a **Team calls** page (+ recordings playable for teammates' calls at `view`; no other write exists). Non-managers get the Calls menu only when they have a team with calls ≥ view. |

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
2. **Meetings:** `FollowUpAccess::allows(DealFollowUp, User, Ability)` (creator, participant, teammate-created/participating at the viewer's level) and a `FollowUpAccess::editableByIds()`; wire into `authorizeSummaryWrite`, update/reschedule/attendance/status endpoints (grep `edit_lead_follow_up` in `MeetingsController`, `DealController`, `LeadContactController`) — keep delete creator-only (D24).
3. **Tasks writes:** grep every `hasPermission(` / `hasOwnedPermission(` / `hasBothPermission(` / `checkAccess(…'edit_tasks'` call missing an `Ability` argument and add it (D25).
4. **Calls:** `CallAccess::canViewTeamCalls($user)` (calls_level ≥ view or team lead) and `teamCallUserIds($user)`; `TelephonyCallLogController` accepts `scope=team` (filters `user_id IN team`), recordings: `canPlayRecording` also true for a teammate's call at `view` (D26).
5. Deals/leads: no query change; verify `DealAccess::allows` honours `view` vs `manage` for show vs edit gates (it does), add a regression test per role scope (`all/added/owned/both/none`) × level (`hidden/view/manage`).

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
   `mine` always; `team` iff in a team and entity level ≥ view (or team lead) — carries `team_name`; `all` iff role scope `all`/admin (D22).
   `RecordScopeOptions::apply(Builder, Entity, scope, User)` per entity (leads: `lead_owner IN me+RM` / `IN team ids` ; tasks: assignee; meetings: creator/participant; deals: agent/participant; calls: `user_id`). Unavailable/unknown scope ⇒ falls back to the default, never widens.
2. Shared prop `recordScopes` (lazy) with the options per entity so every page renders the same pills; counts via the existing facet/count services (`LeadFilterFacetsService`, `TaskFilterCountsService`, meetings tab counts, call summary).
3. Frontend: `Components/Redesign/primitives/RecordScopePills.tsx` (wraps `Segmented`, label `Team leads · Sales Berlin`, count badge, hidden when only one option) + `Hooks/useRecordScope.ts` (`?scope=` via `history.replaceState`, per-page remembered default — follows the existing client-side navigation rule).
4. Wire per page:
   - **Leads** `Pages/Leads/Index.tsx` + `LeadService::FILTER_KEYS` (`scope`) — next to the saved-view bar; included in `ActiveFilters`/saved views.
   - **Tasks** `TasksFilterBar` — add `team` pill to `QuickFilterKey` after "Assigned to me" (`Team tasks · {name}`), `applyTasksQuickFilter('team')`, `QuickFilterCounts.team`.
   - **Meetings** `MeetingsHeader` — scope pills in addition to the Upcoming/Past/All time tabs (`MeetingVisibilityService::scopeForScope`).
   - **Calls** `Pages/Calls/Index.tsx` — scope pills; page opens for team calls viewers (sidebar `canViewCalls` + server gate updated, D26).
   - **Deals** (not requested but same pattern, cheap): `Mine / Team / All` on the deals list and board.
5. Saved views store `scope` inside their filter payload (no schema change); a saved `team` scope for a user who left the team falls back to `mine`.

### Phase 4 — Show the team name wherever access is explained
- Extend the shared `accessVia` into `access.via/team` and render one `AccessViaBadge` (shared Redesign primitive): *"Shared by team Sales Berlin · View only"*, *"You're a relationship manager"*.
- Places: lead header (replace current badge), deal header, task detail modal, meeting detail modal, list rows (small chip in the owner column, tooltip with team + level), `ExplainAccessModal`, notifications for team events, saved-view share option (already says "my team": add the name).
- `HandleInertiaRequests`: `agentTeam: {id,name,role}|null` replaces the `hasAgentTeam` boolean (keep the boolean one release).

### Phase 5 — Tests, i18n, release
- Tests (written, **not runnable here**): `RecordScopeOptionsTest`, `TaskListTeamScopeTest` (regression for the confirmed bug), `MeetingManageGateTest`, `RecordAccessPresenterTest` (role scope × level matrix), `CallTeamScopeTest`, extend `LeadFilterExclusionTest`-style harness for the `scope` filter.
- i18n: all new keys in `eng/de/tr/ru`; bump `I18N_DICT_VERSION`; use `{{name}}` (not `:name`) for any value rendered by the frontend.
- What's New entry (needs a release date from the developer): "Team scopes on leads, tasks, meetings and calls" + "Team settings now show who it affects". Tour registry only if a tour is added.
- Update `.claude/briefs/agent-teams-and-lead-rms.md` decision table (D20–D26) and `AGENTS.md` "Record visibility" (UI must consume `access`, never mirror role scopes).

### Suggested PR split
1. Phase 0 + 1 (server fixes, regression tests) — smallest, fixes "nothing changes".
2. Phase 2 (access object + gates) — fixes edit/delete visibility.
3. Phases 3–4 (scope pills + team names).

### Risks
- Changing `filteredTasksQuery` widens the task list/bulk "select all" for team members — intended, but bulk actions are `all`-only so no new write power.
- Phase 3 `All meetings` for role `all` is a behaviour change (D22) — gate on the flag, call out in What's New.
- Per-row access in lists must stay query-free (performance guard: add the query-count test from T17).
- Role-vs-grant confusion is the single most likely "it doesn't work" report; Phase 0 hints are not optional.
