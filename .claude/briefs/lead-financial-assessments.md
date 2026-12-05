# Lead financial assessments — plan of action

Status: **Mockup approved. Phases 1-2 built (see §12, §13); Phases 3-6 not started.**
Feature flag (proposed): `crm.lead-financial-assessments`

## 1. Intent (as understood)

- A lead's financial situation is captured as an **additive** model attached to the lead: each assessment is a dated snapshot, and the lead's picture is refreshed periodically as new information arrives. Old snapshots are kept, never overwritten.
- Assessment **line kinds** and **line types** are **configurable** (admin adds new ones later with no code change).
- Assessment data is **collectable on the lead page**, **viewable** there, available to **automations**, to the **mapped lead fields exposed via APIs**, and **filterable** on the lead list.

## 1b. What "additive" means here (D1)

1. **Additive over time.** Nothing is overwritten. Each refresh is a new dated snapshot; old ones stay readable. Example: *Jan call* — salary 6,000/mo, savings 40,000 → finalised as **A1**. *April call* — a draft is cloned from A1, salary becomes 6,500 and a new commitment is added → finalised as **A2**, A1 becomes `superseded`. The page can show salary 6,000 → 6,500 (+500) and "new: commitment", and history keeps both.
2. **Additive to the CRM.** New tables only. Nothing is added to or changed on `leads`, custom fields or deals, so existing screens, exports and integrations keep working untouched.
3. **Additive inside a draft.** Information arriving from different places (agent typing during a call, a website form via the API) accumulates into the one open draft; it merges by line, it does not replace the draft. A second source adding a line of an existing type is governed by the write mode (`fill`/`overwrite`/`append`).
4. **Not additive in the arithmetic sense.** Totals are computed from the lines of one assessment only; values are never summed across snapshots (that would double-count).
5. **Finals are immutable.** A correction is a new draft that supersedes, so an automation or decision made on A1 can always be reconstructed.

## 2. What the codebase already gives us (and where assessments plug in)

| Concern | Existing surface | Finding |
|---|---|---|
| Lead page | `Pages/Leads/Redesign` — tabs in `config/workspaceTabs.ts`, state in `context/LeadWorkspaceContext.tsx`, one `hooks/useLead*.ts` per mutation, qualification tab gated by `crm.lead-qualification-tab` | New "Financials" record tab, same pattern. Deferred prop + `<Deferred>` + skeleton; mutations patch context, no Inertia reload |
| Mapped fields → API | `Services/LeadFieldCatalog` served by `GET api/lead-fields`; written through `lead_fields` on `contact/create` by `LeadFieldWriter`. Also `Qualification\LeadFieldCatalog` + `QualificationLeadFieldWriter` + `QualificationFieldMapping`, and `CustomFieldMapping\DefinedFieldRegistry` + `CustomFieldValueConverter` | **All three are targets (D5).** Each is column/allow-list driven, and the public catalog's cache is **not per-company**, so assessment fields (per-company config, not columns) need company-aware extensions (see §6) |
| Automations | `LeadAutomationService` → `LeadFieldResolverService::resolve()` (native column / `custom_field_{id}` / `followup_*`); `AutomationFieldCatalog`; builder UI `Pages/Settings/Automation/config/builderFields.ts` + blade rows; operators `= > < contains exists changed` | Add a `financial_*` resolver branch, catalog entries, builder options, and triggers. `changed` only works on native columns (see §7) |
| Filters | `LeadService::FILTER_KEYS` / `filtersFromRequest` / `sanitizeFilterPayload`, `LeadFilterFacetsService`, `configs/leadFilterConfig.ts`, `LeadSavedView.filters`, flag `crm.leads-filter-v2` | Add filter keys + UI config. Numeric/derived filters need an indexed summary row (see §5) |
| FX | `ExchangeRateService` (Frankfurter/ECB, 12h cache, **fiat only**) | Reuse for fiat. Crypto gets a sibling `CryptoRateService` backed by a free exchange-data API (D4, §4.4) |
| Conventions | bigint ids, `company_id` + `HasCompany`, `BaseModel`, MySQL in prod / SQLite in tests, migrations dated `2026_MM_DD_…` | Diagram uses uuid and `CONTACTS`; here the contact **is** `leads` and ids are bigint |
| Not yet verified | lead automation trigger list, permission registration pattern, `LeadMergeService` handling of child tables, GDPR removal (`RemovalRequestLead`), `LeadExportFields`, AI summary agents' data access | Checked at the start of the phase that touches each; any surprise gets reported before building on it |

## 3. Technical issues from the diagram review → resolution

| # | Issue | Resolution |
|---|---|---|
| T1 | `kind` / `type` were free-text varchars | Two config tables (§4). Calculator is driven by a kind's **role**, not its key, so a brand-new kind works in totals immediately |
| T2 | Referenced tables undrawn (users, documents) | `prepared_by`/`verified_by` → `users`; `proof_file_id` → existing `lead_contact_files` upload path |
| T3 | Nullability unspecified | Defined in §4 (only `lead_id`, `as_of_date`, `status`, `source`, `currency`, and line `type_id`/`amount`/`currency`/`frequency`/`certainty` are required) |
| T4 | No uniqueness rule | Max **one open draft** and **one current final** per lead, enforced by a nullable unique helper column (`draft_lead_id`, `current_lead_id`) maintained in code — portable to MySQL and SQLite, no partial/generated indexes |
| T5 | "Commitment" handling unstated | Role `commitment` = recurring outflow; reported as `commitments_monthly` and `disposable_monthly`, **not** subtracted from `available_now` |
| T6 | "Available now" formula undefined | Defined in §4.4; override recorded next to the computed value, reason mandatory |
| T7 | Deal link lived on an undrawn column | **Deferred** — you asked for a lead-level model. Optional `deals.financial_assessment_id` can be added later without rework |
| T8 | `contributorContactId` null semantics; spouses are rarely leads | Replace with `contributor_label` (e.g. "Spouse") + optional `contributor_lead_id`. Null both = the lead themself |
| T9 | `F1 'verified'` unresolved | **Resolved (Q1):** `verified_at` is simply when the assessment was verified; `verified_by_user_id` records who |
| T10 | Crypto vs fiat-only FX | **Resolved (D4):** live crypto rates from a free exchange API; line `currency` widened to `varchar(10)` because tickers such as `USDT` exceed `char(3)` |
| T11 | `totalsAtFinal` shape unstated | Fixed JSON schema incl. `rates`, `rates_as_of`, `calc_version` (§4.4) so old finals stay reproducible after formula changes |
| T12 | Sensitive data | Dedicated permissions, excluded from outbound email merge tags and AI summaries by default, GDPR erasure + merge handling (§8) |

## 4. Data model

All tables: bigint id, `company_id` (+ `HasCompany`), timestamps, soft deletes unless noted.

### 4.1 Configuration
- `financial_assessment_kinds` — `key` (unique per company, immutable), `label`, **`role`** enum `income | asset | funding | commitment`, `sort_order`, `is_active`, `is_system`.
- `financial_assessment_line_types` — `kind_id`, `key` (unique per company, immutable), `label`, `default_frequency` (nullable), `default_certainty` (nullable), `sort_order`, `is_active`, `is_system`.
- Seeded per company: kinds `income / saving_asset / funding_source / commitment` (roles to match); types `salary, bank, crypto, property_sale, rent` (+ a few obvious ones, to be agreed). Types/kinds are **deactivated, never hard-deleted**, so history stays readable. A type cannot move kind once lines exist.
- Labels editable, keys frozen. Seeded labels via lang files (`t()`); admin-created labels via `td()`.
- Settings UI under the existing lead settings hub (list, add, rename, reorder, deactivate). Company settings: reporting currency (default = company currency) and stale-after days (default 90).

### 4.2 `financial_assessments`
`lead_id`, `as_of_date`, `status` (`draft|final|superseded`), `source` (`call|consultation|client_form|api|manual`), `currency`, `prepared_by_user_id`, `finalised_at`, `verified_by_user_id?`, `verified_at?`, `available_now_override?`, `override_reason?`, `totals` (JSON, set at finalise), `supersedes_assessment_id?`, `notes?`, helpers `draft_lead_id?` / `current_lead_id?`.
Rules: a final is immutable (lines locked); correcting a final = new draft that supersedes it; override requires a reason; verification is a separate action from finalising.

### 4.3 `financial_assessment_lines`
`assessment_id`, `type_id`, `amount`, `currency` (`varchar(10)`: ISO fiat code or crypto ticker), `frequency` (`once|monthly|yearly`), `available_from?`, `certainty` (`confirmed|likely|uncertain`), `contributor_label?`, `contributor_lead_id?`, `proof_file_id?`, `note?`, **`previous_line_id?`** (carry-forward link, powers "changed since last time"), `sort_order`.

**Additive refresh:** starting an update clones the current final's lines into a new draft (`previous_line_id` set). The agent edits only what changed; finalising supersedes the old one. History/trend comes from the chain.

### 4.4 Calculator (pure class, no hooks/DB — unit-tested)
- Normalise every line to the assessment currency; rates used are frozen at finalise.
  - **Fiat** → `ExchangeRateService` (ECB).
  - **Crypto** → new `CryptoRateService` behind a small provider interface; default provider **CoinGecko** (CoinMarketCap pluggable). Free tiers need an API key (`COINGECKO_API_KEY` in env, never committed) and are rate-limited, so requests are batched (one call for all tickers on the assessment) and cached for minutes, not hours. If the provider cannot quote the reporting currency, convert via USD then ECB.
  - Supported crypto assets are a small config table (`ticker ↔ provider asset id`, e.g. `BTC ↔ bitcoin`) editable next to kinds/types, so a new coin needs no deploy.
  - Drafts show a live **indicative** rate; only finalise freezes it. If the provider is down, finalise is blocked with the affected tickers listed, and a manual rate can be entered as an explicit fallback (stored as `rate_source: manual`).
- Per role: `income_monthly` (monthly, yearly÷12), `assets_total`, `funding_total`, `commitments_monthly`, `disposable_monthly = income_monthly − commitments_monthly`.
- `available_now` = confirmed assets + confirmed funding with `available_from ≤ as_of_date` (null = now). `available_projected` adds `likely`. `uncertain` is reported separately, never summed into either.
- Frozen JSON: `{calc_version, base_currency, rates, rates_as_of, totals{…}, by_kind{key:…}, by_type{key:…}, computed_available_now, available_now_override}`.
- Never silently 0: an unavailable rate always blocks finalise (see above).

### 4.5 `lead_financial_summaries` (read model, one row per lead)
Maintained in the same transaction as any finalise/verify/override. Holds `current_assessment_id`, totals in the reporting currency, `verified`, `as_of_date`, `finalised_at`, `is_stale`. It exists so filters, sorting, automations and the API read one indexed row instead of recomputing JSON. Built from the **final** assessment only: a half-typed draft never fires an automation or changes a filter.

## 5. Lead page — collect and view (mockup comes after approval)

New **Financials** record tab (flagged), in `Pages/Leads/Redesign/components/financials/`; shared money/segmented/badge pieces extended in `Components/Redesign/` first. Data via `Inertia::defer` + `<Deferred>`; `useLeadFinancialAssessment.ts` (+ small `useLeadAssessmentLine*` hooks) patch `LeadWorkspaceContext`; no Inertia reloads.

**View:** headline cards (Available now with override badge, Monthly income, Commitments, Disposable), a verified/stale/needs-proof status strip, lines grouped by kind with certainty chips and proof icons, "changed since previous assessment" deltas, assessment history timeline, plus a compact card on Overview.
**Collect:** (a) guided drawer opened from the tab or during a call, grouped by kind, pre-filled from the last final, add-line from the configurable type list; (b) inline row editing for quick fixes; (c) automatically from qualification mappings, API and forms (§6), which land in the open draft; finalise / verify / override as explicit actions.

Mockup (published, 7 boards, private): https://claude.ai/artifact/MT7kaadwQst5mfW8kL7L7t — view, empty/auto-draft, guided collection drawer, review and finalise, history/compare, overview card + list filters + automation + field catalog, settings. Original brief: interactive HTML artifact showing the tab (empty / draft / final+verified / stale states), the guided collection drawer, line editor and history, built on the existing redesign tokens (`design-tokens.json`, `Button`, `Modal`, `Badge`).

## 6. Mapped fields (catalog, qualification, custom-field mapping, read API)

One `AssessmentFieldRegistry` builds descriptors per company from the **active kinds, types and crypto assets**, so a type an admin adds later shows up in every surface below with no deploy:
- **Writable line fields** `assessment.{type_key}` (a money amount; companions below).
- **Read-only metrics** `assessment.metric.{available_now|income_monthly|commitments_monthly|disposable_monthly|assets_total|funding_total|verified|verified_at|age_days|status}`.

All writers go through `AssessmentService` into the lead's **open draft** (created on first write) and **never finalise** (D2). A finalised assessment is never written to.

### 6a. Public field catalog — `GET api/lead-fields` + `lead_fields` on `contact/create`
- `LeadFieldCatalog::all()/find()/byKey()` are cached under one global key and are not company-aware. Assessment descriptors are merged in **after** the cached column list (the endpoint reads `X-COMPANY-ID` like the other API controllers).
- Line fields: `type: number`, `group: financial_assessment`, `write_modes: [fill, overwrite, append]`. Metrics: `writable: false`, `write_modes: []`.
- Additive response key on assessment fields only: `accepts` (`currency`, `frequency`, `certainty`, `available_from`, `note`). Existing fields and consumers are unchanged.
- `LeadFieldWriter::apply()` gets an `assessment.*` branch keeping the existing contract: plain value **or** `{value, mode, currency?, frequency?, certainty?, available_from?, note?}`; failures go to `skipped_lead_fields` with the existing codes (`not_available`, `invalid_value`, `mode_not_supported`) plus `no_permission`/`assessment_locked`; the request never fails.
- Modes: `fill` = add only if the draft has no line of that type; `overwrite` = replace that type's line(s) in the draft; `append` = add another (e.g. a second bank account).
- Runs in its own transaction (the existing writer only mutates the in-memory lead and lets the caller save). `source: api`.

### 6b. Qualification mappings
- `Qualification\LeadFieldCatalog::fields($companyId)` adds a **Financial assessment** group of `assessment.{type_key}` entries (no fixed option list).
- `QualificationFieldMapping` gains a nullable `target_options` JSON column holding the per-mapping companions (`currency`, `frequency`, `certainty`, `available_from`); the mapping UI (`Pages/Leads/QualificationMapping`) shows those controls when an assessment target is picked.
- `QualificationLeadFieldWriter::apply()` gets an assessment branch inside the existing try/catch, so a bad mapping can never fail the call. Answer → amount: parse the numeric answer; for choice answers `option_map` values are read as amounts (e.g. "€5–10k" → 7500). Unparseable → skipped and logged.
- Write modes: `overwrite` updates the draft's line (including a line carried forward from the last final — a new answer is newer information, so this is the expected setting); `fill_empty` writes only when the lead has **no** line of that type in the draft or the current final.
- `source: call`. Never finalises.

### 6c. Custom-field mapping (`DefinedFieldRegistry`)
- New store `STORE_ASSESSMENT_LINE` and value kind `KIND_AMOUNT`; one target per active type (`assessment.{type_key}`, label "Financial · Salary"), **Lead → Lead and Deal → Lead only** (assessments are lead-owned, so there is no Deal target). Deal → Lead keeps its existing "most recent deal's value wins" rule.
- `CustomFieldValueConverter::toDefinedField()` gets a `KIND_AMOUNT` branch reusing its numeric normaliser; the run request must supply `currency`, `frequency`, `certainty` for the target (no guessing); unconvertible values are reported as losses exactly like today.
- Deviation from the registry's own rule ("plain columns only, no money"): allowed because the value never touches a column — it goes through `AssessmentService`, and the settings page is already admin-only. The dry run uses the identical resolution and skips only the write, as today.
- Writes create **drafts** (`source: import`). Drafts fire no automations and affect no filters, so a bulk run is safe — but someone has to finalise each (see Q4).

### 6d. Read API (needed by external services)
- `GET api/leads/{leadId}/financial-assessments` (list: id, status, as_of_date, source, verified_at, totals), `GET …/current`, `GET …/{id}` (lines with type/kind key+label, amount, currency, converted amount, frequency, certainty, available_from, contributor; frozen totals incl. rates).
- Gated by a **new API token scope** (`financial_assessments:read`, registered in `config/api-token-scopes.php` after checking how `ApiTokenScopeService` enforces scopes) — financial data is not covered by the existing lead scopes. Company-scoped via `X-COMPANY-ID` like the other endpoints. Read only; writes stay on the catalog path.

### 6e. Configuration / env
Provider keys are read from env only (never committed): `CRYPTO_RATE_PROVIDER` (default `coingecko`), `COINGECKO_API_KEY`, `COINMARKETCAP_API_KEY` — wired in `config/services.php` and listed in `.env.example` (done). **You add the real values to each environment.**

## 7. Automations
- `LeadFieldResolverService`: `financial_*` branch reading `lead_financial_summaries`.
- `AutomationFieldCatalog` + `builderFields.ts` + blade rows: financial group.
- New triggers: `financial_assessment_finalised`, `financial_assessment_verified`, `financial_assessment_stale` (scheduled daily). Exact trigger list/format checked in Phase 4 before adding.
- `changed` is native-column-only today; for financial values the finalise trigger plus "previous vs new" is the intended way, so I will **not** stretch `changed`.
- Email merge tags: financial fields are **condition-only** by default (same reasoning as the marketing PII chokepoint); opt-in per field later if wanted.
- Typical use: "stale > 90 days → create task: refresh assessment"; "available now ≥ X and verified → move lead / notify".

## 8. Filters
Keys (added to `LeadService` filter lists, `sanitizeFilterPayload`, saved views, facets and `leadFilterConfig.ts`): `fa_has` (any / none / stale), `fa_status`, `fa_verified`, `fa_available_now_min/max`, `fa_income_monthly_min/max`, `fa_disposable_min`, `fa_type[]` (has a line of type), `fa_certainty`, `fa_age_days_max`. Range filters hit the summary row; type filter is an `EXISTS` on current-final lines. Gated by `crm.leads-filter-v2` and the new flag. Optional list column + sort on available now. Export columns only for permitted users.

## 9. Cross-cutting
- **Permissions:** view / edit / finalise-verify-override as separate permissions; field-level hiding where the viewer lacks `view`.
- **Lead merge:** assessments follow the survivor; two current finals → survivor's stays current, the other becomes superseded history.
- **GDPR:** included in erasure/anonymisation; excluded from AI summaries unless allowed.
- **Timeline:** finalise / verify / override emit CRM events; edits are attributable (`prepared_by`, `verified_by`).
- **i18n:** `resources/lang/{eng,de,tr,ru}` + bump `I18N_DICT_VERSION`.

## 10. Phases (one PR each, behind the flag)
0. **Approve plan → mockup → approve mockup.**
1. Schema, models, enums, seeders, calculator, assessment service, FX freeze, settings UI for kinds/types. *Tests:* calculator, constraints, lifecycle.
2. Lead page Financials tab (view + collect), Overview card, hooks, i18n.
3. Field registry; public catalog + writer (6a); qualification mapping target (6b, incl. `target_options` migration + mapping UI); custom-field mapping target (6c); read API + token scope (6d); `CryptoRateService` + supported-asset settings.
4. Automations: resolver, catalog, builder UI, triggers, stale scheduler.
5. Filters: summary read model, filter keys, UI config, saved views, optional column/export.
6. Permissions, merge, GDPR, timeline, docs/CHANGELOG, rollout; verification (phpunit, Pint, PHPStan; no JS test runner exists, so browser check with the pre-installed Playwright).

## 11. Decisions

Resolved:
- **Q1** `verified_at` = when it was verified; `verified_by_user_id` = who. ✔
- **D1** "Additive" as defined in §1b. ✔
- **D2** Finalising is **always manual** (UI only; API, qualification and imports never finalise). ✔
- **D3** Contributor = `contributor_label` + optional `contributor_lead_id`. ✔
- **D4** Crypto via a free exchange-data API (CoinGecko default); keys supplied by you in env. ✔
- **D5** Targets: public catalog + `lead_fields`, **qualification mappings and custom-field mapping** (§6). ✔
- **Q2** A read API is required (§6d). ✔
- **D6/D7** gRPC and the deal link are deferred. ✔
- **D8** Branch is `feat/lead-financial-assessments`. ✔

Open: none.

Previously open:
- **Q4** (resolved: option a) A custom-field migration **never finalises**; it creates drafts that a person finalises one by one. No "finalise as part of this import" option will be built.

## 12. Phase 1 as built

Scope delivered: schema, enums, models, default seeding, calculator, fiat + crypto rates, assessment service, summary read model, and the lead-settings tab for kinds, types, crypto assets and defaults. Behind `crm.lead-financial-assessments` (off by default).

Calculation rules that the plan left open, now fixed in `AssessmentCalculator` (CALC_VERSION 1) and covered by tests that reproduce the mockup's figures exactly:
- **Commitments count at every certainty** (an uncertain obligation is still an obligation). Uncertain **income** is reported as `uncertain_income_monthly` and never summed in.
- **Asset and funding lines ignore frequency** (they are a stock). One-off *income* is not recurring, so it is left out of `income_monthly`.
- `available_projected` = confirmed + likely assets and funding, regardless of date; `uncertain_total` = uncertain assets and funding.
- Each line is converted and rounded to cents before summing, so displayed lines add up to the totals.
- The mockup's funding header showed €210,000 (counted + uncertain). The data model keeps them apart (`funding_total` 180,000, uncertain 30,000), so Phase 2 should show "counted · uncertain" rather than one sum.

Deviations from the plan and mockup, all small:
- The settings screen is a **tab on the existing Leads settings hub** (deferred, flag-gated) rather than a separate page. The "new kind" form stays inline, as in the mockup. Reorder is not built yet (types sort by creation order).
- Kinds, types and crypto assets have **no soft delete** (they are deactivated), so no `deleted_at` on those three tables.
- The `lead_financial_summaries` table is created now, because finalise and verify maintain it; filters and automations read it in Phases 4-5.
- Reporting-currency choices are the company's **fiat** currencies only; the app's currency list can also hold cryptocurrencies.
- A 3-letter currency code is accepted when a line is entered and, if it has no ECB rate (or is a disabled crypto ticker), finalise stops with the missing currency named. Longer tickers (e.g. USDT) must be an enabled crypto asset.

Environment note: crypto rates need `COINGECKO_API_KEY` (or `COINMARKETCAP_API_KEY` with `CRYPTO_RATE_PROVIDER=coinmarketcap`) in each environment. The settings tab shows whether the key is set and has a "Test rate fetch" button.

## 13. Phase 2 as built (Financials tab on the lead page)

Delivered behind `crm.lead-financial-assessments`: the Financials record tab (view, empty and draft-banner states, history and compare), the guided collection drawer, review-and-finalise, verify, and a snapshot card on Overview.

How it works:
- **One payload, one source of truth.** `AssessmentPresenter::workspace()` builds everything the tab needs (summary, current final, open draft with carried/edited/new markers and indicative totals, history, vocabulary, settings). `GET lead-contact/{lead}/financial` returns it, and every mutation returns the same payload, so the page swaps local state (`useLeadFinancials`, held in `LeadWorkspaceContext`) with no Inertia reload. The first load is a background request and never blocks first paint.
- **Actions are queued, not dropped.** A field saved on blur followed straight away by another edit both reach the server, in order.
- **Drafts show live indicative totals and rates** (`AssessmentService::preview()`); nothing is frozen or saved until finalise. A missing crypto rate blocks finalising and the modal offers Retry or a manual rate, as designed.
- **Shared layer:** a new `Drawer` primitive in `Components/Redesign/primitives`, built on `ModalShell` (same overlay, scroll lock, Escape and focus handling) with a small block in `redesign.css`.

Deviations and limits to know about:
- **Permissions:** reading needs `view_lead`, every change (including finalise and verify) needs `edit_lead`. The finer financial permissions (view / edit / finalise-verify-override) are still Phase 6.
- **Proof documents** are chosen from the lead's existing files; uploading from inside the drawer is not built (the drawer says so).
- **Compare** is a wide dialog rather than a full page board; the trend chart is a small inline SVG.
- **Not claimed yet:** the empty state no longer lists capture by qualification answers or website form (Phase 3), and the finalise dialog does not say filters/automations/API use the figures (Phases 4-5). Add that copy when those ship.
- Reordering and an in-drawer "manage kinds and types" link are not built.

## 14. Phase 3 as built (field catalog, mappings, read API)

Delivered behind `crm.lead-financial-assessments` (everything below is invisible and inert while it is off).

**Field catalog (`GET api/lead-fields`, `lead_fields` on `contact/create`)**
- `AssessmentFieldRegistry` builds the fields per company from its *active* kinds and types, so a type an admin adds later appears with no deploy: writable line fields `assessment.{type_key}`, read-only metrics `assessment.metric.*` (available now/projected, uncertain, monthly income/commitments/disposable, totals per kind, verified, verified_at, as_of_date, refresh_due_on, age_days, is_refresh_due, has_assessment, has_draft) and per-type totals `assessment.metric.total.{type_key}`.
- `LeadFieldCatalog::allForCompany()` appends them after the column fields; the endpoint now resolves the company from the token. Descriptors keep the existing shape plus additive keys (`accepts`, `defaults`, `kind`, `role`).
- A write is `value` or `{value, mode: fill|overwrite|append, currency, frequency, certainty, available_from, note}`. Amounts are parsed leniently ("6.500,50", "€ 5 000"). Skip reasons per field: `not_available`, `invalid_value`, `mode_not_supported`.
- **Writes always go to the lead's open draft** (created from the current final if none exists, source `api`). They **never finalise** (decision 2); a person reviews and finalises on the lead page. "fill" means only if the type has no line yet.
- For a *new* contact the fields are held and flushed after the lead is saved (`DealContactApiController::flushAssessmentFields`); an invalid field does not fail the contact.

**Qualification mappings** - a "Financial assessment" group appears among targets. The answer is read as an amount; each mapping can fix currency, frequency and certainty (`qualification_field_mappings.target_options`, new migration). Writes use source `call`, overwrite/fill modes, and never finalise.

**Custom-field mapping** - assessment line types are targets in the "map & migrate" dialog (kind `amount`; currency/frequency/certainty prefilled from the type's defaults). The copy goes through `AssessmentService` with source `import`, with the same skip/overwrite/unchanged accounting and dry-run parity as other targets. **Q4 is still open:** the default built is *drafts only* (nothing is finalised by a migration); a bulk "finalise after import" option can be added if wanted.

**Read API** (own token scopes, group `financial_assessments` in `config/api-token-scopes.php`; `api.lead-fields.index` also added to the leads scope group)
- `GET api/leads/{id}/financial-assessments` (finals and superseded, newest first, no lines, `per_page` capped at 200), `.../current` (current final with lines + summary figures), `.../{assessmentId}`.
- Drafts are never exposed; the lead must belong to the token's company; non-numeric ids return 404. `current` is declared before `{assessmentId}`.
- Froiden's `ApiRoute` returns nothing, so route constraints (`->where()`) cannot be chained; ids are validated in the controller.
- Tokens with no scope list (full access) can read financial data automatically; restrict a token to scopes to exclude it.

**Crypto rates** - settings and env keys were delivered in Phase 1 (`COINGECKO_API_KEY`, `COINMARKETCAP_API_KEY`, `CRYPTO_RATE_PROVIDER`); nothing further was needed here.

**Verification and limits.** The full app cannot boot in the build environment, so verification used a scratch harness: 96 tests / 427 assertions pass (the new ones cover the catalog, write path, both mappings, and the read API controller called directly), Pint is clean on all new files, and `tsc` shows only the 7 pre-existing unrelated errors. The controllers' HTTP wiring (middleware, token auth, Inertia pages) and the new UI were **not exercised in a running app** and need a smoke test in staging. Pint was deliberately not run over pre-existing files I only edited, to avoid unrelated style churn.

## 15. Phase 4 as built (automations)

Delivered behind `crm.lead-financial-assessments` **and** `crm.automation-v2` (the automation hub's own flag). Built on the engine people actually use: `DealAutomation` rows with `subject_type = lead|deal`, run by `DealAutomationService` and `FieldResolverService`. The older `LeadAutomationService` (`lead_automations` tables, flag `crm.lead-automation-engine`) has no builder UI and was left alone.

**Condition fields** - `lead_financial_{name}` (same prefix convention as `lead_marketing_`), resolved by `FinancialAutomationFields` from the lead's summary row, so only the current *final* assessment is ever visible; a draft changes nothing. Works for lead automations directly and for deal automations through the deal's contact.
- Amounts: available now, projected, uncertain, monthly income / commitments / disposable, assets total, funding total, plus a total per active type (`lead_financial_total_{type}`; admin-added types appear automatically).
- Movement: `available_now_change` and `disposable_monthly_change` (new minus the assessment it replaced; unknown for a first assessment or if the reporting currency changed). This is the "previous vs new" answer; the native `changed` operator is deliberately not offered for financial fields.
- Flags (always 0/1): verified, has an assessment, has a draft, refresh overdue. Numbers/dates: days since assessed, days until refresh (negative when overdue), assessed-as-of, verified-at, refresh-due-on.
- Amounts are in the assessment's reporting currency, and the group is labelled that way in the picker.
- **Unknown is not zero.** A lead with no assessment never satisfies `<`, `>` or `=` on a financial amount (PHP would otherwise read null < 5000 as true); only `exists` or the `has_assessment` flag can express "none yet".
- **Condition-only.** `AutomationFieldCatalog::isOutboundBlockedField()` now also blocks `lead_financial_*`, at the same single chokepoint as the marketing identifiers (`resolveTagValue`), so a hand-typed tag or a posted variable mapping can't email the figures either. They are left out of the merge-tag and email-variable-mapping pickers.

**Triggers** (lead automations): `financial_assessment_finalised`, `financial_assessment_verified`, `financial_assessment_stale`.
- Finalised / verified fire from the existing domain events through `FinancialAssessmentAutomationListener` -> `FinancialAutomationTrigger` -> `DealAutomationService::processLead`. They run after the assessment's own transaction commits, and a failing automation is logged and never blocks finalising or verifying. Because finalising is always manual, assessments added by the API, imports or qualification stay drafts and fire nothing by themselves.
- Stale: daily command `financial-assessments:process-stale` (08:45) via `FinancialStaleScanner`. A lead whose refresh-due date has passed fires once; `lead_financial_summaries.stale_notified_for` (new migration) records the due date already notified, so it re-arms when a new final assessment sets a new date. A company with no active stale automation is skipped *without marking anything*, so an automation switched on later also reaches leads that are already overdue (one burst, by design; stated in the trigger's help text). A failed run stays unmarked and is retried on the next scan.
- As with every other lead trigger, an automation with **no** trigger set ("run on any update") also evaluates on these.

**UI** - React hub: trigger labels/explanations/icons in `shared.ts`, a "Lead Financial (reporting currency)" condition group with Yes/No pickers for flags and number/date operators; Blade editor: same group and triggers (shown only while the flag is on).

**Deviations / notes**
- The plan said `financial_*` in `LeadFieldResolverService`; the prefix is `lead_financial_` and the resolver is `FieldResolverService`, for the reasons above.
- Not built: finalise/verify triggers for deal-subject automations (conditions already reach a deal's contact), and opt-in financial merge tags (still condition-only).
- Verification: 117 harness tests (21 new: field values, change deltas, draft invisibility, flag-off, null guard, condition evaluation through `DealAutomationService`, merge-tag block, listener firing, failure isolation, stale scan once / re-arm / retry / company isolation); Pint clean on new files; `tsc` shows only the 7 pre-existing errors. The scheduler entry, the real event wiring in `EventServiceProvider`, and both editors were **not run in a live app**.
- Noticed, not touched: `deal-automation/edit.blade.php`'s `triggerHelp` JS object has an unescaped apostrophe in the `meeting_attended` string (`meeting's`), which is a JS syntax error in that script block independent of this work.

## 16. Phase 5 as built (filters, list column, export)

Delivered behind `crm.lead-financial-assessments`; with the flag off every filter param is ignored, the column and sort are absent and the export offers nothing financial.

**Filters** (`LeadFinancialFilters`, called from `LeadService::applyFilters`, so the Leads list, the agent People list, counts, saved views and the URL all share them). Every predicate is an `EXISTS` on the summary row or on the current final's lines, so rows are never multiplied and nothing clashes with the list's own joins or sorts; they only ever narrow leads the viewer may already see.
- `fa_has` = `any` (assessed) / `none` / `stale` (refresh date passed) / `draft` (a draft is open).
- `fa_verified` = `1` verified / `0` assessed but not verified yet (a never-assessed lead is in neither).
- Ranges `min_/max_fa_available_now`, `fa_income_monthly`, `fa_disposable_monthly` (reporting currency, inclusive). Several figures apply to the same assessment; a lead with no assessment never matches a figure.
- `fa_age_days_max` = assessed within N days.
- `fa_type[]` = has a line of one of these types; `fa_type_mode=not_in` = has none of them (a never-assessed lead qualifies). `fa_certainty[]` = has a line with one of these certainties. **A type and a certainty together describe the same line** ("a confirmed crypto line").
- Only the current final counts: a draft never moves a filter, and a line removed in a newer final stops matching.
- Saved views: the keys are in `LeadService::FILTER_KEYS` (`fa_type` also in the mode lists, `not_in` only), and `sanitizeFilterPayload` drops a made-up word, a non-number or a negative age.

**Sort and column** - `sort_by=fa_available_now` (leads with no assessment sort last in both directions) and an optional sortable "Available now" column on the Leads list: amount, a tick when verified, "Refresh overdue" when due. The People list does not get the column.

**Export** - eight financial columns (available now, monthly income / commitments / disposable, currency, verified, assessed as of, refresh due on) in the existing admin-only bulk export, offered only while the flag is on.

**Modal** - a "Financial" section in the shared filter config (`leadFilterConfig.ts`), so the v2 modal, the legacy drawer and People all show it; the line-type and certainty choices arrive as a deferred `financialFilterOptions` prop and the section stays hidden without it.

**Deviations from §8**
- The range keys follow the existing `min_<field>` / `max_<field>` convention (`min_fa_available_now`) instead of `fa_available_now_min`; a disposable-income maximum comes for free.
- `fa_status` was folded into `fa_has` (it would have duplicated "assessed" / "draft").
- No facet counts next to the options (the facet service is a whole-set count per column; these would need their own summary queries). Not built: assessed-on-date filter, filters on the deal list.
- Access is `view_lead`, the same as the Financials tab; separate financial permissions arrive in Phase 6, and at that point these filters, the column and the export columns must be hidden from viewers who lack the new view permission.

**Verification** - 12 new harness tests (129 in total pass): every filter, draft invisibility, superseded lines, "same line" semantics, flag-off, sort order incl. nulls last, key/sanitise parity with `LeadService`, modal options, export columns. `tsc` shows only the 7 pre-existing errors; Pint is clean on the new files. The list queries, the modal section, the column and the export were **not run in a live app** (MySQL, real pagination, browser).

## 17. Phase 6 as built (permissions, merge, erasure, timeline, rollout)

**Permissions** (`LeadFinancialAccess`; three new all-or-none permissions in the Leads module, shown in Role Permissions)
- `view_lead_financials`: the Financials tab and Overview card; filtering, sorting, the column and export by financial figures. `edit_lead_financials`: start and edit a draft. `finalise_lead_financials`: finalise, verify and override "available now".
- Each is checked **together with** the lead permission for that lead (`view_lead` / `edit_lead` including "added" and "owned"): the financial permission opens the door, the lead permission picks the leads. Editing and finalising also need view.
- Enforced in the controller per action (403 otherwise) and by the payload (`permissions: {view, edit, finalise}`). The UI follows it: no tab without view; a person who can edit but not finalise sees "Someone with finalise permission completes it" instead of "Review and finalise", and no Verify button.
- Without view: the list filters, sort, column, export columns and filter-modal section do nothing and are not sent (asking for "assessed only" cannot reveal who has been assessed). `financialAccess` goes to the lead page and `canViewFinancials` to the Leads list.
- **Access is carried over, not admin-only** (decision after review; supersedes the first version of this phase): `LeadFinancialPermissionBackfill`, run by migration `2026_12_03_100000`, grants `view_lead_financials` to every role and user with `view_lead`, and `edit_lead_financials` and `finalise_lead_financials` to every one with `edit_lead` (any level except none; all-or-none; existing rows untouched, re-runnable). Company admins still get all three from `2026_12_02_100000`, and `PermissionRole::employeeRolePermissions()` includes them so new employee roles start the same way. Narrow a role afterwards in Role Permissions.
- Not gated by these permissions: automation conditions (the system evaluates them, the builder lists field names only) and the read API (governed by its token scopes, as built in Phase 3).

**Merge** (`FinancialAssessmentMerger`, inside the merge transaction, no feature flag needed): assessments move to the kept lead untouched. Both have a current final: the survivor's stays current, the duplicate's becomes superseded. Only the duplicate has one: it becomes the survivor's current final and the summary row is rebuilt. Both have an open draft: the survivor's is kept and the duplicate's discarded (counted). Lines crediting the duplicate as contributor now credit the survivor. The merge event records counts only; the merge review modal does not show assessment counts (existence is permission-sensitive).

**Erasure** (`FinancialAssessmentRetention`, called from `LeadObserver::deleted`, skipped during a merge): leads soft-delete, so the database cascade never fires for the usual delete; assessments, lines (including discarded drafts) and the summary row are hard-deleted with the lead. A failure is logged, not retried: unlike the Sally purge there is no retry job yet, so a logged "Failed to erase financial assessments" must be acted on. There is no lead restore path, so nothing is lost to a restore.

**AI summaries**: the lead summary input never reads financial data; a test fails if any `EntitySummary` class mentions it. A future "allow" setting would be a deliberate, reviewed change (not built).

**Timeline**: `financial_assessment_finalised`, `_verified` and `financial_assessment_override` (config/crm_events.php, `lead` category), recorded by `FinancialAssessmentTimelineListener` with who, when and which assessment, **never an amount or a reason** (timeline rows are visible to people who may not see money). A failure is logged and never undoes the finalise.

**Docs and rollout**: `docs/LEAD_FINANCIAL_ASSESSMENTS.md` (what it is, how to switch it on, permissions, where it shows up, data handling, a staging checklist) and a CHANGELOG entry. `I18N_DICT_VERSION` is 165.

**Verification**: 145 harness tests pass (16 new: permission matrix incl. owned scope, flag off and signed-out, filters inert without view, merge in all four situations, erasure, observer guard, AI-summary guard, timeline rows without figures). `tsc`: only the 7 pre-existing errors. Pint clean on new files. **Not run**: PHPStan (not installable in this environment), the migrations on MySQL, role-permission screens, and anything in a browser or against a live app. The staging checklist in the doc is the way to cover that.

**Decided since**: Q4 (a custom-field migration never finalises; drafts only) and access (carried over from the lead permissions). **Not built**: proof upload inside the collect drawer, line reordering and the "manage kinds and types" shortcut, an optional "allow in AI summaries" setting, a retry job for failed erasure, and the deferred deal link and gRPC.

**Follow-up fixes**: the Blade automation editor's `triggerHelp` object had an unescaped apostrophe in the `meeting_attended` text (a JavaScript syntax error that disabled that page's script); it is escaped and the whole script block now passes `node --check`.

## 18. Financials tab UI rework (plan)

Problems reported on the first build: the empty tab does not fill the tab area, the assessment sheet packs lines, sources and fields together, every edit waits on a server round trip, amounts are plain text boxes, and the loading state is an antd skeleton that looks nothing like the other tabs.

**Findings from the audit**
- Empty state is wrapped in `maxWidth: 720` (`FinancialsTab.tsx`); every other tab's `EmptyState` fills the tab.
- Loading is antd `<Skeleton>`; the Notes/Tasks/Meetings tabs use `TabDeferredSkeleton` (`animate-pulse`, `bg-dr-skeleton`).
- `openDrawer` awaits `startDraft` before the drawer opens, `addLine` awaits a POST (with `amount: 0`) before the row exists, and every response replaces the whole state, so typing next to a pending save is overwritten.
- A line is a wrapping flex row (name, amount box, two selects, ⋯) plus a second flex row of certainty/badges; nothing lines up between rows.
- Deals already has a money field (`DealMoneyInput` + `adapters/moneyInput`) but it lives under `Pages/Deals`, so nothing else can use it.

**Plan**
1. *Tab states.* Loading uses the shared `TabDeferredSkeleton` (called from `LeadViewRedesign` like the other tabs). The empty state fills the full width and carries a three-step preview (Collect → Review → Finalise) with the Start assessment button.
2. *Shared `MoneyInput`.* New `Components/Redesign/primitives/MoneyInput.tsx` (thousand separators, decimal/comma handling, paste parsing, optional attached currency picker); the adapter moves to `Components/Redesign/adapters/`; `DealMoneyInput` becomes a thin wrapper.
3. *Local-first drafts.* `useLeadFinancials` keeps the last server payload plus a local overlay (pending line patches, temporary added lines, removed ids, draft-field patches). The view is payload + overlay, so edits, additions and removals show instantly. Saves are debounced per line and still run one after another; a temporary line's id is resolved when its POST returns; the overlay entry is dropped only when no newer edit exists. `flush()` waits for everything before finalise or closing. A refused save shows the reason and resyncs from the server. Starting a draft opens the sheet at once with a skeleton body.
4. *The sheet, in three numbered steps.* (1) About this assessment: source, as-of date, reporting currency, each with its own label. (2) Lines: one card per kind with a subtotal and an "Add line" action; an empty kind shows its types as quick-add chips. (3) Review: running totals from the draft preview and the Review and finalise button. Lines use one fixed grid (Type · Amount with currency · Frequency · Certainty · actions) with a column header per card, no wrapping, tabular numbers; below the sheet breakpoint the grid stacks into two aligned rows. Extra details (available from, contributor, proof, note) stay behind "More".
5. *Verification.* tsc (only the 9 known errors), browser screenshots of empty, loading, sheet empty/filled and narrow widths, harness tests, What's New copy and its test if labels change.

**As built (§18).** Shared `MoneyInput` (`Components/Redesign/primitives`) with `DealMoneyInput` as a thin wrapper; `adapters/financialDraft.ts` (overlay) + `useLeadFinancials` (local-first queue, `flush()`, `saving`); sheet split into `FinancialCollectDrawer` (three numbered steps), `FinancialKindCard` and `FinancialLineRow` (shared `.dr-fin-grid` in `redesign.css`, container-query stacking below 800px). Checked in the sandbox with a 2.5 s artificial server delay: the sheet opens in ~80 ms, a new line appears focused in ~80 ms, typed amounts show immediately, and an edit session sends one GET, one draft POST and one PUT per edited line (no refetches).
