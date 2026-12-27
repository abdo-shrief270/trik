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
| `/` | Home: live chat hero with the 3D mark, the road (Chat → Profit), live confirmation board, refusal calculator, the problem, features, call-to-action band |
| `/features`, `/features/<slug>` | Overview and one page per feature (`confirmation`, `risk`, `inbox`, `stores`): a product screen drawn in HTML from 1024 px (`FeatureScreen`, `components/mock`), a compact card on a phone (`FeatureVisual`), with pins that match the three points |
| `/how-it-works` | Four steps, each with its own small card |
| `/pricing` | Plan finder (orders a month → the cheapest plan with its extra orders), plans with their prices, the features every plan has, FAQ |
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
- **The road:** `RoadSection` loads GSAP + ScrollTrigger on demand, only on wide screens with motion allowed, so no
  other page or phone downloads it.
- **The 3D mark:** `TrikMark3D` (hero and closing band). The flat drawing is in the HTML at its final size; `three` is
  its own chunk, loaded when the page is idle and the mark is visible. It stays flat on phones, with reduced
  motion, Save-Data, no WebGL or a small device.
- **Demos:** `HeroChat`, `BoardDemo`, `visual/*` run on timers that pause off-screen and in background tabs,
  and show their final state when motion is reduced.
- **Budget:** decorative glows are static (an animated blur cost ~1.7 s of main thread on a GPU-less device). Check with the long-task numbers in
  DevTools before adding anything that animates forever.

## Dark theme

The site follows the device: there is no switch and no script. `modules/theme` rewrites the dark block of
`packages/design-tokens/tokens.css` to `prefers-color-scheme: dark` at build time, so a token changed there changes
here. Never write a colour in a component; use the token classes.

## Brand rules that the code follows

Tokens and the Tailwind theme come from `packages/design-tokens` (`theme.css`, the same file the seller app and Trik
HQ import, so `bg-indigo`, `text-body`, `rounded-control` mean the same everywhere; `UiButton` and `BrandMark` here
are drawn from the same tokens as the kit's). No page may be wider than a 390 px phone: `pnpm visual landing` in
`apps/web` checks every page in both languages (`docs/frontend/visual-checks.md`). Lime only marks a confirmed order: the third tick on indigo,
and the Trik'd chip (ink text). The tick mark sits left of the word in both languages. Arabic text uses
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

## Which reel or post brought them

A link names its reel: `trik.chat/?r=reel1` (or `/en?r=reel1`); `utm_source` and `utm_campaign` are read too, as
`instagram-reel1`. Trik HQ › Reels and posts makes the links and shows the counts (#177).

- `plugins/visits.client.ts` keeps the name in memory while the visitor moves between pages (`useSource`): no cookie and no
  storage of ours, so reloading another page forgets it. (Vue Router keeps scroll positions by address in the tab's
  sessionStorage, as it always did.)
- `useStart` puts it in the WhatsApp message: "Hi Trik, I found you through reel1. …".
- It tells the API `visit`, `page` or `whatsapp` (once a visit) with the name and nothing else, when the browser is idle; no
  answer is fine. `NUXT_PUBLIC_SITE_EVENTS_URL` is where; the edge image sets `/v1/site/events`, the site's own address, and
  the Caddyfile passes that one path to the API. Empty (the default): nothing is counted.
- With Do Not Track or Global Privacy Control nothing is counted and the name isn't used.

`pnpm test:browser` checks all of this on the built site in a real browser (CI too; `CHROME_PATH` if Chrome isn't installed):
the buttons come as HTML without a name, and only a browser shows whether hydration put it in.

The privacy page says exactly this: change them together. Meta's or TikTok's pixel would need a consent banner, their
hosts in the edge's CSP and another privacy page.

## Prices

Every number on `/pricing` (prices, orders, people, WhatsApp numbers, the yearly discount, the trial) comes from
`utils/plans.ts`, never from the locale files. They are constants, in EGP: the build doesn't ask the live API, so a
request that fails can't leave a price empty or wrong. `tests/unit/plans.spec.ts` compares them with the API's launch
prices (the `billing_plans` migration) and trial (`config/billing.php`). It can't see a price changed in Trik HQ › Plans:
change `utils/plans.ts` too, and the page follows with the next release. Online payment isn't connected yet: the FAQ says
so, change it when it is.

Every plan has every feature; they differ in orders, people, WhatsApp numbers and campaign messages a day (the page doesn't
show the last one, the seller's Billing page does). No feature may read as belonging to a bigger plan, here or in `docs/guides`.

## Search engines and share previews

- **Per page** (`usePageSeo`): title, description and the picture a shared link shows. `app.vue` adds the canonical address and the links between
  Arabic and English.
- **`/sitemap.xml`** is written after `pnpm generate` (`modules/seo`) from the pages it has just made, each with the address, the languages and, for
  a guide or a legal page, the date its own HTML says: a new page is in it by itself. `public/robots.txt` names it.
- **Share pictures** (`public/og/<page>-<ar|en>.png`, 1200 × 630): one per page and language; the guides share the Help Center's and the
  legal pages the home page's. They say the page's own headline, and the prices of `utils/plans.ts`. After a change of one of
  those, draw them again and commit them (the unit test says when): `pnpm generate && pnpm og`. Neither CI nor the release's image has the
  browser that draws them.
- **Structured data** (`utils/schema.ts`): Organization, WebSite and SoftwareApplication on the home page; on `/pricing` the plans' prices
  in EGP a month without VAT, and the page's own questions as FAQPage. Only what is true and on the page: no rating, no review, no number of customers.

`pnpm test:site` checks all of it on the built site (CI too). Optional, once the release is live: in Google Search Console and Bing Webmaster Tools, add `trik.chat` (a DNS record
proves it is yours) and submit `https://trik.chat/sitemap.xml`; `robots.txt` lets them find it without that too.

## Placeholders to settle

- No public email address yet: contact goes through WhatsApp.

The names, orders and numbers in the product pictures are sample data and say so. They show only what the site already
claims: no courier or payment company, no other channel, no result rates.

"و" before a Latin name in `ar.json` is followed by a Unicode isolate (U+2066 … U+2069), the text form of `<bdi>`.
