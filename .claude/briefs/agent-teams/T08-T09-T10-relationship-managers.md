# T08 RM backend · T09 RM frontend · T10 RM automation

**Depends on:** T01–T04 (access already derives from the table). **Read first:** master §2 (D4, D9, D12, D14, D17, D19), §5.

# T08 — RM backend

## Files
Create: `app/Http/Controllers/LeadRelationshipManagerController.php`, `app/Observers/LeadRelationshipManagerObserver.php`, `app/Notifications/LeadRelationshipManagerAssigned.php`, `tests/Feature/Visibility/LeadRelationshipManagerEndpointTest.php`
Edit: `routes/web.php` (lead routes group: `grep -n "lead-contact" routes/web.php`), `app/Providers/EventServiceProvider.php` (observer), `app/Observers/LeadObserver.php` (owner change dedupe, ~line 295-345), `app/Http/Controllers/LeadMergeController.php` (union RMs), `app/Http/Controllers/LeadContactController.php` (bulk owner change ~1939-1951: dedupe) and show payload (deferred `relationshipManagers` prop — find where the lead redesign props are built, ~line 380-520)

## Endpoints (JSON, `company()` scoped, 404 on cross-company)
- `GET  lead-contact/{lead}/relationship-managers` → `[{id,name,image,source,can_see_commission,assigned_by}]`
- `POST lead-contact/{lead}/relationship-managers` body `{user_ids:int[], can_see_commission?:bool}` → returns list. 
- `DELETE lead-contact/{lead}/relationship-managers/{user}` → 204.
Route names `lead-contact.relationship-managers.{index,store,destroy}`.

## Rules (each needs a test)
1. Gate: `crm.lead-relationship-managers` flag else 404. Caller must be: admin, OR have `manage_lead_relationship_managers` ≠ none, OR be the lead's owner. Otherwise 403 (`abort_403`).
2. Caller must also pass `checkAccess(user(), 'view_lead', $lead, ['added'=>'added_by','owned'=>'lead_owner'])`.
3. Reject: the lead owner (silently skip), duplicates (idempotent), inactive users, users of another company. Partners allowed (D10).
4. Manual assignment: `source='manual'`, `can_see_commission=true` unless body says otherwise; `assigned_by = user()->id`.
5. Changing `lead_owner` to a user who is an RM deletes that RM row (put in `LeadObserver` where `lead_owner_changed` is already handled, and in the bulk update at `LeadContactController` ~1939 which uses `Lead::whereIn(...)->update()` and bypasses observers — add explicit dedupe there).
6. Merge (`LeadMergeController`): union RMs onto the kept lead (skip if user is the kept owner), delete merged lead's rows.
7. Audit: `AuditLog` row on add/remove (old/new values). `CrmEvent` timeline entry `lead_relationship_manager_added|removed` via the same helper `LeadObserver::recordTimelineEvent` uses (copy the call shape at ~line 342; if the event type must be registered in `CrmEventType`, add a seeder/migration entry copying how `lead_owner_changed` is registered — grep `lead_owner_changed`).
8. Notifications (D12): on add → notify the new RM (`LeadRelationshipManagerAssigned`, mail+database like `NewLeadCreated`). Key events to RMs: extend recipients where `lead_owner` is notified in `LeadObserver` (owner change ~line 67/295) and in SLA breach code — grep `lead_owner`/`leadOwner` in `app/Listeners`, `app/Notifications`: add `relationshipManagers` **only** for: owner change, new inbound communication activity, SLA breach. Do not add RMs elsewhere.
9. No delete or owner-transfer rights flow from RM: assert `LeadContactController` delete/update-owner remain `Ability::Owner`/owner-only (T03 covers delete; for owner change grep `change_owner`/`lead_owner` update at ~1101, ~1289: add `abort_403` unless admin/owner/`edit_lead=all`).

# T09 — RM frontend

## Files
Create: `resources/js/Pages/Leads/Redesign/hooks/useLeadRelationshipManagers.ts`, `resources/js/Pages/Leads/Redesign/components/header/LeadRelationshipManagers.tsx`
Edit: `resources/js/Pages/Leads/Redesign/components/header/LeadOwnerCard.tsx` (render the new component beside the owner), `resources/js/Pages/Leads/Redesign/context/LeadWorkspaceContext.tsx` (add `relationshipManagers` state), `resources/js/Pages/Leads/Redesign/LeadViewRedesign.tsx` (`<Deferred data="relationshipManagers" fallback={…}>` + seed context), `resources/js/Pages/Leads/Redesign/types.ts`, `resources/lang/{eng,de,tr,ru}/pages.php`, `resources/js/lib/i18n.ts` (bump `I18N_DICT_VERSION`)

## Steps
1. Model the hook on `useLeadOwnerReassign.ts` (read it first): returns `{ add(userIds), remove(userId), saving }`, axios to the T08 routes, patches `LeadWorkspaceContext` from the response, **no `router.reload`**.
2. Component: `AvatarStack` (shared) of RMs + "+" button opening `PeoplePicker` (shared; `exclude=[owner.id, ...rmIds]`; people list from the existing agent list prop used by the owner picker — read `LeadOwnerCard.tsx` to reuse it). Remove via `RowActionMenu`/`ConfirmDialog`. Show only when user may manage (prop from server `permissions.manage_relationship_managers`). Use shared `Button`/`Badge`; no raw colours.
3. i18n: add keys under `pages.leads.relationshipManagers.*` in all four languages (title, add, remove, confirmRemove, sourceAutomation, none). Bump `I18N_DICT_VERSION`.
4. Server prop `permissions.manage_relationship_managers` + deferred `relationshipManagers` come from T08's show payload edit.

No JS test runner exists. Verify with `npm run v-build` (must compile) and describe the manual check.

# T10 — RM automation action

## Files
Edit: `app/Services/LeadAutomationService.php` (the `match ($action->action_type)` at ~150), `app/Services/AutomationFieldCatalog.php`, the lead-automation action config UI (`grep -rn "action_type" resources/js | head` to find the builder), `resources/lang/*`, maybe `app/Models/LeadAutomationAction.php`; tests: extend `tests/LeadAutomationTestCase.php` style in a new file `tests/Feature/Visibility/AutomationAssignRmTest.php`

## Steps
1. Read how ONE existing simple action is implemented end-to-end (service `match` arm → config keys in `AutomationFieldCatalog` → builder UI). Add `assign_relationship_manager` mirroring it, config: `{user_id:int, can_see_commission:bool=false}`.
2. Arm: skip if the user is the owner or already an RM; create row with `source='automation'`, `assigned_by=null`, `can_see_commission` from config (default false); respect RM flag; write the same audit/timeline as T08 (reuse a shared service method — extract `LeadRelationshipManagerService::assign(Lead,int,string $source,bool $commission,?int $by)` and have T08's controller call it too).
3. Deal automations: **do not add** (RMs are lead-level).
4. If there is no comparable simple action to mirror → **STOP AND ASK**.

## Done when (all three)
```bash
vendor/bin/pint <changed php>
php artisan test tests/Feature/Visibility tests/Feature/LeadMergeEndpointTest.php
npm run v-build
vendor/bin/phpstan analyse --memory-limit=1G
```
