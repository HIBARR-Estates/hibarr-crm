# T17 Test matrix & hardening (STRONG MODEL) · T18 Rollout

**Depends on:** all previous. **Read first:** master §2, §4.

# T17

## 1. Full matrix test — `tests/Feature/Visibility/VisibilityMatrixTest.php`
Data-provider driven, hand-built schema (`BuildsVisibilitySchema`). Actors: owner, adder-only, outsider, RM(toggle on), RM(toggle off), team lead, member@hidden, member@view, member@manage, member with override beating team default, role-`none` user who is also team lead, partner member, admin.
Entities × operations: lead {list scope, show gate, edit gate, delete gate}, deal {list, show, edit, commission visible}, task {list, show, edit}, meeting {added-list}.
Assert the truth table from master §2 (D1–D6, D9, D17). Include: **flags off ⇒ every cell equals legacy**; cross-company isolation; leaving a team revokes immediately (change membership between two calls in the same test; `app(RecordVisibility::class)` is `scoped`, so use `$this->app->forgetInstance(RecordVisibility::class)` between calls).

## 2. Performance
- Add composite/other indexes only if `EXPLAIN` on sqlite/MySQL shows scans: `agent_team_members(company_id,user_id)` exists (unique); `lead_relationship_managers(user_id)` exists.
- Query-count test: lead list scope for a 50-member team lead adds **≤ 3** queries vs. a non-team user (`DB::enableQueryLog`), and `RecordVisibility` memoises (no duplicate `agent_team_members` queries per request).
- Meetings JSON participants: replace `orWhereJsonContains` loops (T06 `scopeAccessibleToUser`) with a `deal_follow_up_participants(follow_up_id,user_id)` pivot: migration + backfill from the JSON column (chunked) + keep JSON writes in sync in the model's saving hook (grep where `participants` is written: `grep -rn "'participants'" app | head`). **STOP AND ASK** before changing writers — present the writer list first.

## 3. Guard test
`tests/Unit/Visibility/NoHandRolledLeadOwnerRuleTest.php`: scan `app/` (excluding `app/Services/Visibility`, `AgentWorkspace`, `DashboardMetricsService`, `SoftphoneCallPoolAgent`, `MeetingAttendanceConfirmationService`, `TaskPresenter`, `PermissionService`) for `where('lead_owner', user()->id)`/`$user->id`; fail with file:line. Allow-list anything legitimately personal, with a comment.

## 4. Docs
Add a short "Record visibility" section to `AGENTS.md`/`CLAUDE.md`: all new ownership rules go through `RecordVisibility` + `LeadAccess/DealAccess/TaskAccess/FollowUpAccess`; never hand-roll `lead_owner` checks.

## Done when
```bash
vendor/bin/pint --test
php artisan test
vendor/bin/phpstan analyse --memory-limit=1G
```
(Full suite must be at least as green as before this work; report any pre-existing failures separately with names.)

# T18 — Rollout (checklist, no code)
- [ ] Enable `crm.lead-relationship-managers` in staging; run T08–T10 manual path: add RM → RM sees/edits lead & children, cannot delete/transfer, gets notifications.
- [ ] Enable `crm.agent-teams` in staging **together with** T13 migration (saved-view rename). Verify existing shared views still visible as "Global".
- [ ] **Deploy the code and run `php artisan migrate` in the same release step** (migrations first is fine). The saved-view migration renames `team` → `global` and adds `team_id`; code and migration out of order leaves company-shared saved views invisible until the other half lands.
- [ ] Pilot company: create team; test lead / member@hidden / member@view / member@manage; confirm commission masking; confirm `AuditLog` rows; confirm "why can I see this?".
- [ ] Compare visible-record counts per existing user before/after enabling flags on a prod-like dataset (must be identical for users outside teams/RM).
- [ ] Monitor 403 rate, slow queries on lead/deal/task lists, support tickets for a week.
- [ ] Rollback: flags off ⇒ resolver returns empty/false ⇒ identical to legacy; tables stay.
