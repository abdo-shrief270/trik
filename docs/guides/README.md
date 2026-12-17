# User guides

The guides a new seller, a seller's team and a new Trik staff member read to learn the product without help. They are
plain Markdown, in Arabic and English, written from the real screens.

## Where they live

| Folder | Who reads it | Served at |
|---|---|---|
| `ar/<slug>.md` | Sellers and their teams, in Arabic | `trik.chat/help/<slug>` (the list: `trik.chat/help`) |
| `en/<slug>.md` | Sellers and their teams, in English | `trik.chat/en/help/<slug>` (the list: `trik.chat/en/help`) |
| `hq/ar/*.md`, `hq/en/*.md` | Trik staff (the Trik HQ handbook) | Read in the repository for now |

The landing site builds the seller guides into its Help Center at build time: `apps/landing/modules/help` reads this
folder, and every guide becomes a static page under `/help` with a table of contents, search and previous/next links
(no CMS, nothing fetched at run time: this folder is the single source). The app links to them through
`helpUrl(topic, locale)` in `apps/web/app/utils/help.ts` (the address is one setting, `NUXT_PUBLIC_HELP_URL`,
`https://trik.chat/help` by default): the Help menu (**Guide to this page**, **Getting started**,
**All guides**), the "Guide" link in page headers and the "Learn more" links in empty states. No component writes a
guide URL by hand.

Each language has the same files with the same slugs. `index.md` is the list of guides (`order: 0`).

## Front matter

Every guide starts with:

```yaml
---
title: Connect your WhatsApp number   # the same text as the h1
description: One sentence: what the reader will be able to do.
order: 2                               # position in the list; the same in both languages
updated: 2026-12-14                    # the day the guide was last checked against the UI
---
```

Then exactly one `# h1` (the title), and sections at `##`.

## The shape of a guide

| English | Arabic | What goes in it |
|---|---|---|
| `## What it's for` | `## نظرة سريعة` | Why the feature exists, who can use it, what has to be done first. |
| `## <task>` (one per task) | `## <المهمة>` | Numbered steps with the exact path: **Settings** › **WhatsApp** › **Connect a number**. |
| `## What each status means` | `## معنى كل حالة` | A table of every status or label the screen shows. |
| `## Common problems` | `## مشاكل شائعة وحلولها` | `### <the message or symptom>`, then the fix. Quote error messages exactly. |
| `## Related guides` | `## أدلة ذات صلة` | Relative links: `[Orders](./orders.md)`. |

No images, no raw HTML (other than the anchors below) and no placeholders: a guide is complete text or it isn't
merged. The landing build stops on an image, on raw HTML and on a link to a guide or section that doesn't exist.

On the Help Center, the h1 becomes the page title, every `##` and `###` gets an id (its own text, or the explicit
anchor) and a place in the table of contents, and the **Related guides** list is shown as cards. A new guide also
needs a topic on the Help Center's front page: add its slug to `HELP_CATEGORIES` in `apps/landing/app/utils/help.ts`.

## Style rules

- **Exact UI labels.** Every button, menu item, tab, field and status is written in **bold**, exactly as the app shows
  it in that language: copy it from `apps/web/i18n/locales/{ar,en}.json` (seller) or `apps/admin/i18n/locales/` (HQ).
  The Arabic UI is colloquial Egyptian ("الرسايل", "اربط رقم"): keep the label as it is, even when the sentence
  around it is in Modern Standard Arabic. Bold is only for labels (Trik's, or an outside screen's such as Meta's
  **API setup**), never for emphasis.
- **Paths** use `›` between steps, in both languages: **الإعدادات** › **WhatsApp**.
- **Western digits** (0–9) everywhere, Arabic included, as in the app. The unit test rejects Arabic-Indic digits.
- **Glossary.** Use the terms in [`docs/i18n/glossary.md`](../i18n/glossary.md) (for example مساحة العمل for
  workspace) and add a row when you settle a new one.
- **WhatsApp** is written in Latin letters in Arabic too ("على WhatsApp", not "على واتساب"), and Trik's staff are
  "فريق تريك" in the HQ guides.
- **Arabic** is clear Modern Standard Arabic an Egyptian reads easily, written for the reader, not translated line by
  line from the English. **English** is plain: short sentences, second person, no jargon.
- **Only what the product does today.** Check the code (`apps/web`, `apps/admin`, the module READMEs in
  `apps/api/modules`) before describing behavior. A feature that isn't on for every seller (a feature flag) says what
  the seller sees until it is on.
- **No private data.** Example names, numbers and addresses only (laila.myshopify.com, 201012345678, example.com).

## Anchors the app links to

A topic in `HELP_TOPICS` can point at a section of a guide (`message-window` → `message-templates#24-hour-window`).
Those sections carry an explicit id on the line before the heading, in both languages, so the link works whatever the
heading's wording:

```markdown
<a id="24-hour-window"></a>

## The 24-hour window
```

Never rename or remove such an id without changing `HELP_TOPICS`; the unit tests check they exist, in the Markdown
(`apps/web/tests/unit/shell.spec.ts`) and as headings of the built pages (`apps/landing/tests/unit/help.spec.ts`).

## Add a guide

1. Pick a slug: lowercase letters, digits and `-` (`address-capture`).
2. Write `en/<slug>.md` and `ar/<slug>.md` with the front matter and the shape above. Give both the same `order`.
3. Add the slug to `HELP_GUIDES` and a topic to `HELP_TOPICS` in `apps/web/app/utils/help.ts`. If the guide explains
   one screen, map its path in `helpTopicForPath()` so **Help** › **Guide to this page** finds it.
4. Add it to both `index.md` files and to the **Related guides** of the guides next to it.
5. Put the slug in a topic of `HELP_CATEGORIES` in `apps/landing/app/utils/help.ts` (the Help Center's list); the landing
   unit test fails when a guide has no category.
6. Run the web unit tests (`pnpm -s vitest run` in `apps/web`): `tests/unit/shell.spec.ts` fails if a listed guide is
   missing in a language, has no front matter, has more or fewer than one h1, uses Arabic-Indic digits, or lacks an
   anchor a topic points at.

When a screen changes, update its guide in the same PR (and the `updated` date).

## Seller guides

| Order | Slug | Guide |
|---|---|---|
| 0 | `index` | The list of guides |
| 1 | `getting-started` | Getting started with Trik |
| 2 | `connect-whatsapp` | Connect your WhatsApp number |
| 3 | `message-templates` | Message templates and the 24-hour window |
| 4 | `connect-store` | Connect your store |
| 4.5 | `custom-store-api` | The store API for developers |
| 4.6 | `developer-api` | The Trik developer API |
| 5 | `confirmation-rules` | Confirmation rules |
| 6 | `confirmation-board` | The confirmation board |
| 6.5 | `call-queue` | The call queue |
| 7 | `address-capture` | Asking customers for their address |
| 8 | `refusal-risk` | Refusal risk |
| 9 | `inbox` | The inbox |
| 10 | `orders` | Orders |
| 10.5 | `customers` | Customers |
| 11 | `team-and-roles` | Team and roles |
| 11.5 | `team-and-hours` | Team and working hours |
| 12 | `results` | Results |
| 13 | `privacy-requests` | Privacy requests |
| 14 | `get-support` | Get support |
| 18 | `billing` | Billing |

Not written yet, because the app has no screen for them: campaigns (customer consent and STOP words are in the API
behind the `campaigns` flag; sending is still in review) and the workspace time zone and currency (API only). Add their
guides with their screens.

## Trik HQ handbook

Start at [`hq/en/index.md`](hq/en/index.md) or [`hq/ar/index.md`](hq/ar/index.md). The handbook links to the runbooks
in [`docs/runbooks/`](../runbooks/) for anything done on the server.
