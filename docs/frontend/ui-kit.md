# The Trik UI kit

The shared design system of the seller app (`apps/web`) and Trik HQ (`apps/admin`): tokens, formatters and the
`Ui*` components. Read this before building a screen, with [ui-foundation.md](ui-foundation.md): the UI refresh
(light and dark themes, Geist and Cairo, the new shell, motion, 3D, feature states, the command bar and every
component added for it) is described there, and where the two differ that file is the newer one. The landing site (`apps/landing`) shares the tokens and the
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
| Live preview of everything | `/dev/kit`, `/dev/frame` (the shell) and `/dev/motion` in `pnpm dev` (`apps/web/app/pages/dev/`; not in production builds, `TRIK_KIT_PREVIEW=1 pnpm generate` builds them in) |
| Tests | `apps/web/tests/unit/{kit,foundation,format,digits}.spec.ts`, `digits.spec.ts` in admin and landing |

`apps/admin` extends the layer (`extends: ['../web/layers/ui']`), so every component, composable and util here is
available in HQ with no import. Both apps need the `ui.*` keys in their locale files (they have them).

## Rules that never bend

1. **Western digits in both languages.** Never call `Intl.*` or `toLocale*String` yourself: use the formatters
   below. A plain `'ar-EG'` prints ٠-٩; the allowed locale is `ar-EG-u-nu-latn`, and only `intlLocale()` names it.
   ESLint (`no-restricted-syntax` in each app's `eslint.config.mjs`) rejects the plain literal, and
   `tests/unit/digits.spec.ts` fails on it and on any Arabic-Indic digit in a locale file. Write "24 ساعة" in copy.
2. **Lime means "confirmed".** It appears in two places only: the third tick of the mark (`BrandMark`, `UiTrik3D`)
   and the "Trik'd" chip (`<UiChip tone="trik">`, `UiTrikChip`), always with ink text (`text-on-lime`), in both
   themes. Success is green (`success`), a success toast has a white tick, "on" is indigo. There is no lime button,
   switch or text: don't add one.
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
The tables (colour roles in light and dark, type, radius, layout, motion) are in
[ui-foundation.md](ui-foundation.md#themes). In short: `bg-surface` for the work area and cards, `bg-surface-page`
for the rail and panels, `border-line` for hairlines, `border-line-strong` for form controls (3:1), `text-ink`,
`text-muted`, `text-indigo`; `text-body` 14 px, `text-caption` 12.5 px; `rounded-control` 6 px, `rounded-card` 8 px,
`rounded-chip` 4 px, `rounded-pill` for dots, switches and count badges. Status pairs are `bg-success-bg text-success`
(and `warning`, `danger`, `info`); inbox tags use `text-tag-teal`, `-blue`, `-purple`, `-pink`; avatar tints
`clay` and `haze`. Every class has a dark value: never write a `dark:` class to recolour.

Fonts: Geist (Latin) and Cairo (Arabic), weights 400 / 500 / 600 / 700, upright only, self-hosted at build time
(`fonts` in each app's `nuxt.config.ts`). A new weight costs every seller a download, so add one only with a use
for it. `<html lang dir>` and `<html data-theme>` are set before the first paint
(`layers/ui/plugins/html-dir.client.ts`, `layers/ui/public/theme.js`).

Still as before: `shadow-1` / `shadow-2` / `shadow-3` (only on things that float), `shadow-focus`,
`max-w-form` / `max-w-page` / `max-w-wide`, `px-gutter` (16 px, 20 px from 640), `z-sticky` `z-nav` `z-menu`
`z-dialog` `z-toast`, `hit-44` (a 44 px touch target for a control drawn smaller; needs `relative`), `fade-edges`.
Focus: every focusable element gets a 2 px indigo outline on keyboard focus (lime inside `.on-dark`); form controls
show `border-indigo` + `shadow-focus` instead. Don't remove outlines.

## Formatting (`layers/ui/utils/format.ts`, auto-imported)

All take the UI language: `const { locale } = useI18n()` → `locale.value`.

| Function | Example |
|---|---|
| `intlLocale(locale)` | `'ar-EG-u-nu-latn'` / `'en-GB'`: only for a formatter the kit lacks |
| `formatNumber(n, locale, options?)` | `1,234,567.5` |
| `formatPercent(ratio, locale, digits = 1)` | `0.3333` → `33.3%`; `null` → `—` |
| `formatMoney({ amount, currency }, locale)` | minor units: `125050` → `EGP 1,250.50`, in Arabic `1,250.50 ج.م` (it carries its own direction) |
| `currencyDigits(currency)` / `minorPerUnit(currency)` / `minorToMajor(amount, currency)` | Decimals of a currency: 3 for KWD, BHD, OMR and JOD, else 2. Never divide by 100 yourself |
| `currencyLabel(currency, locale)` | the currency beside a field or in a title: `EGP`, in Arabic `ج.م` |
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

Money typed by a person (`layers/ui/utils/money.ts`): `parseMinorUnits(text, max, currency)` turns "250.50" (Arabic digits and
separators too) into whole piastres with string arithmetic, never a float; `minorUnitsToInput(minor, currency)` goes back. Pass the currency (it is `EGP` when left out) and, for the
workspace's own, wait for `useWorkspaceSettings().loaded` before writing amounts into a form. Amounts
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
| `UiBadge` | A count (`<UiBadge :count="3" tone="alert" />`), and the older status chip (`tone`: neutral, indigo, info, success, warning, danger, ink): new code uses `UiChip` for a status | `<UiChip tone="warn">…</UiChip>` `<UiBadge :count="3" />` |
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

`TableColumn` is exported from `UiTable.vue` (`import type { TableColumn } from '../../../ui/components/UiTable.vue'` from `layers/<area>/pages/<area>/`). HQ-only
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
| `BrandMark` | The flat three-tick mark (`tone`: light, ink, indigo, tile, current) | `<BrandMark tone="tile" :size="32" />` |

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
  unnamed controls and unlabelled fields, in both languages at 1440 and 390 px (and, for the pages in `ALSO`, in the
  dark theme and at 1024 px). CI does not run it yet.

## Adding to the kit

1. Token first (`tokens.json` → `node packages/design-tokens/build.mjs` → map in `theme.css` → table above).
2. Component in `layers/ui/components/Ui<Name>.vue` with a usage comment; logic in `layers/ui/utils/kit.ts` with a
   test in `tests/unit/kit.spec.ts`; strings under `ui.*` in **both** apps' locale files.
3. Add it to `/dev/kit` (a test fails when a kit component is on no preview page) and to this file. Check Arabic
   and English, light and dark, at 1440, 1024 and 390 px (`pnpm visual`).
4. Run lint, typecheck, tests and build in `apps/web` **and** `apps/admin` (HQ type-checks the shared layer).

## The seller app shell (`apps/web/app/layouts/default.vue`)

The rail, `UiFrame`, the phone tabs, the More page, the account and workspace menus and the command bar are
described in [ui-foundation.md](ui-foundation.md#the-shell). What stays from before:

| Part | File | Notes |
|---|---|---|
| Help | `HelpMenu.vue` + `app/utils/help.ts` | Guide links only through `helpUrl(topic, locale)`; topics are listed in `HELP_TOPICS` |
| Notices | `AppBanners.vue` | One region: suspension, offline, maintenance, incidents and billing always show; otherwise the most urgent notice, the rest behind "+N". A new kind of notice goes here, not in the layout |
| Settings | `layers/settings/components/SettingsFrame.vue`, `SettingsCard.vue`, `SettingsRow.vue`, `SettingsSide.vue` | Every settings page is a `SettingsFrame` (on `UiFrame`): the sections in the side panel, the save bar (`dirty`, `@save`, `@discard`; leaving with changes asks first), `feature` and `permission` states, and cards of rows. A list is a `SettingsTable`: a `UiTable` where there is room, the drawings' compact row on a phone (a column's `phone` says where its cell goes, `#phone-<id>` replaces it). A form's draft is `useSettingsDraft()` (`commit()` after a save), one write is `useSettingsAction()`, a list whose end panel is a form is `useDirtyPanel()`, a value shown once is `SettingsSecret`. On a phone `/settings` is the list (`SettingsMenu`) |
| Language | `app/composables/useLanguage.ts`, `app/utils/language.ts` | Every language switch goes through `useLanguage().set()`: the page changes at once and, signed in, the choice is saved to the account (`PATCH /auth/me`). After sign-in the app follows `user.locale` (`resolveLocale()`) |
| Roles | `layers/settings/components/RolePicker.vue`, `RoleHelp.vue` | Pick a role from the ones `roleChoices()` allows, each with its description and a "what can this role do?" summary by area (`permissionSummary()`) |
| Work lists not on `UiFrame` yet | `AppFilterPanel.vue`, `AppFilterButton.vue`, `AppListHeader.vue` | The filter column shows from `lg` (or `from="2xl"`); below that quick-filter chips and an `AppFilterButton` that opens the same filters in a `UiSheet`. A redrawn list uses `UiFrame`'s `#side` instead |
| Inbox | `layers/inbox/pages/inbox/index.vue`, `comments.vue` | On `UiFrame`: views, list, chat and the customer from 1200 px; below it the views and the customer fold into drawers, and a phone shows one at a time. The view is in the URL (`viewQuery()` in `utils/tools.ts`; `?c=` the chat, `?p=customer` or `order`, `?v=` a saved view); what is searched for never is (`useInboxSearch()`) |
| Customer dialogs | `layers/inbox/components/CustomerBlockDialog.vue`, `CustomerFlagDialog.vue`, `CustomerMergeDialog.vue` | Each takes a `ContactProfile`, sends its own request and answers the new profile; use them from any screen that shows a customer. Duplicates page: `/contacts/duplicates` |
| Customers | `layers/contacts`, `layers/crm`, `layers/products` | `CustomersSide.vue` is the side panel of every customers screen; `SideChoices.vue` one filter in a side panel; `useCursorPages()` a keyset list with load more and a quiet refresh; `useNamed()` names for ids an answer carries alone; `useCustomerSearch()` and `useOrderSearch()` what those lists search for, in memory and never in the address; `CustomerPick.vue` and `WallClockField.vue` (workspace clock) for forms. Segments, deals and tasks live under `/contacts/…` (feature `crm`), the catalogue at `/products` (feature `chat_commerce`) |
| Notifications | `useNotificationsPanel()`, `NotificationsDrawer.vue` | One panel, mounted by the layout, opened by the rail's bell; `/notifications` on a phone. Where the feature is off it is the mentions list |

Destinations, their order and what is current live in `app/utils/shell.ts` (`SHELL_NAV`, `SETTINGS_NAV`,
`shellSection()`): add a destination there, with `nav.<id>` and `nav.short.<id>` in both locale files. A destination
that belongs to a feature sets `feature`: `useFeatures()` decides how it shows (on, locked, coming soon, hidden;
see ui-foundation.md, "Feature states"), and the layout replaces a work page whose feature is not on with a panel
that explains itself (`featureForPath()`). Pages render inside `<main>` and are never wider than it (wide content
scrolls inside the page); the layout moves focus to `<main>` when the path changes.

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
- Dates people read ("today 14:05") come from `useWhen()` in `layers/ui`; `when.cell()` starts with a capital, for a cell.
- Counts beside filters come from `useLiveCounts()`: one request at a time, asked again after the API's `refresh_after`.
- A setting that names a WhatsApp template also has a language: use `pickLanguage()` and `missingIn()`
  (`layers/settings/utils/templateLanguage.ts`). WhatsApp refuses a template in a language it isn't approved in.
- Before adding a side column, add up the fixed widths (rail 60, side panel 232, a list 340, end panel 320): what is left for the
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

