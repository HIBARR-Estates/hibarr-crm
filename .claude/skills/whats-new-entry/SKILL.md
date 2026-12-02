---
name: whats-new-entry
description: Log a user-facing feature in What's New (the in-app feed of new features, their how-to guides and guided tours). Use whenever you add or change something a CRM user can see or must do differently — a new screen, control, workflow, setting, sidebar item or guided tour, or a changed behaviour of an existing one — and before you call such work done. Also use when adding a ProductTour or a new sidebar menu item.
---

# What's New entry

Every user-visible new or changed feature ships with a What's New entry in the **same change**. Users open What's New from the bottom of the sidebar (and beside the bell in the agent workspace). They see what was added, read how to use it, and start its guided tour from there. Each user is tracked per entry, so an entry stops being "new" for them once they open it.

The rule lives in `AGENTS.md` → "What's New". The plan is in `.claude/briefs/whats-new.md`.

## 1. Decide whether it qualifies

**Log it** when a user can see the change, or has to do something differently:
- a new page, tab, panel, control, workflow or setting;
- a new sidebar/menu item;
- a new or changed guided tour;
- an existing feature that behaves differently.

**Don't log** internal work users won't notice: refactors, performance work, invisible bug fixes, tests, tooling. Ordinary bug fixes go in `CHANGELOG.md` only. If you are unsure, ask the developer.

## 2. Ask the developer before writing it

Ask in one message, with your suggested answers:

1. **Release date** (`published_at`). Leave it unset so the entry publishes when the migration runs, unless they want a set date.
2. **Nav badge end date** (`nav_badge_until`). Ask only when you added a sidebar item (`nav_key`). Suggest two weeks after release. The badge shows for everyone until the end of that day in the company's timezone. Clicking the item does not clear it.
3. **How long it counts as "new"** (`new_for_days`). Default 14 days (`config/whats-new.php`). Only set it if they want something else.
4. **Who should see it**:
   - `audience`: `staff` (default), `partner` or `all`;
   - `feature_flag`: the flag the feature is behind;
   - `permission`: a permission users must hold.

## 3. Scaffold it

```bash
php artisan make:whats-new <slug> --category=<area> [--kind=improved] [--tour=<tourId>] [--url=/account/...] [--flag=<flag>] [--permission=<perm>] [--audience=staff|partner|all] [--nav=<sidebar key>] [--badge-until=YYYY-MM-DD] [--new-days=N] [--steps=3] [--highlight]
```

This writes:
- `database/migrations/<timestamp>_announce_<slug>.php`, which calls `FeatureAnnouncements::upsert([...])`; its `down()` removes the entry;
- TODO copy under `entries.<slug>` in `resources/lang/{eng,de,tr,ru}/whats_new.php`.

`--category` must be one of `config/whats-new.php` `categories`. `--flag` must be in `config/features.php` `known_flags`. `--tour` must be in the tour registry (step 4).

To change an entry later, add a new migration that calls `FeatureAnnouncements::upsert()` with the same slug, and pass every field you want kept: omitted fields go back to their defaults. The release date (`published_at`) and the badge end date (same `nav_key`) are the exception: they keep their stored values unless you pass new ones, so an update never makes an entry "new" again. Never edit a migration that has already run. To change only the copy, edit the lang files; no migration is needed.

## 4. Link the guided tour

If the feature has a `ProductTour` (`resources/js/Components/ProductTour/`):
- Add it to `resources/js/Components/ProductTour/tour-registry.json`:
  - `launch: "url"` with the page `url`, or `launch: "record"` with `record: "deal" | "lead"` for a tour that runs on one record;
  - `flags` mirroring the page's own `showProductTour` gate;
  - optionally `permission` and `audience`.
- Add `whats_new.tours.<tourId>.title` and `.description` in all four locales.
- Pass the tour to the entry with `--tour`.

The page needs nothing extra: `useProductTour` starts the tour when the URL has `?tour=<tourId>`.

## 5. Write the copy (every locale)

Write in plain user language: no flag names, no internal jargon. Address the user as "you".
- `title`: what it is, 3–7 words.
- `summary`: one line, shown on the card.
- `body`: 1–3 sentences on what it does and why it helps.
- `guide.1` … `guide.N`: numbered how-to steps, each one action, naming the real labels the user clicks. `N` is `--steps`.

Translate into `de`, `tr` and `ru` yourself; do not leave English in those files. Then bump `I18N_DICT_VERSION` in `resources/js/lib/i18n.ts`.

## 6. New sidebar items

Give the item a stable `key` in `resources/js/Components/Sidebar/Sidebar.tsx`. Pass the same value as `--nav`. The sidebar shows a "New" pill (a dot when collapsed) while the badge is live. Nothing else to wire.

## 7. Tests

Write or extend tests. Do not run them unless asked. These existing tests already fail when an entry is incomplete:
- `tests/Feature/WhatsNew/WhatsNewLangTest.php`: copy missing in a locale, or still TODO;
- `tests/Feature/WhatsNew/TourRegistryTest.php`: tour not registered, not announced, or missing copy.

Add a test of your own when the entry has unusual gating.

## Checklist before you call the feature done

- [ ] Entry migration added (`make:whats-new`), dates confirmed with the developer
- [ ] Copy in eng, de, tr, ru — no TODO left; `I18N_DICT_VERSION` bumped
- [ ] Tour registered in `tour-registry.json` and linked (if there is one)
- [ ] `nav_key` + `nav_badge_until` for a new sidebar item
- [ ] `CHANGELOG.md` updated as usual
