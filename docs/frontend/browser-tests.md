# Browser tests

`apps/web/tests/e2e` opens the seller app in Chromium and uses it: types, presses, reloads, loses an answer. The API is played by
the tests themselves (or by the visual checks' mock, made from the contract), so there is no backend, no database and no real data.
They check what a unit test can't see: what is really sent, how often, under which key, and what stays on the screen.

```bash
cd apps/web
pnpm exec playwright install --only-shell chromium   # once, and after an update of @playwright/test
pnpm generate && E2E_BUILD=1 pnpm test:e2e           # as in CI: against the built app
pnpm test:e2e inbox-order                            # one file, against `pnpm dev` (started if it isn't running)
PORT=13000 E2E_BUILD=1 pnpm test:e2e                 # when 3000 is taken
SCREENSHOTS=/tmp/shots E2E_BUILD=1 pnpm test:e2e     # keeps the pictures some tests take
```

CI (`.github/workflows/web.yml`, the job `browser`) runs all of them on every pull request that changes `apps/web`, the contract or the design
tokens, four at a time. A failed test leaves its trace as the artifact `browser-traces`: `pnpm exec playwright show-trace trace.zip` shows
every step. There is no second try on purpose: a test that passes only sometimes is a bug, in the test or in the app.

The built app is served with the edge's own Content-Security-Policy, read from `infra/edge/Caddyfile`: a script or an address that production would
refuse is refused here too. (`pnpm dev` has no policy, so run the built app before you trust a new script, frame or address.)

## Rules for a new test

- Wait for what the person sees (`expect(locator)…`, `expect.poll`), never for a time (`waitForTimeout`).
- Nothing may leave the machine: every request to the API is answered by the test, and a script from elsewhere too (`page.route`).
- The whole job stays under about five minutes. A slow journey belongs in the nightly run below, not here.
- Invented data only.

## What is not covered (#183)

| Left out | Why, and what there is instead |
|---|---|
| Sign-up → WhatsApp → order → confirmation against the real API | Needs the staging server that doesn't exist yet. The API's side is in Pest and the security probes; the System Lab plays WhatsApp |
| A nightly run | Comes with the one above |
| Every page's look in both languages | `pnpm visual` (about 500 pictures, 6 to 8 minutes): run it before a pull request that changes a screen ([visual-checks.md](visual-checks.md)) |
| The other pages' behaviour: orders and the confirmation board (but for their filters, saved views and live lists), campaigns, automations, settings, billing | Component tests in `tests/nuxt`, no browser yet |
| Safari and Firefox | Chromium only |
| Trik HQ and the landing site | The landing has its own browser test of the visit counter (`apps/landing/tests/browser`); HQ has none |
| The mobile app | A skeleton so far |
