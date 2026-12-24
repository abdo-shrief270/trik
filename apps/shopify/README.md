# Trik inside Shopify

The pages in the Shopify admin (first time, every day, confirmation rules, when the connection breaks) and three extensions.
What Shopify asks of them, with links: `docs/integrations/shopify-pages.md`. The API behind them: `apps/api/modules/StorePages`
(the numbers, the settings, an order's state) and `apps/api/modules/Commerce` (Shopify's tokens, linking a shop).

| | |
|---|---|
| `src/` | The pages: Vue, with Shopify's own components (`s-*`) and App Bridge from Shopify's CDN. Built to two files, `assets/app.js` and `assets/app.css`, served at `embed.trik.chat` (`infra/edge`); the document around them is the API's (`Commerce\Http\ShopifyPage`), because who may frame it differs per shop |
| `extensions/order-box` | The box on an order (`admin.order-details.block.render`, Preact) |
| `extensions/thank-you` | "One last step" on the thank-you page (`purchase.thank-you.block.render`, Preact) |
| `extensions/whatsapp-button` | "Ask us on WhatsApp" in the shop's theme (an app embed: Liquid and CSS, no script) |
| `shopify.app.embedded.toml` | The app's configuration for Shopify CLI. A pilot shop's copy (`shopify.app.<shop>.toml`) stays out of git |
| `tests/fake-admin` | A stand-in for the Shopify admin, to look at the pages |

**Words:** `src/i18n.ts` (both languages side by side) and each extension's `locales/`. Arabic when the admin (or the checkout) is in
Arabic, English otherwise. Western digits always. What the API says about orders comes in both languages from there.

**Rules:** every request carries Shopify's token and nothing else: no cookie, no storage, no Trik session. The badges, buttons and
switches are Shopify's, in Shopify's colours. Work that isn't on these pages opens Trik in a new tab.

```bash
pnpm install
pnpm lint && pnpm typecheck && pnpm test && pnpm build
```

To look at the pages without a shop (nothing talks to Shopify; its component library is a public file you save once, outside git):

```bash
curl -o /tmp/polaris-2.js https://cdn.shopify.com/shopifycloud/polaris-2.js
pnpm build
POLARIS=/tmp/polaris-2.js node tests/fake-admin/serve.mjs                      # http://127.0.0.1:3900/admin?state=SH4&locale=ar
POLARIS=/tmp/polaris-2.js pnpm visual test-results/shots admin                 # every page, ar/en, 1440 and 390 wide
```

States: `SH3`, `SH3-test`, `SH4`, `SH4-quiet`, `SH5`, `XX1`, `link`, `off`, `failed`. The third argument is Shopify's look: `admin` (today's) or
`admin-next` (the new one); Polaris 2 follows the admin by itself.

Extensions are deployed to Shopify by hand with Shopify CLI (`shopify app deploy --config embedded`), never by CI.
