# Lead financial assessments

Dated snapshots of a lead's financial picture (income, assets, funding, commitments), kept on the lead, refreshed over time, and usable in filters, automations and the API. Switched off by default behind the feature flag `crm.lead-financial-assessments`. Design and per-phase notes: `.claude/briefs/lead-financial-assessments.md`.

## What it is

- A lead has a history of assessments. Each is a **snapshot**: updating starts a draft copied from the current one, and finalising freezes it (figures, exchange rates, who prepared and verified it). Nothing is overwritten. The latest final assessment is the lead's *current* one; older ones are *superseded* history.
- **Finalising is always a person's action** on the lead page. The API, imports, qualification scripts and custom-field migration only ever write to a draft.
- Line **kinds** (income, saving/asset, funding source, commitment) and **types** (salary, bank, crypto, rent, ...) are configured by admins in Settings > Leads > Financial assessments; a type added later is available everywhere (catalog, filters, automations) with no deploy.
- Figures are reported in the company's reporting currency. Fiat uses the ECB reference rates; crypto uses CoinGecko (default) or CoinMarketCap. Rates are frozen into the assessment when it is finalised.

## Turning it on

1. Environment: `COINGECKO_API_KEY` (or `COINMARKETCAP_API_KEY` with `CRYPTO_RATE_PROVIDER=coinmarketcap`). Without a key fiat works and crypto lines cannot be finalised. Settings shows whether the key is set and has a "Test rate fetch" button.
2. Run the migrations (new tables, plus `lead_setting` and `qualification_field_mappings.target_options` columns, `lead_financial_summaries.stale_notified_for`, and the permissions).
3. Check the permissions below. The migrations give them to everyone who can already work leads (see Permissions), so most roles need no change; narrow them per role where finances should be hidden.
4. Enable the flag `crm.lead-financial-assessments`. Automations need `crm.automation-v2` as well; filters on the Leads list also show in the redesigned filter modal under `crm.leads-filter-v2` and in the legacy drawer otherwise.
5. Make sure the scheduler runs (`financial-assessments:process-stale` daily at 08:45).

## Permissions (Role Permissions > Leads)

| Permission | Allows |
| --- | --- |
| `view_lead_financials` | The Financials tab and Overview card; filtering, sorting, the column and export by financial figures |
| `edit_lead_financials` | Starting and editing a draft assessment (also needs `view_lead_financials`) |
| `finalise_lead_financials` | Finalising, verifying and overriding "available now" (also needs `view_lead_financials`) |

Each is checked together with the matching lead permission for that lead (`view_lead` / `edit_lead`, including their "added" and "owned" scopes). The migrations carry today's lead access over: company admins get all three, and every role and user that already has `view_lead` gets view, and every one that has `edit_lead` gets edit and finalise (any level but none; which leads is still decided by the lead permission). New employee roles start the same way. Remove the permission from a role to hide its members' finances. The timeline shows that an assessment was finalised, verified or overridden, never the figures.

## Where it shows up

| Surface | Detail |
| --- | --- |
| Lead page | Financials tab (view, collect in a drawer, review and finalise, verify, compare) and an Overview snapshot card |
| Lead field catalog | `GET api/v1/lead-fields` lists `assessment.{type}` (writable) and `assessment.metric.*` (read only); `lead_fields` on `contact/create` writes to the lead's open draft |
| Mappings | Qualification mappings and custom-field "map & migrate" can target assessment lines (drafts only) |
| Read API | `GET api/v1/leads/{id}/financial-assessments`, `.../current`, `.../{assessmentId}`; token scope group `financial_assessments`; drafts are never exposed |
| Automations | Conditions `lead_financial_*` (condition-only, never a merge tag); triggers finalised, verified, stale |
| Leads list | Filters (assessed / not / refresh overdue / draft, verified, amount ranges, assessed within N days, line type and certainty), an "Available now" column and sort, export columns |

## Data handling

- **Custom-field migration never finalises** (decided): "map & migrate" into assessment lines only ever creates drafts, however large the run. A person finalises each one on the lead page.
- **Lead merge:** assessments follow the surviving lead. If both leads have a current final assessment, the survivor's stays current and the duplicate's becomes superseded history; the survivor keeps one open draft. The merge event records counts only.
- **Erasure:** deleting a lead hard-deletes its assessments, lines (including discarded drafts) and summary row. Leads soft-delete, so the database cascade alone would not do it; the lead observer does. A failure is logged (`Failed to erase financial assessments for lead ID ...`) and should be investigated, as the figures would remain.
- **AI summaries:** the lead summary input never reads financial data (a test guards this). Adding it later would be an explicit, reviewed opt-in.
- **Exports and the API** carry figures only to people (or tokens) allowed to see them; an unrestricted API token (no scope list) can read them.

## Rollout checklist (staging first)

The full step-by-step test, with expected results, is `docs/LEAD_FINANCIAL_ASSESSMENTS_SMOKE_TEST.md`. The short version:

1. Settings > Leads > Financial assessments: defaults seeded for each company; crypto key shows as set; "Test rate fetch" succeeds.
2. Give a test role view / edit / finalise separately and confirm each gate (a role with only view cannot start a draft; edit without finalise sees "Someone with finalise permission completes it").
3. Lead page: start an update, enter lines in EUR and one crypto asset, finalise (rates frozen), verify, compare two assessments.
4. Leads list: each filter, the saved view round trip, the column, sort, and an admin export with the Financial group.
5. API: `GET api/lead-fields` shows `assessment.*`; a `lead_fields` write creates a draft and does not finalise; the read API with a scoped token returns finals only.
6. Automation: a lead automation on "Financial Assessment Finalised" with a `lead_financial_available_now` condition fires on finalise; the stale trigger fires once after `php artisan financial-assessments:process-stale`.
7. Merge two test leads that both have assessments; check the survivor's history. Delete a test lead and confirm the rows are gone.
8. Watch logs for `FinancialAutomationTrigger`, `FinancialAssessmentTimelineListener` and the erasure error above.
