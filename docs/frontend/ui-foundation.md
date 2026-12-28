# The UI foundation

What every screen of the seller app and Trik HQ is built on: the tokens in light and dark, the fonts, the kit, the shell,
motion, the 3D mark, feature states and the command bar. Read this, then [ui-kit.md](ui-kit.md) for the formatters, the
older components and the rules for work screens and forms.

See it running: `pnpm dev` in `apps/web`, then `/dev/kit` (every component, every state), `/dev/frame` (the shell and
`UiFrame`) and `/dev/motion` (motion and 3D). Each page has a theme picker and a language switch.

| What | Where |
|---|---|
| Tokens (light and dark) | `packages/design-tokens/tokens.json` → `node packages/design-tokens/build.mjs` → `tokens.css` |
| Classes | `packages/design-tokens/theme.css` (all three apps), `apps/web/app/assets/css/main.css` (seller app and HQ) |
| Base and motion CSS | `apps/web/layers/ui/assets/css/kit.css` |
| Components | `apps/web/layers/ui/components/` (auto-imported in the seller app and HQ) |
| Composables | `apps/web/layers/ui/composables/` |
| Pure logic | `apps/web/layers/ui/utils/` (`kit`, `motion`, `daterange`, `select`, `command`, `theme`, `frame`, `icons`) |
| The seller shell | `apps/web/app/layouts/default.vue`, `apps/web/app/components/App*.vue` |
| The HQ shell | `apps/admin/app/layouts/default.vue`, `apps/admin/app/components/HqNav.vue` |
| Tests | `apps/web/tests/unit/{foundation,kit,shell}.spec.ts` |

## Rules

1. **The kit and the shell are shared.** A change in `packages/design-tokens`, `apps/web/layers/ui` or the shell files in
   `apps/web/app` reaches every screen of both apps: keep it small and say so in your PR. Something only your screen needs
   goes in your own layer.
2. **Tokens and the kit only.** No hex colour, no `text-[13px]`, no one-off shadow in a page. A class from the
   tables below works in both themes; you never write `dark:` to recolour something.
3. **Never write `bg-white/10`, `bg-ink` as a dark surface, or `text-white` on a surface.** See "Colour roles".
4. **Arabic first.** Logical classes (`ps-*`, `ms-*`, `start-*`, `border-s`), Western digits through the shared
   formatters, every string in `ar.json` and `en.json`.
5. **Phone.** Build the `-M` drawing; nothing scrolls sideways at 390 px; small controls already carry `hit-44`.
6. **Real data only.** The preview pages hold invented sample data; a product page shows only what the API gives.
7. Run `pnpm lint`, `pnpm typecheck`, `pnpm test`, `pnpm generate`, and `pnpm visual <app>`
   ([visual-checks.md](visual-checks.md)). Add your redrawn pages to `ALSO` in `tests/visual/pages.mjs`, so they are
   also shot in the dark theme and at 1024 px.

## Themes

Light, dark, or "same as my device". The choice is kept per person on the device (`localStorage` `trik.theme`).

- `/theme.js` (`apps/web/layers/ui/public/theme.js`, served by the seller app and HQ) is loaded from `<head>` as a
  file and sets `<html data-theme="light|dark">` before the first paint: no flash, and no inline script, so the
  Content-Security-Policy is unchanged.
- `useTheme()` returns `{ choice, theme, set }`: `set('dark' | 'light' | 'device')` applies at once and other tabs
  follow. `<UiThemePicker />` is the control (`compact` for icons only, `block` to fill the row). It is in the
  account menu, on the More page and in HQ's side panel. A settings page that offers it just renders the component.
- Dark values live next to the light ones in `tokens.json` (`dark`: a string replaces `value`, an object replaces the
  keys it names) and are generated into one `[data-theme="dark"]` block.
- An element that must be light inside a dark page (a preview of paper) sets `data-theme="light"` on itself: every
  colour class inside it follows. Give it its own background (`bg-surface`).
- `dark:` exists as a variant for the rare element that must be hidden or shown by theme. Colours never need it.
- **Printed pages** are always light: the dark values are not generated for print, so there is nothing to do. (The
  courier label and the PDF invoice come from the API and were never themed.)
- The landing site and the status page follow the device: their builds rewrite the dark block to
  `prefers-color-scheme: dark` (`apps/landing/modules/theme`, `services/status-worker/src/build/deviceTheme.ts`).
- The theme is not saved to the account: there is no field for it in `PATCH /auth/me` (it stays on the device).

### Colour roles

A colour can paint differently by role in the dark theme, so each name has up to three slots: fill (`bg-*`), text
(`text-*`) and line (`border-*`). You write the same class in both themes.

| Class | Light | Dark | Use |
|---|---|---|---|
| `bg-surface` (`bg-white` means the same) | #FFFFFF | #181724 | The work area, cards, tables, fields |
| `bg-surface-page` (`bg-paper`) | #FAFAFB | #12111B | The rail, the side and end panels, table heads |
| `bg-surface-raised` | #FFFFFF | #1F1E2D | Menus, popovers, dialogs, sheets |
| `bg-surface-sunken` | #F3F4F6 | #23222F | Wells, the segmented track, neutral chips |
| `bg-surface-hover` | #F1F2F4 | #23222F | Hover of a row, a menu item, a ghost button |
| `bg-surface-selected` | #F6F5FF | #201D3B | The selected row; tinted indigo panels |
| `bg-surface-inverse` + `text-white` | #14121F | #08070D | Toasts, tooltips |
| `bg-night` + `text-white` / `text-mist` / `text-dusk` | #14121F | #08070D | Always-dark surfaces: the HQ rail |
| `border-line` / `border-line-soft` | #E5E7EB / #F0F1F3 | #2B2A38 / #252432 | Hairlines / lines between rows |
| `border-outline` | #D9DCE1 | #3D3B4D | Secondary buttons, filter chips, outline chips |
| `border-line-strong` | #878C97 | #706E80 | Form-control borders (3:1, WCAG 1.4.11) |
| `text-ink` | #14121F | #ECEAF4 | Text. `bg-ink/5` is a faint tint in both themes |
| `text-muted` / `text-soft` | #5F6673 / #3F4650 | #A5A3B8 / #CBC9D8 | Secondary text / text of neutral chips |
| `bg-indigo` + `text-white` | #4F3BF0 | #5B48F5 | Primary buttons |
| `text-indigo` / `border-indigo` | #4F3BF0 | #A69BFF / #8172FF | Links, the current tab / the selected edge, focus |
| `bg-indigo-soft` + `text-indigo-strong` | #EFEDFE + #3B2BC4 | #2B2654 + #B9B0FF | The current menu item, info chips |
| `bg-success-bg` + `text-success` (also `warning`, `danger`, `info`) | as before | dark tints, light text | Status |
| `bg-lime` + `text-on-lime` | #B8F25B + #14121F | the same | The "Trik'd" chip only |
| `bg-alert` + `text-white` | #D92D20 | the same | Count badges on the rail and tabs |

What follows from the roles:

- `text-white` is white in both themes: use it only on `bg-indigo`, `bg-danger`, `bg-alert`, `bg-night` and
  `bg-surface-inverse`. On a surface write `text-ink`.
- `bg-white` follows the theme (it is the card surface). So `bg-white/10` is not a white tint: on a dark surface use
  `bg-ink-2` / `bg-ink-3` (raised and selected on `night`), on a normal surface `bg-surface-hover` or `bg-ink/5`.
- `bg-ink` as a solid fill turns light in the dark theme (ink is the text colour). For a surface that is always
  dark use `bg-night`; for a dark chip or toast `bg-surface-inverse`.
- `hover:bg-paper` in older screens still works (it is bridged to the hover surface); new code writes
  `hover:bg-surface-hover`.

### Type, radius, layout

| Class | Value | Use |
|---|---|---|
| `text-body` | 14 / 21 | UI text (the default on `body`) |
| `text-caption` | 12.5 / 18 | Meta, hints, table heads |
| `text-micro` | 11 / 16 | Count badges, key caps |
| `text-title` | 15 / 22, semibold | Card, panel and dialog titles |
| `text-h2` | 17 / 24 | Section headings |
| `text-h1` | 21 / 28, bold | The page title (`UiFrame`, `UiPageHeader`) |
| `text-kpi` / `text-display` | 23 / 30, 26 / 32 | KPI numbers / hero numbers |
| `rounded-control` | 6 px | Buttons, fields, menu items |
| `rounded-card` | 8 px | Cards, tables, dialogs, menus |
| `rounded-chip` | 4 px | Chips, badges, checkboxes |
| `rounded-pill` | 999 px | Count badges, switches, avatars, dots |
| `rounded-sheet` | 16 px | Bottom sheets (top corners) |
| `w-rail` `w-side` `w-aside` `h-topbar` `h-tabbar` | 60, 232, 320, 56, 56 px | The shell's measures |
| `desk:` | from 1200 px | Where the side and end panels are columns |
| `duration-fast` `-base` `-glide` `-draw` | 120, 200, 240, 400 ms | Motion |

Fonts: **Geist** for Latin, **Cairo** for Arabic (400, 500, 600, 700), self-hosted through each app's `fonts`
config, behind `font-sans`, `font-display` and `font-arabic`. No component names a font. In Arabic the whole line is
Cairo. Digits are tabular by default. `rounded-xl` and `rounded-2xl` in older screens are 8 px in the seller app
and HQ, so those screens pick up the new look by themselves. Shadows (`shadow-2`, `shadow-3`) are only for things
that float.

## The shell

```
┌────┬──────────┬──────────────────────────┬───────────┐
│rail│ side     │ top bar (56)             │ end panel │
│ 60 │ panel    ├──────────────────────────┤ 320       │
│    │ 232      │ the page                 │           │
└────┴──────────┴──────────────────────────┴───────────┘
```

The layout draws the rail (and on a phone the bottom tabs: Home, Inbox, Confirm, Orders, More). A page draws the
rest with **`UiFrame`**. A page that is not on `UiFrame` yet keeps working: it gets the workspace switcher in the
rail and, on a phone, the workspace top bar.

```vue
<UiFrame :title="t('orders.all')" :side-label="t('orders.filters')" v-model:aside-open="panel">
  <template #side>
    <UiButton block to="/orders/new"><UiIcon name="plus" :size="16" />{{ t('orders.new') }}</UiButton>
    <div class="mt-3.5">
      <UiSideGroup :title="t('orders.status')" :items="statuses" collapsible @select="(key) => (status = key)" />
    </div>
  </template>
  <template #topbar>
    <span class="text-caption text-muted">{{ summary }}</span>
    <UiButton class="ms-auto" size="sm" variant="secondary">{{ t('orders.export') }}</UiButton>
  </template>

  <div class="px-gutter py-4">…the page…</div>

  <template v-if="order" #aside>
    <UiEndPanel :title="…" :subtitle="…" @close="order = null">
      <UiEndPanelSection :title="t('order.risk')">…</UiEndPanelSection>
      <template #footer><UiButton size="sm">{{ t('order.confirm') }}</UiButton></template>
    </UiEndPanel>
  </template>
</UiFrame>
```

The script side of that example (types come from the components, by relative path; everything else is auto-imported):

```ts
import type { SideItem } from '../../../ui/components/UiSideGroup.vue' // from apps/web/layers/<area>/pages/<area>/

const status = ref('all')
const statuses = computed<SideItem[]>(() => STATUSES.map((s) => ({ key: s, label: t(`order.status.${s}`), count: counts.value?.[s] ?? null, active: s === status.value })))
const panel = ref(false)            // the folded end panel
const order = ref<Order | null>(null)
async function show(id: string) { panel.value = true; order.value = await load(id) }
```

| Width | Rail | Side panel | End panel | Phone tabs |
|---|---|---|---|---|
| from 1200 px (`desk`) | yes | column | column | no |
| 768 to 1199 px | yes | a button at the start of the top bar opens a drawer | a button at its end opens a drawer | no |
| below 768 px | no | the same button opens a bottom sheet | bottom sheet | yes |

SPEC.md says both "from `lg` all columns show" and "tablet (768 to 1199): the side panel opens from a button". The
second is what the drawings and `tools/tablet.js` do, and at 1024 px three columns leave 412 px for the page, so the
columns show from 1200 px.

- **`UiFrame`** props: `title?` (the page's one `h1`), `sideLabel?`, `asideLabel?`, `flush?` (the page manages its own
  scrolling: a chat); models `sideOpen`, `asideOpen` (the folded panels); slots `side`, `topbar`, default, `aside`.
  - Set `asideOpen = true` each time a row is picked, before or after its details load: the folded panel opens as soon
    as `#aside` has something, and at `desk` it does nothing. Closing it (Esc, the backdrop, ✕) sets it back to false.
    A closed panel's content is gone: while its form has unsaved changes pass `asideHeld`. Then those only emit
    `aside-dismiss` (✕: UiEndPanel's `close`) and the page asks before it lets go (settings: `useDirtyPanel()`).
  - Without `title` **and** `#topbar` the frame draws no top bar, so no buttons for the folded panels either. A page
    with its own header must draw both itself (`sideOpen = true`, `asideOpen = true`), or the filters are
    unreachable under 1200 px.
  - On a phone a page on `UiFrame` has no workspace top bar: mentions and Help are then in More (AppMore). The inbox
    keeps its own way to mentions.
  - The frame must be the page's root element. It scrolls inside itself, so don't give the page its own `h-*` or scroller
    unless it is `flush`; anything `absolute` in a scroller you add needs a `relative` on that scroller.
- **`UiSideGroup`** props: `title`, `items: SideItem[]` (`{ key, label, to?, icon?, count?, tone?, active?, mark? }`),
  `collapsible?`; event `select(key)`; slots `item` (`{ item }`: an avatar, a channel icon), `action`.
  `mark` puts a feature's state on the item (see "Feature states").
- **`UiEndPanel`** props: `title`, `subtitle?`, `closable?`, `level?` (2 or 3); event `close`; slots `avatar`,
  `subtitle`, `actions`, default, `footer`. **`UiEndPanelSection`**: `title`, `to?`, `level?` (3 or 4); slots `end`,
  default.
- **`UiRail`** (`label`, `tone: 'light' | 'night'`; slots `logo`, default, `bottom`) and **`UiRailItem`** (`label`,
  `icon`, `to?`, `current?`, `badge?`, `badgeLabel?`, `mark?`, `keys?`): the seller layout and the HQ layout use them;
  a page never does. The sections scroll on a short window; a menu's trigger goes in `logo` or `bottom`.
- **`UiBottomBar`** (`label`, `phoneOnly?`; slots `note`, default): the one or two actions of a page, pinned at the
  bottom.
- The layout hands `UiFrame` the head of the side panel through `provide(UI_FRAME_HOST, …)` (the seller app: the
  workspace switcher). A page never thinks about it.

**Seller shell files** (`apps/web/app/components`): `AppRail`, `AppTabBar`, `AppTopBar` (legacy pages on a phone),
`AppMore` (the content of "More"), `AppMoreSheet` (the sheet), `pages/more.vue` (the same as a page, `/more`),
`WorkspaceSwitcher` (`variant: 'side' | 'rail' | 'bar'`), `AccountMenu` (status, profile, language, theme,
shortcuts, sign out), `HelpMenu`, `AgentStatusMenu`, `AppBanners` (now also "you are offline"), `AppCommandBar`.
Destinations still come from `app/utils/shell.ts` (`SHELL_NAV`, `SETTINGS_NAV`): add yours there.

**HQ shell**: an ink rail (`UiRail tone="night"`) with the places staff open most (`rail: true` in `NAV`,
`apps/admin/app/utils/shell.ts`), and the side panel with every destination and the red Staff tag (`HqNav`). Below
1200 px the panel opens from the menu button in the top bar. An HQ page on `UiFrame` uses `topbar` and `aside`;
it needs no `side` slot (HQ's panel is the navigation). HQ's older pages scroll the window; one on `UiFrame` gets a shell
of exactly the window's height, as in the seller app.

## The kit: what is new

Everything from [ui-kit.md](ui-kit.md) is still there, restyled, with the same names, props and events.
Additions to existing components are optional props:

| Component | Added |
|---|---|
| `UiButton` | `variant="danger-quiet"` (red text, no fill). Sizes are now 28 / 36 / 44 px |
| `UiBadge` | `tone="alert"` (the red count). For a status use `UiChip` |
| `UiAvatar` | `size="xs"` (26 px). A person shows one letter, a workspace or store (`square`) two |
| `UiIcon` | `stroke` (width); about 30 more icons (`utils/icons.ts`) |
| `UiTable` | `#bulk` slot (`{ selected, clear }`), `current` (the row open in the end panel), a last row of sums with `#total-<column id>` slots (`total-label` names it) |
| `UiTooltip` | `side="start" \| "end"`, `keys` (a key cap) |
| `UiMenu` | `placement="up-start" \| "up-end"`; write items as `UiMenuItem`; inside a box that would clip it (a table's row menu) it is lifted out by itself |
| `UiSheet` | `flush`, `#header` |
| `UiSearchField` | Nothing new. In a filter row give it `class="w-full md:w-72"`: it fills its row on a phone |
| `UiEmptyState` | `art="mark" \| "parcel"`, `art-size`, `centered`; the text now sits at the reading start |
| `UiErrorState` | "Copy" beside the reference; `centered` |
| `UiSpinner` | `size` |
| `BrandMark` | `tone="tile"` (the app icon) and `"current"`; `label` |

New components:

| Component | Purpose | Example |
|---|---|---|
| `UiChip` | A status chip. `tone`: `ok`, `warn`, `bad`, `info`, `mute`, `out`, `trik`; `icon?` | `<UiChip tone="warn">{{ t('…') }}</UiChip>` |
| `UiTrikChip` | The animated "Trik'd" chip (the confirm signature). `playing`, `before-tone`, `#before` | see "Motion" |
| `UiFeatureMark` | The one mark of a feature's state. `state`, `long?`, `plan?` | `<UiFeatureMark :state="mark('automations')" />` |
| `UiFilterChip` | One filter that opens a menu or picker. `label`, `value?`, `count?`, `active?`, `clearable?`, `icon?`, `add?`; event `clear` | `<UiFilterChip :label="t('…')" :count="3" @clear="…" />` |
| `UiDateRange` | Quick ranges and two months. Model `{ from, to } \| null`; `label`, `today`, `min`, `max`, `presets`, `clearable`, `compare` + `v-model:compare-on` | `<UiDateRange v-model="range" :label="…" :today="todayIn(zone)" />` |
| `UiMultiSelect` | Pick several of many, with search. Model `string[]`; `label`, `options`, `placeholder`, `remote` + `@search`, `loading`; `hint`, `error`, `hide-label`, `disabled`, `max-shown`. With `remote`, put the options of values already chosen in the first `options` (their labels) | `<UiMultiSelect v-model="cities" :label="…" :options="…" />` |
| `UiKpi` | A KPI card; a number counts up once. `label`, `value`, `hint?`, `tone?`, `loading?`, `to?` | `<UiKpi :label="…" :value="23" to="/confirmations" />` |
| `UiNumber` | A number that counts up once, never on a poll. `value`, `still?` | `<UiNumber :value="count" />` |
| `UiProgress` | A thin bar. `value`, `max?`, `label`, `valueText?`, `tone?` | `<UiProgress :value="72" tone="danger" :label="…" />` |
| `UiTimeline` | What happened, as an ordered list. `items: TimelineItem[]`, `label`; slots `item`, `empty` | `<UiTimeline :label="…" :items="events" />` |
| `UiBulkBar` | The bar above a list while rows are selected. `count`, `total?`; events `clear`, `select-all`; slot `note` | inside `UiTable`'s `#bulk`, or alone |
| `UiSkeletonRows` | Skeletons shaped like the content. `shape`: `list`, `table`, `cards`, `lines`, `chat`; `rows` | `<UiSkeletonRows v-if="waiting" shape="list" />` |
| `UiProblemState` | A page or panel that cannot be used, and who can change that. `kind`: `permission`, `feature-off`, `hidden`, `locked`, `soon`, `offline`, `suspended`, `unavailable`, `not-found` | `<UiProblemState kind="permission" :title="…" :body="…">…</UiProblemState>` |
| `UiMenuItem`, `UiMenuDivider` | Rows of a `UiMenu`. `icon?`, `to?`, `href?`, `tone?`, `keys?`, `checked?` (one of several choices), `disabled?`; slots `hint`, `icon`, `end` | `<UiMenuItem icon="edit" keys="E" @click="…">…</UiMenuItem>` |
| `UiKbd` | A key cap | `<UiKbd>Ctrl</UiKbd>` |
| `UiThemePicker` | Light, dark, device. `compact?`, `block?`, `menu?` (inside a `UiMenu`) | `<UiThemePicker />` |
| `UiListMotion` | A list whose rows glide. `tag?`, `keys?` | see "Motion" |
| `UiTrik3D` | The 3D mark and parcel. `scene`, `size`, `still?`, `label?` | see "3D" |
| `UiCommandBar` | The command bar. `items`, `recent?`, `search?`; event `ran` | the layout mounts it |
| `UiFrame`, `UiSideGroup`, `UiEndPanel`, `UiEndPanelSection`, `UiRail`, `UiRailItem`, `UiBottomBar` | The shell | see "The shell" |

Which state component? Loading: a skeleton with the shape of the content, shown after 300 ms
(`useDelayedLoading`), never a full-page spinner. Nothing there: `UiEmptyState` (title says what is true, body says
when it fills, one action; `filtered` gets "Clear filters" and never a drawing). A failed load: `UiErrorState`.
Not allowed, not turned on, locked, offline: `UiProblemState` (never red).

**PrimeVue is not installed.** The date range and the multi-select are the kit's own, so there was no control that
needed it. If your screen needs a virtual scroller, a tree or a very large table, add `primevue` pinned to exactly
`4.5.5` in your PR (never 5), unstyled, imported per component, wrapped in a `Ui*`-style component in your layer.

## List filters

One shape for the filters of every list (`layers/ui/utils/filters.ts`): `FilterField[]` says what can be chosen, `Chosen`
what is. Write the fields once in the page and give them to the parts:

| Part | Where | Shows |
|---|---|---|
| `UiSideGroup` | side panel | The single choice: the queue, the status. One current row |
| `UiFilterSide` | side panel, under it | "Filters, they add up", "Clear all", the fields with counts |
| `UiFilterBar` | above the list | What is on, as chips to take off. With `button` (a phone; with `wrap`, HQ): "Filters" with its number, the chips, the daily shortcuts, the result's size and "Clear all" |
| `UiFilterSheet` | a phone | The same fields as chips in a sheet, with a search and a button that shows the result |
| `UiFilterSearch` | the list's search box | A word that is a filter's value, offered as that filter under the box |
| `UiFilterNone` | the empty list | Which filters are on, a button to take each of the last ones off |

- Fields add up (AND); the values of one field are alternatives (OR). `many: true` is a square mark (a real checkbox);
  `many: false` a round one (a real radio button) where another value replaces the first and a press on the chosen one takes it off.
  `max`: the most values the API takes.
- `required`: one value is always on, the first when nothing is chosen ("Newest", "Everyone"). The first is no filter: no chip, not counted.
- `pressValue()` is what a press does, `appliedFilters()` the chips, `shortcuts()` the ones worth offering now.
- A count beside a value is a promise: leave it out (`null`) when the list would not show that many. `capped()` writes 999+ from 1,000
  and 120+ for "at least"; a count that is a text is shown as it is.
- `useWaysOut()` asks how many rows come back without each filter an empty list offers to take off; give its answer to `UiFilterNone` as `leaves`.
- The state lives in the address, so a tick navigates. `UiFrame`'s folded side panel stays open on a tick and closes on a link.
- `usePlacedFilter()` is the field "Placed": any time, today, yesterday, the last 7 days, or the dates of a `UiDateRange`. The first ones are names
  (`?placed=today`), not dates: a kept link or a saved view means the day it is opened.
- **Saved views** (the seller app): `useListViews('inbox' | 'orders' | 'board')` reads and writes them, live; `SavedViews` lists them in the side panel, `ViewsDialog` is
  "Save this view" (sharing, renaming, updating, deleting, every refusal in words). What a person may do with a view is the API's to say (`can_change`, `can_delete`,
  `usable`), never worked out here. `?v=` in the address is the view that was opened.
- The inbox (`layers/inbox/composables/useInboxFilters.ts`) and the orders page are the examples.

## Motion

CSS in `kit.css`, composables in `composables/useMotion.ts`, logic in `utils/motion.ts`. Only `transform` and
`opacity` move (and the SVG stroke of a tick). `prefers-reduced-motion: reduce` turns all of it off: each end state
is the element's own style. Nothing blocks work: a click acts at once and the motion follows.

| Moment | How |
|---|---|
| Page change | Automatic (the layouts call `usePageMotion`): the page fades in and rises 6 px, 160 ms |
| Rows arrive, move, leave | `<UiListMotion tag="ul" :keys="rows.map((r) => r.id)">` around keyed rows. **Always pass `keys`**: without them nothing moves. It stays still when more than 12 rows change, while the pointer is over the list, and with reduced motion. In a list longer than 12 rows only the new rows slide in; the rest take their places at once |
| A new message | class `ui-rise` on the bubble; `<span class="ui-typing"><span /><span /><span /></span>` for the dots |
| Order confirmed (the signature) | `const trikd = useTrikd({ onDone })`; `trikd.play()` at the press (send the request yourself, at once); `<UiTrikChip :playing="trikd.phase.value !== 'idle'">`; `trikd.hold(true)` while the pointer is on the row; `trikd.undo()` / `trikd.fail()`. On the order page and the chat bar pass `{ stay: true }`: nothing collapses. In a queue, take the row out of the data in `onDone`; inside `UiListMotion` it then leaves by itself (there is no collapse component) |
| Numbers | `<UiNumber>` or `useCountUp(() => value)`: once on first load, never on a poll |
| Panels, sheets, menus | Built into `UiModal`, `UiSheet`, `UiMenu`, `UiFrame` |
| Cards tilt | `useTilt(el)` + class `ui-tilt`: home, onboarding and landing cards, mouse only. Never tables or chat |
| Charts | class `ui-draw-bar` on a bar (`:style="{ '--i': index }"`), `ui-draw-line` on a path; gate them with `useInView(el, { once: true })` |
| Skeleton to data | class `ui-fade-in` on the data |

Also: `useReducedMotion()`, `useDelayedLoading(() => pending, 300)`. No animation loops in the inbox, orders or HQ
tables; rows and cards never lift or grow on hover, they change background only.

## 3D

`<UiTrik3D scene="mark | parcel | success | empty" :size="120" />`: the three-tick mark on its tile as extruded
solids, and a small parcel. Geometry is built in code (`utils/trik3d.ts`): no model, no texture, colours from the
tokens.

- **Where:** sign-in (the layout already has it), onboarding, large empty states (`UiEmptyState art="mark"` when
  work is finished, `art="parcel"` before the first order), the landing hero and closing band, and once after the
  first order is ever confirmed. **Never** in the inbox, a table, an order list or an HQ data page. One per screen.
- **Loading:** the flat drawing is on screen from the first frame at the same size (no layout shift). WebGL loads in
  an idle moment, only once the drawing is visible, from its own chunk. It turns slowly, leans toward a mouse
  pointer, stops when off screen or when the tab is hidden, caps the pixel ratio at 2, and frees everything on
  unmount.
- **The flat drawing stays** with reduced motion, `Save-Data`, no WebGL, a small device (under 4 GB or 4 cores),
  under 40 px, or when the chunk fails to load. Below 40 px use `<BrandMark tone="tile">` directly.
- It follows `scene`, `size` and the theme if they change, and goes back to the flat drawing when reduced motion is
  turned on or the browser takes the WebGL context away.
- `three` is imported by name in one file and only through `import()`; a test keeps it out of every other file.
  The landing site does not share the layer: it has its own small twin, `TrikMark3D`.

## Feature states

One source: `useFeatures()` (`apps/web/app/composables`), from `GET /workspace/features`.

```ts
const { enabled, view, detail, isNew, mark, loaded } = useFeatures()
enabled('campaigns')   // boolean: do the API's routes answer?
view('campaigns')      // 'on' | 'locked' | 'coming_soon' | 'hidden'
mark('campaigns')      // 'new' | 'locked' | 'soon' | undefined  → <UiFeatureMark>, SideItem.mark
detail('campaigns')    // { view, plan, newSince, seen, expected } | undefined
```

- **The contract:** `features` says on or off; `items` describes each feature the seller may know about (feature flags v2,
  the Workspaces README). `parseFeatureDetails()` (`app/utils/features.ts`) is the one place that reads it. A feature that is
  off and has no item is `hidden`. The server's `false` is never shown as on.
- **Menus:** `shellNav(can, enabled, view)` keeps a `locked` or `coming_soon` destination in its place with a mark
  and drops a `hidden` one; the rail, the More page and the command bar all use it.
- **Routes:** the layout replaces the page of a feature that is not on (`featureForPath()` in `shell.ts`: add your
  route there) with a panel that explains itself: hidden, locked (with "See plans" for someone who manages billing),
  coming soon, and "turned off a moment ago" when it was on when the page opened. Never an error page. What each
  feature's page says is in `featurePage.*` of the locale files.
- A link chosen at run time (`<component :is>`): `const NuxtLink = resolveComponent('NuxtLink')` in the script, never
  `resolveComponent()` in the template (it builds to a dead tag; a test rejects it).
- **Buttons and panels** of a flagged feature inside another page: `v-if="view('deposits') !== 'hidden'"`, with
  `<UiFeatureMark :state="…" />` inside the button for the other states.
- It is a courtesy, never the guard: the API refuses too, and pages still handle its 404.

## Command bar

Ctrl+K / Cmd+K from any page and any focus, or the search icon in the rail. `AppCommandBar` lists the pages the
member may open (from `shellNav` and `settingsNav`) and their actions: a new order, switching workspace, their own
status, the theme, the language, the shortcuts, support, signing out. `>` lists actions only.

**Server search** (`useServerSearch()`, called by `AppCommandBar`) asks `GET /search` from two characters while the
`command_bar` feature is on: customers, orders and conversations, each only for people who may see them (the API sends
null for the others). Digits put orders first, `#` lists orders only, `@` people only. The rows are made in
`app/utils/search.ts` (pure, tested). On a phone the bar opens from the top of the More page. It plugs in through
`useCommandBar().provideSearch(fn | null)`; nothing typed is kept or put in the address.

`CommandItem` and `CommandSearch` are in `layers/ui/utils/command.ts`. Results come grouped, three per group, best
match first and already selected. A dangerous action sets `danger` and its `run` opens the confirm dialog
(`useConfirm`): it never runs on Enter alone. To add an action for your area (with the same `can(…)` and
`enabled(…)` as its button), add it to the list in `AppCommandBar.vue` in your PR (one line; say so).

## What is not here

- Saving the theme to the account (there is no field for it).
- 3D on phones for the landing: it keeps the flat mark.
