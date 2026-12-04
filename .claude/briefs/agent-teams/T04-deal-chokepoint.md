# T04 — Deal chokepoint (STRONG MODEL)

**Depends on:** T02 (T03 recommended first). **Read first:** master §4.

## Idea
~25 `checkAccess` closures already call `$deal->isVisibleToUser()` (view) or `$deal->hasTeamMemberAccess()` (edit). Change those two **model methods** and they all inherit the grants. Separately replace the few *list-query* `whereHas('leadAgent'…)` visibility closures with one helper.

## Files
Create: `app/Services/Visibility/DealAccess.php`, `tests/Feature/Visibility/DealAccessTest.php`
Edit: `app/Models/Deal.php` (`hasTeamMemberAccess` ~235, `isVisibleToUser` ~248), `app/Http/Controllers/DealController.php` (~306, ~375, ~411), `app/DataTables/DealsDataTable.php` (~413), `app/Http/Controllers/LeadBoardController.php` (**only** the 4 visibility closures that use `$user`: ~539, ~642, ~725, ~835), `app/Services/MeetingVisibilityService.php` (`schedulableDealsQuery`, ~93-110)

**Do NOT touch** the `whereHas('leadAgent', … $request …)` closures in `LeadBoardController` (~180, 197, 365, 551, 624, 707, 794) — those are user-chosen *filters*, not visibility. Do not touch `DealFilters.php`, `AgentSearch`, `PortfolioController`, `MeetingAttendanceConfirmationService`.

## 1. `DealAccess` (copy)
```php
final class DealAccess
{
    /** Same set as today's `owned` closure: agent OR participants (+ watchers for View) — widened by team + RM. */
    public static function applyOwned(Builder $q, User $user, Ability $ability): void
    {
        $rv  = app(RecordVisibility::class);
        $ids = array_merge([(int) $user->id], $rv->teammateIds($user, Entity::Deals, $ability));
        $q->where(function ($w) use ($ids, $user, $ability, $rv) {
            $w->whereHas('leadAgent', fn ($a) => $a->whereIn('user_id', $ids))
              ->orWhereHas('dealParticipants', fn ($p) => $p->whereIn('users.id', $ids));
            if ($ability === Ability::View) {
                $w->orWhereHas('dealWatchers', fn ($x) => $x->where('users.id', $user->id));
            }
            if ($ability !== Ability::Owner && $rv->rmEnabled()) {
                $w->orWhereIn('deals.lead_id', $rv->managedLeadIds((int) $user->id));
            }
        });
    }

    /** Grants beyond the legacy agent/participant/watcher rules. Legacy checks stay in Deal. */
    public static function allows(Deal $deal, int $userId, Ability $ability): bool
    {
        if ($ability === Ability::Owner) { return false; }
        $rv = app(RecordVisibility::class);
        $assigned = array_filter(array_merge(
            [$deal->leadAgent?->user_id],
            $deal->dealParticipants->pluck('id')->all(),
        ));
        if (array_intersect(array_map('intval', $assigned), $rv->teammateIds($userId, Entity::Deals, $ability))) {
            return true;
        }
        return $deal->lead_id !== null && $rv->isRelationshipManager($userId, (int) $deal->lead_id);
    }
}
```

## 2. `Deal` model (append after existing logic; do not remove legacy checks)
```php
public function hasTeamMemberAccess(int $userId): bool
{
    if (/* existing agent check */ || /* existing participant check */) { return true; }
    return DealAccess::allows($this, $userId, Ability::Manage);
}
public function isVisibleToUser(int $userId): bool
{
    if ($this->hasTeamMemberAccess($userId)) { return true; }
    if (/* existing watcher check */) { return true; }
    return DealAccess::allows($this, $userId, Ability::View);
}
```
Keep the existing early-return structure; only add the final `DealAccess` fallbacks.

## 3. List sites
For each listed site: read ~20 lines around it. If the closure is exactly "agent OR participants OR watchers" (as in `MeetingVisibilityService::schedulableDealsQuery`, whose `owned` closure has signature `($q, User $user)`), replace the **closure body** with `DealAccess::applyOwned($q, $user, Ability::View)` (keep the closure signature!). If it differs in any way → **STOP AND ASK**. For sites that apply it directly on `$query` with `$user` in scope, call `DealAccess::applyOwned($query, $user, Ability::View)`.

## 4. Tests `DealAccessTest`
Matrix with `permission('view_deals')='owned'`: agent, participant, watcher(view only), outsider, RM of the deal's lead (view+edit), teammate-agent level view (view yes / edit no), level manage, team lead (all), role `none` (deny all), delete → owner-path only (no `DealAccess` grant), flags off = legacy. Also assert `Deal::hasTeamMemberAccess` for watcher stays **false** (legacy). Assert list scope SQL for watcher-only viewer includes the watcher branch only for `Ability::View`.

## Done when
```bash
vendor/bin/pint app/Models/Deal.php app/Services/Visibility app/Http/Controllers/DealController.php app/DataTables/DealsDataTable.php app/Http/Controllers/LeadBoardController.php app/Services/MeetingVisibilityService.php
php artisan test tests/Feature/Visibility tests/Feature/Deals
vendor/bin/phpstan analyse --memory-limit=1G
```
