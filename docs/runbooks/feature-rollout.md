# Releasing a feature from Trik HQ

A release puts the whole app on the server. **HQ › Features** then decides which shops have each feature, and when. This is
how to do that: for a few shops, for a plan, in steps, at a date, and how to stop it.

Nothing here deletes data. Turning a feature off hides it and refuses it; turning it on again brings everything back.

- **Who may do it:** owners and admins of Trik HQ. What each plan includes (**Plans and features**) is for owners only.
- **What every change asks for:** a reason, and a fresh code from your authenticator app. Both are in the audit log.
- **When it takes effect:** within seconds. Times are Cairo time.

## Before you start

1. **Check what the feature needs on the server** (a real courier account, ClamAV, a payment gateway): the table "Turning features on"
   in the release notes, for example [`v1.8.0.md`](../releases/v1.8.0.md#4-turning-features-on). HQ can't check that for you.
2. **Open HQ › Features** and find it by name or key. The page shows who has it now, what it needs, and what is planned.
3. **"The server's setting"** means HQ decides nothing yet: the setting on the server does (`FEATURE_*`, mostly off).
   A workspace's own override still counts. The first time you choose something else and save, HQ takes over.

## Who wins

When two things disagree, the first line that applies decides:

1. **Emergency off**: off for everyone, System Lab included.
2. **The workspace's own override**, on or off, until its end date.
3. **System Lab** workspaces: on.
4. **The feature's rule**: off, picked customers, by plan, or everyone (perhaps only a percent so far).
5. **The server's setting.**

Then everything the feature needs must be on too, or it is off. Today: deposit payment links need deposits, deposits need risk
actions, risk actions need the refusal risk score; WooCommerce, Google Sheets and the custom store API need the store
connection; the AI agent needs the AI assistant.

HQ › Workspaces › a workspace › **Features** says which line decided, for each feature.

## A usual release, start to end

### 1. Try it in the System Lab

Lab workspaces have every feature, so there is nothing to turn on. Walk through the guide of that feature once in Arabic
and once in English.

### 2. Pilot: a few shops you can call

1. Open the feature. Under **Who gets it**, choose **Picked customers**.
2. Set **Stage label** to **Pilot**, and leave **What sellers see without it** on **Hidden**.
3. **Review and save**. If the feature needs another one, tick **Turn on what it needs in the same change**.
4. Under **Also these customers**, **Pick** each shop.

A picked customer has no effect while the feature is on **The server's setting** or **Off**: save **Picked customers** first.
To give one shop a feature for a few weeks only, use an override with an end date instead: the workspace's page › **Features** ›
**Override**.

Stay here at least a week. Look at HQ › Health, failed jobs in Operations, and the support desk, and call the shops.

For a **new** shop, use the next section instead: everything it starts with, in one go.

### 3. Announce it (optional)

1. Choose what the other shops see: **Hidden**, **Coming soon** (with a day if you are sure of it), or **Locked, with upgrade**.
2. Save. The label, what sellers see and the expected day change at once, also when the rest of the change has a later date.

### 4. A plan, or everyone

1. Choose **By plan** and tick the plans, or choose **Everyone**. Picked customers keep it.
2. Choose when it starts:
   - **Now.**
   - **On a date**: it starts at that minute, even if the scheduler is down.
   - **In steps**: each step has a higher percent and a later time, for example 10% on Sunday, 50% on Wednesday, 100% a week
     later. A shop that got it in one step keeps it in the next.
3. Read **What it does**: how many workspaces it turns on for and off for. If a number surprises you, stop and look again.
4. **Review and save.** The change is in HQ › **Releases** until its time.

Prefer Sunday to Wednesday, in the morning. Avoid the days before a big sale or a holiday.

### 5. Finish

When everyone has it and it has been quiet for two weeks, set the label to **Live** or **No label**. Update the guide if it says "if
your plan has it".

## Start a shop

HQ › Workspaces › a workspace › **Start** turns on everything a new shop needs, with one reason and one code. The guide:
[Workspaces](../guides/hq/en/workspaces.md#start-a-shop).

- **The set** is in one place, `Modules\Platform\Domain\StarterSet`: 13 features for a shop on EasyOrders, `commerce_woocommerce` or
  `commerce_custom` more for the others, no `commerce` without a store. Everything in it works with nothing from outside Trik.
  Changing it is a code change: a feature after the ones it needs, and its line in HQ's texts (`start.what`), both languages.
- **It writes overrides**, as the Features tab does, one audit entry each. Nothing else works while a feature is on the server's
  setting. So a shop started this way **keeps these features whatever you do to their rules later** (a plan, a roll back, off on a
  day): only an emergency off beats an override. Before selling one of them by plan, decide what these shops keep: the rule's page
  counts them under "override", and **Follow the rules** on the shop's Features tab ends it.
- **Who wins stays as above.** What is on already gets no override. An emergency off is respected, and the feature starts there when
  you lift it. A feature turned off for that shop stays off, one its plan doesn't have stays off, and so does what needs them. A
  paused rollout doesn't stop it: a pause holds planned changes, and this one is made now; the page says the feature is paused.
- **Customers**: turning the set on sends nothing by itself. Confirmation, the risk line, order checks and deposits are off until the
  shop sets them, and campaigns go out when somebody sends them. A shop that had some of these before gets back what it had set up: its
  rules apply to the orders that come in from then on, and back-in-stock messages customers asked for while "Selling in chat" was on
  go out if the product is in stock and the request hasn't lapsed.
- **Pressing it again** does only what is left.
- **"Not possible yet"** is read from the server's settings (`ServerConnections`), yes or no, never a value: 360dialog's partner
  credentials (`D360_PARTNER_*`), the Shopify app, a payment gateway, a real courier, Google Sheets, Trik's Meta app for Instagram
  and Messenger, ClamAV's own address (`CLAMAV_HOST` or `CLAMAV_SOCKET`, not the default `127.0.0.1`), the AI key. It says what is set up, not what
  Meta, Google or Shopify approved: a line that went away still needs the check in the release notes.

## Changing a plan

HQ › **Plans and features** has the whole table. Adding a tick gives the feature to every customer of that plan. Removing one asks
what current customers keep:

| Choice | What happens |
|---|---|
| Keep it until they renew, then lock it | Each shop keeps it until its term ends. The usual choice |
| Keep it for good | Only new customers go without it |
| Lock it for all of them when I save | They lose it at once. They paid for it: use it only for a mistake |

No email goes to these customers by itself: tell them.

## Slowing down

| You want to | Do | What happens |
|---|---|---|
| Hold the next steps | The feature › **Pause rollout** | Planned changes wait. Whoever has it keeps it |
| Go on | **Resume rollout** | Planned changes move later by the length of the pause |
| Go back a step | **Roll back** to a lower percent (0 is allowed) | Shops above it lose it now, and the rollout pauses. Picked customers and overrides keep it |
| Hold every planned release, for example during an incident | **Releases** › **Pause all releases** | Nothing planned happens until you resume. Changes made "now" still apply |
| Move or cancel one planned change | **Releases**, open it: **Move**, **Cancel release** or **Release now** | A paused one still waits after **Release now** |
| Turn a feature off on a day | The feature › **Turn off again on** | It goes off for everyone then, picked customers included. Overrides stay |

## Emergency off

Use it when the feature harms sellers or their customers: wrong messages, wrong amounts, errors on a page they need.

1. The feature › **Emergency off**. Read which other features stop with it. Write the reason, enter the code.
2. It stops for every workspace within seconds: overrides and the System Lab too. Work that was already waiting stays where it is.
3. Write to the shops that used it, and open an incident if customers noticed ([`incident-response.md`](incident-response.md)).
4. After the fix is live, **Lift the emergency off**. Everything returns at once as it was, steps whose time passed meanwhile
   included. To come back slowly, **Roll back** to a lower percent before you lift it.

If only one shop is affected, an override **off** on that workspace is enough.

## What a seller sees at each stage

| Stage in HQ | A shop that has it | A shop that doesn't |
|---|---|---|
| The server's setting, off | Nothing | Nothing |
| Picked customers, hidden | The feature in the menu, with "New" for 14 days or until opened; "Pilot" or "Beta" in Settings › Features if you set the label | Nothing |
| Coming soon | As above | The feature greyed, marked "Soon", with the day if you gave one and **Tell me**: one email when it turns on for them |
| Locked | As above | The feature with a lock, a page that says what it does and names the cheapest plan that has it. The owner can change the plan; the others can **ask the owner**, once a week |
| Rollout in steps | As above | What you chose under "What sellers see without it" |
| Everyone | As above; "New" goes after 14 days | Nobody is without it, except by an override |
| Rolled back, or turned off | The page says it was turned off a moment ago and that nothing was deleted; then as the next column | What you chose |
| Emergency off | The same message, then nothing in the menu | Nothing |

The shop's own people may still not see it: a role without the permission doesn't, and an owner can hide a feature from the
team in Settings › Features.

Sellers never see the percent, your reasons, internal labels or other shops.

## Before you go back to an older release

A release before v1.8.0 doesn't know these rules: a feature that only a rule or an emergency off keeps off would come back on.
Run the guard first: [`v1.8.0.md`](../releases/v1.8.0.md#5-rolling-back).

## If something looks wrong

| You see | Why | Do |
|---|---|---|
| You picked a shop and it still doesn't have it | The feature is on the server's setting or off; something it needs is off there; or the shop has an override off | The workspace's **Features** tab says which |
| "Something it needs is off…" when you save | The need covers fewer shops than your change | Tick **Turn on what it needs in the same change** |
| "Some customers would lose a feature their plan includes" | You took a plan out | Do it on **Plans and features** |
| Someone else changed the feature meanwhile | Two people on one feature. Nothing was saved | Read how it is now, then press the button again |
| On, but its page answers with an error | The server part is missing (a key, a scanner, a gateway) | Turn it off for that shop, finish the step in the release notes |
| Deposit payment links stay off | The code refuses them in production until a real gateway exists | Nothing to do in HQ |

How it works inside: the Platform module's README, "Feature flags v2".
