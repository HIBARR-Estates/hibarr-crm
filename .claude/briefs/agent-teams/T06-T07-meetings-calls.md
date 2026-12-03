# T06 — Meetings / follow-ups  &  T07 — Calls, recordings, email

**Depends on:** T02–T04. **Read first:** master §4, F2, F5, F6.

# T06 Meetings

## Facts
- Meetings = `DealFollowUp`. Permission `view_lead_follow_up` has only `all|added|none`. At `added` the code filters `added_by = me` at: `LeadService.php:~245` (raw SQL string `' AND f.added_by = ?'`), `LeadService.php:~364`, `LeadFollowupDataTable.php:~126`, `Deal.php:~310-318` (`follow()`), `LeadContactController.php:~665`.
- Separate mechanism: `DealFollowUp::scopeVisibleToUser` (creator + JSON `participants`) powers personal widgets (`DashboardController:~148`, `DashboardMetricsService`) → **leave unchanged (D8)**.
- Participants JSON means `whereJsonContains` per teammate: acceptable now, optimised in T17.

## Files
Create: `app/Services/Visibility/FollowUpAccess.php`, `tests/Feature/Visibility/FollowUpAccessTest.php`
Edit: the five sites above; `app/Services/MeetingVisibilityService.php` (add `scopeAccessibleToUser`); `app/Http/Controllers/MeetingsController.php` and `MyCalendarController.php` (workspace/calendar list queries only)

## Code
```php
final class FollowUpAccess
{
    /** @return list<int> user ids whose `added_by` meetings I may list: me + teammates (View). */
    public static function addedByIds(User $user): array
    {
        return array_merge([(int) $user->id], app(RecordVisibility::class)->teammateIds($user, Entity::Meetings, Ability::View));
    }
}
```
Add to `MeetingVisibilityService`:
```php
public static function scopeAccessibleToUser(Builder|Relation $query, User $user): Builder|Relation
{
    $ids = FollowUpAccess::addedByIds($user);
    return $query->where(function ($q) use ($ids, $user) {
        $q->visibleToUser((int) $user->id);                      // legacy: creator/participant
        $mates = array_values(array_diff($ids, [(int) $user->id]));
        if ($mates) {
            $q->orWhereIn('added_by', $mates);
            foreach ($mates as $id) { $q->orWhereJsonContains('participants', $id)->orWhereJsonContains('participants', (string) $id); }
        }
    });
}
```
Steps: (1) replace `where('added_by', user()->id)` at the five `added` sites with `whereIn('added_by', FollowUpAccess::addedByIds(user()))`; for the raw-SQL site build `?` placeholders: `implode(',', array_fill(0, count($ids), '?'))` and extend the bindings array in the same order. (2) In `MeetingsController` and `MyCalendarController` find the list queries that call `visibleToUser(` / `MeetingVisibilityService::scopeVisibleToUser` **for the Meetings workspace / calendar only** and switch to `scopeAccessibleToUser`; leave dashboard/personal callers. If unsure whether a caller is personal → **STOP AND ASK**.
RM: no special meeting widening (an RM sees meetings exactly as any viewer with lead access and their own `view_lead_follow_up`).

## Tests
`added` viewer + teammate level view sees teammate's meeting; level hidden doesn't; team lead sees all members'; `all` unaffected; personal `scopeVisibleToUser` unchanged; raw-SQL placeholder count matches bindings.

---

# T07 Calls, recordings, email attach

## Facts
`CallLogService::leadScope` filters deals by `isVisibleToUser` (covered by T04); `TelephonyCallLogController@lead`, `CallRecordingController:451/480`, `TelephonyCallController:87`, `TelephonySoftphoneEventController:181/881` use the `'lead_owner'` sentinel (covered by T03). Decision D11: whoever sees the lead sees calls/recordings. `CallAccess::canPlayRecording(?User $user, ?int $ownerId)` is owner/admin-based.

## Files
Edit (maybe): `app/Support/CallAccess.php`; Tests: `tests/Feature/Visibility/CallAccessGrantsTest.php`, extend nothing else.

## Steps
1. `grep -n "canPlayRecording" -r app` — read every caller. If callers already pass through a lead/deal `checkAccess` before playback (as `CallRecordingController` does), **change nothing** and say so. If playback is authorised solely by `$ownerId === $user->id || admin`, **STOP AND ASK** (D11 implies extending it to lead/deal access).
2. Write `CallAccessGrantsTest` (hand-built schema + `CallLogService::leadScope`): RM of a lead gets that lead's deal ids in `lead_ids/deal_ids`; teammate with deals level `view` gets the teammate's deals; outsider gets none.
3. Email: `EmailAccess:216` only checks `view_lead==='all'`, leave. `Email/Matching/LeadVisibility` done in T03.

## Done when (both)
```bash
vendor/bin/pint <changed files>
php artisan test tests/Feature/Visibility tests/Feature/CallRecordingAccessTest.php tests/Feature/CallLogServiceTest.php
vendor/bin/phpstan analyse --memory-limit=1G
```
