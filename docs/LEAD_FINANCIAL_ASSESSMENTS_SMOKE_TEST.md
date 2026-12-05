# Lead financial assessments: staging smoke test

Run this on **staging** before enabling `crm.lead-financial-assessments` anywhere else. The feature was built and tested in an environment that could not boot the full app, so none of it has been run against MySQL, real HTTP, the scheduler or a browser. This checklist is what closes that gap.

Background and design: `docs/LEAD_FINANCIAL_ASSESSMENTS.md` and `.claude/briefs/lead-financial-assessments.md`.

How to use it: work top to bottom (later sections reuse data from earlier ones). Tick a box only when the **Expect** line is what you saw. Anything else is a finding: note it in the log at the bottom, with what you did and what happened. A section marked **STOP** blocks the rest if it fails.

Time needed: about 90 to 120 minutes, two people (one with admin rights, one without).

---

## 0. Before you start

### 0.1 Environment

- [ ] Staging runs the branch `feat/lead-financial-assessments` (commit `1efbcc55` or later). Note the commit: `______`
- [ ] Database backup or snapshot taken, so the new tables can be dropped again if needed.
- [ ] `COINGECKO_API_KEY` is set (or `COINMARKETCAP_API_KEY` with `CRYPTO_RATE_PROVIDER=coinmarketcap`). Never paste the key into a ticket or chat.
- [ ] The queue worker and the scheduler (`php artisan schedule:run` every minute) are running.
- [ ] Browser console open (F12) for the whole test. Every red error is a finding.

### 0.2 Migrations (**STOP** on any error)

Run `php artisan migrate --force` and read the output.

- [ ] All of these run without error:
  - `2026_11_25_100000_create_financial_assessment_config_tables`
  - `2026_11_25_100100_create_financial_assessments_tables`
  - `2026_11_25_100200_add_financial_assessment_settings_to_lead_setting`
  - `2026_11_25_100300_seed_financial_assessment_defaults`
  - `2026_11_26_100000_add_target_options_to_qualification_field_mappings`
  - `2026_11_27_100000_add_stale_notified_for_to_lead_financial_summaries`
  - `2026_12_02_100000_add_lead_financial_permissions`
  - `2026_12_03_100000_grant_lead_financial_permissions_from_lead_permissions`
- [ ] Running `php artisan migrate --force` a second time reports nothing to migrate.
- [ ] The tables exist: `financial_assessment_kinds`, `financial_assessment_line_types`, `financial_crypto_assets`, `financial_assessments`, `financial_assessment_lines`, `lead_financial_summaries`.

### 0.3 Test people, roles and data

Create these once and reuse them. Use test records only, never real leads.

| Name used below | What it is |
| --- | --- |
| **Admin** | A company admin user |
| **Viewer** | A user whose role has `view_lead` (all) and **no** financial permissions. The migration gives every lead-permission holder the financial permissions, so **remove** them from this role (and from the user's own permissions) before testing |
| **Collector** | A role with `view_lead`, `edit_lead` and `view_lead_financials` + `edit_lead_financials` only |
| **Finaliser** | A role with `view_lead`, `edit_lead` and all three financial permissions |
| **Owner-only** | A user with `view_lead` = owned, `edit_lead` = owned and all three financial permissions |
| **Lead A, B, C, D, E** | Five test leads (names like `ZZ Smoke A`), all owned by Admin |
| **Lead O** | A test lead owned by Owner-only |

- [ ] The roles above exist (Settings > Role Permissions). Confirm the three financial permissions appear in the **Leads** module list.
- [ ] Company admins hold all three permissions (check one admin's role).
- [ ] **Carry-over:** a role that had `view_lead` and `edit_lead` before the migration now has all three financial permissions; a role with `view_lead` only has just `view_lead_financials`; a role with leads switched off has none. Check one role of each kind (and one individual user with a personal permission set).
- [ ] A **new** employee role created after the migration starts with all three (Role Permissions > reset to default also does this).

---

## 1. Feature flag and the off switch (**STOP** if the flag does not gate everything)

With the flag **off**:

- [ ] A lead page shows no **Financials** tab and no financial card on Overview.
- [ ] `GET /account/lead-contact/{leadId}/financial` returns 404.
- [ ] The Leads list has no "Available now" column, and the filter modal has no **Financial** section.
- [ ] `GET /api/v1/lead-fields` (with a valid token) lists no `assessment.*` fields.
- [ ] `GET /api/v1/leads/{leadId}/financial-assessments` returns 404.
- [ ] The automation builder shows no "Financial Assessment ..." triggers and no **Lead Financial** field group.

Now switch the flag **on** and reload.

- [ ] The Financials tab appears on a lead page (as Admin).
- [ ] No errors in the browser console or the Laravel log.

---

## 2. Settings: kinds, types and crypto (Admin)

Settings > Leads > **Financial assessments**.

- [ ] Four default kinds are listed (Income, Saving asset, Funding source, Commitment), each with its default types (for example Salary, Bank, Crypto, Rent, Mortgage).
- [ ] Add a kind (`Smoke kind`, role Income) and a type under it (`Smoke type`, frequency Monthly, certainty Likely). Both save and appear.
- [ ] Rename the type. The change persists after a reload.
- [ ] Deactivate the type. It disappears from the list of active types but is not deleted.
- [ ] Set the reporting currency to EUR and "refresh after" to 90 days. Save, reload: both persist.
- [ ] The crypto section shows the key as **set** and the provider you configured.
- [ ] Press **Test rate fetch**. Expect a success message with a BTC rate. (Failure here means crypto lines cannot be finalised: stop and fix the key.)
- [ ] Enable or add a second crypto ticker (for example ETH) if offered. It saves.

---

## 3. The lead page: collect, finalise, verify (Finaliser, on Lead A)

### 3.1 Empty state and first assessment

- [ ] Financials tab shows an empty state with **Start assessment**.
- [ ] Click it. A drawer opens with a draft, listing every active kind with its types.
- [ ] Add: Salary 6,500 EUR monthly confirmed; Bank 42,000 EUR confirmed; Mortgage 1,450 EUR monthly confirmed.
- [ ] Add a crypto line: Crypto 0.4 BTC confirmed. The line shows a **live indicative rate** and a converted EUR amount.
- [ ] Edit an amount, tab away. The drawer shows "Saving..." then "Saved". Reload the page: the draft and your edit are still there.
- [ ] Close with **Save and close**. The tab shows a draft banner, and no figures are counted yet.

### 3.2 Finalise

- [ ] Reopen, click **Review and finalise**. The dialog shows the totals, the rates that will be frozen, and what finalising does.
- [ ] Finalise. The tab now shows the assessment as **Final** with the stat cards (available now, monthly income, commitments, disposable, projected, uncertain).
- [ ] Check the numbers by hand: monthly income 6,500; commitments 1,450; disposable 5,050; available now = 42,000 + the BTC value in EUR (not the salary).
- [ ] The Overview tab shows a snapshot card with the same available-now figure.
- [ ] The history rail lists the assessment with its date and source.

### 3.3 Missing rate blocks finalising

- [ ] Start an update, then add a crypto line in a ticker that is not enabled (or temporarily clear the provider key). Try to finalise.
- [ ] Expect: finalising is refused, the missing currency is named, and the dialog offers **Retry** or a **manual rate**. Nothing is finalised.
- [ ] Enter a manual rate and finalise. It succeeds. Remove the extra line afterwards if you do not want it.

### 3.4 Verify

- [ ] Click **Mark as verified** on the current assessment. A verified badge with your name and the time appears.
- [ ] The button disappears once verified.

### 3.5 Update, carry-forward and compare

- [ ] Click **Update assessment**. A new draft opens with every line **copied** and marked as such.
- [ ] Change Salary to 7,000, add a Pension line, leave the rest. The drawer shows counts of edited / new / unchanged.
- [ ] Finalise. The new assessment becomes current; the previous one is listed as **Superseded** in the history.
- [ ] Open **Compare assessments**. Salary shows raised, Pension shows new, others unchanged. The trend chart renders.
- [ ] Open the superseded assessment from the history: its original figures are unchanged (nothing was overwritten).

### 3.6 Override

- [ ] Start another update. In the finalise dialog, override "available now" with a value and give no reason. Expect a validation error: a reason is required.
- [ ] Add a reason and finalise. The tab shows the overridden figure with the override marked, and the calculated figure is still visible.

### 3.7 Discard and concurrency

- [ ] Start a draft, press **Discard draft**, confirm. The draft is gone and the current assessment is unaffected.
- [ ] Open the same lead in two browser tabs, start a draft in one. The other tab, after an action or reload, shows the same single draft (a lead never has two).

---

## 4. Permissions (Viewer, Collector, Finaliser, Owner-only)

Sign in as each user in turn (a private window per user is easiest).

### 4.1 Viewer (no financial permissions)

- [ ] No Financials tab and no Overview financial card on Lead A.
- [ ] `GET /account/lead-contact/{leadA}/financial` returns 403.
- [ ] Leads list: no "Available now" column; no **Financial** section in the filter modal; the export dialog (admin only) is not relevant here.
- [ ] Add `?fa_has=any` to the Leads list URL. The list is **not** narrowed (the filter is ignored).
- [ ] `?sort_by=fa_available_now` does not sort by money (falls back to the normal order).

### 4.2 Collector (view + edit, no finalise)

- [ ] The Financials tab and current figures are visible.
- [ ] **Update assessment** works, and lines can be added and edited.
- [ ] In the drawer there is **no** "Review and finalise" button. A note says someone with finalise permission completes it.
- [ ] No **Mark as verified** button.
- [ ] Calling the finalise endpoint directly returns 403 (browser dev tools > replay the finalise request, or `curl` with the session).

### 4.3 Finaliser

- [ ] Can finalise and verify. Everything in section 3 worked as this user.

### 4.4 Owner-only (leads scope respected)

- [ ] On **Lead O** (owned): Financials tab visible and fully usable.
- [ ] On **Lead A** (not owned): opening `/account/lead-contact/{leadA}/financial` returns 403 and the lead's page shows no tab.

### 4.5 Change a role live

- [ ] Remove `view_lead_financials` from the Collector role. Within a minute (the permission sync job), the Collector loses the tab. Re-add it and confirm it returns.

---

## 5. Leads list: filters, column, sort, export (Finaliser / Admin)

Prepare data first. Give four leads different assessments (finalise each):

| Lead | Data |
| --- | --- |
| A | From section 3 (current, verified, has crypto, recent) |
| B | Bank 10,000 only, **not** verified |
| C | Bank 90,000 + Salary 9,000, verified |
| D | Assessed long ago: finalise, then in the database set `lead_financial_summaries.refresh_due_on` for D to yesterday and `as_of_date` to 6 months ago |
| E | Never assessed. Also start (but do not finalise) a draft on lead E |

### 5.1 Column and sort

- [ ] The Leads list shows an **Available now** column: amount, a tick for verified, and "Refresh overdue" for D. Lead E (a draft only) shows a dash.
- [ ] Sort ascending then descending. Leads without an assessment are last in **both** directions.

### 5.2 Filters (open the filter modal, section **Financial**)

For each, apply it, check the result, then clear it.

- [ ] **Assessment = Assessed**: A, B, C, D (not E).
- [ ] **Assessment = Not assessed**: E (and any other never-assessed leads).
- [ ] **Assessment = Refresh overdue**: D only.
- [ ] **Assessment = Draft in progress**: E only.
- [ ] **Financially verified = Verified**: A, C. **Not verified yet**: B, D (E is in neither).
- [ ] **Available now** min 20,000: excludes B and E. Max 20,000: B only. A bound with only a minimum works on its own.
- [ ] **Monthly income** and **Disposable per month** ranges behave the same way (C has the highest).
- [ ] **Assessed within** 30 days: A, B, C; not D.
- [ ] **Line type = Crypto**: A. **Has no line of Crypto**: everyone except A, including E.
- [ ] **Line certainty = Confirmed**: leads with a confirmed line. With **Line type = Bank** and **certainty = Confirmed** together, only leads whose *bank line itself* is confirmed match.
- [ ] A lead's draft figures never change any result (E's draft does not make E "assessed").
- [ ] Combine two filters (for example Verified + Available now min 20,000): A and C.

### 5.3 Saved views, URL and counts

- [ ] Save a view with a financial filter, clear the filters, apply the view: the same result.
- [ ] Reload the page with the filter in the URL: the chip and result persist.
- [ ] Share the URL with the Viewer: their list is **not** narrowed (see 4.1).
- [ ] The **People** (agent workspace) list also offers the filters (no column), and filtering works there.

### 5.4 Export (Admin)

- [ ] Select a few leads, Export. The field picker has a **Financial** group (available now, monthly income / commitments / disposable, currency, verified, assessed as of, refresh due on).
- [ ] Export XLSX or CSV with those fields. Values match the lead pages; a never-assessed lead has empty cells.
- [ ] As the Viewer (if they can export at all): no Financial group.

---

## 6. API

Set `BASE` to the staging URL and use a token for the test company. Send `X-API-TOKEN: <token>` (or `Authorization: Bearer <token>`) and `X-COMPANY-ID: <company id>`. Do not paste real tokens anywhere.

### 6.1 Field catalog

- [ ] `GET {BASE}/api/v1/lead-fields` lists, besides the column fields, fields named `assessment.<type>` (writable, with `accepts`, `defaults`, `kind`, `role`) and `assessment.metric.*` (read only), including `assessment.metric.total.<type>`.
- [ ] The type you added in section 2 appears as `assessment.smoke_type`; the one you deactivated does not.

### 6.2 Writing through `contact/create`

`POST {BASE}/api/v1/contact/create` with the usual contact fields (name, email) for an **existing** test lead, plus:

```json
{
  "lead_fields": {
    "assessment.bank": 35000,
    "assessment.crypto": { "value": "0.4", "currency": "BTC", "certainty": "confirmed" },
    "assessment.salary": { "value": -5 },
    "assessment.metric.available_now": 99999,
    "assessment.nope": 1
  }
}
```

- [ ] The contact call succeeds (a bad field never fails the contact).
- [ ] The response's `skipped_lead_fields` lists `assessment.salary` (invalid value), `assessment.metric.available_now` (read only) and `assessment.nope` (not available), and **not** the two good ones.
- [ ] On the lead, the Financials tab shows an **open draft** (source: API) containing Bank 35,000 and the Crypto line. Nothing was finalised, and the lead's current figures are unchanged.
- [ ] Send the same request again with `"mode": "fill"` semantics (default): no duplicate lines are created. Then send `assessment.bank` with `"mode": "overwrite"` and a new value: the draft's Bank line is replaced.
- [ ] Create a **new** contact (new email) with `lead_fields`: the lead is created and gets a draft with the lines.

### 6.3 Read API

Use a token **with no scope list** first, then a scoped token that has only the three `financial_assessments` scopes.

- [ ] `GET {BASE}/api/v1/leads/{id}/financial-assessments` returns finals and superseded assessments, newest first, without lines; `per_page=5000` is capped at 200.
- [ ] `GET .../financial-assessments/current` returns the current final with lines and a `summary` block.
- [ ] `GET .../financial-assessments/{assessmentId}` returns one with its lines. Using the id of a **draft** returns 404 (drafts are never exposed).
- [ ] `GET .../financial-assessments/abc` returns 404, not a server error.
- [ ] A lead from another company returns 404.
- [ ] A scoped token **without** these scopes is refused.

---

## 7. Mappings

### 7.1 Qualification mapping

Settings > Leads > Qualification field mapping.

- [ ] The lead-field picker has a **Financial assessment** group.
- [ ] Map a numeric script question to `Financial · Bank`, set currency EUR and certainty. It saves and reloads with the same options.
- [ ] Run the qualification for a test lead and answer that question (for example "35.000" or "EUR 35,000"). Expect the answer to land as a **draft** line on the lead (source: call). Nothing is finalised.

### 7.2 Custom-field map and migrate

Settings > Custom fields > map & migrate.

- [ ] Assessment lines appear as targets (labelled `Financial · ...`), with currency, frequency and certainty selectors prefilled from the type's defaults.
- [ ] Run a **dry run** on a custom field that holds amounts: the preview counts what would be written and skipped.
- [ ] Run it for real, including a run that touches many leads. Every lead gets the values as **draft** lines (source: import); **none** is finalised, and there is no option to finalise as part of the run. Re-running does not duplicate them.

---

## 8. Automations (needs `crm.automation-v2`)

Create these as Admin in Settings > Automation. Use a harmless action (Create task or Create note), assigned to yourself.

### 8.1 Finalised trigger and conditions

- [ ] Create a **lead** automation: trigger **Financial Assessment Finalised**, condition **Lead Financial > Available now** greater than 20,000, action Create task "Smoke: finalised".
- [ ] The condition picker offers the **Lead Financial (reporting currency)** group; flags (verified, refresh overdue, ...) offer a Yes/No picker; the merge-tag picker for the task text does **not** list financial fields.
- [ ] Finalise an assessment on a lead with available now above 20,000: the task is created. On a lead below 20,000: no task.
- [ ] A lead that has **never** been assessed does not match "Available now less than 5,000" (create that condition on an "any update" lead automation and trigger an update to check).
- [ ] Hand-type `{{lead_financial_available_now}}` into the task title. The task is created with that text **blank** (merge tags cannot carry figures). Check the log for the "Blocked a merge tag" warning.

### 8.2 Verified trigger

- [ ] An automation on **Financial Assessment Verified** creates its task when you press **Mark as verified**.

### 8.3 Stale trigger (**needs the scheduler**)

- [ ] Create an automation on **Financial Assessment Stale** with action Create task "Smoke: refresh".
- [ ] Make Lead D overdue (see 5): `lead_financial_summaries.refresh_due_on` in the past, `stale_notified_for` NULL.
- [ ] Run `php artisan financial-assessments:process-stale`. A task is created for Lead D, and `stale_notified_for` is now set to its due date.
- [ ] Run the command again: **no** second task.
- [ ] Finalise a fresh assessment on Lead D, then make it overdue again and run the command: a new task is created (it re-armed).
- [ ] With the automation switched **off**, the command creates nothing and does not set `stale_notified_for`.
- [ ] Confirm the daily schedule is registered: `php artisan schedule:list` shows `financial-assessments:process-stale` at 08:45.

### 8.4 Failure isolation

- [ ] Temporarily break an automation action (for example a task with a missing required field). Finalising an assessment still succeeds, and the failure is only in the logs.

---

## 9. Timeline

On Lead A's timeline (Activity / Timeline tab):

- [ ] "Financial assessment finalised" appears for each finalise, with the person who did it.
- [ ] "Financial assessment verified" appears for the verification.
- [ ] "Available now was overridden" appears for the override in 3.6.
- [ ] None of these rows shows an amount or the override reason.
- [ ] The Viewer (no financial permissions) can see these rows but learns no figures.

---

## 10. Lead merge

Create two fresh test leads for each case, then merge them (Lead merge needs `merge_lead`).

- [ ] **Both have a current final:** merge duplicate into primary. The primary's Financials tab keeps **its own** assessment as current; the duplicate's now appears in the history as superseded, with its figures and verification intact. The list column still shows the primary's own figure.
- [ ] **Only the duplicate has one:** after merging, the primary shows that assessment as current and the list column and filters reflect it.
- [ ] **Both have an open draft:** the primary keeps its own draft; the duplicate's is gone.
- [ ] A line that named the duplicate as contributor now names the primary.
- [ ] The merge event on the timeline exists and shows no figures.
- [ ] The merge review modal still opens and completes without error.

---

## 11. Erasure with the lead

- [ ] On a test lead with a current assessment, a superseded one and a discarded draft, note the lead id: `______`.
- [ ] Delete the lead through the normal delete action.
- [ ] Confirm no rows remain (database):

```sql
SELECT COUNT(*) FROM financial_assessments       WHERE lead_id = :id;   -- 0
SELECT COUNT(*) FROM lead_financial_summaries    WHERE lead_id = :id;   -- 0
SELECT COUNT(*) FROM financial_assessment_lines  WHERE assessment_id IN (SELECT id FROM financial_assessments WHERE lead_id = :id); -- 0
```

- [ ] The Laravel log has **no** "Failed to erase financial assessments for lead ID" line.
- [ ] Bulk delete of two assessed leads erases both (same queries).

---

## 12. AI summary

- [ ] Generate the AI summary for an assessed lead (if AI summaries are on). The summary and its input contain no financial figures from the assessment.

---

## 13. Final checks

- [ ] Browser console: no errors during the whole run.
- [ ] Laravel log: nothing from `FinancialAutomationTrigger`, `FinancialAssessmentTimelineListener` or the erasure message beyond what you caused on purpose in 8.4.
- [ ] Response times: the Leads list loads in about the same time with the flag on as off; the Financials tab loads in the background without blocking the lead page.
- [ ] Turn the flag **off** again: section 1's "off" list holds, and the data is still there when you switch it back on.
- [ ] Rollback rehearsal (optional): `php artisan migrate:rollback` is **not** safe for this release on a shared database; to back out, switch the flag off and leave the tables in place.

---

## Run log: what was already executed (sandbox, 3 Dec 2026)

Before this was handed over, the checklist was run against a real copy of the app (the branch at `2bfb6aed` plus the fixes listed below) on MariaDB 10.11, over real HTTP with real middleware, plus Chromium for the screens. It is **not** a substitute for staging: there is no SSO, no scheduler daemon, no crypto key, and the frontend was built with Vite (production uses the Mix layout). Re-run everything on staging; use this log to know what to expect.

| Section | Result |
| --- | --- |
| 0.2 Migrations | All seven ran on MySQL; a second run is a no-op. Upgrade path checked: with roles and users already holding lead permissions, the carry-over migration gave `sm_editor` and `sm_owner` all three financial permissions, `sm_viewer` view only, `sm_none` nothing, and individual users the same |
| 1 Flag | Off: Financials endpoint 404, list filters/column/export ignored, read API 404, catalog has no `assessment.*`, lead page `financialAccess` all false, Blade editor shows no financial triggers. Back on: data intact |
| 2 Settings | Defaults, kind and type add / rename / deactivate all work. "Test rate fetch" was not run (no key) |
| 3 Lead page | Start, edit, finalise, manual-rate path, verify, update with carry-forward, superseded history intact, override (reason required), discard, single draft. Totals checked by hand. Crypto lines accept a draft but finalising without a rate is refused with the currency named |
| 4 Permissions | No access, view-only, collector (no finalise, no verify), owner-only scope, and a stripped view permission all behave; the Collector drawer shows the "someone with finalise permission" note and no finalise button |
| 5 List | Every filter, the "same line" type + certainty rule, saved-view keys, sort with unassessed last both ways, column, the filter modal Financial section (applying "Refresh overdue" narrows the list), and an admin CSV export with correct values. A user without view permission gets no filtering, no summaries and a 403 on export |
| 6 API | Catalog, writes through `contact/create` (skipped fields reported, draft created, fill / overwrite, new contact), read API incl. draft 404, bad ids 404, scoped / unrestricted / missing / other-company tokens |
| 7 Mappings | Qualification mapping saves with target options and rejects a bad frequency. Custom-field migration: dry run reports counts, apply creates a **draft** only (source: import), unparseable values skipped, re-run does not duplicate. A real qualification call (needs OL) was not run |
| 8 Automations | Finalised / verified triggers with a condition, never-assessed leads do not match "less than", the hand-typed merge tag resolves blank with a warning logged, stale scan once / re-arm / off. The schedule lists the command at 08:45 |
| 9 Timeline | Finalised, override and verified rows with the acting user and no figures |
| 10 Merge | Both-final, duplicate-only, both-drafts and lone-draft cases, summary rebuilt, merge review endpoint still answers |
| 11 Erasure | Deleting a lead (single and bulk) removed every assessment (including a discarded draft), line and summary row |

Browser (Chromium, 1500x1000): Financials tab, collect drawer, finalise dialog, Overview card, list column, filter modal and the compare dialog all render and work with no console errors.

**Bugs this run found, all fixed in the same commit:**

1. The stale-assessment scan queried `deal_automations.company_id`, a column that does not exist, so the stale trigger could never run (the earlier tests had invented the column).
2. `DealAutomationService` recorded a failed action with the status `failed`, which is not a valid `CrmEventStatus`; any failed automation action threw out of `processLead`. It now records `error_occurred`.
3. The collect drawer's primary button sat under the softphone dock (it floats bottom-right above every overlay) and could not be clicked; the drawer footer now keeps its actions clear of it.

**Not covered here, still for staging:** crypto rates and "Test rate fetch" (keys pending), a live role-permission change reaching users through the one-minute sync job (4.5), a real qualification run through OL (7.1), the AI summary (12), two browsers on one lead at the same time (3.7), real SSO sign-in, and the Mix-built frontend.

**Things noticed that are not this feature** (they affected setting up the sandbox, not the feature): a database built only from the migrations lacks `tasks.source_email_message_id` (so the Create-task automation action fails on it); `OrganisationSettingsTableSeeder` aborts on an `email_notification_settings` column-count mismatch, which stops a new company's setup steps; and the 2024 `password_encrypt` migration cannot be replayed on an empty database. Staging's existing database is unaffected by all three.

---

## Findings log

| # | Section | What I did | What happened | Severity (blocker / fix soon / note) |
| --- | --- | --- | --- | --- |
| 1 | | | | |
| 2 | | | | |
| 3 | | | | |

## Sign-off

| | |
| --- | --- |
| Tester | |
| Date | |
| Commit tested | |
| Result | pass / pass with notes / fail |
| Blockers open | |
| Ready to enable in production | yes / no |
