---
title: Customer segments
description: Group customers by rules, such as VIPs or people who haven't ordered in 90 days, and send a campaign to the group.
order: 10.6
updated: 2026-12-26
---

# Customer segments

## What it's for

A segment is a group of customers described by rules: agreed to marketing and no order in 90 days, or VIPs in Cairo. It
keeps itself up to date: a customer joins or leaves as they match.

Use a segment as the audience of a [campaign](./campaigns.md) or as a condition in an [automation](./automations.md).

Segments are there if they are on for your workspace. Until then, **Customers** has no **Segments** in its side panel, or shows it
locked. Owners, admins and marketers build segments. Supervisors and read-only members can look at them.

## Create a segment

1. Open **Customers** › **Segments** and choose **New**.
2. Type a **Name**, and a **Description (optional)** for your team.
3. Under **Customers who match**, choose **Add rule**, or choose what the rule is about under **Add a rule about**.
4. Set the condition and the value, for example **Last order**, **more than … ago**, 90 days.
5. With more than one rule, choose **All of these** or **Any of these**.
6. Check **Matches now**: the count changes as you edit, with the first customers who match.
7. Choose **Save segment**.

**Add group** puts rules inside a group, so you can say "VIP and (Cairo or Giza)". A segment holds up to 30 rules in 3
levels, and a workspace up to 100 segments.

### What a rule can look at

| Group | Rules about |
|---|---|
| **Customer** | Name, email, language, when they were added, tags, tier, risk flags, blocked, and your own customer fields. |
| **Orders** | Orders placed and delivered, total ordered and delivered, last order, a product, the governorate, an abandoned cart. |
| **Messaging** | Marketing and utility consent, and the last message. |

## Make a segment from the customers list

1. In **Customers**, set the filters you want.
2. Choose **Save as segment** above the list, check the name and choose **Save segment**.

A search is not part of the segment, only the filters are.

## Send a campaign to a segment

1. Open the segment. If you changed it, save it first.
2. Under **Use this segment**, choose **Start a campaign**. The new campaign opens with this segment as its
   **Audience**. The button shows if your workspace has campaigns and your role creates them.

Only customers in the segment who may receive the message get it. The list is fixed when the campaign starts.

## Change, copy or delete a segment

Open it from the list. **Not saved** at the top reminds you of changes you haven't saved. The copy button starts a new
segment with the same rules. The bin deletes the segment: the customers stay, and a campaign that already uses it still
goes out.

## Common problems

### The number beside the name is not the number I see now

The list shows the last count. Counts refresh when you open a segment.

### "Counting took too long. Make the rules simpler, or try again."

Use fewer rules, or drop the ones that read every order.

### "Too many counts in a minute. Wait a little and try again."

Trik counts at most 30 times a minute for each person. Wait a moment.

### The campaign reaches fewer people than the segment

Marketing goes only to customers who opted in, and never to blocked customers or people who opted out.

## Related guides

- [Customers](./customers.md)
- [Campaigns and consent](./campaigns.md)
- [Automations](./automations.md)
