---
title: Features and releases
description: Decide who has each feature and when, by plan, by customer, in steps or on a date, see why a workspace has it, and stop a feature that causes harm.
order: 15
updated: 2026-12-26
---

# Features and releases

## What it's for

New code reaches the server switched off for sellers. These pages decide who gets each feature, and when. Nothing here
deletes data: turning a feature off hides it and refuses it, and turning it on brings everything back.

| Page | What it's for |
|---|---|
| **Features** | Every feature: who has it now, and the emergency off |
| One feature's page | Who gets it, the steps and dates, what others see, its history |
| **Plans and features** | Which plan includes which feature, and the plans' limits |
| **Releases** | A calendar of what changes when |
| A workspace's **Features** tab | Why this workspace has a feature or not, and an exception for it |

Every role can look. Owner and admin change features, releases and exceptions. Only the owner changes **Plans and
features**.

Every change needs a **Reason** (at least 3 characters) and a fresh code from your authenticator app. Both the change and
the reason are in the [audit log](./audit-log.md). Times are Cairo time.

The steps of a whole rollout, from the first pilot to everyone, are in the [feature rollout
runbook](../../../runbooks/feature-rollout.md).

<a id="who-wins"></a>

## Who wins

The first line that applies decides:

1. **Emergency off**: off for everyone, System Lab included.
2. The workspace's own exception (override), on or off, until its end date.
3. A System Lab workspace: on.
4. The feature's rule: off, picked customers, by plan or everyone, perhaps only a percent so far.
5. **The server's setting**, when HQ decides nothing about the feature.

Whatever wins, a feature is also off where something it needs is off.

## See where a feature stands

1. Open **Features**. The list is grouped by area. Search by name or key, or filter by **Area**, **Stage**, **Plan** or
   **Sellers see**.
2. Read the line: **Where it stands**, **On for** (how many workspaces, lab left out), **Without it, sellers see** and
   **Next change**.
3. Select it to see **Who has it now** with the number for each rule, and its last changes.
4. Select **Open feature** for its page.

The **Running** switch on the line is the emergency off. It is not how you turn a feature on for sellers.

## Change who gets a feature

1. On the feature's page, under **Who gets it**, choose one:

   | Choice | Who has it |
   |---|---|
   | **Off** | Nobody, except a workspace with its own exception |
   | **Picked customers** | Only the workspaces you name, on any plan |
   | **By plan** | The plans you tick, and picked customers |
   | **Everyone** | Every workspace |
   | **The server's setting** | Nothing is decided here: the setting on the server is used |

   The website and the sellers' guides say that every plan has every feature. **By plan** makes that untrue for the feature: ask the
   Owner first, and have both texts changed.

2. Under **When the change above starts**, choose **Now**, **On a date** or **In steps**. Steps are for **By plan** and
   **Everyone**: each one has a higher percent and a later time. A workspace that is in a step stays in.
3. Under **What sellers see without it**, choose **Hidden**, **Locked, with upgrade** or **Coming soon**. Set the **Stage
   label** if you want one.
4. In **Save your changes**, read **What it does**: how many workspaces it turns on for and off for.
5. If it says something the feature needs is off for some of them, tick **Turn on what it needs in the same change**.
6. Write the **Reason**, select **Save** and enter your code.

The stage label, what sellers see and the expected day change as soon as you save, even when the rest has a later date.

### Pick a customer

1. Under **Also these customers**, search for the workspace in **Pick a customer** and select it.
2. Give the reason and your code. It applies at once.

Picked customers have no effect while the feature is on **The server's setting** or **Off**. The page says so. Save
**Picked customers**, **By plan** or **Everyone** first, and they count.

## Hold, go back or stop

| You want to | Do | What happens |
|---|---|---|
| Hold the next steps | **Pause rollout** on the feature | Planned changes wait. Whoever has it keeps it |
| Go on | **Resume rollout** | Planned changes move later by the length of the pause |
| Go back to a lower percent | The **Roll back** button under the steps | Workspaces above that percent lose it now, and the rollout pauses |
| Turn it off on a day | **Turn off again on**, then **Set a date** | It goes off for everyone then. Exceptions stay |
| Stop it now, everywhere | **Emergency off** | See below |

### Emergency off

Use it when a feature harms sellers or their customers.

1. On the feature's page, select **Emergency off**. Read which other features stop with it.
2. Write the reason and enter your code.

It stops for every workspace within seconds, whatever their plan or exception. Work that was already waiting stays where
it is. After the fix, select **Lift the emergency off**: the feature follows its rule again at once. If only one
workspace is affected, an exception on that workspace is enough.

## Use the releases calendar

**Releases** shows every change with a date. Use **Calendar** or **List**, and filter by feature, stage or for whom.

- **Schedule a release**: choose the feature, for whom, the percent and the time. For several steps, open the feature
  instead.
- Select a release to see what happens and what stands in its way. Then **Move**, **Release now** or **Cancel release**.
  You can also drag it to another day: Trik still asks for a reason.
- **Pause all releases** holds every planned change, for example during an incident. Changes made now still apply.
  **Resume releases** moves the waiting ones later by the length of the pause. A feature paused on its own stays paused.

These are not the code releases on **Operations**.

## Change what a plan includes (owner)

1. Open **Plans**, then **Plans and features** at the top. Only features set to **By plan** are in the table.
2. Tick a feature under a plan to add it, or remove the tick. The plans' limits are at the top of the same table.
3. Read **Before you save**: what changes, and for how many workspaces.
4. If a plan loses a feature, choose **What current customers keep**: until they renew, for good, or nothing.
5. Write the reason, save and enter your code.

New limits count for new subscriptions now, and for current ones at their next renewal. No email goes to these customers:
tell them yourself.

## Make an exception for one workspace

1. Open the workspace, then its **Features** tab. Each line says why the feature is on or off, for example **On for
   everyone**, **A picked customer**, **Turned on here** or **Off for everyone**.
2. Select the feature. Choose **On** or **Off**. **Follow the rules** removes the exception.
3. In **Ends on**, set when it ends. After that the workspace follows the rules again. Empty means no end.
4. Write the **Reason**, select **Save override** and enter your code.

An exception beats the plan and everyone's setting. Two things beat it: the emergency off, and something the feature needs
being off in that workspace.

## Common problems

### I picked a workspace and it still doesn't have the feature

Open its **Features** tab: it says which rule decided. Usually the feature is still on **The server's setting**, something
it needs is off, or the workspace has an exception that says off.

### I can't take a plan out on the feature's page

That changes what paying customers have. Do it on **Plans and features**, which asks what they keep.

### "The numbers changed while you were writing. Look at them again, then save."

Workspaces or rules changed meanwhile. Your changes are still there. Check the new numbers and save again. When
someone else changed the same feature, nothing is saved: Trik shows how it is now, and pressing the button again saves on
top of that.

### A release didn't happen at its time

It is **On hold**: its feature or all releases are paused. **Release now** doesn't pass a pause. Resume first.

## Related guides

- [Workspaces](./workspaces.md)
- [Plans and prices](./plans-and-prices.md)
- [Operations and backups](./operations-and-backups.md)
- [Audit log](./audit-log.md)
