# apps/landing — trik.chat

The marketing site: a static Nuxt 4 site, Arabic first (`/`), English under `/en`. Built with `nuxt generate`
and served as plain files from any static host or CDN.

```bash
pnpm install
pnpm dev          # http://localhost:3100
pnpm lint && pnpm typecheck && pnpm test
pnpm generate     # static site in .output/public
```

## Pages

| Route | What |
|---|---|
| `/` | Home: live chat hero, order ticker, the problem, the pinned "road" (Chat → Profit), live confirmation board, refusal calculator, features, call-to-action band |
| `/features`, `/features/<slug>` | Overview and one page per feature (`confirmation`, `risk`, `inbox`, `stores`), each with its own animated visual |
| `/how-it-works` | Four steps with a sticky panel that follows the step in view |
| `/pricing` | Plan finder (orders a month → plan), plans, FAQ |
| `/help`, `/help/<slug>` | The Help Center: search, guides by topic, and one page per guide in `docs/guides` |

Every route exists in both languages (`/en/...`). Copy lives only in `i18n/locales/{ar,en}.json`; keep the two
in step. Arabic uses the Egyptian voice of the brand book.

## Help Center

The guides are not written here: `modules/help` reads `docs/guides/<ar|en>/*.md` at build time (with `marked`, a
build-only dependency) and gives the pages rendered HTML, the headings and a search index as build templates. Nothing
is fetched at run time, and the browser never gets Markdown or a parser. Each guide's HTML is its own chunk; the
search index of a language is downloaded when the visitor first uses the search box, and the matching runs in the
browser (`utils/help.ts`: Arabic letters, diacritics and digits are compared in one form).

- Heading ids are the anchors the seller app links to (`HELP_TOPICS` in `apps/web/app/utils/help.ts`).
  `tests/unit/help.spec.ts` checks that every guide and anchor the app uses is a page and a heading, in both languages.
- Topics on `/help`: `HELP_CATEGORIES` in `utils/help.ts` (the test fails when a guide is in none).
- "Contact support" opens the seller app's support page (`NUXT_PUBLIC_APP_URL`, `https://app.trik.chat` by default).
- "Was this guide helpful?" is not shown: there is no endpoint to send the answer to. Setting
  `NUXT_PUBLIC_HELP_FEEDBACK_URL` shows it (it posts the guide, the language and yes/no, nothing about the visitor).
- A build from the repository needs `docs/guides` next to `apps/landing` (the edge image copies it).

## Motion

- **Reveal on scroll:** `v-reveal` (optionally `v-reveal="120"` for a delay). Rendered on the server; content is
  never hidden without JavaScript.
- **Smooth scroll:** Lenis (`plugins/motion.client.ts`), off under `prefers-reduced-motion`.
- **Pinned horizontal scroll:** `RoadSection` loads GSAP + ScrollTrigger on demand, only on wide screens with
  motion allowed, so no other page or phone downloads it.
- **Demos:** `HeroChat`, `BoardDemo`, `visual/*` run on timers that pause off-screen and in background tabs,
  and show their final state when motion is reduced.
- **Budget:** decorative glows are static (an animated blur cost ~1.7 s of main thread on a GPU-less device);
  the marquee is transform-only on its own layer and pauses off-screen. Check with the long-task numbers in
  DevTools before adding anything that animates forever.

## Brand rules that the code follows

Tokens and the Tailwind theme come from `packages/design-tokens` (`theme.css`, the same file the seller app and Trik
HQ import, so `bg-indigo`, `text-body`, `rounded-control` mean the same everywhere; `UiButton` and `BrandMark` here
are drawn from the same tokens as the kit's). No page may be wider than a 390 px phone: `pnpm visual landing` in
`apps/web` checks every page in both languages (`docs/frontend/visual-checks.md`). Lime only marks a confirmed order (the third tick, the Trik'd label)
and never sits on a light background. The tick mark sits left of the word in both languages. Arabic text uses
Cairo throughout and Latin text Geist (the same tokens as the apps). Fonts are self-hosted at build time (`@nuxt/fonts`).

## Start on WhatsApp

Every call to action (`StartButton`) and the footer's Contact link open a WhatsApp chat with Trik's business
number, with a prefilled message in the visitor's language (plus the plan or feature, where there is one).
Set the number at build time:

```bash
NUXT_PUBLIC_WHATSAPP_NUMBER=201012345678 pnpm generate   # digits, country code, no "+"
```

Without a valid number the buttons go to How it works, so they never lead nowhere. When the web app's sign-up
is live, change `composables/useStart.ts` to point at it; every button follows.

## Placeholders to settle

- Plan bundles in `utils/plans.ts` (300 / 1,500 / 5,000) and the team sizes in the plan copy are drafts until
  pricing is set (#147, #148). Prices show "Ask on WhatsApp".
- No public email address yet: contact goes through WhatsApp.
- Legal pages (#175), an Open Graph image (#176) and analytics (#177) are not in this app yet.
