# T11 Team backend · T12 Team settings UI · T13 Saved-view rename + team scope

**Depends on:** T01, T02. **Read first:** master §2 (D2, D5, D7, D10, D15, D16, D18, D19), §5.

# T11 — Team backend

## Files
Create: `app/Http/Controllers/AgentTeamController.php`, `app/Services/AgentTeamService.php`, `app/Observers/UserTeamMembershipObserver.php` (or extend `UserObserver`: read it first, line ~18 already handles `status → deactive`), `tests/Feature/Visibility/AgentTeamEndpointTest.php`
Edit: `routes/web.php`, `app/Providers/EventServiceProvider.php` (only if a new observer)

## Endpoints (JSON; gate `crm.agent-teams` flag → 404; permission `manage_agent_teams` ≠ none or admin → else 403)
- `GET    agent-teams` → teams with `members_count`, levels.
- `POST   agent-teams` `{name, leads_level, deals_level, tasks_level, calls_level, meetings_level}` (levels default `hidden`; **no lead required** D7).
- `PUT    agent-teams/{team}`; `DELETE agent-teams/{team}` (cascade members).
- `POST   agent-teams/{team}/members` `{user_id, role: lead|member}` — **if the user is already in another team: 422** with message (one team per user, D5). Partners allowed.
- `PUT    agent-teams/{team}/members/{member}` `{role?, leads_level?, … (nullable = inherit)}`.
- `DELETE agent-teams/{team}/members/{member}` — never blocked, even last lead.
Validation: levels `Rule::enum(TeamVisibilityLevel::class)`; members must be active users of the same company.
Every mutation writes `AuditLog` (old/new) via `AgentTeamService`. Controllers stay thin; logic in the service.
User deactivation (`status` → `deactive`): delete that user's `agent_team_members` row (audit it).
Leaderless detection: team payload includes `has_lead: bool` (for the UI banner).

## Tests
create without lead OK; second team for same user → 422; deactivation removes membership; removing last lead allowed; role without permission → 403; flag off → 404; cross-company team id → 404; audit rows written.

# T12 — Team settings UI

## Files
Create: `resources/js/Pages/Settings/AgentTeams/AgentTeamsPage.tsx` (find the settings-page convention: `grep -rn "Inertia::render('Settings" app | head -3`; mirror one existing settings page for layout, route and nav entry), `hooks/useAgentTeams.ts`, `components/TeamForm.tsx`, `components/MemberTable.tsx`
Edit: settings nav (where Lead settings hub links are listed: `LeadSettingsHubController`), `AgentTeamController` (Inertia page action returning teams + `users` list as props), `resources/lang/{eng,de,tr,ru}/pages.php`, `resources/js/lib/i18n.ts` (`I18N_DICT_VERSION`)

## UI spec
- Team list (name, members, lead(s), "No team lead" `Badge` warning when `has_lead=false`), create/rename/delete (`ConfirmDialog`).
- Team detail: five rows (Leads, Deals, Tasks, Calls, Meetings) each a shared `Segmented` or `SearchableSelect` with `Hidden / View / Manage`. Calls row helper text: "Follows lead & deal access" (open item default).
- Member table: user (shared `Avatar`), role switch (`Switch` lead/member), per-entity override select with first option "Inherit (<team value>)". Add member via shared `PeoplePicker` excluding users already in any team (server returns `in_team` flag).
- Hook returns `{ teams, createTeam, updateTeam, addMember, updateMember, removeMember, saving }`, patches local state from responses, no reloads. Shared components only (`Components/Redesign/primitives`), no raw colours.
Verify with `npm run v-build`.

# T13 — Saved views: `team` → `global`, new `team`

## Facts (verified)
`visibility` is a string column (default `private`) on `lead_saved_views`, `task_saved_views`, `meeting_saved_views`, `project_saved_views`. Constants `VISIBILITY_TEAM = 'team'` in the four models; validation `Rule::in([...])` in `{Lead,Task,Meeting,Project}SavedViewController`; `scopeVisibleTo()` returns own OR `visibility = team` (= whole company today).
Frontend: `resources/js/Features/Filters/{ViewsBar,useLeadSavedViews,EntityFilterModal,SaveViewPopover,SavedViewsDrawer}.tsx|ts` use the literal `"team"`.
**Default decision:** rename in all four tables; add the new team scope to Lead/Task/Meeting only (Project saved views get rename only).

## Files
Create: `database/migrations/2026_12_01_000004_saved_views_team_to_global.php`, `tests/Feature/Visibility/SavedViewTeamScopeTest.php`
Edit: the four models, the four controllers, the five Filters files, lang files (`eng,de,tr,ru`: labels "Global"/"Team"), `i18n.ts` version.

## Steps (order matters — one release)
1. Migration `up()`: add nullable `unsignedBigInteger('team_id')` + index to lead/task/meeting saved views; **then** `UPDATE … SET visibility='global' WHERE visibility='team'` on all four tables. `down()` reverses (`global`→`team`, drop `team_id`).
2. Models: add `VISIBILITY_GLOBAL='global'`; keep `VISIBILITY_TEAM='team'` (now = agent team). `scopeVisibleTo(Builder $q, int $userId)`: own OR `global` OR (`team` AND `team_id` = viewer's team id from `RecordVisibility::teamOf($userId)['team_id'] ?? null`). Project model: own OR `global` only.
3. Controllers: allow `private|global|team` (Project: `private|global`). On store/update with `team`: set `team_id` from the viewer's team; if viewer has no team → 422. Admin override rule (`canSetVisibility`, `isAdminManagedTeamView`-style at LeadSavedView ~51-75): replace `VISIBILITY_TEAM` with `VISIBILITY_GLOBAL` there.
4. Frontend: types `"private" | "global" | "team"`; `SaveViewPopover` three radios (default stays `global` to preserve today's behaviour; hide `team` when `viewer.hasTeam` is false — expose via existing saved-views payload); tags in `ViewsBar`/`SavedViewsDrawer` show Global/Team labels from lang files.
5. Tests: migration maps existing `team`→`global`; teammate sees `team` view, non-teammate doesn't; `global` visible to all; private only owner; viewer without team can't create `team` view.

## Done when
```bash
vendor/bin/pint <changed php>
php artisan test tests/Feature/Visibility
npm run v-build
vendor/bin/phpstan analyse --memory-limit=1G
```
**STOP AND ASK** if any saved-view table differs from the verified facts.
