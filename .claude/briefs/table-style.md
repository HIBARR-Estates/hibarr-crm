# Table style (v2): the design every list table follows

Approved by the product owner on 2026-12-17 after the Leads list redesign ("Leads table without horizontal scroll"). Every table that is created or changed from now on uses this style. First shipped on the Leads list (`Features/Leads/Columns/v2.tsx`, flag `crm.leads-table-v2`).

## Why

The old Leads table had 11 columns summing 1,504 px (1,934 with optional columns) and scrolled sideways. The page is `max-w-screen-2xl` (1,488 px) and the sidebar takes 260 px, so a 1,440 px laptop with the menu open gets about **1,132 px**. Short facts (category, source, status, temperature) each took a whole column, and the row's real information was split across them.

## Rules

1. **No horizontal scroll, ever.** The columns' minimum widths must sum to 1,110 px or less. Use a fixed table layout with percentage widths (`tableLayout="fixed"`, no `scroll.x`), not `max-content`.
2. **Related facts share one column.** Name + temperature + email + phone is one cell. Stage + source, due + created, status + owner (below 1,024 px) share cells too. Every cell is at most three lines.
3. **Multiple values: first tag + "+N".** Use `TagOverflow`. The "+N" button opens a popover with all of them. Sort uses the first value; a filter matches any.
4. **Names wrap to two lines, then truncate**, with the full name on hover. Never one clipped line.
5. **Numbers are right-aligned.** Tables that are pure figures (commission ledgers, unit types) keep their columns; do not merge numbers.
6. **One main job per row is a real button** (Call, Approve, Generate exposé). Everything else is in the ⋮ menu. No bare text links as actions.
7. **Change from the row.** A value that can be changed in place (status, agent, assignees) is edited without leaving the table:
   - Status is a coloured dropdown (pill-shaped, with a chevron).
   - Agent / assignees show as plain text with a small pencil (`RowEditButton`) that opens a searchable list. A task has several assignees, so its list has tick boxes and Done.
   - The pencil shows on row hover and keyboard focus, always on touch screens. Only render it for people allowed to edit; everyone else sees plain text.
   - Saving patches local state from the response and shows an Undo toast. No page reload, no `router.reload()`.
8. **Fit rules.** At 1,100 px and above: full columns. From 800 to 1,099 px: Owner folds under Status, Last contacted under Next step. Under 800 px: stacked cards (target; the Leads list does not have them yet and keeps its compressed columns there). Never sideways scroll.
9. **Look.** Borders only, no shadows. Header: 12 px, 700, uppercase, `TEXT_MUTED` on `SURFACE_2`, 44 px high. Cells: 10 px by 14 px padding, `BORDER_SOFT` row lines. Colours from `Components/Redesign/design-tokens.json`; firm, not pastel.

## Building blocks

- `Components/Redesign/table/tableCells.ts`: `v2HeaderCell`, `v2BodyCell`.
- `Components/Redesign/table/TagOverflow.tsx`: first tag + "+N" popover.
- `Components/Redesign/table/RowEditButton.tsx`: the in-row edit pencil (CSS `.dr-row-edit` in `redesign.css`).
- Add new shared pieces next to these, not inside a page.

## Rollout

Each table moves to this style behind its own feature flag (`crm.<table>-table-v2`) in `config/features.php`, with a What's New entry. Do not change a table's look without its flag.
