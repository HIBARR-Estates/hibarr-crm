# Agent guidance (HIBARR CRM)

This file supplements [CLAUDE.md](./CLAUDE.md) with rules agents should follow consistently.

## Translations

The frontend uses two complementary mechanisms:

### Static / fixed UI copy → lang files + `t()`

- Add strings to `resources/lang/{eng,de,tr,ru}/*.php` (nested keys become dot paths, e.g. `pages.dashboard.personal.queue.overdue` → `t("pages.dashboard.personal.queue.overdue")`).
- In React, use `useTranslation()` and `t("pages....")`.
- Prefer this for labels, buttons, panel titles, empty states, and any copy that is known at build time.
- When a shared component would otherwise run `td()` on text you already resolved with `t()`, pass **`localize={false}`** (e.g. `DashboardPanel`, `StatTile`, `MultiStatTile`, `SegmentedControl`).

### Dynamic / server- or user-generated English → `td()`

- Use `useDynamicTranslation()` / `td(text, { source: "en" })` for arbitrary English from the server, config, or user input (pipeline names, event type names, meeting platform labels, ad-hoc toasts, etc.).
- Do not add lang-file keys for one-off or unbounded vocabulary.

### Cache busting

- After adding or changing lang-file keys consumed by the Vite app, bump **`I18N_DICT_VERSION`** in `resources/js/lib/i18n.ts` so clients reload the dictionary.

### Do not double-translate

If the caller used `t()`, downstream components must receive final strings and `localize={false}` where applicable. Mixing `t()` and automatic `td()` on the same string produces wrong or duplicated translations.

## What's New (user-facing feature log)

Every new or changed feature a CRM user can see ships with a **What's New entry in the same change**. Users read about it, learn how to use it, and start its guided tour from **What's New** at the bottom of the sidebar.

- **Use the skill**: `.claude/skills/whats-new-entry/SKILL.md`. It covers what qualifies, the questions to ask, `php artisan make:whats-new`, the copy and the tour link.
- **Entries are written by migrations** through `App\Support\WhatsNew\FeatureAnnouncements::upsert()`. Never insert rows by hand or from the UI. Copy lives in `resources/lang/{eng,de,tr,ru}/whats_new.php` under `entries.<slug>`; write all four locales and bump `I18N_DICT_VERSION`.
- **Ask the developer before writing the entry**:
  - the release date;
  - for a new sidebar item, the date its "New" badge ends (suggest two weeks after release);
  - whether the default 14-day "new" window should change.
- **Guided tours**: every `ProductTour` `tourId` is listed in `resources/js/Components/ProductTour/tour-registry.json` and linked from an entry. What's New starts tours with `?tour=<tourId>`; don't add another way.
- **Not logged**: refactors, performance work, invisible fixes. Those go in `CHANGELOG.md` only, which is still updated for everything.
- **Enforced by tests**:
  - `tests/Feature/WhatsNew/WhatsNewLangTest.php`: missing or TODO copy;
  - `tests/Feature/WhatsNew/TourRegistryTest.php`: unregistered or unannounced tours.
