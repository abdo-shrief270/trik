# UI refresh: build spec

The owner approved the full set on 2026-12-23: 337 screens, in light and dark, for web, tablet and phone. `SCREENS.md` lists every
screen with its id and file. `source/*.dc.html` hold the exact values, spacing, icons and copy (plain HTML inside `<x-dc>`; sample data).
Match them closely, in the kit's terms. Where a drawing and a rule below disagree, the rule wins.

**This folder stays on the branch `design/ui-refresh`; never merge it into a build branch.** Read it from a second worktree:
`git worktree add ../design origin/design/ui-refresh`. To see a screen, open its file in Chromium. `tools/` has the scripts that made
the dark (`dark.mjs`), tablet (`tablet.js`) and phone versions: read them for the exact dark colours and what folds at 1024 px.

## Rules

1. **Real data only.** The drawings hold invented numbers. Show a value only when the API gives it; never hard-code or fake
   one. If an element has no API, leave it out and list it in the PR under "Drawn but not built: needs an API".
2. **Lose no feature.** A screen today does more than its drawing shows (states, permissions, filters, shortcuts, bulk
   actions, feature flags, suspended workspaces, realtime). Every one stays reachable, in the new style.
3. **Arabic (RTL) is the default.** Logical classes only, Western digits, every string in `ar.json` and `en.json`.
4. **Phone.** 390 px works on every screen, with no sideways scrolling. Small controls keep a 44 px touch area (`hit-44`).
5. **Tokens and the kit only.** No hex colours or one-off sizes in pages. Keep `Ui*` component names, props and events
   backward compatible: screens not redrawn yet must keep working and pick up the new look by themselves.
6. Accessible names, focus order, contrast 4.5:1, live-region rules: as `docs/frontend/ui-kit.md` says. `pnpm visual` passes.
7. **Security headers stay as they are.** No new third-party origin, inline script, `eval` or remote asset.

## The look

- White surfaces; `#FAFAFB` for the rail, side panel and table heads (`surface.page` becomes this, instead of the warm paper);
  hairlines `#E5E7EB`; indigo actions; selected row `#F6F5FF` with a 3 px indigo edge at the start.
- Radius: 6 px controls, 8 px cards, 4 px chips. Shadows only on things that float. UI text 14/21, meta 12.5.
- Chips are square-ish, tinted, medium weight. Lime appears only as the "Trik'd" chip (ink text) and the third tick; this
  replaces the kit's "never lime on light" rule for that one chip.

## The shell (owned by the foundation; everyone else uses it)

- **Icon rail**, 60 px, light, at the start: logo, sections with badges, then help, settings, avatar. Each icon has a tooltip
  and an accessible name. HQ uses an ink rail plus a red "Staff" tag.
- **Side panel**, 232 px: workspace switcher, the page's primary button, then collapsible groups of links with counts.
- **Page frame**, component `UiFrame` in `layers/ui`, props `title?: string`, `sideLabel?: string`, slots:
  `side` (the side panel's groups), `topbar` (56 px header content), default (the page), `aside` (end panel, 320 px).
  From `lg` all columns show; under `lg` the aside becomes a sheet; under `md` the side panel does too, and the bottom
  tab bar stays.
- **`UiSideGroup`**, props `title: string`, `items: { key: string; label: string; to?: RouteLocationRaw; icon?: IconName;
  count?: number | null; tone?: 'default' | 'danger'; active?: boolean }[]`, `collapsible?: boolean`, event `select(key)`,
  slot `item` (for avatars and channel icons).
- **`UiChip`**, props `tone: 'ok' | 'warn' | 'bad' | 'info' | 'mute' | 'out' | 'trik'`.
- Pages that don't use `UiFrame` yet keep working in the new shell.

## Motion (from the landing site, now in all three apps)

Shared in `layers/ui` as composables and CSS; `apps/web` and `apps/admin` get them from there.

| Moment | What moves |
|---|---|
| Page change | 160 ms fade and 6 px rise of the page only; the shell stays still |
| Lists (conversations, orders, "Do next") | New rows slide in, moved rows glide (FLIP), done rows collapse |
| New message | Bubble rises 8 px; the typing dots |
| **Order confirmed (the signature)** | The third tick draws itself, the chip turns lime, one short ring; under 700 ms |
| Numbers | Count up once on first load, never on a poll |
| Panels, sheets, menus | Slide or scale from their edge, 200 ms |
| Cards on home, onboarding, landing | Tilt up to 4 degrees toward a mouse pointer; never on tables or chat |
| Charts | Bars and lines draw once |

- Only `transform` and `opacity` (and SVG stroke for the tick). No layout animation on long lists: at most 12 rows move.
- Nothing blocks work: a click acts at once, and the motion follows it.
- `prefers-reduced-motion: reduce` turns all of it off. No animation loops in the inbox, orders or HQ tables.

## 3D

- One component, `UiTrik3D` in `layers/ui` (client only, async, own chunk, `three` imported by name): the three-tick mark as
  soft extruded solids, and a small parcel. Prop `scene: 'mark' | 'parcel' | 'success' | 'empty'`. It turns slowly and
  leans toward the pointer. Geometry is built in code: no model or texture files.
- Where: landing hero and closing band, sign-in, onboarding, large empty states, and once after the first order is ever
  confirmed. **Never** in the inbox, tables, order lists or HQ data pages.
- Loads after the page is usable, only when visible, and never in the first bundle. Stops when hidden or off screen.
  Pixel ratio capped at 2. Disposes everything on unmount.
- With reduced motion, `Save-Data`, no WebGL or a small device: the flat SVG mark instead, same size, no layout shift.

## PrimeVue

Allowed only for controls the kit lacks: date-range picker, multi-select with search, virtual scroller, tree, very large
tables. **Pin `primevue` to exactly 4.5.5 (MIT)**; version 5 is commercial and needs a licence key, so never install it.
Unstyled mode, imported per component, wrapped in a `Ui*` component and styled with our tokens. No PrimeVue theme or icon font.

## Fonts

**Geist** for English and **Cairo** for Arabic (weights 400, 500, 600, 700), self-hosted through each app's `fonts` config, behind the
tokens `font.display`, `font.ui`, `font.arabic`. They replace Space Grotesk, Inter and IBM Plex Sans Arabic everywhere. No component
names a font.

## Dark, tablet and phone

- **Dark** is a real theme through semantic tokens, not a filter: light, dark or "same as my device", kept per person, no flash on load.
  The courier label and printed invoices are always light.
- **Tablet (768 to 1199):** the rail stays, the side panel opens from a button, the end panel becomes a sheet.
- **Phone:** build the `-M` screen, don't shrink the desktop. Bottom tabs: Home, Inbox, Confirm, Orders, More.

## Feature flags in the UI

One source, `useFeatures()`, from `GET /workspace/features`. A feature is `on`, `locked`, `coming_soon` or `hidden` for the seller:
W60 (locked), W61 (just turned on), M9 (all states), S30 (settings). Every menu entry, page, panel and button of a flagged feature goes
through it, so a feature appears the moment HQ turns it on, without a release. Never use the flag as the only guard: the API refuses too.
Until the new fields are in the contract, treat a feature that is off as `hidden`.
