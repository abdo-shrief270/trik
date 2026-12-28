// What the visual checks open: every page of the three apps, plus the states that only show with the right data.
// A page is [name, url]; the screenshot is <app>/<name>[.<variant>]-<ar|en>-<1440|390>.png.
import { FIRST_ID, PAY, TRACK, uuid, WA_STATE, WIDGET_KEY, waTemplateId } from './mock.mjs'
import { ORDER_FORM_STATES } from './orderForm.mjs'

const CONVERSATION = FIRST_ID
const ORDER = FIRST_ID

export const WEB = [
  ['home', '/'], ['more', '/more'], ['inbox', '/inbox'], ['inbox-chat', `/inbox?c=${CONVERSATION}`], ['inbox-customer', `/inbox?c=${CONVERSATION}&p=customer`],
  ['confirmations', '/confirmations'], ['confirmations-filters', '/confirmations'], ['confirmations-selected', '/confirmations'], ['confirmations-settings', '/confirmations/settings'], ['confirmations-calls', '/confirmations/calls'],
  ['inbox-create-order', `/inbox?c=${CONVERSATION}`], ['inbox-order', `/inbox?c=${CONVERSATION}&p=order`], ['confirmations-drawer', '/confirmations'],
  ['orders', '/orders'], ['orders-filters', '/orders'], ['order', `/orders/${ORDER}`], ['order-new', '/orders/new'],
  ['results', '/results'], ['report-confirmation', '/reports/confirmation'],
  ['settings', '/settings'], ['settings-whatsapp', '/settings/whatsapp'], ['settings-stores', '/settings/stores'], ['connect-woocommerce', '/connect/woocommerce?site=https%3A%2F%2Fbeit-elotn.example&return=https%3A%2F%2Fbeit-elotn.example%2Fwp-admin%2Fadmin.php%3Fpage%3Dtrik-woocommerce&state=ssssssssssssssssssssssssssssssssssssssss&challenge=ccccccccccccccccccccccccccccccccccccccccccc'], ['connect-woocommerce-broken', '/connect/woocommerce'], ['settings-team', '/settings/team'], ['settings-risk', '/settings/risk'], ['settings-shipping', '/settings/shipping'], ['settings-privacy', '/settings/privacy'],
  // settings pack: workspace (time zone, currency), audit log, organisation, contacts, the role pickers
  ['settings-workspace', '/settings/workspace'], ['settings-workspace-search', '/settings/workspace'], ['settings-audit', '/settings/audit'], ['settings-organisation', '/settings/organisation'],
  ['settings-billing', '/settings/billing'], ['settings-billing-invoice', `/settings/billing?invoice=${ORDER}`], ['settings-billing-export', `/settings/billing?export=${ORDER}`], ['settings-billing-return', `/settings/billing?payment=${ORDER}`], ['settings-billing-plan', '/settings/billing'], ['billing-fake-checkout', `/settings/billing/fake-checkout?payment=${ORDER}`],
  ['billing-invoice-print', `/settings/billing/invoice-print?invoice=${ORDER}`], ['settings-organisation-billing', '/settings/organisation/billing'],
  ['settings-team-invite', '/settings/team'], ['settings-team-role', '/settings/team'], ['contacts', '/contacts'], ['contacts-search', '/contacts'],
  ['support', '/support'], ['support-ticket', `/support/${ORDER}`],
  // inbox tools: filters and saved views, mentions, search, bulk bar, a note with the @ list, the / list, snooze, tags
  ['inbox-filters', '/inbox'], ['inbox-mentions', '/inbox?mentions=1'], ['inbox-search', '/inbox'], ['inbox-bulk', '/inbox'], ['inbox-snoozed', '/inbox?f=snoozed'],
  ['inbox-note', `/inbox?c=${CONVERSATION}`], ['inbox-quick-reply', `/inbox?c=${CONVERSATION}`], ['inbox-snooze', `/inbox?c=${CONVERSATION}`], ['inbox-tags', `/inbox?c=${CONVERSATION}`],
  ['settings-quick-replies', '/settings/quick-replies'], ['settings-quick-replies-new', '/settings/quick-replies'], ['settings-tags', '/settings/tags'], ['settings-tags-new', '/settings/tags'],
  // customers: the profile (with its edit form and the block dialog), the export dialog, the import wizard (the file step, then the check), custom fields
  ['contact', `/contacts/${ORDER}`], ['contact-edit', `/contacts/${ORDER}`], ['contact-block', `/contacts/${ORDER}`], ['contacts-export', '/contacts?exports=1'],
  ['contacts-filters', '/contacts?tier=vip'], ['contacts-filtered', `/contacts?tier=vip&mc=granted&flag=any&q=${encodeURIComponent('منى')}`],
  ['contacts-import', '/contacts/import'], ['contacts-import-check', '/contacts/import'], ['settings-custom-fields', '/settings/custom-fields'], ['settings-custom-fields-new', '/settings/custom-fields'],
  // segments, deals, follow-ups, products (W13 to W15, W17), a row open in the end panel, and their dialogs
  ['contacts-panel', '/contacts'], ['contacts-add', '/contacts'], ['contacts-save-segment', '/contacts?tier=vip&mc=granted'], ['contact-flag', `/contacts/${ORDER}`],
  ['segments', '/contacts/segments'], ['segments-new', '/contacts/segments?s=new'], ['deals', '/contacts/deals'], ['deals-list', '/contacts/deals?view=list'], ['deal', `/contacts/deals?deal=${uuid('deal', 4)}`], ['deal-new', '/contacts/deals'], ['deals-pipeline', '/contacts/deals'],
  ['tasks', '/contacts/tasks'], ['task', `/contacts/tasks?task=${uuid('task', 2)}`], ['products', '/products'], ['product', '/products'], ['product-new', '/products'], ['products-alerts', '/products?alerts=waiting'], ['products-collections', '/products'],
  // team and hours: the four tabs, the team and agent dialogs, the status menu, the inbox's overdue filter and assignment history
  ['settings-team-hours', '/settings/team-hours'], ['settings-team-hours-assignment', '/settings/team-hours?tab=assignment'], ['settings-team-hours-teams', '/settings/team-hours?tab=teams'], ['settings-team-hours-team-new', '/settings/team-hours?tab=teams'],
  ['settings-branches', '/settings/branches'], ['settings-branches-open', '/settings/branches'], ['settings-team-hours-panel', '/settings/team-hours?tab=panel'], ['settings-team-hours-agent', '/settings/team-hours?tab=panel'], ['shell-status', '/inbox'], ['inbox-overdue', '/inbox?od=1'], ['inbox-assignment', `/inbox?c=${CONVERSATION}&p=customer`],
  // WhatsApp setup (#48, #52–#54, #267, #268): the numbers with their health, the return from the provider (its
  // states are below), a number's settings, the templates, the editor (new, and a rejected one), the library
  ['settings-whatsapp-return', `/settings/whatsapp?state=${WA_STATE}&client=cl_demo&channels=[ch_demo]`], ['settings-whatsapp-forged', '/settings/whatsapp?state=someone-elses-state&client=cl_x&channels=[ch_x]'],
  ['settings-whatsapp-connect', '/settings/whatsapp?connect=1'], ['settings-whatsapp-own-app', '/settings/whatsapp'], ['settings-whatsapp-own-app-new', '/settings/whatsapp?connect=1'], ['settings-whatsapp-edit', '/settings/whatsapp'], ['settings-whatsapp-test-message', '/settings/whatsapp'],
  ['settings-whatsapp-templates', '/settings/whatsapp?tab=templates'], ['settings-whatsapp-template-new', '/settings/whatsapp?tab=templates&template=new'], ['settings-whatsapp-template-invalid', '/settings/whatsapp?tab=templates&template=new'],
  ['settings-whatsapp-template-rejected', `/settings/whatsapp?tab=templates&template=${waTemplateId('winter_offer_ar')}`],
  ['settings-whatsapp-delete', '/settings/whatsapp?tab=templates'], ['settings-whatsapp-library', '/settings/whatsapp?tab=library'], ['settings-whatsapp-library-use', '/settings/whatsapp?tab=library'],
  // click-to-chat (#139, #243): the links with their numbers, a new link, a QR code, the website button
  ['settings-chat-links', '/settings/chat-links'], ['settings-chat-links-new', '/settings/chat-links'], ['settings-chat-links-qr', '/settings/chat-links'], ['settings-chat-links-button', '/settings/website-chat'],
  // reports and costs (#140–#145, #133–#136, #125, #226, #227): the dashboard, the funnel, the team, campaign results and
  // one campaign's, the cost report; the budget and report emails in settings (and the schedule dialog); the review
  // step of a campaign with its cost estimate
  ['reports', '/reports'], ['reports-funnel', '/reports/funnel'], ['reports-agents', '/reports/agents'], ['reports-campaigns', '/reports/campaigns'], ['reports-campaign', `/reports/campaigns/${ORDER}`],
  ['reports-costs', '/reports/costs'], ['reports-costs-custom', '/reports/costs'], ['reports-profit', '/reports/profit'], ['reports-couriers', '/reports/couriers'], ['reports-ads', '/reports/ads'], ['reports-ads-connect', '/reports/ads'],
  // the team's live view (one person open), quality and targets (a review open, the target dialog)
  ['reports-live', '/reports/agents/live'], ['reports-live-agent', '/reports/agents/live'], ['reports-quality', '/reports/agents/quality'], ['reports-quality-review', '/reports/agents/quality'], ['reports-quality-target', '/reports/agents/quality'], ['settings-message-costs', '/settings/message-costs'], ['settings-report-emails', '/settings/report-emails'], ['settings-report-emails-new', '/settings/report-emails'],
  ['campaign-review', `/campaigns/new?id=${ORDER}`],
  // settings and billing (S1 to S33): your profile, security, turning on two-step sign-in (its three steps)
  ['settings-profile', '/settings/profile'], ['settings-security', '/settings/security'], ['settings-two-factor', '/settings/security/two-factor'], ['settings-two-factor-code', '/settings/security/two-factor'], ['settings-two-factor-codes', '/settings/security/two-factor'],
  ['settings-team-new-role', '/settings/team'], ['settings-social', '/settings/social'], ['settings-social-rule', '/settings/social'],
  // S14 to S30: selling, the AI agent, costs, privacy, developers, features, and their panels
  ['settings-shipping-rate', '/settings/shipping'], ['settings-shipping-courier', '/settings/shipping'], ['settings-payments', '/settings/payments'], ['settings-payments-connect', '/settings/payments'], ['settings-selling', '/settings/selling'], ['settings-selling-discount', '/settings/selling'],
  ['settings-ai', '/settings/ai'], ['settings-ai-review', '/settings/ai'], ['settings-ai-question', '/settings/ai'], ['settings-costs-products', '/settings/message-costs/products'], ['settings-costs-products-new', '/settings/message-costs/products'],
  ['settings-developers', '/settings/developers'], ['settings-developers-key', '/settings/developers'], ['settings-developers-webhook', '/settings/developers'], ['settings-features', '/settings/features'], ['settings-store-sheet', `/settings/stores/${uuid('store', 2)}/sheet`], ['settings-store-developer', `/settings/stores/${uuid('store', 3)}/developer`],
  // the inbox redrawn (W1, W16, W18, W19, W62–W64, X2, X3, X5, A15): the suggested reply, a payment link, blocking,
  // the merge dialog, comments and their rules, duplicates, notifications (the panel and the page), the website chat
  ['inbox-template', `/inbox?c=${CONVERSATION}`], ['inbox-tools', `/inbox?c=${CONVERSATION}`], ['inbox-assist', `/inbox?c=${CONVERSATION}`], ['inbox-payment', `/inbox?c=${CONVERSATION}`], ['inbox-block', `/inbox?c=${CONVERSATION}&p=customer`], ['inbox-merge', `/inbox?c=${CONVERSATION}&p=customer`],
  ['comments', '/inbox/comments'], ['comment', `/inbox/comments?c=${CONVERSATION}`], ['comment-rule-new', `/inbox/comments?c=${CONVERSATION}`],
  ['duplicates', '/contacts/duplicates'], ['notifications', '/notifications'], ['notifications-panel', '/inbox'], ['widget', `/widget/${WIDGET_KEY}`],
  // orders and home: an order from the board that asks for a change, a new order being typed (with its catalogue), delivery
  // rescue and returns (the list, one open, recording one), and the courier labels to print
  ['orders-selected', '/orders?status=confirmed'], ['order-delivered', `/orders/${uuid('id', 10)}`], ['order-address', `/orders/${uuid('id', 5)}?edit=address`], ['order-new-filled', '/orders/new'], ['order-new-invalid', '/orders/new'], ['order-new-picker', '/orders/new'],
  ['returns', '/orders/returns'], ['returns-open', `/orders/returns?r=${uuid('return', 0)}`], ['returns-record', '/orders/returns'], ['returns-reschedule', '/orders/returns'],
  ['order-labels', `/orders/labels?ids=${[8, 9, 7, 99].map((n) => uuid('id', n)).join(',')}`],
  // joined to API round 2: an export with its file, the returns' filters, the inbox by an order's state, and the command bar finding things
  ['orders-export', `/orders?export=${uuid('export', 43)}`], ['orders-search', '/orders'], ['returns-filtered', '/orders/returns?status=requested&kind=return'], ['inbox-by-order', '/inbox?or=awaiting_confirmation'], ['command-search', '/more'],
  ['campaigns', '/campaigns'], ['campaign-new', '/campaigns/new'], ['campaign', `/campaigns/${ORDER}`], ['campaign-consent', '/campaigns/consent'],
  // automations (W40 to W42): the list with the recipes, the builder with a step open, its phone sheet, runs, a test and versions
  ['automations', '/automations'], ['automations-recipes', '/automations?recipes=all'], ['automation', `/automations/${ORDER}`], ['automation-step', `/automations/${ORDER}`], ['automation-add', `/automations/${ORDER}`],
  // the guided setup (W50 to W52) and every way connecting WhatsApp can stop (W53)
  ['setup', '/setup'], ['setup-whatsapp', '/setup?step=whatsapp'], ['setup-store', '/setup?step=store'], ['setup-payments', '/setup?step=payments'], ['setup-rules', '/setup?step=rules'], ['whatsapp-problems', '/settings/whatsapp-problems?code=number-registered-elsewhere'],
  ['automation-runs', `/automations/${ORDER}/runs`], ['automation-run', `/automations/${ORDER}/runs`],
  // access: a new request to support (its own screen on a phone), help, the shortcuts, an address that leads nowhere, the
  // steps after the email is confirmed
  ['support-new', '/support?new=1&from=/orders'], ['support-details', `/support/${ORDER}`], ['support-search', '/support'], ['help', '/help'], ['help-menu', '/orders'], ['whats-new', '/help'], ['shortcuts', '/help'], ['unknown-page', '/orders/1048/old'], ['unknown-page-search', '/shop/1048'], ['verified-setup', '/verified'],
]

/** Signed out. */
export const WEB_GUEST = [
  ['sign-in', '/sign-in'], ['sign-up', '/sign-up'], ['forgot-password', '/forgot-password'],
  ['reset-password', '/reset-password?token=demo&email=owner@example.test'], ['invite', '/invite/demo-token'], ['verified', '/verified'],
  // the daily summary's unsubscribe link (#226): a good one, and a broken one
  ['unsubscribe', `/unsubscribe?u=${ORDER}&w=${ORDER}&signature=${'ab12'.repeat(16)}`], ['unsubscribe-invalid', '/unsubscribe?u=someone'],
  // the code step, "check your email", an address that leads nowhere
  ['two-factor', '/sign-in'], ['two-factor-recovery', '/sign-in'], ['forgot-sent', '/forgot-password'], ['unknown-page-guest', '/nothing/here'],
  // what a shop's customer opens: a payment link in each state, and an order's steps
  ...['open', 'paid', 'expired', 'cancelled', 'refunded', 'failed', 'missing'].map((s) => [`pay-${s}`, `/pay/${PAY(s)}`]), ['track', `/track/${TRACK('out')}`], ['track-placed', `/track/${TRACK('placed')}`], ['track-cancelled', `/track/${TRACK('cancelled')}`],
]

/** Signed-out forms submitted with mistakes: the error summary, the field errors, where the keyboard lands. */
export const WEB_INVALID = ['sign-in', 'sign-up', 'forgot-password', 'reset-password']

/** Mock state → the pages worth seeing in it (see mockApi). */
export const WEB_STATES = {
  // the order form in a chat (#112): every state of it (orderForm.mjs)
  ...Object.fromEntries(ORDER_FORM_STATES.map((state) => [state, ['inbox-order']])),
  // a workspace where Campaigns is not turned on (#32): the page says so, and the menu has no Campaigns
  featureoff: ['campaigns'],
  // billing: day 8 of the trial, a limited workspace with an invoice to pay (the banner shows on every page), a cancellation waiting
  trial: ['settings-billing'],
  pastdue: ['settings-billing', 'home', 'campaign-new'],
  cancelling: ['settings-billing'],
  // a teammate is typing, and the reply meets 409 conversation-changed
  collision: ['inbox-chat'],
  // phones masked (#85: no search, no copy), team settings read-only; and a blocked customer (profile and inbox panel)
  masked: ['contacts', 'contact', 'inbox-chat', 'orders', 'settings-team-hours', 'confirmations-calls', 'order-labels'],
  blocked: ['contact', 'inbox-customer'],
  empty: ['reports-profit', 'reports-couriers', 'reports-ads', 'reports-live', 'reports-quality', 'report-confirmation', 'settings-chat-links', 'settings-chat-links-button', 'reports', 'reports-funnel', 'reports-agents', 'reports-campaigns', 'reports-costs', 'settings-message-costs', 'settings-report-emails', 'settings-team-hours', 'settings-team-hours-assignment', 'settings-team-hours-teams', 'settings-team-hours-panel', 'settings-quick-replies', 'settings-tags', 'settings-custom-fields', 'contacts-import', 'settings-audit', 'contacts', 'campaigns', 'home', 'inbox', 'confirmations', 'orders', 'results', 'settings-whatsapp', 'settings-stores', 'settings-team', 'support', 'returns', 'confirmations-calls', 'comments', 'duplicates', 'notifications', 'automations', 'automation-runs', 'campaign-consent', 'settings-shipping', 'settings-payments', 'settings-selling', 'settings-ai', 'settings-costs-products', 'settings-developers', 'settings-privacy'],
  notifyoff: ['notifications'],
  gone: ['widget'],
  firstrun: ['home', 'setup', 'setup-store', 'segments', 'deals', 'tasks', 'products'],
  // reports: an agent sees only their own numbers; the month's budget nearly spent with the hard stop on (the meter,
  // the settings, and a campaign the budget refuses before it is sent)
  agentown: ['reports-agents', 'reports-quality', 'home'],
  budgetstop: ['home', 'settings-message-costs', 'campaign-review'],
  error: ['home', 'order', 'returns', 'confirmations-calls', 'reports', 'reports-costs', 'reports-profit', 'reports-live', 'settings-audit', 'contacts', 'inbox', 'confirmations', 'orders', 'results', 'settings-whatsapp', 'comments', 'duplicates', 'notifications', 'campaigns', 'automations', 'automation', 'segments', 'deals', 'tasks', 'products', 'contact', 'confirmations-settings', 'settings-risk', 'settings-shipping', 'settings-payments', 'settings-selling', 'settings-ai', 'settings-costs-products', 'settings-developers', 'settings-privacy', 'support', 'support-ticket'],
  loading: ['reports', 'reports-agents', 'reports-profit', 'reports-live', 'home', 'inbox', 'inbox-chat', 'confirmations', 'orders', 'results', 'report-confirmation', 'order', 'returns', 'confirmations-calls', 'order-labels', 'comments', 'campaigns', 'campaign', 'automations', 'automation', 'contact', 'segments', 'deals', 'tasks', 'products', 'confirmations-settings', 'settings-ai', 'settings-features', 'support', 'support-ticket'],
  closed: ['inbox-chat', 'inbox-template'],
  closedsheet: ['inbox-chat'],
  // the confirmation template isn't approved in the saved language: the notice with its button, and the reminder's field
  wronglanguage: ['confirmations-settings'],
  // order ops: a delivered order with its shipping timeline, and a confirmed one waiting for "Book shipment"
  // a campaign over the daily limit: part 1 sent, the rest waiting for tomorrow (#554)
  parts: ['campaign', 'campaigns'],
  // WhatsApp: the screen as it was (Connect WhatsApp not turned on), one number, and the provider return while it
  // connects, refused (the number is on WhatsApp elsewhere), over the plan, and connected (the test-message step)
  walegacy: ['settings-whatsapp', 'whatsapp-problems', 'settings-whatsapp-delete'],
  // the stores feature is off (production's default): Home's setup checklist has no store step, nor the guided setup
  nostores: ['home', 'setup'],
  wasingle: ['settings-whatsapp', 'inbox', 'settings-whatsapp-connect'],
  // the seller's own Meta app: details missing, waiting for the first message, the address to paste, arrived, a token that ends, refused, and on the older page
  oaneeds: ['settings-whatsapp', 'settings-whatsapp-own-app'], oamanual: ['settings-whatsapp-own-app'], oagreen: ['settings-whatsapp-own-app', 'settings-whatsapp-edit'], oaends: ['settings-whatsapp-own-app'],
  oarefused: ['settings-whatsapp-own-app-new'], oaoldneeds: ['settings-whatsapp'],
  waconnecting: ['settings-whatsapp-return'],
  wafailed: ['settings-whatsapp-return'],
  walimit: ['settings-whatsapp-return'],
  waconnected: ['settings-whatsapp-return'],
  shipped: ['order'],
  book: ['order'],
  // growth: the shared feature pages. Campaigns in a bigger plan, for an owner (W60) and for a member; Campaigns announced (M9)
  featurelocked: ['campaigns'],
  featuremember: ['campaigns'],
  featuresoon: ['campaigns'],
  featurenew: ['automations'],
  // Trik cannot be reached, and is being updated (C8)
  down: ['home'],
  updating: ['home'],
  // back from a checkout the gateway hasn't answered about, and one it refused
  paying: ['settings-billing-return'],
  payfailed: ['settings-billing-return'],
  ticketclosed: ['support-ticket'],
  ticketmissing: ['support-ticket'],
}

const HQ_WS = `/workspaces/${ORDER}`
export const ADMIN = [
  ['overview', '/'], ['desk', '/desk'], ['desk-ticket', `/desk/${ORDER}`], ['workspaces', '/workspaces'], ['workspaces-panel', '/workspaces'],
  // one workspace, a tab at a time (H4, H5, H25 to H29)
  ['workspace', HQ_WS], ['workspace-billing', `${HQ_WS}?tab=billing`], ['workspace-billing-credit', `${HQ_WS}?tab=billing`], ['workspace-members', `${HQ_WS}?tab=members`], ['workspace-channels', `${HQ_WS}?tab=channels`],
  ['workspace-features', `${HQ_WS}?tab=features`], ['workspace-features-override', `${HQ_WS}?tab=features`], ['workspace-support', `${HQ_WS}?tab=support`], ['workspace-audit', `${HQ_WS}?tab=audit`], ['workspace-timeline', `${HQ_WS}?tab=timeline`], ['workspace-suspend', HQ_WS],
  // starting a new shop: fresh, the reason and the code, what came back when two of the set didn't turn on
  ['workspace-start', `${HQ_WS}?tab=start`], ['workspace-start-ask', `${HQ_WS}?tab=start`], ['workspace-start-failed', `${HQ_WS}?tab=start`],
  // feature flags (H21 to H24): a rollout, picks that have no effect yet, a change being written, the emergency off
  ['features', '/features'], ['features-panel', '/features'], ['feature', '/features/campaigns'], ['feature-picks-ignored', '/features/commerce_sheets'], ['feature-change', '/features/campaigns'], ['feature-emergency', '/features/campaigns'], ['feature-stopped', '/features/deposit_links'],
  ['releases', '/releases'], ['releases-panel', '/releases'], ['releases-schedule', '/releases'], ['plans-features', '/plans/features'], ['plans-features-change', '/plans/features'],
  ['plans', '/plans'], ['plans-edit', '/plans'], ['plans-confirm', '/plans'], ['coupons', '/coupons'], ['coupons-new', '/coupons'], ['users', '/users'], ['users-panel', '/users'], ['user', `/users/${ORDER}`],
  ['health', '/health'], ['operations', '/operations'], ['announcements', '/announcements'], ['reels', '/reels'], ['reels-new', '/reels'], ['status', '/status'], ['deletions', '/deletions'], ['deletions-panel', '/deletions'], ['audit', '/audit'], ['audit-panel', '/audit'], ['lab', '/lab'], ['staff', '/staff'],
  ['menu', '/'], ['search', '/'],
]
export const ADMIN_STATES = {
  empty: ['overview', 'desk', 'workspaces', 'users', 'audit', 'deletions', 'coupons', 'plans', 'features', 'releases', 'announcements', 'lab', 'reels'], error: ['overview', 'workspaces', 'workspace', 'health', 'features', 'feature', 'releases', 'plans-features', 'desk', 'reels'], loading: ['overview', 'workspaces', 'feature'],
  // every release held: the banner on the list and on the calendar
  paused: ['releases', 'features'],
  ignored: ['feature-picks-ignored'],
  starthalf: ['workspace-start'],
  startunasked: ['workspace-start'],
  startdone: ['workspace-start'],
  startdown: ['workspace-start'],
}

/** Arabic at the root, English under /en. */
export const LANDING = [
  ['home', '/'], ['features', '/features'], ['feature-confirmation', '/features/confirmation'], ['feature-risk', '/features/risk'], ['feature-inbox', '/features/inbox'], ['feature-stores', '/features/stores'],
  ['how-it-works', '/how-it-works'], ['pricing', '/pricing'], ['privacy', '/privacy'], ['terms', '/terms'],
  // The Help Center, built from docs/guides: the list, a guide with tables and a guide with anchors the app links to.
  ['help', '/help'], ['help-confirmation-board', '/help/confirmation-board'], ['help-message-templates', '/help/message-templates'],
  ['not-found', '/404.html'],
]

/**
 * Failures we know about and have a plan for: reported, not counted. Each entry is [pattern of the screenshot path,
 * why], for example [/^admin\/audit-(ar|en)-390\.png$/, 'not laid out for phones yet (#123)']. Keep this list short
 * and delete an entry with the fix: the run says when an entry no longer matches a failure.
 */
export const KNOWN_FAILURES = []

/** Error pages that are looked at on purpose: name → the status they must show (anywhere else an error page fails the shot). */
export const EXPECTED_ERRORS = { 'not-found': 404 }

/** The kit preview pages (development pages: the visual build includes them). */
export const WEB_KIT = [['kit', '/dev/kit'], ['kit-frame', '/dev/frame'], ['kit-motion', '/dev/motion']]

/**
 * The pages also shot in the dark theme (`<page>.dark-…`) and at tablet width (1024 px: the rail stays, the side
 * and end panels fold): the shell and one screen of each kind, not every page. Add a page here when it is redrawn.
 */
export const ALSO = {
  web: ['orders-filters', 'orders-export', 'orders-selected', 'returns', 'inbox-by-order', 'command-search', 'notifications-panel', 'home', 'inbox', 'inbox-chat', 'confirmations', 'confirmations-selected', 'confirmations-drawer', 'confirmations-calls', 'orders', 'order', 'order-new-filled', 'returns-open', 'order-labels', 'contacts', 'more', 'settings', 'settings-team', 'reports', 'reports-profit', 'report-confirmation', 'reports-funnel', 'reports-couriers', 'reports-agents', 'reports-live-agent', 'reports-quality-review', 'reports-campaigns', 'reports-campaign', 'reports-ads', 'reports-costs', 'results', 'campaigns', 'shell-status', 'kit', 'kit-frame', 'kit-motion', 'sign-in', 'inbox-customer', 'inbox-filters', 'inbox-create-order', 'inbox-assist', 'comments', 'comment', 'duplicates', 'notifications', 'widget', 'campaign', 'campaign-review', 'campaign-consent', 'automations', 'automation', 'automation-step', 'automation-run', 'setup-store', 'whatsapp-problems', 'contacts-panel', 'contact', 'contacts-import', 'contacts-import-check', 'segments', 'deals', 'deals-list', 'tasks', 'task', 'products', 'product', 'settings-profile', 'settings-security', 'settings-two-factor-code', 'settings-workspace', 'confirmations-settings', 'settings-whatsapp', 'settings-stores', 'connect-woocommerce', 'connect-woocommerce-broken', 'settings-risk', 'settings-shipping', 'settings-privacy', 'settings-audit', 'settings-organisation', 'settings-billing', 'settings-billing-invoice', 'settings-billing-plan', 'settings-team-invite', 'settings-team-role', 'settings-quick-replies', 'settings-quick-replies-new', 'settings-tags', 'settings-tags-new', 'settings-custom-fields', 'settings-custom-fields-new', 'settings-team-hours', 'settings-team-hours-assignment', 'settings-team-hours-teams', 'settings-team-hours-team-new', 'settings-branches', 'settings-branches-open', 'settings-team-hours-panel', 'settings-team-hours-agent', 'settings-whatsapp-connect', 'settings-whatsapp-edit', 'settings-whatsapp-test-message', 'settings-whatsapp-templates', 'settings-whatsapp-template-new', 'settings-whatsapp-template-rejected', 'settings-whatsapp-library', 'settings-whatsapp-library-use', 'settings-chat-links', 'settings-chat-links-new', 'settings-chat-links-qr', 'settings-chat-links-button', 'settings-message-costs', 'settings-report-emails', 'settings-report-emails-new', 'settings-two-factor', 'settings-two-factor-codes', 'settings-team-new-role', 'settings-shipping-rate', 'settings-shipping-courier', 'settings-payments', 'settings-payments-connect', 'settings-selling', 'settings-selling-discount', 'settings-ai', 'settings-ai-review', 'settings-ai-question', 'settings-costs-products', 'settings-costs-products-new', 'settings-developers', 'settings-developers-key', 'settings-developers-webhook', 'settings-features', 'settings-store-sheet', 'settings-store-developer', 'settings-social', 'settings-social-rule', 'sign-up', 'forgot-password', 'forgot-sent', 'reset-password', 'two-factor', 'invite', 'verified', 'verified-setup', 'unsubscribe', 'support', 'support-ticket', 'support-new', 'support-details', 'help', 'help-menu', 'shortcuts', 'unknown-page', 'unknown-page-search', 'unknown-page-guest', 'pay-open', 'pay-paid', 'pay-expired', 'track', 'billing-invoice-print'],
  admin: [
    'overview', 'desk', 'desk-ticket', 'workspaces', 'workspace', 'workspace-billing', 'workspace-members', 'workspace-channels', 'workspace-features', 'workspace-start', 'workspace-support', 'workspace-audit', 'workspace-timeline', 'features', 'feature', 'feature-change', 'releases', 'plans-features', 'plans', 'coupons',
    'users', 'user', 'health', 'operations', 'announcements', 'reels', 'status', 'deletions', 'audit', 'lab', 'staff', 'sign-in',
  ],
  landing: ['home', 'features', 'feature-confirmation', 'feature-risk', 'feature-inbox', 'feature-stores', 'how-it-works', 'pricing', 'privacy', 'terms', 'help', 'help-confirmation-board', 'not-found'],
}
export const TABLET = { width: 1024, height: 768, phone: false }
/** A small laptop: the pages in FITS are also shot there, and none of their tables may scroll sideways. */
export const LAPTOP = { width: 1280, height: 800, phone: false }
export const FITS = ['orders']

export const VIEWPORTS = [
  { width: 1440, height: 900, phone: false },
  { width: 390, height: 844, phone: true },
]
export const LOCALES = ['ar', 'en']

/** Every screenshot of an app as a job: { name, url, locale, viewport, state, variant }. */
export function jobsFor(app) {
  const jobs = []
  for (const locale of LOCALES) {
    for (const viewport of VIEWPORTS) {
      const push = (job) => jobs.push(job)
      // every page in the light theme; the ALSO pages again in the dark theme, and (below) at tablet width
      const add = (name, url, state, variant) => {
        push({ app, name, url, locale, viewport, state, variant })
        if (!variant && ALSO[app]?.includes(name)) {
          push({ app, name, url, locale, viewport, state, variant: 'dark', theme: 'dark' })
          if (viewport === VIEWPORTS[0]) for (const theme of ['light', 'dark']) push({ app, name, url, locale, viewport: TABLET, state, variant: theme === 'dark' ? 'dark' : undefined, theme })
        }
      }
      if (app === 'web') {
        for (const [n, u] of WEB) add(n, u, 'data')
        if (viewport === VIEWPORTS[0]) for (const n of FITS) push({ app, name: n, url: WEB.find((p) => p[0] === n)[1], locale, viewport: LAPTOP, state: 'data', fits: true })
        for (const [n, u] of WEB_GUEST) add(n, u, 'guest')
        for (const [n, u] of WEB_KIT) add(n, u, 'guest')
        for (const n of WEB_INVALID) add(n, WEB_GUEST.find((p) => p[0] === n)[1], 'guest', 'invalid')
        for (const [state, names] of Object.entries(WEB_STATES)) for (const n of names) add(n, WEB.find((p) => p[0] === n)[1], state, state)
      } else if (app === 'admin') {
        for (const [n, u] of ADMIN) add(n, u, 'data')
        add('sign-in', '/sign-in', 'signedout')
        for (const [state, names] of Object.entries(ADMIN_STATES)) for (const n of names) add(n, ADMIN.find((p) => p[0] === n)[1], state, state)
      } else {
        for (const [n, u] of LANDING) if (n !== 'not-found' || locale === 'ar') add(n, locale === 'en' ? `/en${u === '/' ? '' : u}` : u, 'data')
      }
    }
  }
  return jobs
}
