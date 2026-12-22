> **ON HOLD (2026-12-22, owner's decision).** All screens are being designed first; nothing is built until the owner approves
> the full set. If you are a builder: stop now, push nothing, open no PR, and end your session with "stopped: on hold".

# UI refresh: build spec

The owner approved these 15 screens on 2026-12-22. `screens/*.png` show the target; `source/*.dc.html` hold the exact
CSS values, spacing, icons and copy (plain HTML inside `<x-dc>`; sample data). Match them closely, in the kit's terms.

| Id | Screen | File | Route |
|---|---|---|---|
| W1, W2 | Inbox (English, Arabic) | `Inbox`, `InboxAr` | `/inbox` |
| W3 | Home | `Home` | `/` |
| W4 | Confirmations | `Confirmations` | `/confirmations` |
| W5, W6 | Orders, order page | `Orders`, `OrderDetail` | `/orders`, `/orders/[id]` |
| W7 | Analytics | `Analytics` | `/reports` |
| W8 | Campaigns | `Campaigns` | `/campaigns` |
| W9 | Automations | `Automations` | `/automations` (new screens) |
| W10 | Onboarding | `Onboarding` | the first-run setup |
| W11, W12 | Phone inbox, phone chat | `MobileInbox`, `MobileChat` | `/inbox` under `md` |
| H1, H2 | HQ overview, workspace | `HqOverview`, `HqWorkspace` | HQ `/`, `/workspaces/[id]` |
| L1 | Landing home | `LandingHome` | landing `/` |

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

## The shell (owned by `feat/ui-base`; everyone else uses it)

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

The owner is choosing a new pair (English and Arabic). Keep every font behind the tokens `font.display`, `font.ui`,
`font.arabic` and each app's `fonts` config. No component names a font, and nothing depends on one font's exact widths.
