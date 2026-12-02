# T05 — Task chokepoint (STRONG MODEL)

**Depends on:** T02. **Read first:** master §4, F7.

## Facts
- Task `owned` = assignee (`task_users`), `added` = `added_by`/`created_by`. Tasks attach to leads/deals via morph pivot `taskables` (`Task::leads()`, `Task::deals()`).
- Rules live in `TaskVisibilityService::viewPermissionRules()` (applyScope-style closures `($q, User $user)`), `TaskVisibilityService::userCanViewTask()`, and `Task::hasOwnedPermission/hasBothPermission` (read them: `grep -n "function has.*Permission" app/Models/Task.php`).
- `Task::scopeVisibleToUser` and `Task::scopeAssignedToUser` are **personal** ("mine", used by dashboards): **do not change them** (D8).

## Files
Create: `app/Services/Visibility/TaskAccess.php`, `tests/Feature/Visibility/TaskAccessTest.php`
Edit (part A): `app/Services/TaskVisibilityService.php`, `app/Models/Task.php` (permission helpers only), `app/Http/Controllers/TaskController.php` (show/edit gates only)
Edit (part B, after A is green): `app/DataTables/TasksDataTable.php`, `ArchiveTasksDataTable.php`, `RecurringTasksDataTable.php`, `WaitingForApprovalDataTable.php`, `app/Http/Controllers/TaskBoardController.php`, `TaskCalendarController.php`, `RecurringTaskController.php`, `app/Services/TaskService.php`, `app/Http/Controllers/MyCalendarController.php` (~92 only)

## `TaskAccess` (copy)
```php
final class TaskAccess
{
    /** Assignee ∈ {me + teammates}  OR  task linked to a lead I'm RM of  OR  to a deal of such a lead. */
    public static function applyOwned(Builder $q, User $user, Ability $ability): void
    {
        $rv  = app(RecordVisibility::class);
        $ids = array_merge([(int) $user->id], $rv->teammateIds($user, Entity::Tasks, $ability));
        $q->where(function ($w) use ($ids, $user, $ability, $rv) {
            $w->whereHas('users', fn ($u) => $u->whereIn('users.id', $ids));
            if ($ability !== Ability::Owner && $rv->rmEnabled()) {
                $managed = $rv->managedLeadIds((int) $user->id);
                $w->orWhereHas('leads', fn ($l) => $l->whereIn('leads.id', $managed))
                  ->orWhereHas('deals', fn ($d) => $d->whereIn('deals.lead_id', $managed));
            }
        });
    }

    public static function allows(Task $task, User $user, Ability $ability): bool { /* same logic on a loaded model:
        assignee ids ∩ ({me} ∪ teammateIds) ≠ ∅, or RM of any linked lead / of lead_id of any linked deal */ }
}
```
For `Ability::Manage` the viewer needs team level `manage` (handled by `teammateIds`).

## Steps
**Part A**
1. In `viewPermissionRules()['owned']` closure: keep signature `function ($q, User $user)`; replace body with `TaskAccess::applyOwned($q, $user, Ability::View)`.
2. In `userCanViewTask(...)`: the `'owned'`/`'both'` branches compare `$taskUserIds`; add `|| TaskAccess::allows($task, $user, Ability::View)`.
3. In `Task::hasOwnedPermission` / `hasBothPermission`: add `|| TaskAccess::allows($this, user(), …)` (Ability from the permission being checked: view_tasks→View, edit_tasks→Manage; if the helper can't tell which, **STOP AND ASK**).
4. `TaskController` lines ~565 and ~722 already call `$deal->isVisibleToUser` (T04 covers). Only touch other gates if they hand-roll `task_users`.
**Part B** — for each file: `grep -n "permission('view_tasks')\|task_users\|'owned'" <file>`; at each hand-rolled `owned`/`both` branch replace the assignee clause with `TaskAccess::applyOwned($query, user(), Ability::View)` (keep `added` branches). If a branch joins `task_users` instead of using the relation (e.g. `join('task_users'…)->where('task_users.user_id', user()->id)`), **do not** change it blindly: add a `STOP AND ASK` comment in your report with file:line.

## Tests `TaskAccessTest`
assignee, creator(`added`), outsider, teammate view/manage, team lead, RM via lead-linked task, RM via deal-linked task, role `none`, flags off=legacy, `scopeVisibleToUser` unchanged for a teammate (still excludes).

## Done when
```bash
vendor/bin/pint <changed files>
php artisan test tests/Feature/Visibility tests/Unit/Support/TaskPresenterRelationsTest.php tests/TaskLifecycleTestCase.php
vendor/bin/phpstan analyse --memory-limit=1G
```
