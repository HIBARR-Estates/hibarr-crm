# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

Worksuite-based CRM: a Laravel 10 monolith with Inertia.js bridging to React 19 for the modern screens (TypeScript, `resources/js/Pages/**`). Older screens are still plain Blade + jQuery/Bootstrap 4. There is no separate API/SPA split — Inertia controllers return page props directly.

Current focus area: **`resources/js/Pages/Deals/Redesign/`** — the individual Deal page rebuild. The principles below (reuse-first, no full reloads, background-load everything non-critical) are being established here first and are meant to become the default for the rest of the frontend as it's touched.

## Commands

Backend (PHP):
- `php artisan serve` — run the app locally
- `composer install` — install PHP deps (triggers ide-helper generation)
- `php artisan test` or `vendor/bin/phpunit` — run the full suite (`tests/Unit`, `tests/Feature`, sqlite in-memory per `phpunit.xml`)
- `vendor/bin/phpunit --filter TestMethodOrClassName` — run a single test
- `php artisan test tests/Feature/Path/To/FileTest.php` — run a single test file
- `vendor/bin/pint` — fix PHP style (Laravel Pint)
- `vendor/bin/phpstan analyse` — static analysis via Larastan (`phpstan.neon.dist`, level 2, scoped to `app/Models|Console|Actions|Events|Observers|Listeners|View|Http` + `database`)

Frontend (JS/TS) — **two asset pipelines coexist, pick the one matching the layout you're editing**:
- `npm run v-dev` / `npm run v-build` — Vite (modern; `vite.config.mjs`, entry `resources/js/inertia.tsx`). Used by `resources/views/layouts/inertia_vite.blade.php`. Prefer this for new/redesigned pages.
- `npm run dev` / `npm run watch` / `npm run prod` — Laravel Mix (legacy; `webpack.mix.js`). Used by `inertia.blade.php` / `inertia_alt.blade.php`.
- No JS test runner or linter is configured in this repo (no jest/vitest/eslint config present) — don't assume `npm test` exists.

## Architecture

- **Deferred, non-blocking page loads**: Inertia controllers ship a minimal synchronous prop set and wrap everything else in `Inertia::defer(fn () => ...)` (see `app/Http/Controllers/DealController.php:533` `show()`). The frontend matches each deferred key with Inertia's `<Deferred data="..." fallback={<Skeleton/>}>` (see `DealViewRedesign.tsx`). **New data a page/tab needs should be deferred server-side and wrapped in `<Deferred>` client-side, not fetched eagerly or awaited on first paint.**
- **Local-state-as-source-of-truth for mutations**: pages hold their deferred relations in a React context (e.g. `DealWorkspaceContext.tsx`) seeded from Inertia props. Mutations hit a REST-ish endpoint via `axios` (e.g. `deals.gathering.inline_update`) and patch the context state directly from the response — they do **not** trigger an Inertia visit/reload. This is what keeps edits feeling instant. Follow this pattern for new mutations instead of `router.reload()` or a full page visit.
- **Tab/section navigation is client-side, URL-synced state** — not Inertia navigation. See `useDealViewNavigation.ts`: active tab/section live in `useState`, initialized from `?tab=`/`?section=` query params and kept in sync via `history.replaceState` (no network round-trip, no page reload, back/forward + shareable links still work).
- **Two-tier translation** — **Static/fixed UI copy** belongs in `resources/lang/{eng,de,tr,ru}/*.php` and is rendered with `useTranslation()` / `t("pages....")`. **Dynamic or server-generated English** (record names, event types, meeting platforms, unbounded labels) uses `useDynamicTranslation()` / `td(text, { source: "en" })` (async, batched). Hook-free config may keep English defaults; translate at the render site with `t()` when keys exist, otherwise `td()`. If a parent already used `t()`, pass `localize={false}` to shared panels/tiles/switchers so nothing runs `td()` twice. Bump `I18N_DICT_VERSION` in `resources/js/lib/i18n.ts` when adding lang keys. See `AGENTS.md` for the full rule.
- **Custom fields / pipeline categories** are the generic extensibility mechanism for deal data — categories are scoped server-side per pipeline (`DealController@show`) before reaching the page, so don't re-filter them client-side.

## Design system — one token set per design version

Each design version owns one token set, and its screens read only from that set. Button colours are named tokens inside each set — change a version's buttons there, never inline.

- **Redesign** — v2 reference is the Tasks workspace (`Pages/Tasks/Redesign`) and Meetings (`Pages/Meetings/Redesign`); the Deal/Lead redesign uses the same set. Token file: `resources/js/Components/Redesign/design-tokens.json`.
  - `colors` + `fontSans` → `REDESIGN_TOKENS` / `REDESIGN_FONT_STACK` (`tokens.ts`), Tailwind `dr-*` utilities and `--dr-*` CSS variables (`tailwind.config.js`; additive only — Tailwind defaults such as `font-sans` stay untouched for legacy screens).
  - `buttons` → button colour tokens, each naming a palette colour (`PRIMARY_BG → BLUE`, `PRIMARY_HOVER_BG → BLUE_PRESSED`, `NAVY_*`, `GHOST_*`, `DANGER_*`). Use `REDESIGN_BUTTON_TOKENS` in TS, `--dr-button-*` in CSS (`.dr-btn-*`, Lead `.v2-btn-*`) or `bg-dr-button-primary-bg` in Tailwind — prefer the shared `Button` primitive. Don't style buttons with raw palette keys.
  - `meetingPlatformColors` → `meetingPlatformColor()` for platform icons/chips.
  - Primitives: `primitives/` (`Button`, `Modal`, `ModalShell`, `Badge`, pickers, …) and `redesign.css` (`.dr-*` classes, the one `.redesign-modal-overlay` at z-index 1300). Import them directly — no page-prefixed re-exports (`DealButton`, `TaskSegmented`) or restated CSS.
- **Legacy** — Blade/Bootstrap screens and non-redesign React/antd pages keep their existing look. Blade button colours are the `$btn-*` tokens in `resources/scss/variables.scss` (read by `btn.scss` and `.btn-active`). Don't point legacy screens at redesign tokens or redesign screens at legacy ones.

### Component layers (each design version)

Every design version has **one shared library** plus **page-local components**. Do not copy UI between pages when it belongs in the shared layer.

| Layer | Redesign (v2) | Legacy |
| --- | --- | --- |
| **Shared** | `resources/js/Components/Redesign/` — `design-tokens.json`, `primitives/`, `workspace/` (e.g. `EmptyState`, `OverviewColumn`, `WorkspaceEmptyStates`), cross-page modals under `modals/` and `meeting/` | `resources/scss/variables.scss`, Bootstrap patterns, shared Blade partials |
| **Page-specific** | `resources/js/Pages/{Deals,Leads,Tasks,Meetings,...}/Redesign/components/` — composition for that screen only (`header/`, `tabs/`, `workspace/`, …) | Blade views + page-scoped JS under `resources/js/Pages/**` (non-Redesign) |
| **Page primitives** | `Pages/.../Redesign/components/primitives/` — **only** when the widget is tied to that entity or page data (e.g. `DealMoneyInput`, `TaskStatusSelect`). Thin i18n wrappers over shared primitives (`DealModal` → `Modal`) live here too | N/A |

**Rules:** If Deal and Lead (or two tabs) need the same UI, add or extend `Components/Redesign/` first. Page files wire data, permissions, and navigation; they should not restate dashed empty states, column chrome, or button/modal markup. Import shared pieces from `@/Components/Redesign` (or a direct path under that tree), not from another page’s folder — except temporary bridges called out in code review.

## Tables

**Every new or changed list table uses the v2 table style.** The full rules are in `.claude/briefs/table-style.md`; read them before touching or creating any table. In short:

- **Never scroll sideways.** Columns must fit 1,132 px (a 1,440 px laptop with the menu open): fixed layout with percentage widths, no `scroll.x: "max-content"`.
- **Related facts share a column** (name + contact, stage + source, due + created); several tags show the first plus a "+N" popover (`TagOverflow`); numbers are right-aligned; names wrap to two lines then truncate.
- **One main action per row is a real button**; the rest lives in the ⋮ menu. Status is an inline dropdown; agent and assignees are plain text with a small edit pencil (`RowEditButton`) that saves in place with an Undo toast (no reload).
- **Reuse** `Components/Redesign/table/` (`tableCells`, `TagOverflow`, `RowEditButton`); add new shared table pieces there, not inside a page. Reference implementation: `Features/Leads/Columns/v2.tsx`.
- **Ship behind a feature flag** (`crm.<table>-table-v2` in `config/features.php`) and add a What's New entry. Old look stays until the flag is on.

## Product tours

Spotlight walkthroughs use the shared engine in `resources/js/Components/ProductTour/` (`ProductTour` + `useProductTour` + `product-tours.seen`). Do not add a second tour library.

- **Detail pages (shipped):** deal redesign (`dealTourSteps.ts`, `deal-redesign-v1`) and lead redesign (`leadTourSteps.ts`, `lead-redesign-v1`, flag `crm.leads-product-tour`). Brief: `.claude/briefs/lead-product-tour.md`.
- **Every tour** is listed in `ProductTour/tour-registry.json` and announced in What's New. `?tour=<tourId>` on a page starts its tour, even if it was seen before.
- **List & settings (implement by phase):** tasks list (redesign), lead list, deal list, Preferences, Reminder preferences — one flag `crm.list-product-tours`. Prompt against `.claude/briefs/list-product-tours.md` (e.g. “Implement Phase 1 of `.claude/briefs/list-product-tours.md`”). Build Phases 0–5 first; Phase 6 is verification only.

## What's New (user-facing feature log)

Every user-visible new or changed feature ships with a What's New entry in the same change: a migration via `FeatureAnnouncements::upsert()`, copy in `resources/lang/{eng,de,tr,ru}/whats_new.php`, and its guided tour linked through `resources/js/Components/ProductTour/tour-registry.json`. **Follow `.claude/skills/whats-new-entry/SKILL.md`** (scaffold with `php artisan make:whats-new`). Ask the developer for the release date and, for a new sidebar item, when its "New" badge should end (suggest two weeks). Full rule: `AGENTS.md` → "What's New". Design: `.claude/briefs/whats-new.md`.

- Server: `App\Services\WhatsNew\WhatsNewService` (visibility, per-user "new", sidebar count, nav badges), `WhatsNewController` (`/account/whats-new`), shared prop `whatsNew`. Behind `crm.whats-new`.
- Client: `Pages/WhatsNew/`, the sidebar footer item and nav "New" pills in `Components/Sidebar/Sidebar.tsx`, `AgentWhatsNewButton` in the agent workspace header, and `Components/WhatsNew/whatsNewSummary.ts` (the live count).

## Working in `Deals/Redesign/`

Layout of the area:
- `components/primitives/` — deal-specific composites only (money input, value block/editor) and thin i18n wrappers over shared primitives (`DealModal`, `DealPanelHeader`, `DealPeoplePicker`, …). The shared UI vocabulary (buttons, modals, badges, editable fields, pickers, switches) is `resources/js/Components/Redesign/` — **check there first** before writing a new button/modal/input variant.
- `components/{header,tabs,workspace,deal-info,timeline}/` — feature composition, built from primitives.
- `hooks/useDeal*.ts` — one hook per mutation/data-shape (`useDealPackages`, `useDealTaskUpdate`, `useDealNoteMutations`, ...). Each wraps an axios call + patches `DealWorkspaceContext` state. New deal mutations should follow this same shape (hook returns action(s) + `saving`/`loading` state; no direct axios calls from components).
- `adapters/` — pure functions with no hook access (e.g. `dateFormat.ts`) for formatting/shaping data outside the render path.
- `config/` — static, hook-free config objects (nav sections, labels). Prefer lang-file keys resolved with `t()` at the call site; use `td()` only when the string is unbounded/dynamic English.
- `context/DealWorkspaceContext.tsx` — the one source of truth for `deal`/`notes`/`tasks`/`dealFollowUps`/`files` on this page.

Rules for changes here (apply repo-wide as other pages get touched):
1. **Reuse before creating.** Search `Components/Redesign/`, `components/primitives/` and existing `hooks/useDeal*.ts` for something close before adding a new component or a new fetch path. Extend an existing primitive/hook rather than forking it, unless the behavior genuinely diverges.
2. **Never block first paint on non-essential data.** New tab/section data goes through `Inertia::defer` + `<Deferred>` with a skeleton fallback, matching the existing tabs in `DealViewRedesign.tsx`.
3. **Mutations update local state, not the page.** Patch `DealWorkspaceContext` (or the relevant local state) from the mutation response instead of reloading/re-visiting via Inertia — that's what makes edits feel instant.
4. **Navigation stays client-side.** Tab/section switches go through `useDealViewNavigation` (URL query sync via `history.replaceState`), never a server round-trip.
5. **Translate at the boundary**: static UI copy → lang files + `t()`; dynamic English → `td(..., { source: "en" })`. See `AGENTS.md`.

## Git branches

Only create branches with descriptive, human-readable names that say what the work is (e.g. `fix/detail-page-back-button-placement`, `feat/deal-payments-tab`), using a `fix/`, `feat/`, `chore/`, or `docs/` prefix. Never use random or auto-generated names (e.g. `claude/modest-hypatia-56xwzi`). If a session hands you a randomly named branch, rename it to a meaningful name before opening a PR, unless the harness or user requires that exact branch.
