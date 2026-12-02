# T03 — Lead chokepoint (STRONG MODEL)

**Depends on:** T01, T02. **Read first:** master §4, §4.2.

## Idea
~30 call sites pass `['owned' => 'lead_owner']` to `PermissionService::checkAccess/applyScope`. Instead of editing them, make the **string `'lead_owner'`** mean "owner OR RM OR team grant" **inside `PermissionService`**, when the model/query is a `Lead`. Then fix the handful of sites that bypass `PermissionService`.

## Files
Create: `app/Services/Visibility/LeadAccess.php`, `tests/Feature/Visibility/LeadAccessTest.php`
Edit: `app/Services/PermissionService.php`, `app/Models/Lead.php` (`allLeads`), `app/Services/LeadService.php` (`applyPermissionScope`, ~lines 630-650), `app/DataTables/LeadContactDataTable.php` (lines ~224, ~233), `app/Services/MeetingVisibilityService.php` (`schedulableLeadsQuery`, lines ~131-139), `app/Http/Controllers/ProposalController.php` (line ~81: read context first), `app/Email/Matching/LeadVisibility.php` (`canSee`)

**Do NOT edit** (personal "mine" semantics, D8, or routing): `DashboardMetricsService` lines ~160/~732, `SoftphoneCallPoolAgent:193`, `MeetingAttendanceConfirmationService:155`, anything under `app/Services/AgentWorkspace`, `app/Support/TaskPresenter.php`.

## 1. `LeadAccess` (copy)
```php
final class LeadAccess
{
    public const OWNER_RULE = 'lead_owner';

    public static function allows(Lead $lead, User $user, Ability $ability): bool
    {
        if ($lead->lead_owner !== null && (int) $lead->lead_owner === (int) $user->id) {
            return true;
        }
        if ($ability === Ability::Owner) {            // delete/transfer: owner only
            return false;
        }
        $rv = app(RecordVisibility::class);
        if ($lead->lead_owner !== null
            && in_array((int) $lead->lead_owner, $rv->teammateIds($user, Entity::Leads, $ability), true)) {
            return true;
        }
        return $rv->isRelationshipManager((int) $user->id, (int) $lead->id);
    }

    /** Adds "owner OR teammate-owned OR RM" as ONE nested where group on a leads query. */
    public static function applyOwned(Builder $q, User $user, Ability $ability, string $table = 'leads'): void
    {
        $q->where(function ($w) use ($user, $ability, $table) {
            $w->where("$table.lead_owner", $user->id);
            if ($ability === Ability::Owner) {
                return;
            }
            $rv  = app(RecordVisibility::class);
            $ids = $rv->teammateIds($user, Entity::Leads, $ability);
            if ($ids !== []) {
                $w->orWhereIn("$table.lead_owner", $ids);
            }
            if ($rv->rmEnabled()) {
                $w->orWhereIn("$table.id", $rv->managedLeadIds((int) $user->id));
            }
        });
    }
}
```

## 2. `PermissionService` edits (exact)
In `checkAccess`, the `$evaluate` closure needs `$permissionName`: change `use ($user, $model)` → `use ($user, $model, $permissionName)`, and replace the `is_string($condition)` branch:
```php
if (is_string($condition)) {
    if ($condition === LeadAccess::OWNER_RULE && $model instanceof Lead) {
        $result = LeadAccess::allows($model, $user, Ability::fromPermission($permissionName));
    } else {
        $result = ($model->{$condition} == $user->id);   // unchanged
    }
}
```
In `applyScope`, `$applyRule` needs `$permissionName`: `use ($user, $permissionName)`, and:
```php
if (is_string($rule)) {
    if ($rule === LeadAccess::OWNER_RULE
        && method_exists($q, 'getModel') && $q->getModel() instanceof Lead) {
        LeadAccess::applyOwned($q, $user, Ability::fromPermission($permissionName));
    } else {
        $q->where($rule, $user->id);                      // unchanged
    }
} elseif (is_callable($rule)) { $rule($q, $user); }
```
Note: `added` rule and `all/none/added` permission paths are untouched ⇒ D1 holds (grants only via `owned`/`both`).

## 3. Direct sites (read ~15 surrounding lines of each before editing)
Pattern to replace — `owned`: `->where('lead_owner', user()->id)`; `both`: `->where(fn($q)=>$q->where('lead_owner', user()->id)->orWhere('added_by', user()->id))`.
- Owned branch → `LeadAccess::applyOwned($query, user(), Ability::View)`.
- Both branch → `$query->where(function ($q) { LeadAccess::applyOwned($q, user(), Ability::View); $q->orWhere('leads.added_by', user()->id); })` (keep the same table qualification as the surrounding query; `leads.` prefix is safe).
- `LeadVisibility::canSee`: replace `$owns` with `LeadAccess::allows($lead, $user, Ability::View)`; keep `$added` as is.
- If a site's logic differs from these patterns → **STOP AND ASK**.

## 4. Tests `LeadAccessTest` (uses `BuildsVisibilitySchema`, Mockery `User` partial for `permission()`)
Matrix — viewer `permission('view_lead')='owned'`, flags on:
| Case | `checkAccess` view | `applyScope` ids |
|---|---|---|
| owner | allow | included |
| outsider | deny | excluded |
| RM of lead | allow | included |
| teammate, level view | allow (view) / **deny (edit)** | included |
| teammate, level manage | allow edit | included |
| team lead | allow view+edit all members' leads | all members' |
| any grant, `delete_lead` | deny (except owner) | — |
| role `none` | deny always (even team lead / RM) | empty |
| role `added` | only `added_by` (no grants) | |
| role `both` | owner OR added OR grants | |
| flags off | identical to legacy | |
Plus: `applyScope` with a pre-existing `->where('company_id',1)` still ANDs correctly (grouping check: assert generated SQL contains one parenthesised OR group).

## Done when
```bash
vendor/bin/pint app/Services/PermissionService.php app/Services/Visibility app/Models/Lead.php app/Services/LeadService.php app/DataTables/LeadContactDataTable.php app/Services/MeetingVisibilityService.php app/Http/Controllers/ProposalController.php app/Email/Matching/LeadVisibility.php
php artisan test tests/Feature/Visibility          # incl. untouched characterization suite
php artisan test tests/Feature/LeadMergeEndpointTest.php tests/Feature/LeadContactMethodEndpointTest.php
vendor/bin/phpstan analyse --memory-limit=1G
```
All green; characterization test file has **zero diff**.
