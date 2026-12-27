---
title: Customers
description: Read a customer's profile and value, flag or block a customer, merge duplicates, add your own fields, and import or export your contacts.
order: 10.5
updated: 2026-12-26
---

# Customers

## What it's for

**Customers** lists every customer who wrote to your WhatsApp number or placed an order, newest first. Each customer
has one profile: who they are, what they are worth to your store, whether they tend to refuse orders, and everything
that happened with them.

Open **Customers** from the icon menu on a computer; on a phone, choose **More**, then **Customers**. The side panel
holds **All customers** and **Imports and exports**, and [segments](./segments.md), [deals](./deals.md),
[tasks](./tasks.md) and **Duplicates** if they are on for your workspace.

Everyone who can see customers can open a profile. Editing, flagging and blocking are for owners, admins, supervisors
and agents. Importing is for owners, admins and marketers. Exporting and custom fields are for owners and admins.

Some roles see phone numbers and emails partly hidden (for example +2010••••5678). They can't copy a number, call it
or search by it: the list says "Phone numbers are partly hidden for your role, so search by number is off. Ask the owner
or an admin if you need the full numbers."

## Find a customer

1. Open **Customers**.
2. Type in **Search customers**: a name (2 letters or more), or a phone number or its start (at least 4 digits;
   010…, +20… and Arabic digits all work). Roles that see numbers partly hidden search by name only.
3. To narrow the list, choose filters in the side panel (on a smaller screen or a phone, choose **Filters** first): **Tier**,
   **Risk flags**, **Marketing messages** or **Utility messages** (**Opted in**, **Opted out** or **Not recorded**),
   **Tags**, or **Blocked only**. They add up; each takes one choice, and another one replaces it. Under a phone's search
   box, the tiers, **Any flag** and **Blocked only** are one press away.
4. A filter typed in the search box is offered under it: type "vip" and choose **Tier: VIP**.
5. The filters that are on show under the search box: choose one to take it off, or **Clear all**.
6. Choose a row. On a computer, the customer opens beside the list with **Open chat** and **Profile**; on a phone, the
   row opens the profile.

Each row shows the customer's tier, their **Orders**, the **Delivered** and **Refused** shares, and their risk flags,
so you can spot a VIP or a customer who refuses at the door without opening the profile. A name search looks through
the 200 newest matches.

If you build [segments](./segments.md), **Save as segment** (on a phone, at the top of **Filters**) keeps the filters you set
as a group that updates itself. On a phone your segments are tabs with a star; each opens its own list.

## Add a customer by hand

Customers are added when they write or order. To add one yourself (owners, admins, supervisors and agents):

1. In **Customers**, choose **Add customer**.
2. Type the **Phone**, and the **Name**, **Email** and **Language** if you have them.
3. Choose **Add customer**. If the number is already a customer, Trik says so and offers **Full profile**.

## Read a profile

The top of the profile shows the name, the phone number, the tier, the tags, and the **Blocked** label and risk flags
when there are any. **Open chat** opens the conversation, **Orders** lists the newest orders (**All their orders** opens
the orders list for this number), and **Notes** holds your team's notes about the customer.

**Details** shows the email, the **Language** Trik writes to the customer in, **First seen**, the first and last order,
who the conversation is **Handled by**, and your custom fields. To change them:

1. Choose **Edit**.
2. Change the **Name**, **Email**, **Language** or any custom field. The phone number never changes.
3. Choose **Save**. The change shows in **Activity** with the name of who made it.

**Messaging consent** shows whether the customer agreed to marketing messages (see
[Campaigns and consent](./campaigns.md#consent)).

<a id="value"></a>

## Customer value and tiers

The numbers at the top of the profile are worked out from the customer's orders with you:

| Tile | What it counts |
|---|---|
| **Orders** | Every order, with how many are still open. |
| **Delivered** | The share of orders that reached the door and were accepted. |
| **Refused** | The share of orders that reached the door and were refused. |
| **Paid in total** | The value of the delivered orders. |
| **Average order** | The delivered value divided by the delivered orders. |
| **Returned** | Orders sent back after the customer had accepted them. |

Rates count only orders that reached the door, so open and cancelled orders don't change them.

| Tier | Who gets it |
|---|---|
| **New** | Fewer than 2 delivered orders. |
| **Regular** | 2 delivered orders or more. |
| **VIP** | 5 delivered orders or more, or 5,000 EGP delivered. |

<a id="flags"></a>

## Risk flags

A flag warns your team wherever the customer shows: in the inbox and on the profile.

| Flag | Meaning |
|---|---|
| **Refuses orders** | The customer refused 2 orders or more, or half of their finished orders once they have 2 or more. |
| **High-risk order** | An open order of theirs is at or above your refusal-risk line (see [Refusal risk](./refusal-risk.md)). |
| **Flagged by the team** | Someone on your team added it, with a reason. |

To add your own flag, choose **Flag this customer** (at the top of the profile it is **Flag**), write why, and choose
**Add flag**. **Remove the flag** takes it off. The first two flags are worked out by Trik from the orders; they go
away by themselves when the reason does.

<a id="block"></a>

## Block a customer

1. On the profile choose **Block** (in the inbox: the three dots next to the customer's name, then **Block**).
2. Write a **Reason (optional)**. Only your team sees it.
3. Choose **Block customer**.

After that Trik sends this customer no automatic messages: no order confirmations, reminders, shipping updates or
campaigns. Their conversation leaves the inbox list. Their messages are still received, and a reply your team writes by
hand still goes out. An open order stays open: blocking doesn't cancel it. WhatsApp itself is not told about the block.

**Unblock** on the profile or in the customer panel undoes it. Tick **Blocked only** in **Customers** to list everyone
you blocked.

## The activity timeline

**Activity** lists what happened with the customer, newest first: conversations opened and closed, orders placed,
confirmed, shipped, delivered, returned and cancelled, opt-ins and opt-outs, campaign messages, internal notes, and
what your team did to the profile (edits, blocks, flags, imports, merges). **Open chat** and **Open order** go to the
item. **Load earlier activity** shows older entries.

<a id="duplicates"></a>

## Merge duplicate customers

The same person can end up as two customers, for example after ordering with a second number. Merging keeps one profile
and moves the other one's orders, chats, notes and tasks to it. Trik never merges by itself: you decide every pair.

**Duplicates** shows if it is on for your workspace, for owners, admins and supervisors. Until then it isn't in the menu.

1. Open **Customers** › **Duplicates**. Trik compares phone numbers, emails and full names, and looks again every
   night when your customers changed. Choose **Scan again** to look now; new pairs show on the page after a few minutes.
2. Under **Same person?**, check the two customers. The table shows each field and what it will be **After merging**.
3. The one marked **Keeps the profile** keeps its number and what your team typed, and takes what it is missing from the
   other. Choose **Swap** to keep the other one.
4. Choose **Merge into** with the customer's name. If they are two people, choose **Not the same person** (the pair isn't
   suggested again), or **Decide later**.

Messages from both numbers then open the same customer. An opt-out or a block always carries over to the kept customer;
an opt-in never does.

You can also start from one customer: **Possible duplicate** on the profile, then **Review and merge**, or
**Find duplicates** under the three dots in the inbox's customer panel.

### Undo a merge

1. In **Duplicates**, find the merge under **Recent merges**.
2. Choose **Undo**, then **Undo the merge**. The other customer comes back with their orders, chat and consent.
   If the customer refused messages while the two were one, neither of the two gets campaigns: Trik can't tell which number refused.

You have 24 hours. A merge can't be undone once the kept customer was merged again, or the customer wrote in a new
conversation since.

<a id="custom-fields"></a>

## Custom fields

Custom fields are your own fields on every profile: a birthday, a size, a customer type.

1. Go to **Settings** › **Customer fields** and choose **Add field**.
2. Type the **Field name** and choose the **Type**: **Text**, **Number**, **Date** or **List of choices**.
3. For a list, write the **Choices**, one per line.
4. Check the **Key**: a short name in English letters that imports and exports use. It can't change after you save.
5. Use the arrows to put the fields in the order the profile should show them, then save.

You can have up to 50 fields. When you remove a field its values are hidden, not deleted: add a field with the same
key to see them again.

<a id="import"></a>

## Import contacts

1. Open **Customers** and choose **Import**, or **Imports and exports** in the side panel.
2. Choose a CSV file (up to 5 MB and 50,000 rows) and choose **Check the file**. Nothing is saved yet.
3. Read **Columns Trik recognised**, the first rows and **Rows Trik will skip** (you can download those rows).
4. Tick **Replace existing names, emails and fields with the file's values** only if the file is more correct than
   what your team typed (owners and admins). Without it, the file only fills what is empty.
5. If these customers agreed to marketing messages, tick **These customers agreed to receive marketing messages**
   and the proof statement under it (owners, admins and marketers, where Campaigns is on).
6. Choose the import button (it says how many contacts it will add). A file over 2,000 contacts is finished in the
   background: **Past imports** shows when it is done.

The first row holds the column names, in English or Arabic:

| Column | Names Trik recognises |
|---|---|
| Phone (required) | phone, موبايل, رقم |
| Name | name, الاسم |
| Email | email, البريد |
| Language | language, اللغة (the value is ar or en) |
| A custom field | its **Field name** or its **Key** |

An example file with English column names:

```
phone,name,email,language
01012345678,Mona Ahmed,mona@example.com,ar
+201112345678,Karim Adel,,en
```

The same file with Arabic column names:

```
موبايل,الاسم,البريد,اللغة
01012345678,منى أحمد,mona@example.com,ar
+201112345678,كريم عادل,,en
```

**Past imports**, beside the steps, lists the last 20 with when each was sent and finished. A big file being read shows
how far it is ("7,000 of 18,211 contacts read…"), and a failed one says why.

Numbers can be written any way your customers write them (010…, +20…, 0020…, Western or Arabic digits). One contact
is kept per number: a number that is already a contact is updated, not added twice, and an empty cell never erases
anything. Save the file as CSV in UTF-8; Excel's Arabic CSV works too.

<a id="export"></a>

## Export contacts

1. Open **Customers**. To export only part of the list, filter or search it first: the
   export uses the same filters, and the dialog lists them.
2. Choose **Export**, then **Request export**.
3. Trik builds the file in the background and emails you the link. The file also shows under **Recent exports**
   with **Ready**: choose **Download**.

The file is a CSV that opens in Excel and Google Sheets, with one column per custom field. Files are kept for 72
hours, and a workspace can ask for 5 a day. Someone who sees phone numbers partly hidden gets them hidden in the file too.

## What each status means

| Label | Meaning |
|---|---|
| **Blocked** | No automatic messages go to this customer. |
| **Waiting** | The import or export is in line. |
| **Importing** / **Building** | Trik is working on it. |
| **Done** / **Ready** | The import finished; the export can be downloaded. |
| **Failed** | It did not finish. Try again. |
| **Expired** | The export was deleted after 72 hours. |

## Common problems

### "You can't search by phone number"

Your role sees phone numbers partly hidden, so searching by number is not allowed. Ask an owner or an admin.

### "Nothing to import"

No row has a valid phone number. Check that the column with the numbers is named phone (or موبايل) and that the file
is saved as CSV.

### "Trik couldn't read this file. Save it as CSV (UTF-8), up to 5 MB, and try again."

The file is not a CSV, or it is too large. In Excel use **Save as** and choose CSV UTF-8; split a large list into
several files.

### "This file is no longer available: exports are deleted after 72 hours. Request a new one."

Choose **Request export** again.

### "This file holds phone numbers or emails your role can't see. Request your own export."

A colleague who may see phone numbers made that file. Request an export yourself: yours has the numbers masked.

### A customer still gets my replies after I blocked them

Blocking stops automatic messages only. A reply a team member writes by hand is still sent.

## Related guides

- [The inbox](./inbox.md)
- [Orders](./orders.md)
- [Refusal risk](./refusal-risk.md)
- [Segments](./segments.md)
- [Deals](./deals.md)
- [Follow-up tasks](./tasks.md)
- [Campaigns and consent](./campaigns.md)
- [Team and roles](./team-and-roles.md)
