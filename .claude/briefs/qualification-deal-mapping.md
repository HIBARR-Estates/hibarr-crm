# Qualification script mapping to deals: plan

Status: **Plan, awaiting approval. Nothing is built.**
Jira: HIB-2191 (one subtask per phase)
Proposed feature flag: `crm.qualification-deal-mapping`

## 1. Goal

Today a script answer can only be written to the **lead**. This adds writing answers to **deals**:

1. Map script questions to deal fields.
2. Choose when the write happens: when the call ends, when a deal is created, or both.
3. Limit a mapping to chosen pipelines, with a different mapping per pipeline where needed.

Lead mapping keeps working as it does now.

## 2. How it works today

| Part | Where | What matters here |
|---|---|---|
| Settings page | `Pages/Leads/QualificationMapping/Index.tsx`, `Features/Leads/QualificationMapping/mappingApi.ts` | One flat table, one lead field per question |
| Storage | `qualification_script_settings`, `qualification_field_mappings` | Unique on (script, question), so one question has one target |
| Write | `QualificationLeadFieldWriter`, called by `LeadQualificationService::complete()` | Runs when the call is **completed**. The page says "during the call", which is wrong and should be corrected |
| Field list | `Qualification\LeadFieldCatalog` | Lead only |
| Pipeline field visibility | `PipelineScopeResolverService` | Custom field categories and fields can be hidden per pipeline or stage |
| "Create deal" call action | `QualificationActionCatalog` | Still "coming soon". This plan does not depend on it |

### Findings that shape the design

- **There is no single place where deals are created.** `DealCreationService` (API) saves with `saveQuietly()`, so `DealObserver::created` never runs for those deals. An observer-only solution would miss them.
- **The observer also runs too early.** `DealController::store()` saves the deal first and adds the form's custom fields and packages afterwards. A write from `created` would see fields as empty that the agent had just filled in.
- **A new deal can change pipeline straight away** through package routing. The rule must be picked after routing.
- **`updateCustomFieldData()` does not check the deal lock.** The new writer must check it.
- **`DealCreationService::upsertHibarrFields()` blanks fields.** Every API push writes `''` to budget range, motivation and message when they are not sent, including on existing deals. It would erase mapped answers, so it must only write keys that were sent.

## 3. Behaviour

### Deal rules
A script has a list of **deal rules**. Each rule holds its pipelines, its timing and its own question-to-field table.

- A pipeline can be in **one rule per script**, so two rules never compete.
- One rule per script can be set to **All pipelines**. It covers every pipeline, including ones added later. A pipeline that has its own rule uses that rule instead, and the page says which pipelines those are.
- "All pipelines" is an explicit choice; a rule left with no pipelines writes nothing.
- A question can be mapped to a lead field and to a deal field at the same time.

### When to write

| Setting | What happens |
|---|---|
| When the call ends | Writes to every open deal of the lead in the rule's pipelines. If there is none, nothing is written later |
| When a deal is created | Fills in each new deal of that lead, in the rule's pipelines, from the lead's latest completed call |
| Both (default) | The open deals now, and new deals later |

- **Open deal** means `outcome_status` is null and the deal is not locked.
- **Several open deals match:** write to all of them, each with its own pipeline's rule and only the fields that pipeline shows (decision D1).
- **Latest call:** the latest completed qualification that has an active rule for the deal's pipeline. Abandoned and unfinished calls are never used.
- **If the field has a value:** the same two modes as leads. "Only if empty" stays the default, so values typed in the deal form win.
- **Imports** (CSV and Bitrix) do not trigger mapping, because they load historical data.
- **Moving a deal to another pipeline later** does not trigger mapping in this version (decision D2).

### Deal fields offered
- `HibarrDealFields` text fields: interested in, motivation, purchase timeline, budget range, message.
- Deal category. Not close date: a deal with one counts as closed, so deal creation would no longer find it and would add a duplicate.
- Deal custom fields: text, number, date and choice types.

Not offered: deal value, currency, products and packages (they affect payment requests and commission), agent, pipeline, stage, outcome, lock, files, and payment or contract status fields.

A field hidden in one of a rule's pipelines gets a warning in settings and is skipped for that pipeline.

### Saving a call again
"Save to deals" on a finished call (lead's Qualification tab) lets an agent save its answers to one, some or all open deals of the lead, also when they were saved before.

- Lists the open deals the agent may edit. Locked deals and deals whose pipeline has no active rule are shown but cannot be picked. The rule's timing does not matter here.
- Shows per deal what is written, kept, already there or skipped. "Replace values already on the deal" also writes over "Only if empty" fields.
- The call and deal keep one write record, updated by each save.

## 4. Data model

New tables only, so existing lead mappings need no migration.

**`qualification_deal_rules`**: `script_setting_id` (FK, cascade), `is_active`, `write_on_call_end`, `write_on_deal_create`, `applies_to_all_pipelines` (at most one per script), `sort_order`

**`qualification_deal_rule_pipelines`**: `rule_id` (FK, cascade), `script_setting_id`, `lead_pipeline_id` (FK, cascade), **unique (`script_setting_id`, `lead_pipeline_id`)**

**`qualification_deal_field_mappings`**: `rule_id` (FK, cascade), `segment_key`, `deal_field`, `write_mode`, `option_map` (json), **unique (`rule_id`, `segment_key`)**

**`qualification_deal_writes`**: `lead_qualification_id`, `deal_id`, `rule_id` (nullable), `trigger` (`call_end`, `deal_created` or `manual`), `written_fields`, `skipped_fields` (json, field and reason), **unique (`lead_qualification_id`, `deal_id`)**

The last table stops a retry writing twice and feeds the "Saved from this call" panel.

## 5. Backend

1. **`Qualification\DealFieldCatalog`**: same shape as `LeadFieldCatalog`, plus the pipelines in which each field is hidden.
2. **`Qualification\QualificationAnswerResolver`**: move `resolveValues()` out of the lead writer so both writers share it. Existing lead tests must pass unchanged. For a choice answer going into a text field, the deal writer uses the saved option labels (`answer_labels`), never the raw option keys.
3. **`Qualification\QualificationDealFieldWriter`**
   - `applyOnCallEnd($qualification)`
   - `applyOnDealCreated($deal)`
   - Checks company, lock, rule and field visibility. Converts dates and numbers, and skips answers that do not convert, with a reason.
   - Never throws. A bad mapping must not fail a call or block a new deal.
4. **Call sites**
   - `LeadQualificationService::complete()`: after the lead write, before the `qualification_completed` automations.
   - `DealController::store()`: after custom fields and package routing.
   - `DealCreationService`: a new step after `package_routing` and before `api_automation`, for new deals only.
   - `DealGatheringService::initializeDeal()` and `CommunicationActivityResolverService::createDealIfNeeded()`: after the save.
   - `HomeController` public lead form: not needed, since it creates a new lead with no calls.
   - If a mapped field is a package routing trigger, routing runs once more. Mapping is not applied a second time.
5. **Fix `upsertHibarrFields()`** as described in section 2.
6. **Endpoints**: extend the existing ones.
   - `show` also returns `deal_rules`.
   - `update` accepts an optional `deal_rules` list and saves it in the same transaction. If the key is missing, deal rules are untouched.
   - Pipelines must belong to the company. Permission stays `manage_qualification_mapping`.
7. **Lead merge**: qualifications and deals already move to the surviving lead, so write records stay valid. Cover with a test.

**Automations:** on deals created in the app, `deal_created` automations run before answers are written, so their conditions cannot rely on mapped fields. Custom field writes fire `custom_field_updated`, which can be used instead. API deals are not affected.

**Privacy:** the write is done by the system. If the agent cannot open the deal, the panel says a deal was updated without naming it.

## 6. User interface

Settings page, built from `Components/Redesign` primitives (`Segmented`, `MenuSelect`, `Switch`, `Badge`, `Modal`):

- Two tabs: **Lead fields** (today's table) and **Deal fields**.
- Deal fields: rule list on the left; pipelines, timing and mapping table on the right.
- The pipeline picker has **All pipelines** at the top. Choosing it clears the single choices.
- **Add rule** dialog: pipelines already in a rule are disabled with the reason; a new rule can copy another rule's fields.
- One **Save mapping** button covers both tabs.
- Split `Index.tsx` (about 900 lines): share the mapping table and option dialog between tabs instead of copying them.
- The table follows `.claude/briefs/table-style.md`: percentage widths, no sideways scrolling.

End of call and Qualification tab: "Saved from this call" lists lead fields, the updated deal, and answers waiting for a deal.

New copy goes in the four language files with `t()`. Bump `I18N_DICT_VERSION`.

## 7. Build order

| Phase | Contents | Done when |
|---|---|---|
| 1. Foundation | Flag, tables, models, deal field catalog, shared answer resolver | Existing lead mapping tests pass unchanged |
| 2. Settings | Endpoints, tabs, rules, Add rule dialog, warnings | Rules save, reload and validate |
| 3. Call end | Writer, `complete()`, write records | Every covered open deal is updated |
| 4. Deal creation | Four call sites, `upsertHibarrFields()` fix | Every listed creation path is tested |
| 5. Agent view | "Saved from this call" panel | Written, kept and waiting states show |
| 6. Release | What's New entry, translations, flag on | Checked with a real script |

Phases 3 and 4 can ship separately. Hide a timing option until its phase is live.

### Tests that matter most
- A pipeline's own rule beats "All pipelines"; "All pipelines" covers a pipeline added later; a pipeline cannot be saved in two rules, nor "All pipelines" twice.
- No matching pipeline, rule off, or rule with no pipelines: nothing is written.
- Form values survive "Only if empty" on `deals.store`.
- API-created deals are filled, and a later API push does not blank them.
- Package routing changes the pipeline: the final pipeline's rule applies.
- Locked deal, hidden field, or answer that does not convert: skipped with a reason, and the call still completes.
- Repeating the same call and deal does not write twice.
- Another company's pipelines and deals are never touched.

## 8. Decisions needed

| # | Question | Recommendation |
|---|---|---|
| D1 | Lead has several open deals in the rule's pipelines | Decided: update all open, unlocked deals |
| D2 | A deal moves into a mapped pipeline later | Leave out of the first version |
| D3 | How old may a call be and still fill a new deal? | No limit at first; "Only if empty" and the write record keep it traceable |
| D4 | Should deal value be mappable? | No, because of payment requests and commission |
