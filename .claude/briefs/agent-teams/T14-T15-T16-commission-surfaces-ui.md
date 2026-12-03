# T14 Commission masking · T15 Remaining surfaces · T16 Badges & "why can I see this?"

**Depends on:** T03–T08, T11. **Read first:** master §2 (D8, D9, D15, D19), F4.

# T14 — Commission masking

## Rule (D9)
Show commission data to: the deal's agent, deal participants, admins / roles that see it today, **plus** the team lead of the agent's team, **plus** RMs of the deal's lead with `can_see_commission=1`. Hide from everyone else (incl. watchers and plain teammates).
**Roles that see it today:** read how `DealController` at ~975 decides (grep `value_breakdown` surroundings and any `permission(` guard). If today there is **no** gate (everyone who can view the deal sees it), then masking applies **only** to people whose access comes *solely* from the new grants (team member, RM without toggle) — never remove commission from anyone who has it today. Implement as: `CommissionAccess::canSee($viewer, $deal)` = `legacyCanSee || teamLead || rmWithToggle`, where `legacyCanSee` = admin, agent, participant, watcher-if-today-allowed, or any viewer whose access is not new-grant-only. **STOP AND ASK** if you can't determine today's behaviour from the code.

## Files
Create: `app/Services/Visibility/CommissionAccess.php`, `tests/Feature/Visibility/CommissionAccessTest.php`
Edit: `app/Http/Controllers/DealController.php` (~975, ~2490), `app/Http/Controllers/DealGatheringController.php` (~401, ~566), `app/Http/Controllers/DealSummaryController.php` (if it exposes commission), plus wherever `commission_locked`, `max_commission_percentage`, `referral_commission_*` are serialised for the deal page (grep each name in `app/Http`, `app/Services`).

## Steps
1. `CommissionAccess::canSee(User $viewer, Deal $deal): bool` (memoise per request by deal id + viewer id).
2. At each site, when `! canSee`: `$deal->makeHidden([...])` for the attribute list and set `value_breakdown` commission sub-key to `null` (read the structure of `value_breakdown` first; keep totals/values intact, strip only commission/referral parts).
3. Frontend: where the deal UI renders commission blocks, treat `null` as "not available" (no layout break). Grep `value_breakdown` in `resources/js/Pages/Deals/Redesign` and guard the commission section only.
4. Tests: agent/participant/admin see; team lead sees; RM sees only with toggle; plain teammate/RM-without-toggle/watcher don't; legacy-only viewers unchanged.

# T15 — Remaining surfaces

Goal: **visible-to-me** vs **mine** (D8). Personal dashboards/KPIs/commission summaries are NOT changed.

1. **Reassign rule (D15):** in `LeadContactController` (owner change ~1101, ~1289, bulk ~1939), the deal agent change endpoint(s) (`grep -rn "agentWouldChange" app`), task assignee updates: if the actor's authority comes **only** from team lead (not owner/admin/`edit_*=all`), the new assignee must be a member of the actor's team, else 422. Implement `RecordVisibility::isTeamLead()` + `teamOf()['member_ids']` check in one helper `ReassignmentGuard::assertAllowed(User $actor, int $newOwnerId, Entity $e)`.
2. **Reports/list filters:** `AgentReportScope`, `LeadMetricsService`, `LeadReportController` (~99,~122), `DashboardController` list widgets (not KPI): find where `view_*` scope is hand-applied; use the same `LeadAccess/DealAccess/TaskAccess::applyOwned`. Do not touch functions named `*Summary`/KPI for the logged-in user's own numbers.
3. **API tokens:** no change; verify `ApiV2`/`Api` controllers use `PermissionService` (grep `'lead_owner'` / `view_lead` in `app/Http/Controllers/Api*`); if one hand-rolls ownership, list it in your report (don't fix).
4. **Exports:** `grep -rln "Export" app/Exports | xargs grep -ln "lead_owner\|view_lead"`; any hand-rolled owner filter → use `LeadAccess::applyOwned`.
5. **Notifications for team leads:** per-user opt-in column `notify_team_events` on `agent_team_members` (migration + checkbox in T12 member row; off by default). Wire only: new lead assigned to a member, SLA breach on a member's lead. Use existing notification classes with extra recipients; if there is no obvious hook → **STOP AND ASK**.
Tests per item where feasible (reassign guard: lead can reassign within team, not outside, admin unaffected).

# T16 — Badges & "why can I see this?"

## Backend
`App\Services\Visibility\AccessExplainer::explain(User $viewer, Model $record): array` → list of grant paths: `owner|assigned|participant|watcher|rm|team_lead|team_member{team,level}|role_all`. Endpoint `GET visibility/explain?type=lead|deal|task&id=…` — admin or `manage_agent_teams` only. Also add `access_via` (`team|rm|null`) to lead and deal show payloads (cheap: derive via `AccessExplainer` without extra heavy queries; compute only when viewer is not owner/admin).
## Frontend
- Lead/Deal header: shared `Badge` "Via team" / "Via relationship manager" next to the owner card when `access_via` set; if team grant level is `view`, show read-only state (disable edit affordances using the existing permission props: set `edit_*` props to `none` for that record in the payload — server-side, not client-only).
- Admin-only "Why can I see this?" action in the ⋮ menu (`MoreMenu.tsx`) → shared `Modal` listing explain() output.
- i18n keys + `I18N_DICT_VERSION`.

## Done when (T14–T16)
```bash
vendor/bin/pint <changed php>
php artisan test tests/Feature/Visibility tests/Feature/PackageCommission tests/Feature/HiddenCommissionLevel
npm run v-build
vendor/bin/phpstan analyse --memory-limit=1G
```
