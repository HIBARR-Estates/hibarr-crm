# What's New — feature announcements, guides and "new" badges

**Date:** 2026-12-02
**Scope:** `hibarr-crm`: a What's New page, a sidebar entry, per-user "new" tracking, links to guided tours, nav badges that expire, and agent rules that keep it up to date.
**Status:** Built (all phases) behind `crm.whats-new`. Tests are written but have not been run yet. The decisions in §10 are settled.

This brief is the implementation source of truth. Prompt against one phase at a time, e.g. "Implement Phase 2 of `.claude/briefs/whats-new.md`".
**Tests:** every phase writes its tests. In the session that writes them, do **not** run them unless the user asks.

---

## 1. Goal

Users get one place in the app that tells them what has been added or changed, how to use it, and a button to start the guided tour for it. The sidebar shows when there is something they have not opened yet. Every feature an agent ships adds an entry to this place, so the list stays complete without anyone having to remember.

## 2. What already exists (reuse, don't fork)

| Piece | Where | Reuse how |
|---|---|---|
| Tour engine | `resources/js/Components/ProductTour/` (`ProductTour`, `useProductTour`, `ProductTourHandle.restart()`) | Launch tours from What's New. Engine gains a deep-link start (Phase 1). |
| Per-user tour seen-state | `user_product_tours`, `UserProductTour::seenTourIdsForUser()`, shared as `auth.user.seen_product_tours` in `HandleInertiaRequests` | Same per-user, cached-list pattern for announcement interactions. |
| 9 shipped tours | `deal-redesign-v1`, `lead-redesign-v1`, `deals-list-v1`, `leads-list-v1`, `tasks-list-v1`, `preferences-v1`, `reminder-preferences-v1`, `personal-dashboard-v1`, `team-dashboard-v1` | Backfilled as the first entries (Phase 5). These tours are the "existing guides" the request refers to. |
| Feature flags | `config/features.php` `known_flags`, `props.featureFlags` | Each entry can be gated by a flag. |
| Redesign primitives | `Components/Redesign/primitives/` (`Modal`, `Badge`, `Button`, `EmptyState`, `Segmented`, `SectionLabel`, …) | The page and modal are built only from these. |
| Data migrations | e.g. `2026_06_13_000001_add_north_cyprus_to_countries_table.php` | There is precedent for migrations that write rows. |

## 3. Problems with the idea as stated, and what this plan does about them

1. **Content in migrations doesn't translate and can't be edited.** A migration runs once per database. If the title and description are hard-coded in it, fixing a typo takes another migration, and the text exists only in English (the app ships eng/de/tr/ru).
   → The migration records only **structure**: slug, dates, tour id, flag, permission, nav key. All text lives in lang files (`resources/lang/{eng,de,tr,ru}/whats_new.php`) under `whats_new.entries.<slug>.*`, so it is translatable and can be edited without a migration. Migrations go through one idempotent helper (upsert by slug; `down()` deletes by slug).

2. **New users would see the whole back catalogue as "new".** If "new" means "no interaction row", a user created today gets every entry ever written badged as new.
   → An entry counts as new for a user only if `published_at` is after `max(user.created_at, now − NEW_WINDOW)` and the user has no interaction with it. Older entries stay in the list, under **Earlier**, without the badge.

3. **Users would be told about features they can't use.** Many features sit behind flags (`crm.list-product-tours`, `crm.leads-product-tour`, …) or permissions. Partner-only accounts see only three nav sections.
   → Each entry has optional `feature_flag`, `permission` (Worksuite permission key that must be `all`) and `audience` (`staff` | `partner` | `all`). The server filters entries before they reach the client, and the unseen count uses the same filter, so the badge never counts something the user can't see.

4. **Tours can't be started from another page today.** A tour is mounted inside its own page, and `useProductTour` decides once, on mount, whether to auto-show it. Nothing lets a tour start from somewhere else.
   → A **tour registry** (JSON, readable from both PHP and TS) maps each tourId to where it lives and its gate. The What's New CTA visits that URL with `?tour=<id>`; `useProductTour` reads the param, starts the tour even if it was seen, then removes the param with `history.replaceState` so a refresh doesn't start it again.

5. **Record-page tours have no URL.** `deal-redesign-v1` and `lead-redesign-v1` run on a specific deal or lead, so there is no single page to send the user to.
   → For these, the registry entry has `launch: "record"`. The CTA opens the **most recent record the user has access to**: a small `GET whats-new/tours/{tourId}/target` returns a URL, and if there is no record the CTA is disabled with an explanation. Alternative: send them to the list and start the list tour. See Open decisions.

6. **Some tours are behind flags or on one variant of a page.** `tasks-list-v1` exists only on `TasksWorkspaceRedesign`. The list tours are off unless `crm.list-product-tours` is on.
   → The registry carries the tour's own gate. The Guided Tours section and the CTA show a tour only when its gate passes.

7. **The app has two sidebars.** React `Components/Sidebar/Sidebar.tsx` serves Inertia pages; Blade `sections/sidebar.blade.php` + `menu.blade.php` serves the legacy screens. The agent workspace (`/agent`) has its own chrome.
   → The item and badges go in the React sidebar footer and the agent workspace header. The Blade sidebar is ignored (decision 8).

8. **"Every user has a tracked interaction with every feature" means users × features rows.** That's fine if rows are written only when something happens, not created for every pair up front.
   → `user_feature_announcements` gets a row the first time a user interacts with an entry. "Seen" is the absence of "new", not a stored row.

9. **"Interacted" isn't defined.** Possible meanings: opened the page, opened the modal, started the tour, used the feature.
   → Store `seen_at` (the entry was shown on the page), `opened_at` (modal opened) and `tour_started_at`. Proposal: opening the page clears the **sidebar count**; each card keeps its **New** chip until its modal is opened or its tour is started. Also, if the user has already completed the entry's tour (`user_product_tours`), treat the entry as opened.

10. **Nav badges.** Menu items are hard-coded in two places, and nothing has expiry logic.
    → An entry can declare `nav_key` (the sidebar item's `key`, e.g. `whats-new`, `calls`) and `nav_badge_until` (date). The shared prop `whatsNew.navBadges` lists the keys whose badge is still live. Both sidebars render a "New" pill (a dot when collapsed) for those keys. Expiry is checked on the server against the company timezone, so the badge doesn't disappear at a different time for each user. The default is published + 14 days; the skill makes the agent **ask the developer** for the date.

11. **Cost on every request.** The sidebar count is needed on every page, and Inertia shares props on every response.
    → `WhatsNewService::summaryFor($user)` is cached per user (same TTL pattern as `UserProductTour`). The cache is cleared on any interaction write and whenever announcements change. The list itself is deferred (`Inertia::defer`) on the What's New page only.

12. **"Every new or updated feature" is too vague to enforce.** Logging every bug fix would bury the real changes.
    → Rule: log it if a **user can see the change or has to do something differently** (a new screen, control, workflow or setting, or a changed behaviour of an existing one). Internal fixes, refactors and performance work are not logged unless users would notice them. `CHANGELOG.md` remains the developer log; What's New is the user log.

13. **Nothing checks that agents follow the rule.** CLAUDE.md text alone doesn't stop an agent from forgetting.
    → A consistency test (Phase 6) fails CI when:
    - a registered tour has no announcement;
    - an announcement points at a tour that isn't registered;
    - an announcement's lang keys are missing in any of the four locales.

    A `php artisan make:whats-new {slug}` generator writes the migration and lang stubs, so the right way is also the easy way.

14. **There is no JS test runner.** The UI behaviour (deep-link tour start, badge rendering) can't be covered by automated tests in this repo.
    → PHP tests cover the server side and the registry. Each UI phase ends with a manual check list.

### Existing bugs in `Sidebar.tsx` found while planning (don't copy these patterns)

- `{item.badge && (…)}` renders a literal `0` when `badge` is 0. Use `item.badge ? … : null`, or a boolean `isNew`.
- `renderNavItem` wraps every item in `<a href>`, and children render another `<a>` inside it: nested anchors (invalid HTML; screen readers and middle-click misbehave). Parent items with no href render `<a>` with no destination.
- The `.map` that filters children assigns to `a.children` on the render array, mutating it during render.
- Footer actions (Integrations Hub, Settings) are `div`s with `onClick`, so keyboard users can't reach them. The new What's New item must be a real `<Link>`/`<button>`.

Fixing the first three is a small, separate change. Recommend doing it in Phase 3, since we add badge rendering there anyway.

---

## 4. Data model

**`feature_announcements`** (global: features ship to everyone, not per company)

| column | type | notes |
|---|---|---|
| id | id | |
| slug | string, unique | e.g. `deal-redesign`, `whats-new`. Lang keys use `whats_new.entries.<slug>.*` |
| category | string | `deals`, `leads`, `tasks`, `meetings`, `dashboard`, `settings`, `general`, … (for filtering and icon) |
| kind | string | `new` \| `improved` |
| tour_id | string, nullable | must exist in the tour registry |
| target_url | string, nullable | "Go to feature" link when there's no tour (relative path) |
| feature_flag | string, nullable | entry hidden unless enabled for the user |
| permission | string, nullable | Worksuite permission that must be `all` |
| audience | string, default `staff` | `staff` \| `partner` \| `all` |
| nav_key | string, nullable | sidebar item key that gets a "New" badge |
| nav_badge_until | date, nullable | last day the badge shows |
| published_at | timestamp | can be in the future (scheduled) |
| is_highlighted | bool | shows as the large hero card at the top |
| guide_steps | unsignedTinyInteger | number of `guide.N` lang keys (written how-to steps) |
| timestamps | | |

**`user_feature_announcements`**: `user_id`, `feature_announcement_id`, `seen_at`, `opened_at`, `tour_started_at`, timestamps; unique (`user_id`, `feature_announcement_id`); FKs cascade.

**Lang** `resources/lang/{eng,de,tr,ru}/whats_new.php`:
```php
'entries' => [
  'deal-redesign' => [
    'title' => 'A new deal page',
    'summary' => 'One line shown on the card.',
    'body' => 'What changed and why it helps (modal).',
    'guide' => ['1' => 'Step one…', '2' => 'Step two…'],
  ],
],
```

**Tour registry** `resources/js/Components/ProductTour/tour-registry.json` (PHP reads it too; same idea as `design-tokens.json`):
```json
{ "deals-list-v1": { "launch": "url", "url": "/account/deals", "flags": ["crm.list-product-tours"], "titleKey": "whats_new.tours.deals-list-v1" },
  "deal-redesign-v1": { "launch": "record", "record": "deal", "flags": ["crm.deal-view-redesign"], "titleKey": "…" } }
```
The `*_TOUR_ID` constants in the page configs stay as they are; the registry test checks that they all appear in the registry.

## 5. Migration helper (how agents add an entry)

```php
// database/migrations/2026_12_xx_000000_announce_calls_page.php
return new class extends Migration {
    public function up(): void
    {
        FeatureAnnouncements::upsert([
            'slug' => 'calls-page',
            'category' => 'calls',
            'kind' => 'new',
            'tour_id' => 'calls-page-v1',
            'feature_flag' => 'crm.softphone',
            'nav_key' => 'calls',
            'nav_badge_until' => '2026-12-31', // asked the developer
            'published_at' => '2026-12-17 00:00:00',
            'guide_steps' => 3,
        ]);
    }
    public function down(): void { FeatureAnnouncements::remove('calls-page'); }
};
```
`FeatureAnnouncements::upsert` validates the slug format, checks that `tour_id` exists in the registry, defaults `nav_badge_until` to published + 14 days only when `nav_key` is set, writes the row and clears the summary cache. Later changes to the same entry are a new migration calling `upsert` again; text changes need no migration.

`php artisan make:whats-new {slug} --tour= --nav= --flag=` generates the migration and adds the lang stubs in all four locales.

## 6. Server

- `App\Services\WhatsNew\WhatsNewService`
  - `visibleFor(User)`: published, gate passes (flag, permission, audience), sorted by `published_at` desc.
  - `summaryFor(User)`: `{ unseenCount, navBadges: string[], hasHighlight }`, cached per user.
  - `isNewFor(User, entry)`: rule from §3.2 plus §3.9.
- `WhatsNewController` (AccountBaseController):
  - `GET /account/whats-new` → Inertia `WhatsNew/Index`. Synchronous props: `summary`, `tours` (registry filtered by gate). Deferred: `entries`.
  - `POST /account/whats-new/seen` (batch of ids shown) → `seen_at`.
  - `POST /account/whats-new/{slug}/opened` → `opened_at`.
  - `POST /account/whats-new/{slug}/tour-started` → `tour_started_at`.
  - `GET /account/whats-new/tours/{tourId}/target` → URL of the record to run a record tour on (most recent record the user can see), or 404.
- `HandleInertiaRequests`: share `whatsNew` = `summaryFor(user)`, skipped for guests.
- Blade: a view composer on `sections.sidebar` provides the same summary.
- Feature flag `crm.whats-new` in `known_flags` (off until ops enable it; local override on). Every surface here is hidden when it is off.

## 7. UI

**Sidebar (React + Blade):** a "What's New" item in the footer group above Support, using a gift/sparkle icon.
- When `unseenCount > 0`: count pill, plus a soft pulse on the icon for the first session only.
- Collapsed sidebar: a dot on the icon; the tooltip shows the count.
- Nav "New" pills: any item whose `key` is in `whatsNew.navBadges`.

**Page `Pages/WhatsNew/Index.tsx`** (Redesign tokens and primitives only):
1. Header: title, a subtitle, a "Mark all as seen" ghost button, category filter (`Segmented`) and search.
2. **New for you**: entries that are new for this user. The highlighted entry is shown as a hero card. Others are cards with category icon, title, summary, date, `New`/`Improved` badge, and a "Take the tour" chip if `tour_id` is set.
3. **Earlier**: everything else, grouped by month, as compact rows.
4. **Guided tours**: every tour from the filtered registry, each with Start (and "Completed" if it's in `seen_product_tours`).
5. Empty and skeleton states come from `Components/Redesign/workspace`.

**Entry modal** (`Modal`): title, kind badge, date, body, numbered guide steps, primary CTA **Start guided tour** (or **Go to feature** when there's no tour), secondary **Close**. Opening it writes `opened_at` and patches local state (no reload).
- The open entry is URL-synced as `?entry=<slug>` via `history.replaceState`, so the modal can be linked to directly.
- Starting the tour writes `tour_started_at`, then `router.visit(url + "?tour=" + id)`.

**Page's own tour** `whats-new-v1` explains the sections. The What's New feature is itself entry #1, with `nav_key: whats-new`.

Mutations follow the CLAUDE.md pattern: a hook `useWhatsNewInteractions` wraps axios calls and patches page state; the sidebar count is decremented locally.

## 8. Agent rules (Phase 6 content)

- **CLAUDE.md**: new "What's New (user-facing changelog)" section; one paragraph plus a link to the skill.
- **AGENTS.md**: the rule itself:
  - Any user-visible new or changed feature ships with a What's New entry (migration + 4-locale lang keys).
  - If the feature has a tour, the entry links it and the tour is in the registry.
  - New nav items get `nav_key` + `nav_badge_until`, and the agent **asks the developer for the expiry date** (default suggestion: 2 weeks from release).
  - CHANGELOG.md is still updated separately.
- **Skill** `.claude/skills/whats-new-entry/SKILL.md`: the step-by-step:
  1. Decide if the change qualifies (§3.12).
  2. Ask the developer for the publish date and the badge expiry.
  3. Run `make:whats-new`.
  4. Write user-facing copy: plain language, what it is, why it helps, 2–5 how-to steps.
  5. Translate it into de/tr/ru.
  6. Bump `I18N_DICT_VERSION`.
  7. Register any new tour.
  8. Write the tests.

  Mirrored to `.github/skills/` if that folder is what other agents read.

## 9. Phases

| Phase | Work | Tests written (not run in the authoring session) |
|---|---|---|
| 0 | Flag, both tables, models, `FeatureAnnouncements` helper, `WhatsNewService`, cache | `WhatsNewServiceTest`: visibility (flag, permission, audience, future `published_at`), new-ness (window, `user.created_at`, interactions, completed tour), nav badge expiry incl. timezone edge, cache invalidation; `FeatureAnnouncementsHelperTest`: idempotent upsert, remove, unknown tour rejected, default badge date |
| 1 | `tour-registry.json`; `?tour=` deep-launch in `useProductTour` (force start, strip param); `tours/{id}/target` endpoint | `TourRegistryTest`: every `*_TOUR_ID` constant in `resources/js` is registered (grep-based), registry JSON valid; `WhatsNewTourTargetTest`: returns a URL the user may access, 404 when none |
| 2 | Controller and routes, shared `whatsNew` prop, Blade view composer | `WhatsNewControllerTest`: routes registered with auth middleware, interaction endpoints write the right column and clear cache, other users' rows untouched (same harness caveat as `UserProductTourTest`) |
| 3 | Sidebar item and nav badges (React + Blade); fix the `badge` 0 bug and nested anchors | Manual check list only (no JS runner) |
| 4 | Page, modal, guided-tours section, `whats-new-v1` tour, lang keys ×4, `I18N_DICT_VERSION` bump | `WhatsNewLangTest`: every entry's keys exist in eng/de/tr/ru; manual UI check list |
| 5 | Backfill migration: entries for the 9 shipped tours + What's New itself (dates from git history of each tour) | Covered by the Phase 1 and 4 consistency tests |
| 6 | CLAUDE.md + AGENTS.md rule, skill, `make:whats-new` command | `MakeWhatsNewCommandTest`: generates migration + 4 lang stubs |

## 10. Decisions (settled 2026-12-02)

1. **What's New's own badge:** two weeks after release. The backfill entry leaves `nav_badge_until` unset, so it defaults to published + 14 days.
2. **Sidebar count:** drops **as each entry is opened** (or its tour is started from What's New, or its tour was already finished). Opening the page alone does not clear it.
3. **Nav "New" badges:** end **only at their end date**, for everyone. Clicking the item does not clear them.
4. **Record tours** (deal/lead page): open the **user's most recently updated** deal or lead they may view (same permission scope as the index). With none, the user is told to open one first.
5. **"New" window:** 14 days by default (`config/whats-new.php` `new_for_days`). The developer can set it per entry (`new_for_days` / `--new-days`).
6. **Partners:** included. Entries and tours carry an `audience`. What's New itself and Preferences are `all`; staff features stay `staff`.
7. **Agent workspace:** included. `AgentWhatsNewButton` sits beside the bell.
8. **Blade sidebar:** out of scope, ignored entirely (developer's call). Section 3.7's Blade half and the view composer are dropped.

## 11. What was built

| Piece | Where |
|---|---|
| Flag, config | `crm.whats-new` in `config/features.php` (local override on); `config/whats-new.php` |
| Tables | `2026_12_02_000000_create_feature_announcements_tables.php` (`feature_announcements`, `user_feature_announcements`; `seen_at` was dropped, since only open/tour matter) |
| Backfill | `2026_12_02_000001_announce_whats_new_and_existing_tours.php`: What's New + 9 shipped tours, dated from git |
| Models | `FeatureAnnouncement`, `UserFeatureAnnouncement` (saving clears the user's summary cache; so does `UserProductTour`) |
| Write helper | `App\Support\WhatsNew\FeatureAnnouncements` (validates slug/category/kind/audience/flag/tour/url) |
| Tour registry | `resources/js/Components/ProductTour/tour-registry.json` + `App\Support\WhatsNew\TourRegistry` |
| Service | `App\Services\WhatsNew\WhatsNewService` (visibility, new-ness, cached summary, nav badges, interactions, record tour targets) |
| HTTP | `WhatsNewController`; routes `whats-new.index`, `.opened`, `.tour-started`, `.tour-target`; shared prop `whatsNew` |
| i18n | `resources/lang/{eng,de,tr,ru}/whats_new.php`, added to `I18nTranslationService::TRANSLATION_FILES`; `I18N_DICT_VERSION` 168 |
| Tour deep link | `useProductTour`: `?tour=<id>` forces the tour, then is stripped with `history.replaceState` |
| Sidebar | `Sidebar.tsx`: footer What's New link (count, pulse, "New"), nav "New" pills/dots, bug fixes from §3 |
| Agent workspace | `Components/Redesign/agent/AgentWhatsNewButton.tsx` |
| Page | `Pages/WhatsNew/` (Index, components, hooks `useWhatsNewEntries` / `useLaunchTour`, config with `whats-new-v1` tour, CSS on `--dr-*` tokens) |
| Live count | `Components/WhatsNew/whatsNewSummary.ts` (page mutations patch the sidebar without a reload) |
| Agent rules | `AGENTS.md` and `CLAUDE.md` sections, `.claude/skills/whats-new-entry/SKILL.md` (mirrored in `.github/skills/`), `php artisan make:whats-new` |
| Tests (not run yet) | `tests/Feature/WhatsNew/*` |
