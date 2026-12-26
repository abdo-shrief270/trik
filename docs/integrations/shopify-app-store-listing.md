# Shopify App Store: listing, screenshots and review checklist

Texts to paste in the Partner Dashboard when the app is ready for the App Store (steps: [Trik inside Shopify](shopify-pages.md)). Nothing
here is submitted. Limits and rules read on 2026-12-24:
[listing best practices](https://shopify.dev/docs/apps/launch/shopify-app-store/best-practices),
[requirements](https://shopify.dev/docs/apps/launch/shopify-app-store/app-store-requirements).

## Texts

English is the primary listing; Shopify translates English into eight languages by itself, not into Arabic. The Arabic one is **Add
translated listing**: if Arabic can't be chosen there, keep it for trik.chat.

| Field (limit) | English | العربية |
|---|---|---|
| App name (30) | Trik: COD Order Confirmation | Trik: تأكيد طلبات الكاش |
| Card subtitle | Confirm cash on delivery orders on WhatsApp before you ship | أكّد طلبات الدفع عند الاستلام على WhatsApp قبل ما تشحن |
| Introduction (100) | Confirm cash on delivery orders before you ship, from your own number. | أكّد طلبات الدفع عند الاستلام قبل ما تشحن، من رقمك إنت. |
| Details (500) | Trik asks every cash on delivery customer on WhatsApp, from your own number, before you pay for shipping. They confirm, change something or cancel with one tap, and the order is tagged in Shopify. No reply? Trik reminds them once, then the order joins a call list. A box on each order says whether the customer confirmed, how risky the order is and whether the address is clear. Your team answers every customer from one shared inbox, in Arabic or English. | تريك بيسأل كل عميل دفع عند الاستلام على WhatsApp، من رقمك إنت، قبل ما تدفع شحن. العميل بيأكّد أو يغيّر حاجة أو يلغي بضغطة، والطلب بيتعلّم عليه في Shopify. مردش؟ تريك بيفكّره مرة، وبعدها الطلب بيروح لقائمة المكالمات. وعلى كل طلب صندوق بيقولك العميل أكّد ولا لأ، والطلب خطر قد إيه، والعنوان واضح ولا لأ. وفريقك بيرد على كل العملاء من صندوق رسايل واحد، بالعربي أو الإنجليزي. |
| Feature (80) | Every COD order asked on WhatsApp | كل طلب كاش بيتسأل عليه على WhatsApp |
| Feature | No reply? It goes to a call list | مردش؟ يروح لقائمة المكالمات |
| Feature | Refusal risk before you pay for shipping | خطر الرفض قبل ما تدفع شحن |
| Feature | One inbox for the whole team | صندوق رسايل واحد للفريق كله |
| Feature | Arabic and English | عربي وإنجليزي |
| Search terms (5) | cash on delivery, COD confirmation, WhatsApp, order confirmation, returns | الدفع عند الاستلام، تأكيد الطلبات، WhatsApp، تأكيد الأوردر، المرتجعات |
| Works with | WhatsApp | WhatsApp |

**Different from the approved drawing (SH1), because of Shopify's rules:** the name there has 34 characters (the limit is 30), so WhatsApp moved
to the subtitle; "Free trial" belongs in the pricing section only, and "No reviews yet" is Shopify's own; "Try the demo" is Shopify's button and
needs a demo store address.

## Pictures

- **Icon:** 1200 × 1200, Trik's mark on violet, no words.
- **Feature picture:** 1600 × 900, the customer's message with its three buttons, on one plain colour. No Shopify logo, no numbers claimed.
- **Screenshots:** 1600 × 900, the app only (no browser, no desktop), made-up names, alt text, no prices and no results promised. In English and in Arabic:

| # | Shows | Alt text | النص البديل |
|---|---|---|---|
| 1 | Every day (SH4) | Today's cash on delivery orders and the ones that need a call | طلبات الدفع عند الاستلام النهارده واللي محتاجة مكالمة |
| 2 | The box on an order (SH6) | An order in Shopify with the customer's answer, the risk and the address | طلب في Shopify وعليه رد العميل والخطورة والعنوان |
| 3 | Confirmation rules (SH5) | Choosing the message, the reminder and the quiet hours | اختيار الرسالة والتذكير وساعات الهدوء |
| 4 | First time (SH3) | Four steps to the first confirmed order | أربع خطوات لأول طلب متأكد |
| 5 | The thank-you page (SH7) | A customer confirms on WhatsApp right after ordering | عميل بيأكّد على WhatsApp بعد الطلب على طول |
| 6 | Phone: every day | The same day on a phone | نفس اليوم على الموبايل |

- **Screencast** for the reviewer, in English: install, link to Trik, connect a test number, an order, the answer on WhatsApp, the tag on the order, the three
  extensions turned on.

## Review checklist

| Requirement | State |
|---|---|
| 1.1.1 ID tokens; works without third-party cookies or storage | **Met** |
| 1.2 Charges only through Shopify, plan changes without support | **Missing**: [ADR 0016](../architecture/adr/0016-shopify-app-store-billing.md) |
| 2.2.2 Off-platform features integrated in the admin | **At risk**: connecting WhatsApp, the inbox and the call list open Trik in a new tab. The day, the rules, each order and the test message are inside. Ask Partner Support before submitting |
| 2.2.3 Latest App Bridge, first script | **Met** |
| 2.2.4 GraphQL only | **Met** |
| 2.2.5, 2.2.6 Admin block complete, no promotion | **Met** |
| 2.3.1 Installed only from Shopify; no shop address typed | **Missing** for the public app: Trik's Settings › Stores asks for the myshopify.com address. For App Store shops its **Connect** must become a link to the listing. The rule is about the app under review, so the app connected from Trik can stay for pilots |
| 2.3.2 to 2.3.4 Authenticates at once after install and reinstall, then opens its page | **Met** (managed installation and token exchange) |
| 3.1.2 Expiring offline tokens | **Met** |
| 3.1.3 IP allowlist | **Owner**: a network policy with the server's address |
| 3.2 Only the scopes it needs | **Met**: orders and order edits (items changed with the customer), fulfilments, customers, products. `read_all_orders` is not asked for |
| Privacy webhooks | **Met** (#333) |
| `frame-ancestors` per shop | **Met** |
| 4.1 Unique name, the same everywhere | **Owner**: search the App Store for "Trik" first |
| 4.3.2 Only languages the pages have | **Met**: Arabic and English |
| 4.3.8 Geographic requirements | Say where Trik works: Egypt, Saudi Arabia, the UAE, Kuwait, Qatar, Bahrain, Oman |
| 4.5.3 Screencast; 4.5.4 a test account with no two-step sign-in or code | **Owner**: a workspace of its own with the test number |
| 4.5.6 Emergency contact | **Owner** |
| 5.1 Theme extension, with instructions and a link to turn it on | Extension and guide **met**. The link (`/admin/themes/current/editor?context=apps&activateAppId=<client id>/whatsapp-button`) has no place in the approved drawings yet: **to decide** |
| Protected customer data, level 2 | **Owner**: [what to answer](shopify-pages.md#protected-customer-data-what-to-answer) |
| Privacy policy and support address | **Missing** (`docs/legal/launch-checklist.md`) |
| WhatsApp's rules | The customer gave the phone for this order, and the message is a utility template about it. Say so in the listing's data section |
