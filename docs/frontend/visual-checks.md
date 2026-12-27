# Visual checks

One command opens every page of the seller app (`apps/web`), Trik HQ (`apps/admin`) and the landing site
(`apps/landing`) in Arabic and English, at 1440 and 390 px, takes a full-page screenshot of each, and **fails** when a
page breaks one of the rules below. Use it before opening a PR that touches a screen, and attach the summary.

```bash
cd apps/web
pnpm exec playwright install chromium   # once per machine
pnpm visual                             # all three apps; or: make visual (from the repository root)
```

| Command | What it does |
|---|---|
| `pnpm visual` | Builds the three apps (`pnpm generate` in each) and checks all of them: over 3,000 screenshots, most of them the seller app's. Use `--filter` while you work |
| `pnpm visual web` (`admin`, `landing`) | One app |
| `pnpm visual web --no-build` | Reuses the last `pnpm generate` of the app (faster; make sure it is not stale) |
| `pnpm visual --filter 'sign-(in|up)'` | Only the screenshots whose path matches the regular expression (`web/sign-in-ar-390.png`) |
| `pnpm visual admin --sweep --filter …` | Also opens every menu, help bubble, tooltip and folded part of each page, one at a time, and fails when something covers it. Slow (about 10 seconds a page): use it after changing the frame, the rail or a floating piece of the kit. What it could not try (gone, or behind something) is counted in the summary and named in `report.json` (`swept.missed`) |
| `pnpm visual --out <dir>` | Where the output goes. Default: `apps/web/tests/visual/output/` (ignored by git) |

The seller app's build for these checks includes the kit preview pages (`/dev/kit`, `/dev/frame`, `/dev/motion`).
The pages named in `ALSO` (`pages.mjs`) are also shot in the dark theme (`<page>.dark-…`) and at tablet width
(1024 px, where the rail stays and the side and end panels fold): add a page there when you redraw it. The pages in `FITS`
are also shot at 1280 px, where none of their tables may scroll sideways.
The landing has no theme switch, so its dark pictures come from a browser whose device theme is dark.

On a machine whose Chromium is not the build this Playwright version downloads (a cloud sandbox), point the run at
the one that is there: `TRIK_CHROMIUM=/path/to/chrome pnpm visual`.

Each app needs its dependencies installed (`pnpm install` in `apps/web`, `apps/admin`, `apps/landing`).

**CI does not run this yet** (no Playwright browser in the workflows): run it locally and say so in the PR.

## What fails the run

| Check | How it is measured |
|---|---|
| The page scrolls sideways | `scrollWidth` of the document (and of `body`) is larger than the viewport's `clientWidth`. Not `innerWidth`: that includes a scrollbar and would hide a small overflow |
| Content is cut off at the edge | A visible element reaches past the viewport edge and nothing scrolls to it. The landing clips its overflow, so a too-wide block does not scroll: it is silently cut, which the first check cannot see. Left out: decoration (`aria-hidden`, `pointer-events: none`) and anything inside its own scroller or clipping box |
| Something floats under another thing | An open menu, help bubble, tooltip or list of choices: 36 points of it are tried, and each must hit the piece itself, inside the window. A `sticky` element is a layer of its own: what opens from it can't rise above its neighbours unless it has a `z-*` of its own (`z-nav` on the rail) |
| A control has no name | A visible link, button, tab, menu item or switch with no text, `aria-label`, `aria-labelledby`, `title` or image `alt` |
| A field has no label | A visible input, select or textarea with no `<label>`, `aria-label`, `aria-labelledby` or `title`. A placeholder is not a label |
| A failed submit loses the keyboard | For the forms submitted with mistakes (`*.invalid-*`): focus must be on the first invalid field, with exactly one alert on the page |
| The page did not load | Navigation error or timeout |
| The app never appeared | Every picture waits until Vue has mounted the app, the document has its language and there is text on the page; after 30 s without that the shot fails (and still keeps its picture). The same when the page is empty at the moment of the picture. A blank document has nothing to cut off and no unnamed control, so it used to pass, on a busy machine |
| The page crashed | Nuxt swapped the page for its error page: its own 404 / 500, or the app's `error.vue` (the landing). It passes every layout check too. The pages in `EXPECTED_ERRORS` (`pages.mjs`: the landing's 404) must show theirs |

A failure we already know about and have planned can be listed in `KNOWN_FAILURES` (`pages.mjs`) with its reason:
it is still reported, but not counted. The list is empty today: keep it that way where you can, and delete an entry
with its fix (the summary says when an entry no longer matches anything).

The exit code is 1 when any screenshot fails (and 2 when the run could not start). Script errors in the console are
listed in the report but do not fail the run (the browser's own "Failed to load resource" lines for the mock's 401,
404 and 500 answers are left out).

## Output

- `<app>/<page>[.<variant>]-<ar|en>-<1440|390>.png`: the screenshots. Variants are states that need the right data:
  `empty`, `firstrun`, `error`, `loading`, `closed` (inbox with the 24-hour window shut), `shipped` and `book` (an order with its shipping timeline, and one
  waiting for "Book shipment"), `invalid` (a form
  submitted with mistakes).
- `summary.md`: the table to paste in the PR, and every failure with its reason.
- `report.json`: one entry per screenshot (`overflowX`, `clipped`, `unnamed`, `unlabelled`, where focus is, console
  errors, plus `h1` count and small touch targets for reading).

## How it works (`apps/web/tests/visual/`)

| File | Role |
|---|---|
| `run.mjs` | The command: builds, serves each static build on a free loopback port, drives Chromium, writes the report |
| `pages.mjs` | The pages and states of each app. **Add a new page here** |
| `mock.mjs` | The API mock: every answer is generated from `packages/contracts/openapi/trik.v1.yaml` with invented Egyptian sample data; a few bodies (the signed-in user, permissions, a chat) are written by hand. No backend, database or real customer data is involved |
| `lists.mjs` | The mock's lists with filters (the inbox, orders, the board) and saved views: one invented shop, and every answer counted from it, so a number beside a filter is what the list shows after a press on it |
| `audit.mjs` | The in-page checks and the list of what counts as a failure |

The apps are built with their default API origin (`http://localhost:8080`); the browser never reaches it, every
request is answered by the mock. The test browser's language is Egyptian Arabic (`ar-EG`) on purpose: a formatter
that bypasses the shared helpers prints Arabic-Indic digits, and you see them in the screenshot.

To show a screen in a state the generator does not produce (a closed window, an empty list), add the state to
`mockApi()` in `mock.mjs` and name the pages that use it in `pages.mjs`. To set a screen up before the picture
(open a sheet, tick rows, submit a form), add the steps to `act()` in `run.mjs`.
