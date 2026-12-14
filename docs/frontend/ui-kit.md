# The Trik UI kit

The shared design system of the seller app (`apps/web`) and Trik HQ (`apps/admin`): tokens, formatters and the
`Ui*` components. Read this before building a screen. The landing site (`apps/landing`) shares the tokens and the
Tailwind theme (the same class names), not the components: its own `UiButton` and `BrandMark` are drawn from the
same tokens, with what only a marketing page needs (the arrow, the magnetic hover, the tick animation).

| What | Where |
|---|---|
| Tokens (source of truth) | `packages/design-tokens/tokens.json` → `node packages/design-tokens/build.mjs` → `tokens.css` |
| Tailwind theme (maps tokens to classes) | `packages/design-tokens/theme.css`, imported by `apps/web/app/assets/css/main.css` (`apps/admin` imports that) and by `apps/landing/app/assets/css/main.css` |
| Visual checks (screenshots, overflow, names, labels) | `pnpm visual` in `apps/web`: [visual-checks.md](visual-checks.md) |
| Components (auto-imported) | `apps/web/layers/ui/components/Ui*.vue` |
| Composables | `apps/web/layers/ui/composables/` (`useToast`, `useConfirm`, `useDialog`, `usePopover`, `useOverflowFade`) |
| Formatters and pure logic | `apps/web/layers/ui/utils/` (`format.ts`, `money.ts`, `kit.ts`, `icons.ts`, `avatar.ts`) |
| Live preview of everything | `/dev/kit` in `pnpm dev` (`apps/web/app/pages/dev/kit.vue`; not in production builds, `TRIK_KIT_PREVIEW=1 pnpm generate` builds it in) |
| Tests | `apps/web/tests/unit/{kit,format,digits}.spec.ts`, `digits.spec.ts` in admin and landing |

`apps/admin` extends the layer (`extends: ['../web/layers/ui']`), so every component, composable and util here is
available in HQ with no import. Both apps need the `ui.*` keys in their locale files (they have them).

## Rules that never bend

1. **Western digits in both languages.** Never call `Intl.*` or `toLocale*String` yourself: use the formatters
   below. A plain `'ar-EG'` prints ٠-٩; the allowed locale is `ar-EG-u-nu-latn`, and only `intlLocale()` names it.
   ESLint (`no-restricted-syntax` in each app's `eslint.config.mjs`) rejects the plain literal, and
   `tests/unit/digits.spec.ts` fails on it and on any Arabic-Indic digit in a locale file. Write "24 ساعة" in copy.
2. **Lime means "confirmed", and never on a light background.** In the kit it appears only in `BrandMark`
   (`tone="ink" | "indigo"`). Success on light is green (`success`), a success toast (on ink) has a white tick, "on"
   is indigo. There is no lime badge, button or switch: don't add one.
3. **Arabic RTL is the default, English LTR second.** Use logical classes only (`ps-*`, `pe-*`, `ms-*`, `me-*`,
   `start-*`, `end-*`, `text-start`, `text-end`, `border-s`, `rounded-s-*`), never `left`/`right`. Arrows that point
   along the reading direction use `UiIcon name="arrowStart"` (it flips by itself). Wrap LTR data in an RTL
   sentence (order numbers, phones, money, ids) in `dir="ltr"` or `<bdi>`.
4. **Every string through i18n**, in `ar.json` and `en.json` together. The kit's own strings are under `ui.*`.
5. **Tokens only.** No hex colours, no `text-[15px]`, no ad-hoc shadows in components or pages
   (`kit.spec.ts` enforces this inside `layers/ui`). Need a new value? Add it to `tokens.json`, rebuild, map it in
   `theme.css`, document it here.
6. **Live regions:** never wrap text that changes on a poll (counts, relative times) in `role="alert"` /
   `aria-live`. Toasts announce through one polite region; `UiErrorState` announces its message once; `UiAlert`
   is silent unless you set `live`.

## Tokens

Classes come from the `@theme` block in `packages/design-tokens/theme.css`; CSS variables are `--trik-<group>-<name>`.

### Colour

| Class (`bg-*`, `text-*`, `border-*`) | Value | Use |
|---|---|---|
| `ink`, `ink-2`, `ink-3` | #14121F, #1E1B2E, #2A2740 | Text; the rail; raised surfaces on ink; the HQ sidebar |
| `indigo`, `indigo-strong`, `indigo-soft` | #4F3BF0, #3B2BC4, #EFEDFE | Actions and links; hover / text on soft; selected rows, info chips |
| `lime` | #B8F25B | Confirmed only, on ink only (rule 2) |
| `paper` | #F7F6F2 | Page background, hover on white |
| `muted` | #5F6673 | Secondary text (5.3:1 on paper) |
| `mist`, `dusk` | #C9C6D6, #8C88A8 | Secondary / tertiary text on ink |
| `success` + `success-bg` | #146C3F on #E6F4EC | Good news |
| `warning` + `warning-bg` | #7A4F00 on #FFF4DB | Needs attention, waiting |
| `danger` + `danger-bg`, `danger-strong`, `danger-on-dark` | #B42318 on #FDECEA, #931B13, #FF8A80 | Problems; danger hover; error icon on ink |
| `info` + `info-bg` | #3B2BC4 on #EFEDFE | Neutral information |
| `risk-medium` | #B45309 | Medium refusal risk (5.0:1 on white) |
| `clay` + `clay-bg`, `haze` + `haze-bg` | | Avatar tints |
| `tag-teal`, `tag-blue`, `tag-purple`, `tag-pink` | #0F6E6E, #1D5FBF, #7A2FB8, #B0246E | Inbox tag colours the tokens above don't cover (the other six tags reuse `muted`, `danger`, `risk-medium`, `warning`, `success`, `indigo`); each is 4.5:1 or more on white. A tag is a dot plus its name, never colour alone (`InboxTagChip`) |

### Surfaces (the slots a dark theme will fill)

| Class | Token | Light value |
|---|---|---|
| `bg-surface` | `surface.card` | #FFFFFF: cards, tables, fields, dialogs |
| `bg-surface-page` | `surface.page` | #F7F6F2: the page |
| `bg-surface-sunken` | `surface.sunken` | ink at 4%: wells, segmented track, code |
| `bg-surface-inverse` | `surface.inverse` | #14121F: toasts, tooltips |
| `border-line` | `surface.border` | #E5E7EB: hairlines between and around surfaces |
| `border-line-strong` | `surface.border-control` | #7F8696: **form-control borders** (3.6:1 on white, 3.4:1 on paper; WCAG 1.4.11) |

There is no dark theme yet. Each surface token carries a `dark` value in `tokens.json` that the generator does not
emit; when dark mode is built it becomes a `[data-theme="dark"]` block and components that use the classes above
follow without edits. So: prefer `bg-surface` over `bg-white` in new code.

### Type

| Class | Size / line | Use |
|---|---|---|
| `text-micro` | 11 / 16 | Count badges |
| `text-caption` | 13 / 18 | Hints, errors, table headers, meta (was `text-[13px]`) |
| `text-sm` | 14 / 20 | Labels, small buttons |
| `text-body` | 15 / 22 | Default UI text (was `text-[15px]`) |
| `text-body-lg` | 17 / 26 | Lead paragraphs |
| `text-title` | 18 / 26 | Card and dialog titles |
| `text-h2` | 22 / 28 | Section headings |
| `text-h1`, `lg:text-h1-lg` | 28 / 34, 32 / 38 | The page title (`UiPageHeader` does it) |
| `text-display` | 40 / 44 | Hero numbers |

Fonts: `font-display` (Space Grotesk) for titles and big numbers, `font-sans` (Inter) for the rest; in Arabic
everything is IBM Plex Sans Arabic. Numbers that line up use `tabular-nums`.

Only these are loaded (`fonts` in each app's `nuxt.config.ts`): upright styles, the Latin and Arabic subsets, weights
400 / 500 / 600 / 700 (`font-normal`, `font-medium`, `font-semibold`, `font-bold`), and the display face in bold
only: always write `font-display font-bold`. There is no italic and no light weight; a new weight costs every
seller a download, so add it to the config only with a use for it. `<html lang dir>` is set before the first paint
(`layers/ui/plugins/html-dir.client.ts`), so an Arabic page never starts left-to-right in the Latin fonts.

### Radius, elevation, layout, motion

| Class | Value | Use |
|---|---|---|
| `rounded-control` | 8 px | Buttons, fields, menu items |
| `rounded-card` | 16 px | Cards, tables, dialogs |
| `rounded-sheet` | 20 px | Bottom sheets (top corners) |
| `rounded-chip` | 999 px | Badges, chips, switches |
| `shadow-1` / `shadow-2` / `shadow-3` | | Hover and sticky headers / menus, popovers, toasts / dialogs and sheets |
| `shadow-focus` | 4 px indigo halo | Focused form controls (with `border-indigo`) |
| `max-w-form` / `max-w-page` / `max-w-wide` | 720 / 1120 / 1360 px | Page frames (`UiPage width=…`) |
| `px-gutter` | 16 / 24 / 32 px | Page gutters: phone / ≥ 640 / ≥ 1024 |
| `duration-fast` / `duration-base` | 120 / 200 ms | Hover and press / menus, dialogs |
| `z-sticky` `z-nav` `z-menu` `z-dialog` `z-toast` | 20 40 50 60 100 | Stacking order |
| `hit-44` | | A 44 px touch target for a control drawn smaller (needs `relative`) |
| `fade-edges` | | Faded edges of a scrolling strip (with `useOverflowFade`) |

Focus: every focusable element gets a 3 px indigo outline on keyboard focus (lime inside `.on-dark`). Form
controls show `border-indigo` + `shadow-focus` instead. Don't remove outlines.

## Formatting (`layers/ui/utils/format.ts`, auto-imported)

All take the UI language: `const { locale } = useI18n()` → `locale.value`.

| Function | Example |
|---|---|
| `intlLocale(locale)` | `'ar-EG-u-nu-latn'` / `'en-GB'`: only for a formatter the kit lacks |
| `formatNumber(n, locale, options?)` | `1,234,567.5` |
| `formatPercent(ratio, locale, digits = 1)` | `0.3333` → `33.3%`; `null` → `—` |
| `formatMoney({ amount, currency }, locale)` | minor units: `125050` → `EGP 1,250.50` |
| `formatDate(value, locale, 'short' \| 'medium' \| 'long', timeZone?)` | `14 Dec` / `14 Dec 2026` / `14 December 2026` |
| `formatDateTime(value, locale, timeZone?)` | `14 Dec 2026, 15:04` |
| `formatTime(value, locale, timeZone?)` | `15:04` |
| `formatDuration(minutes, locale, { h, min })` | `1 h 30 min` (unit words from i18n) |
| `relativeTime(iso, locale, now?)` | `12 minutes ago` (never inside a live region) |
| `dayBounds(day, timeZone)` / `todayIn(timeZone)` / `zoneOffsetLabel(timeZone)` | A `YYYY-MM-DD` day as its first and last instant in a time zone (date filters: send `to` as the end of the day where the workspace is); today there; `UTC+2` |
| `formatPhone(digits)` | `+20 10 1234 5678` (show with `dir="ltr"`) |
| `orderNo(n)` | `#1001` → `1001` (screens add their own `#`) |
| `toWesternDigits(text)` / `hasEasternDigits(text)` | Normalise what a seller typed on an Arabic keyboard before parsing |

Dates return `''` for a missing or invalid value. The seller app's chat times (`shortTime`, `clockTime`,
`dayLabel`) stay in `apps/web/app/utils/format.ts`; HQ's Cairo-time helpers stay in `apps/admin/app/utils`.

Money typed by a person (`layers/ui/utils/money.ts`): `parseMinorUnits(text, max)` turns "250.50" (Arabic digits and
separators too) into whole piastres with string arithmetic, never a float; `minorUnitsToInput()` goes back. Amounts
from the API are integer piastres: show them with `formatMoney`, and never multiply or divide them as decimals.

## Components

Each file starts with a usage comment; this is the map. All are RTL-correct, keyboard operable and labelled.

### Layout

| Component | Purpose | Example |
|---|---|---|
| `UiPage` | The page frame: gutters and one of three widths | `<UiPage width="form">…</UiPage>` |
| `UiPageHeader` | Back link, the page's one `h1`, subtitle, actions, guide link | `<UiPageHeader :title="t('orders.all')" back-to="/" :help-href="…"><template #actions>…</template></UiPageHeader>` |
| `UiCard` | A white card; with `title` a section (description, `#actions`, `#help`, `#footer`, `flush`) | `<UiCard :title="t('team.members')" flush>…</UiCard>` |
| `UiTabs` | In-page tabs (`v-model`; `id` prefixes the tab and panel ids, see `tabDomId()` / `tabPanelId()`) or link tabs (`to` on each tab); scrolls with faded edges | `<UiTabs id="orders" v-model="tab" :label="…" :tabs="[{ id, label, count }]" />` |

### Data

| Component | Purpose | Example |
|---|---|---|
| `UiTable` | The data table: `#cell-<id>` slots, numeric columns, row link, selection, `stack` cards on phones (or by its own width with `stack-below`), skeleton / empty / error states, count + "Load more" | see below |
| `UiPagination` | "Showing 50 of 1,284" + Load more for cursor lists | `<UiPagination :loaded="rows.length" :has-more="!!cursor" :loading="more" @load-more="next" />` |
| `UiStat` | Stat tile: label, value, delta with tone and arrow, hint, `#help`, `loading`, `to` | `<UiStat :label="…" :value="formatPercent(r, locale)" delta="+4.2" delta-tone="success" delta-direction="up" />` |
| `UiBadge` | Status chip or count (`tone`: neutral, indigo, info, success, warning, danger, ink) | `<UiBadge tone="warning">…</UiBadge>` `<UiBadge :count="3" />` |
| `UiAvatar` | Initials on a stable tint | `<UiAvatar :id="u.id" :name="u.name" size="sm" />` |
| `UiFilterChips` | Quick-filter chips (`v-model`, `multiple`) or applied filters (`removable`, `clearable`) | `<UiFilterChips v-model="status" :label="…" :chips="[{ id, label, count }]" />` |
| `UiChecklist` | Setup steps with progress; the next step opens with its action | `<UiChecklist :steps="steps" @action="go" />` |

```vue
<UiTable
  :caption="t('orders.all')" :columns="columns" :rows="orders" stack
  :loading="loading" :error="!!error" :row-to="(o) => `/orders/${o.id}`" :row-label="(o) => `#${orderNo(o.number)}`"
  selectable v-model:selected="picked"
  :loaded="orders.length" :has-more="!!cursor" :loading-more="loadingMore" @load-more="more"
>
  <template #cell-total="{ row }"><bdi>{{ formatMoney(row.total, locale) }}</bdi></template>
  <template #empty><UiEmptyState variant="filtered" compact :title="t('orders.none')" /></template>
  <template #error><UiErrorState compact :message="t(problemMessageKey(error.problem))" @retry="load" /></template>
</UiTable>
```

`TableColumn` is exported from `UiTable.vue` (`import type { TableColumn } from '~/layers/ui/components/UiTable.vue'`). HQ-only
components (`HqAnnounce`, `HqDateTimeField`, `HqBarChart`) stay in `apps/admin` until the seller app needs one: then it
moves to `layers/ui` and the HQ name re-exports it. Component tests (a screen that crashed on mount) live in
`apps/web/tests/nuxt/` and run in the Nuxt environment; the pure logic stays in `tests/unit/`.

`columns` is `TableColumn[]`: `{ id, label, numeric?, align?, hideLabel?, primary?, stackHidden?, class? }`. Mark one
column `primary` (the card title in stack mode and the row's link). `rowKey` defaults to `id`.

Stacking: `stack` turns rows into cards when the window is below `md`. Where a rail or a filter column, not the
window, decides how much room the table has, add `:stack-below="900"` (px): the table then stacks by **its own**
width, so a 768–1100 px window gets cards instead of a table that scrolls sideways inside its card. Pick the number
the columns need. Inside cell slots and column classes, style the two layouts with the `stacked:` and `unstacked:`
variants (`stacked:justify-end`, `unstacked:block`; defined in `main.css`), not `max-md:` / `md:`: they follow
whichever rule the table uses. A selected card is tinted with an indigo border; every card keeps its border. Rows
carry `data-row-key` so a page can move focus between them (keyboard shortcuts).

### Forms

| Component | Purpose | Example |
|---|---|---|
| `UiInput` | Text field: label, hint, error, `prefix` / `suffix`, `type="number"`, password toggle, `#help`, `describedby` (the id of something outside the field that also describes it) | `<UiInput v-model="price" type="number" inputmode="decimal" :label="…" suffix="EGP" dir="ltr" />` |
| `UiTextarea` | Multi-line field with an optional counter | `<UiTextarea v-model="note" :label="…" :maxlength="500" />` |
| `UiSelect` | Native select: `error`, `disabled`, `required`, `placeholder` | `<UiSelect v-model="role" :label="…" :options="roles" />` |
| `UiCheckbox` | Checkbox with label and description; `indeterminate`; `hide-label` in tables | `<UiCheckbox v-model="agree" :label="…" />` |
| `UiSwitch` | A setting that applies at once (`role="switch"`) | `<UiSwitch v-model="on" :label="…" :description="…" />` |
| `UiSegmented` | Pick one of 2-5 options (radio group, arrow keys) | `<UiSegmented v-model="risk" :label="…" :options="[{ value, label }]" />` |
| `UiDateField` | Native date picker, model `YYYY-MM-DD` | `<UiDateField v-model="from" :label="…" :max="today" />` |
| `UiSearchField` | Search box: icon, clear, `@search` on Enter or after `debounce`; `hint` for a line under it (a minimum length) | `<UiSearchField v-model="q" :label="…" :debounce="300" @search="load" />` |
| `UiField` | The label / hint / error frame, for a custom control | `<UiField :label="…" v-slot="{ id, describedBy }">…</UiField>` |
| `UiButton` | Button or link; variants primary, secondary, ghost, danger, light; `loading`; icon-only with `icon` + `label` | `<UiButton icon="trash" :label="t('x.delete')" variant="ghost" />` |

Field models are strings. Every field needs a `label` (use `hide-label` to hide it visually, never drop it).
Errors go in `error` (linked with `aria-describedby`, sets `aria-invalid`).

### Feedback and states

| Component | Purpose | Example |
|---|---|---|
| `UiAlert` | Inline callout: info, success, warning, danger; `title`, `#action`, `dismissible`, `live` | `<UiAlert tone="warning" :title="…">…</UiAlert>` |
| `UiErrorState` | A failed load: message, retry, support link, request reference | `<UiErrorState :message="…" :request-id="id" support-to="/support" @retry="load" />` |
| `UiEmptyState` | Nothing to show. `variant`: `default`, `first-run` (steps, action, guide link), `filtered`, `done` | `<UiEmptyState variant="first-run" :title="…" :steps="[…]"><UiButton …/></UiEmptyState>` |
| `UiSkeleton` | Loading placeholder shaped like the content | `<UiSkeleton class="h-4 w-40" />` |
| `UiSpinner` | 20 px spinner in the text colour | `<UiSpinner />` |
| `UiToaster` + `useToast()` | Toasts; one live region; optional action | `toast.success(t('x.saved'), { action: { label: t('ui.undo'), onClick: undo } })` |

Which one? Result of an action the user just took: toast. Something about this page they should know: `UiAlert`.
The content could not load: `UiErrorState` in its place. Nothing there: `UiEmptyState` with the right variant.

### Overlays and help

| Component | Purpose | Example |
|---|---|---|
| `UiModal` | Dialog or side drawer (`side`) on `<dialog>`: focus trap, Esc, focus returns | `<UiModal v-model="open" :title="…"><template #footer>…</template></UiModal>` |
| `UiSheet` | Bottom sheet on phones, drawer (or `desktop="modal"`) from `md`: filters, pickers, "More" | `<UiSheet v-model="filters" :title="…">…</UiSheet>` |
| `UiConfirmDialog` + `useConfirm()` | Promise-based confirmation; replaces `window.confirm` | `if (await confirm({ title, body, confirmLabel, tone: 'danger' })) …` |
| `UiMenu` | Dropdown menu (arrow keys, Esc); `placement`: `start`, `end`, `side`, `side-up` | `<UiMenu :label="…"><template #trigger="{ toggle, attrs }">…</template>…</UiMenu>` |
| `UiTooltip` | Hint on hover, focus and long press; merged into `aria-describedby`; makes a non-focusable target focusable | `<UiTooltip :text="…"><UiBadge>82</UiBadge></UiTooltip>` |
| `UiHelp` | "?" button with a short explanation and a "Learn more" link | `<UiHelp :title="…" :href="guideUrl">{{ t('help.x') }}</UiHelp>` |
| `UiIcon` | Stroke icons (`layers/ui/utils/icons.ts`); `label` when it carries meaning | `<UiIcon name="filter" :size="16" />` |
| `BrandMark` | The three-tick mark (`tone`: light, ink, indigo) | `<BrandMark tone="ink" :size="18" />` |

`UiToaster` and `UiConfirmDialog` are mounted once per app (`app.vue` / the layouts); don't mount them in pages.
A layout with a bottom bar sets `--ui-toast-offset` (the bar's height) so toasts sit above it.
A tooltip is a hint, never the only place a fact lives (touch users may not see it): explanations go in `UiHelp`.

## Accessibility checklist for a new screen

- One `h1` (`UiPageHeader`), headings in order (`UiCard` uses `h2`; pass `:level="3"` when nested).
- Tab through it in Arabic and English: the order follows the visual order; every control shows its focus ring.
- Icon-only buttons have a `label`; tables have a `caption`; groups (`UiTabs`, `UiSegmented`, `UiFilterChips`)
  have a `label`.
- Touch targets are 44 px (kit controls already are; use `hit-44` on your own small ones).
- Colour is never the only signal: pair it with text or an icon (`UiStat` deltas have an arrow, risk has a word).
- At 390 px nothing scrolls sideways: tables use `stack`, tab and chip strips scroll inside themselves.
- Run `pnpm visual` ([visual-checks.md](visual-checks.md)): it fails on sideways scrolling, cut-off content,
  unnamed controls and unlabelled fields, in both languages at 1440 and 390 px. CI does not run it yet.

## Adding to the kit

1. Token first (`tokens.json` → `node packages/design-tokens/build.mjs` → map in `theme.css` → table above).
2. Component in `layers/ui/components/Ui<Name>.vue` with a usage comment; logic in `layers/ui/utils/kit.ts` with a
   test in `tests/unit/kit.spec.ts`; strings under `ui.*` in **both** apps' locale files.
3. Add it to `/dev/kit` and to this file. Check Arabic and English at 1440 and 390 px (`pnpm visual`).
4. Run lint, typecheck, tests and build in `apps/web` **and** `apps/admin` (HQ type-checks the shared layer).

## The seller app shell (`apps/web/app/layouts/default.vue`)

| Part | File | Notes |
|---|---|---|
| Rail (from `md`) | `app/components/AppRail.vue`, `AppRailItem.vue` | Labels always visible: under the icon when compact (84 px), beside it when wide (from `lg`; the user's choice, kept in `localStorage` `trik.rail`) |
| Phone top bar (below `md`) | `AppTopBar.vue` | Workspace switcher and Help |
| Phone tab bar | `AppTabBar.vue` | Home, Inbox, Confirm, Orders, More; white with an indigo current tab (never lime on light) |
| "More" sheet | `AppMoreSheet.vue` | Results, Settings, Help, workspaces, language, sign out |
| Help | `HelpMenu.vue` + `app/utils/help.ts` | Guide links only through `helpUrl(topic, locale)`; topics are listed in `HELP_TOPICS` |
| Notices | `AppBanners.vue` | One region: suspension, maintenance and incidents always show; otherwise the most urgent notice, the rest behind "+N". A new kind of notice goes here, not in the layout |
| Settings | `layers/settings/components/SettingsFrame.vue`, `SettingsNav.vue` | Side navigation from `md`; on a phone `/settings` is the list and each section a page |
| Language | `app/composables/useLanguage.ts`, `app/utils/language.ts` | Every language switch goes through `useLanguage().set()`: the page changes at once and, signed in, the choice is saved to the account (`PATCH /auth/me`). After sign-in the app follows `user.locale` (`resolveLocale()`) |
| Roles | `layers/settings/components/RolePicker.vue`, `RoleHelp.vue` | Pick a role from the ones `roleChoices()` allows, each with its description and a "what can this role do?" summary by area (`permissionSummary()`) |
| Work lists (board, orders) | `AppFilterPanel.vue`, `AppFilterButton.vue`, `AppListHeader.vue` | The filter column shows from `lg` (or `from="2xl"` on pages with a wide table); below that the page shows quick-filter chips and an `AppFilterButton` with the number of filters on, which opens the same filters in a `UiSheet`. `AppListHeader` is the title row: the column's title is the `h1` when it shows, otherwise the header's |
| Inbox | `layers/inbox/pages/inbox/index.vue` | List, chat and customer panel side by side only when each has room (`md`, `2xl`); on narrower screens one view at a time, kept in the URL (`?c=`, `?p=customer`) with back buttons. With the 24 h window closed a phone opens the template picker in a sheet |

Destinations, their order and what is current live in `app/utils/shell.ts` (`SHELL_NAV`, `SETTINGS_NAV`,
`shellSection()`): add a destination there, with `nav.<id>` and `nav.short.<id>` in both locale files. A destination
that belongs to a feature sets `feature` (Inbox, Orders, Campaigns; in settings: Stores, Refusal risk): it shows only
with the permission and where the feature is on. `useFeatures()` (`app/composables`) is the one place that asks: it
loads `GET /workspace/features` next to the permissions when a workspace is entered (`enabled('campaigns')`,
`loaded`). Until the list arrives only the core features (inbox, orders) count as on, and the layout replaces a work
page whose feature is off with one "not turned on for this workspace" panel (`featureForPath()`). Pages render
inside `<main>` and are never wider than it (wide content scrolls inside the page); the layout moves focus to
`<main>` when the path changes.

### Work screens: rules of thumb

- A list is a `UiTable` with `stack` + `stack-below` (cards when the columns do not fit) and `sticky` (the header
  stays while the list scrolls inside the table: put it in a flex column of fixed height and it fills what is
  left; stacked cards scroll with the page). Its footer shows how many rows are loaded and "Load more".
- Keyboard shortcuts on a work screen: `useShortcuts({ j, k, c, … })` (`app/composables`). They never fire while
  someone types, inside a dialog, sheet, menu or help popover, or with Ctrl / Cmd / Alt; keys are matched by
  position, so they work with an Arabic layout. Move real focus (so Enter and screen readers follow), and list
  every binding in `SHORTCUT_GROUPS` (`app/utils/shortcuts.ts`): the `?` sheet and Help › Keyboard shortcuts show it.
- A write that sends or creates (an order from a chat, a change approval, a shipment) goes through `useAttempt()`
  (`layers/orders/composables/useOrderOps.ts`): one call at a time, the same Idempotency-Key when the same payload is
  retried after a network or gateway failure, a new one after a definite answer. Its errors read through
  `useOpsError()` (`opsErrorKeys()` → `ops.errors.<code>`), never the server's English text.
- A term a new seller may not know gets a `UiHelp` right after it, with the matching guide through `helpUrl()`.
- Counted words ("2 hours", "ساعتين", "7 أيام") use one message per form and `pluralForm(n, locale)`.
- Before adding a side column, add up the fixed widths (rail 240, filters 256, a list 340): what is left for the
  content must fit it at 1280 and 1366 px. `useBreakpoint('md' | 'lg' | 'xl' | '2xl')` (`app/composables`) is for the
  few cases where a breakpoint changes *which element* renders (a column or a sheet, which heading is the `h1`);
  everything else is `md:` / `lg:` classes.
- Empty lists say why: `filtered` (with "Clear filters"), `first-run` (what will appear, the steps, a button, the
  guide through `helpUrl()`), `done` (a queue that is finished). Failed loads are `UiErrorState` with retry and the
  request reference. Skeletons have the shape of what is loading.

## Sign-in and sign-up forms (`apps/web/layers/auth`)

The pattern for a form that is submitted as a whole (the settings forms follow it too):

- **Placeholders are examples, never labels** (`auth.placeholders.*`): every field keeps its visible label.
- **Autofill:** `autocomplete="email"`, `current-password` (sign-in), `new-password` (sign-up, reset, both fields),
  `one-time-code` (the 6-digit code), `name`, `organization`. The reset form carries the account's email in a hidden
  `autocomplete="username"` field so a password manager saves the new password under it.
- **Password rules** are a live checklist (`PasswordRules.vue`, from `passwordRules()` in `app/utils/forms.ts`),
  tied to the field with `describedby`. It is not a live region: it changes on every key press.
- **Errors are announced once.** On a failed submit: each field shows its message, one `UiAlert live="assertive"`
  says how many fields need fixing (`forms.summary`) or what the server refused, and the keyboard moves to the first
  invalid field (`focusFirstInvalid()` after `await nextTick()`). Field messages are not live regions: the summary
  is the announcement (the keyboard is often in the invalid field already, so moving focus alone reads nothing),
  and the field's own message is read when the reader lands on it. `pnpm visual` checks both on the `*.invalid`
  screenshots: one alert, focus on an invalid field.
- Emails and other LTR data inside an Arabic sentence go in `<bdi>` with `break-all`, so a long address wraps at
  390 px instead of widening the page.

