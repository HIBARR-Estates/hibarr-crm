# T02 — Resolver core + shared test schema (STRONG MODEL)

**Depends on:** T01. **Read first:** master brief §4.

## Files
Create:
- `app/Services/Visibility/Ability.php`, `Entity.php`, `RecordVisibility.php` (code in master §4.1)
- `tests/Concerns/BuildsVisibilitySchema.php`
- `tests/Feature/Visibility/RecordVisibilityTest.php`
Edit:
- `app/Providers/AppServiceProvider.php` — add `$this->app->scoped(\App\Services\Visibility\RecordVisibility::class);` next to the `PipelineScopeResolverService` line (~55)

## RecordVisibility behaviour (implement exactly)

- `teamOf(int $userId)`: if `! teamsEnabled()` return `null`. Else one query `AgentTeamMember::where('user_id',$userId)->first()` → null if none. Load team, load `member_ids = AgentTeamMember::where('team_id',…)->pluck('user_id')`. `levels[entity] = member.{col} ?? team.{col}` (both already cast to `TeamVisibilityLevel`); if `role==='lead'` every level is `Manage`. Memoise in a private array keyed by user id.
- `isTeamLead($user)`: `teamOf(id)['role'] === 'lead'`.
- `teammateIds(User|int $viewer, Entity $e, Ability $a)` (normalise: `$viewerId = $viewer instanceof User ? $viewer->id : $viewer`; never query `users`):
  1. `$a === Ability::Owner` → `[]`.
  2. `$t = teamOf($viewer->id)`; null → `[]`.
  3. `$t['levels'][$e->value]->allows($a)` false → `[]`.
  4. Return `array_values(array_diff($t['member_ids'], [$viewer->id]))`.
  (Decision D6 is satisfied because the team lead is a member.)
- `managedLeadIds(int $userId)`: `rmEnabled()` ? `DB::table('lead_relationship_managers')->select('lead_id')->where('user_id',$userId)` : `DB::table('lead_relationship_managers')->select('lead_id')->whereRaw('1 = 0')`.
- `isRelationshipManager($userId,$leadId)`: `rmEnabled() && DB::table(...)->where(...)->exists()`.
- No method may read any other table. No method may throw when tables are empty.

## Shared test schema: `tests/Concerns/BuildsVisibilitySchema.php`
A trait with `buildVisibilitySchema()` / `dropVisibilitySchema()` creating minimal sqlite tables: `users(id, company_id, name, status)`, `leads(id, company_id, lead_owner, added_by, client_name)`, `lead_agents(id, company_id, user_id)`, `deals(id, company_id, lead_id, agent_id, added_by, name)`, `deal_participants(deal_id,user_id)`, `deal_watchers(deal_id,user_id)`, `tasks(id, company_id, added_by, created_by, heading)`, `task_users(task_id,user_id)`, `taskables(task_id, taskable_id, taskable_type)`, `lead_relationship_managers(...)` (all columns from T01), `agent_teams(...)`, `agent_team_members(...)`. Mirror `TeamDownlineTest::createMinimalSchema()` for style (`Config::set('database.default','sqlite')`, `DB::purge`, `DB::reconnect`). Later tasks add tables here only if needed (append, never reorder).

## Tests (`RecordVisibilityTest`, uses the trait + `SetsFeatureFlags`)
Each test sets flags explicitly.
1. flag off, member in team → `teammateIds` = `[]`.
2. no team → `[]`.
3. team lead → all other members for every `Entity` at `Manage`, even when team defaults are `hidden`.
4. member, team default `view` for leads → `teammateIds(leads, View)` = other members; `(leads, Manage)` = `[]`.
5. member override `manage` beats team `hidden`; member override `hidden` beats team `view`.
6. `Ability::Owner` → always `[]`.
7. viewer id never in result.
8. `managedLeadIds` returns only that user's lead ids; RM flag off ⇒ empty.
9. memoisation: second call performs no extra query (`DB::enableQueryLog`).
10. user in no team of another company is not returned (company scoping — create two companies' rows).

## Characterization tests (write now, they gate T03–T07)
`tests/Feature/Visibility/LegacyVisibilityCharacterizationTest.php` — **no DB**, Mockery partial `User`, `PermissionService::checkAccess` with a `Lead` made via `new Lead(['lead_owner'=>5,'added_by'=>6])`: assert today's results for every permission value `all|added|owned|both|none` × {owner, adder, outsider} for rules `['added'=>'added_by','owned'=>'lead_owner']`. 15 assertions. These MUST stay green forever and must not be edited later.

## Done when
```bash
vendor/bin/pint app/Services/Visibility tests/Concerns/BuildsVisibilitySchema.php tests/Feature/Visibility
php artisan test tests/Feature/Visibility
vendor/bin/phpstan analyse --memory-limit=1G
```
All green.

## STOP AND ASK if
A model uses a global scope that makes `AgentTeamMember` queries ignore `company_id` unexpectedly; `FeatureFlags::enabled` cannot be overridden in tests.
