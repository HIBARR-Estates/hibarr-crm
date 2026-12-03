# Agent teams & lead relationship managers — MASTER BRIEF

**Date:** 2026-11-30 · **Repo:** `hibarr-crm` · **Branch:** `feat/agent-teams-visibility` (CLAUDE.md naming; never auto-generated names)
**Task files** (in `.claude/briefs/agent-teams/`): `T01-schema-models-flags.md`, `T02-resolver-and-test-schema.md`, `T03-lead-chokepoint.md`, `T04-deal-chokepoint.md`, `T05-task-chokepoint.md`, `T06-T07-meetings-calls.md`, `T08-T09-T10-relationship-managers.md`, `T11-T12-T13-teams.md`, `T14-T15-T16-commission-surfaces-ui.md`, `T17-T18-hardening-rollout.md`. Files that hold several tasks have a `# Txx` heading per task — do only the one you were asked for. **Read this file + the one task file, then do only that task.**
**Prompt format:** "Implement T03 of `.claude/briefs/agent-teams-and-lead-rms.md`".

---

## STATUS (2026-12-02)

All of T01–T17 are implemented on `feat/agent-teams-visibility`. **None of it has been test-run** (no PHP deps installable in the authoring sessions; every PHP file passes `php -l`). T18 is the rollout checklist below (no code).

Beyond the original task files: RM notifications for owner change / assignment / inbound activity / SLA breach · opt-in team-lead notifications (`agent_team_members.notify_team_events`) · task-assignee reassignment guard · admin "Why can I see this?" modal on the lead menu · `deal_follow_up_participants` derived index (migration + backfill + model sync, JSON fallback when the table is absent) · `VisibilityMatrixTest` · whitespace-only churn reverted in 12 files.

**First thing to do:** run `composer install`, then `php artisan test tests/Feature/Visibility tests/Unit/Visibility` and the full suite; expect to fix what the never-run code breaks.

**Known gaps / decisions left open:**
- Whitespace-only churn remains in `DealsDataTable`, `RecurringTaskController`, `ProposalController` (automatic revert did not apply cleanly).
- Reports/exports audit: `AgentReportScope`/`LeadMetricsService`/report controllers contain no hand-rolled owner visibility rule (they filter by selected agents), so nothing was changed there.
- New UI strings (team settings, RM picker, explain panel, automation fields) are in `pages.agent_teams.*` in all four languages; the saved-view "everyone" rewording is also in de/tr/ru.
- `DealAccess::applyOwned(..., includeParticipants)` is `false` on the deals table and board (their legacy rule never matched participants) so flags-off lists are unchanged; elsewhere it is `true`.
- `TaskAccess::allows` still issues up to two lookups per row on task tables when the RM flag is on (follow-up: resolve once per request).
- `calls_level` stores a value but enforces nothing extra (calls follow lead/deal access).
- Meetings index: a writer that bypasses model events leaves `deal_follow_up_participants` stale; that can only hide a meeting from a teammate. Rebuild by re-running the migration's backfill logic.
- Admin "Why can I see this?" panel is on both the lead and deal menus.

## 0. Rules for the executing model (read first, obey strictly)

1. One task per run. Do not start the next task. Do not "also fix" unrelated things.
2. Only edit files listed under **Files** in your task file. If you believe another file needs editing, **stop and report** instead.
3. **Never edit, delete, skip or loosen a characterization/visibility test to make it pass.** If one goes red, your change is wrong — fix the code, or stop and report.
4. Use only the column types, names and signatures in this brief. Do not invent alternatives.
5. Copy the code skeletons below verbatim, then adapt. They encode decisions already made.
6. Run every command in the task's **Done when**. Report the real output (pass/fail counts). If something fails and you cannot fix it in the task's scope, say so — do not claim success.
7. PHP style: run `vendor/bin/pint <changed files>`. Static analysis: `vendor/bin/phpstan analyse --memory-limit=1G` only if the task says so.
8. Follow `CLAUDE.md` and `AGENTS.md` (i18n two-tier, shared Redesign components first, no Inertia reloads for mutations, no raw hex/inline button colours).
9. When something in the task says **STOP AND ASK**, stop and ask. Do not guess.
10. Commit message: `feat(agent-teams): Txx short description`. Do not open a PR.

---

## 1. Goal

Add two new ways to be granted access to a record, with **zero change for users who are in no team and no RM row**:

1. **Agent teams** — members see teammates' leads/deals/tasks/calls/meetings per team visibility settings; a **team lead** sees *and edits* everything of every member, ignoring the settings.
2. **Lead relationship managers (RMs)** — users assigned to a lead get the same access as the lead owner (edit, not delete/transfer), derived dynamically to everything on that lead.

Teams are **not** MLM (`lead_agents.parent_agent_id`, `agent_hierarchy`) and **not** the HR `App\Models\Team` (department). New tables, new names (`AgentTeam…`).

## 2. Decisions (final — do not reopen)

| # | Decision |
|---|---|
| D1 | Grants **never override role permission**. Role `none` stays `none`; `all` needs nothing; `added` gets no grants. Grants only satisfy the **`owned`** predicate (this includes the `owned` half of `both`). |
| D2 | Team lead: view + edit everything of all members (still bounded by role `edit_*`; a role at `none` stays none). Member: access is opt-in per entity, team default with per-member override. |
| D3 | A teammate's record = they **own or are assigned** to it. Lead→`lead_owner`. Deal→agent user or deal participant. Task→assignee. Meeting→creator/host/participant. Not `added_by` alone. |
| D4 | RM access is **derived dynamically** (EXISTS subquery). Never copied into `deal_participants` etc. |
| D5 | One team per user; no sub-teams. |
| D6 | Members also see their team lead's records when their level ≥ `view`. |
| D7 | A team may exist with no lead (creation and later). Removing/deactivating the last lead is never blocked. No lead ⇒ nobody gets lead bypass. |
| D8 | Personal KPIs/commissions/dashboards stay "mine". Do not touch `DashboardMetricsService` personal queries. |
| D9 | Commission visible to: agent, participants, admins (today) **plus** team lead (of the agent's team) and the lead's RMs (if `can_see_commission`). Watchers excluded. |
| D10 | Partners may be team members/leads. `/agent` workspace out of scope. (See Phase-0 finding F1: inert for now.) |
| D11 | Calls/recordings follow lead/deal access. No extra gate. |
| D12 | RMs get notified of: owner change, new inbound activity, SLA breach. Team leads get nothing unless they opt in per user. |
| D13 | Assignment pools and MLM stay fully separate. |
| D14 | RMs can be assigned by automations; action has `can_see_commission` toggle, default **off**. |
| D15 | Team lead may reassign records **only to members of their own team**. |
| D16 | Leaving a team removes access immediately; records/history untouched. |
| D17 | RM "edit" = `edit_lead` + children. **Delete is owner/admin-only** (also for team leads and RMs). **Owner transfer** is owner/admin-only for RMs; a team lead may transfer only between members of their own team (D15 wins where the two overlap). |
| D18 | Saved views: existing `visibility='team'` → renamed `'global'`; new `'team'` = shared with the viewer's agent team. Ship together. |
| D19 | Audit everything (`AuditLog`); RM changes also `CrmEvent` timeline; admin "why can I see this?" panel. |

**One open item (recommended default applies unless user says otherwise):** `calls_level`. Because calls follow lead/deal access (D11) and the call-log page is gated by `CallAccess::canManageCalls` (admin or `manage_calls=all`), `calls_level` has nothing extra to gate in v1. **Default: store the column and show it in the UI labelled "follows lead & deal access"; enforce nothing extra.**

## 3. Phase-0 findings (already verified — do not redo)

- **F1 Partners:** `RestrictPartnerAccounts` middleware 403s/redirects partners away from `/account/lead-contact`, `/deals`, `/tasks`, `/meetings`, etc. So partner team membership has **no effect on those pages**; it only matters on the `/agent` workspace (out of scope). No conflict with `RestrictPartnerAccountsTest`; just don't add partner exclusions.
- **F2 Call log:** `TelephonyCallLogController@index` passes `null` scope (whole company) but is gated by `CallAccess::canManageCalls`. Not a leak. `@lead` uses `checkAccess(view_lead)` — covered by the lead chokepoint. `CallAccess::canPlayRecording($user, $ownerId)` is owner/admin-based — see T07.
- **F3 `LeadUserNote`:** per-user read/seen marker for notes (`LeadNoteController:119`), not private notes. Ignore.
- **F4 Commission fields on deals:** `value_breakdown` (set at `DealController:975`, `DealController:2490`, `DealGatheringController:401`, `DealGatheringController:566`), plus attributes `commission_locked`, `commission_locked_at`, `max_commission_percentage`, `referral_commission_type`, `referral_commission_value` (latter two already in `Deal::$hidden`).
- **F5 Meeting host:** `DealFollowUp::scopeVisibleToUser` checks only `added_by` + `participants` JSON. Treat host as not covered; T06 does not change it (out of scope), just don't regress.
- **F6 Follow-up permission** `view_lead_follow_up` only has `all|added|none` (no `owned`). Team/RM widening for meetings happens at the `added` sites (T06).
- **F7 Tasks** link to leads/deals via morph pivot `taskables` (`Task::leads()`, `Task::deals()`), not columns. Visibility rules: `TaskVisibilityService::viewPermissionRules()` + `Task::hasOwnedPermission/hasBothPermission/hasAllPermission/hasAddedPermission`.
- **F8 Automations:** `LeadAutomationService.php:150` `match ($action->action_type) {…}` dispatches actions; `DealAutomationService` has its own.

## 4. Architecture — chokepoints, not 100 edits

Everything funnels through a few places. Do **not** rewrite the ~30 `'owned' => 'lead_owner'` rule arrays.

```
PermissionService::applyScope / checkAccess      ← lead sentinel string 'lead_owner' handled here (T03)
Deal::hasTeamMemberAccess / Deal::isVisibleToUser ← deal model methods used by ~25 checkAccess closures (T04)
DealAccess::applyOwned()                          ← replaces ~7 inline whereHas('leadAgent') visibility closures (T04)
TaskAccess / TaskVisibilityService                ← tasks (T05)
FollowUpAccess                                    ← meetings at the 'added' sites (T06)
RecordVisibility (scoped service)                 ← the ONLY place that reads team/RM tables
```

Namespaces: `App\Services\Visibility\{Ability,Entity,RecordVisibility,LeadAccess,DealAccess,TaskAccess,FollowUpAccess,CommissionAccess}`, `App\Enums\TeamVisibilityLevel`.

### 4.1 Core contracts (copy verbatim in T02)

```php
// app/Services/Visibility/Ability.php
enum Ability: string {
    case View = 'view'; case Manage = 'manage'; case Owner = 'owner'; // Owner = delete/transfer: NO grants
    public static function fromPermission(string $permission): self {
        return match (true) {
            str_starts_with($permission, 'delete_') => self::Owner,
            str_starts_with($permission, 'edit_'), str_starts_with($permission, 'add_') => self::Manage,
            default => self::View,
        };
    }
}
// app/Services/Visibility/Entity.php
enum Entity: string {
    case Leads = 'leads'; case Deals = 'deals'; case Tasks = 'tasks'; case Calls = 'calls'; case Meetings = 'meetings';
    public function column(): string { return $this->value.'_level'; }
}
// app/Enums/TeamVisibilityLevel.php
enum TeamVisibilityLevel: string {
    case Hidden = 'hidden'; case View = 'view'; case Manage = 'manage';
    public function allows(\App\Services\Visibility\Ability $a): bool {
        return match ($a) {
            \App\Services\Visibility\Ability::View => $this !== self::Hidden,
            \App\Services\Visibility\Ability::Manage => $this === self::Manage,
            \App\Services\Visibility\Ability::Owner => false,
        };
    }
}
```

```php
// app/Services/Visibility/RecordVisibility.php  — bound `scoped` (mimic AppServiceProvider line ~55 PipelineScopeResolverService)
final class RecordVisibility
{
    public function teamsEnabled(): bool { return FeatureFlags::enabled('crm.agent-teams'); }
    public function rmEnabled(): bool    { return FeatureFlags::enabled('crm.lead-relationship-managers'); }

    /** @return array{team_id:int, role:string, levels:array<string,TeamVisibilityLevel>, member_ids:list<int>}|null  (memoised per user id) */
    public function teamOf(int $userId): ?array;

    public function isTeamLead(User|int $user): bool;

    /**
     * Other users (never includes $viewer) whose records $viewer may access at $ability for $entity.
     * Team lead ⇒ all other members (Manage on all entities, regardless of settings).
     * Member ⇒ all other members iff effective level (override ?? team default) allows $ability.
     * Ability::Owner, flag off, or no team ⇒ [].
     * @return list<int>
     */
    public function teammateIds(User|int $viewer, Entity $entity, Ability $ability): array;   // int = user id (avoids a User query in model methods)

    /** Query builder (illuminate Query\Builder) selecting lead_id for leads $userId is an RM of; RM flag off ⇒ whereRaw('1 = 0'). */
    public function managedLeadIds(int $userId): \Illuminate\Database\Query\Builder;

    public function isRelationshipManager(int $userId, int $leadId): bool;
}
```

**Effective level rule:** `member.{entity}_level ?? team.{entity}_level`. Lead role ⇒ `Manage`.
**Grants never apply when `Ability::Owner`.**
**Flags off ⇒ resolver returns empty/false ⇒ behaviour identical to today.**

### 4.2 Gotcha: `applyScope` vs `checkAccess` closure signatures differ

- `PermissionService::applyScope` calls rule closures as `$rule($query, $user)`.
- `PermissionService::checkAccess` calls them as `$condition($user, $model)`.
Same array key, **opposite argument order**. Never share one closure between the two. String rules (`'lead_owner'`) work in both — that is why the sentinel approach is used.

## 5. Conventions the executor must follow

| Topic | Rule |
|---|---|
| **Column types** | `users.id` **int unsigned** → `unsignedInteger('user_id')`. `leads.id` **int unsigned** → `unsignedInteger('lead_id')`. `deals.id` **bigint unsigned** → `unsignedBigInteger('deal_id')`. `tasks.id` int unsigned. Own tables: `$table->id()` (bigint) and `unsignedInteger('company_id')` — copy `company_id` style from `2026_08_21_113751_create_task_participants_table.php` / a `HasCompany` model migration (check one before writing). Always add FKs with `onDelete('cascade')` for user/lead/team references. |
| **Models** | Extend `BaseModel`, `use HasCompany`, `$guarded = ['id']` or `$fillable`. Copy `AgentHierarchy` / `LeadAgent` style. |
| **Permissions** | Add to `Module::MODULE_LIST` (see `view_team_dashboard` ~line 1735 for the exact array shape) **and** a backfill migration copying `2026_09_05_000001_add_team_dashboard_permission.php`. |
| **Feature flags** | Add strings to `config/features.php` list next to `'crm.team-dashboard'`: `crm.agent-teams`, `crm.lead-relationship-managers`. Check with `FeatureFlags::enabled()`. Tests: `use Tests\Concerns\SetsFeatureFlags;` → `$this->setFeatureFlag('crm.agent-teams', true)`. |
| **Observers** | Register in `app/Providers/EventServiceProvider.php` `$observers` map (see `User::class => [UserObserver::class]` ~line 693). |
| **Tests (pure logic)** | Mockery partial `User` with `->shouldReceive('permission')->with('view_lead')->andReturn('owned')`, as in `tests/Feature/Deals/DealPaymentPermissionTest.php`. No DB. |
| **Tests (needs tables)** | Hand-built sqlite in-memory schema in `setUp()` — copy the pattern from `tests/Feature/Dashboard/TeamDownlineTest.php` / `tests/Feature/CallRecordingAccessTest.php` (`resetSchema()`/`createMinimalSchema()`). The shared schema builder is `tests/Concerns/BuildsVisibilitySchema.php` created in T02; reuse it, never duplicate. |
| **Frontend** | Vite entry; pages under `resources/js/Pages/**`. Shared UI from `resources/js/Components/Redesign/` first (`PeoplePicker`, `AgentPicker`, `Button`, `Modal`, `Badge`, `Switch`, `SettingsPanel`, `SearchableSelect`, `ConfirmDialog`). Hooks: one per mutation (`useLeadOwnerReassign.ts` is the closest model), axios + patch `LeadWorkspaceContext`, return `{action, saving}`. No raw hex; buttons via shared `Button`. Defer non-critical props with `Inertia::defer` + `<Deferred>`. |
| **i18n** | Static copy: add keys to `resources/lang/{eng,de,tr,ru}/*.php`, use `t("pages…")`. Bump `I18N_DICT_VERSION` in `resources/js/lib/i18n.ts`. Dynamic English → `td()`. |
| **Audit** | `App\Models\AuditLog` (see model for fields). Timeline: `LeadObserver::recordTimelineEvent` pattern (~line 342). |

## 6. Task index (execute in order; dependencies in each file)

| Phase | Task | What | Model tier* |
|---|---|---|---|
| 1 Foundation | **T01** | Migrations + models + flags + permissions (RM + teams) | small |
| 1 | **T02** | Enums, `RecordVisibility`, shared test schema, resolver tests | **strong** |
| 2 Chokepoints (grants active only with flag + rows) | **T03** | Lead chokepoint (`PermissionService` sentinel + direct sites) | **strong** |
| 2 | **T04** | Deal chokepoint (`Deal` methods + `DealAccess` + list closures) | **strong** |
| 2 | **T05** | Task chokepoint | **strong** |
| 2 | **T06** | Meeting/follow-up chokepoint | medium |
| 2 | **T07** | Calls/recordings + email attach | medium |
| 3 RM | **T08** | RM backend (controller, routes, observer, notifications, audit, merge) | small |
| 3 | **T09** | RM frontend (lead header picker, hook) | small |
| 3 | **T10** | RM automation action | small |
| 4 Teams | **T11** | Team backend (CRUD, members, overrides, deactivation) | small |
| 4 | **T12** | Team settings UI | small |
| 4 | **T13** | Saved-view rename + new team scope | medium |
| 5 | **T14** | Commission masking | medium |
| 5 | **T15** | Reports/dashboards "visible" vs "mine", exports, API, reassign rule | medium |
| 5 | **T16** | Badges + "why can I see this?" panel | small |
| 6 | **T17** | Test matrix + performance + hardening | **strong** |
| 7 | **T18** | Rollout checklist (no code) | — |

\* "strong" = security-sensitive; use the strongest model available. Everything else is mechanical enough for a smaller model if it follows its task file.

## 7. Out of scope

`/agent` workspace queries (`AgentSearch`, `CallerGlance`, `ContactDeals` own raw queries, `AgentWorkspace\LeadVisibility`, `PortfolioController`) — **note:** because chokepoints live in `PermissionService` and the `Deal` model, workspace code that calls those will pick up grants automatically; code with its own raw queries will not. Do not fix. Sub-teams, multi-team, MLM/commission-calculation changes, pool changes, separate recording gate.
