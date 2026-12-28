---
title: Branches
description: Say which places each of your branches serves, so every order and its customer's next chat go to the right one.
order: 11.6
updated: 2026-12-28
---

# Branches

## What it's for

If you deliver from two places or more, tell Trik which places each one serves. A new order then goes by itself to the
branch that serves its address, and the customer's next chat goes to that branch's team.

If you ship from one place, you don't need this page.

Branches are there if they are on for your workspace. Until then **Settings** has no **Branches**, or shows it locked. Owners and
admins add and change branches. The rest of the team can see them, except marketers.

## Add a branch

1. Open **Settings** › **Branches** and choose **New branch**.
2. Type its **Name**, for example "Giza branch".
3. Choose its **Team** if one team answers its customers. Teams are made in [Team and working hours](./team-and-hours.md).
4. Under **What it serves**, choose its **Whole governorates**.
5. If two branches share a governorate, leave it out of **Whole governorates**. In **Only some districts** choose the
   governorate, then choose the districts this branch serves.
6. Choose **Save branch**.

A place belongs to one branch. A place another branch already serves can't be chosen, and shows that branch's name beside it.
You can have up to 100 branches.

<a id="the-rest"></a>

## Choose who takes the rest

Turn on **Takes the rest** in one branch. It then gets the orders from every place no other branch serves. Only one branch
can have it: turning it on in another one moves it there.

Without it, orders from those places stay without a branch. The page then says how many governorates have no branch.

## Try an address

Under **Where would an order go?** choose a **Governorate** and a **District**. Trik names the branch and says why.

Trik looks for the district first, then for the governorate, then for the branch that takes the rest.

## See a branch's orders

- **One order:** its page shows the **Branch** with the address.
- **The list:** in **Orders**, under the filters, choose a **Branch**. The number beside each branch is how many orders
  you would see.
- **The report:** in **Reports** › **Funnel**, under **Split by**, choose **Branch**. **Download CSV** then gives a line for each branch.

## Change or delete a branch

Choose the branch in the list, change it and choose **Save branch**. Changes count for new orders, and for an order
whose address changes later. The other orders stay where they are.

**Delete** removes the branch, and first says where new orders from its places go. Its orders stay, without a branch, and you can't bring the branch back.

## Common problems

### An order has no branch

No branch serves its address and none takes the rest, or the order came before you added your branches. If the address
is wrong, fix it on the order's page: Trik chooses the branch again.

### "Another branch took one of these places meanwhile. Choose the places again."

Somebody else on your team saved the same place in another branch while your panel was open. The list now shows whose it is.

### The customer's chat didn't go to the branch's team

The branch has no team, or the chat was already with a team or a person. Only a new chat, or one the customer opens again,
goes to the team by itself.

## Related guides

- [Team and working hours](./team-and-hours.md)
- [Orders](./orders.md)
- [Reports](./reports.md)
