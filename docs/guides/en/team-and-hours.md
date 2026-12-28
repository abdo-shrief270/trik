---
title: Team and working hours
description: Set your working hours, group people in teams, share out conversations automatically, greet customers and keep reply times in check.
order: 11.5
updated: 2026-12-24
---

# Team and working hours

## What it's for

**Settings** › **Teams and hours** is where you tell Trik how your team works: when you are open, who gets a new
conversation, what a customer hears when nobody is there, and how fast a person should reply.

Everything automatic is off until you turn it on, except marking inactive agents away (see
[Set your status](./team-and-hours.md#agent-status)). With nothing set you are **Always open**, conversations wait in
**Unassigned**, and no automatic message is sent.

Owners and admins change these settings. Everyone else who can see the teams can open the page and read it. It is one
page with four sections: **Teams**, **Team now**, **Assignment & targets** and **Hours & messages**. The names at the top
jump to each one. The **Right now** card says **Open now**, **Closed now** or **Always open**.

The page has one save bar. When you change hours, messages, assignment or targets, choose **Save changes** at the top (at
the bottom on a phone), or **Discard**. Teams and a person's settings have their own windows and save by themselves.

<a id="working-hours"></a>

## Set your working hours

1. Go to **Settings** › **Teams and hours** › **Hours & messages**.
2. Turn on **Set working hours**.
3. For each day, turn the switch on and pick the opening and closing times. A day that is off shows **Closed**.
4. For a split day (10:00 to 14:00, then 17:00 to 22:00) choose **Add hours**. A day takes up to 4 sets of hours.
   Pick **Midnight** as the closing time to stay open until the end of the day.
5. To give every day the same hours, set one day and choose **Copy to all days**.
6. Choose **Save changes**.

Times are in your workspace's time zone. Change it with **Change the time zone** (it opens **Settings** ›
**General**).

Working hours decide three things: who is on shift for automatic assignment, when the away message goes out, and
whether response targets pause while you are closed.

### Closures and holidays

Under **Closures and holidays**, choose **Add a closure**, pick the **First day** (and the **Last day** for more than
one day), give it a name if you like, then choose **Save changes**. The whole day counts as closed, whatever the weekly hours
say. Closures only apply while working hours are on.

<a id="auto-messages"></a>

## Greet customers automatically

In **Hours & messages**, under **Automatic messages**:

1. Turn on **Welcome message**, **Away message**, or both.
2. Write the **Text in Arabic**, the **Text in English**, or both. Trik answers in the language the customer wrote
   in and falls back to the other one.
3. Set **Don't repeat within** (12 hours unless you change it): each customer gets at most one automatic message in
   that period, a welcome or an away message, not both.
4. Choose **Save changes**.

| Message | When it is sent |
|---|---|
| **Welcome message** | A customer starts a conversation, or writes again after it was closed. |
| **Away message** | A customer writes outside your working hours. It replaces the welcome message then. |

Customers who opted out never get these messages. In the inbox an automatic message is marked **Automatic**, it does
not mark the conversation as read, and it does not stop the response clock. The away message needs working hours: with
hours off you are always open, so it is never sent.

<a id="auto-assignment"></a>

## Share out conversations automatically

In **Assignment & targets**, under **Automatic assignment**, pick one and choose **Save changes**:

| Method | What it does |
|---|---|
| **Off** | Conversations wait in **Unassigned** until someone takes them. |
| **Take turns** | Each new conversation goes to the next available agent in turn, so everyone gets the same number. |
| **Least busy first** | Each new conversation goes to the available agent with the fewest open conversations. |

Trik assigns a new conversation, and a reopened one that nobody holds, only to people who are **Online**, on shift and
under their capacity. If nobody fits, the conversation waits in **Unassigned**, and Trik assigns it once someone does.

Once you pick a method other than **Off**, these show under it:

- **Reassign when an agent goes offline** sends that agent's automatically assigned open conversations to someone
  available.
- **Also reassign conversations a person assigned** includes the ones someone assigned by hand. Off, those stay with
  the agent.

**Default capacity** is the most open conversations automatic assignment gives an agent who has no capacity of
their own (empty means no limit). To give one person a different limit, open **Team now**, choose **Edit** next to
them and type a **Capacity** (empty: the workspace default applies; **Team now** then shows "of the workspace
default"). There you can also turn on **Own working
hours** for someone whose shift differs from the workspace's hours.

In a conversation, the customer panel has an **Assignment** section. **Show assignment history** lists every change:
who was assigned, by whom or **Automatic**, and why (**New conversation**, **The customer wrote again**, **Moved to a
team**, **The agent went offline**, **It was waiting and someone had room**,
**The order's branch**, see [Branches](./branches.md)).

## Create teams

A team groups people by what they handle, such as Sales or Support.

1. Go to **Settings** › **Teams and hours** › **Teams** and choose **New team**.
2. Type the **Team name** and tick its **Members**. A person can be in several teams.
3. Under **Assignment in this team**, keep the workspace's rule or pick a different one for this team.
4. Choose **Save team**.

To send a conversation to a team, open it in the inbox, open the customer panel and use **Move to a team**. It joins
that team's queue; if nobody holds it, the team's assignment rule picks one of its members. In the inbox, **Filters**
has a **Team** filter (including **No team**), and you can keep it in a saved view.

Deleting a team leaves its conversations in the inbox with no team.

<a id="agent-status"></a>

## Set your status

Everyone who answers conversations has a status, shown as a dot on your photo at the bottom of the icon bar. Choose your
photo to change it. On a phone it is under **More** › **Your status**. It is in **Settings** › **Profile** too.

| Status | What it means |
|---|---|
| **Online** | New conversations can be assigned to you. |
| **Away** | A short break: you keep your conversations, no new ones arrive. |
| **Offline** | Done for now: no new conversations. |

Everyone starts **Offline**: set yourself **Online** when you start work. With **Mark inactive agents away** on
(it is on unless you turn it off, in **Assignment & targets**, with the time in **Away after**), an online agent whose app has been closed or hidden for the time you
set (10 minutes unless you change it) becomes **Away**, and **Offline** an hour later. Opening the app again brings
you back from an automatic **Away**. It never changes an **Away** or **Offline** you chose yourself.

**Team now** shows everyone's status, their open conversations against their capacity, whether they are **On shift**
and their teams. Owners and admins can change a person's status there for someone who forgot.

<a id="response-targets"></a>

## Set response targets

1. In **Assignment & targets**, under **Response targets**, turn on **First reply**, **Following replies**, or both.
2. Type the time and pick minutes or hours.
3. Leave **Count working hours only** on to pause the clock while you are closed: a message at night is then due the
   next morning.
4. Choose **Save changes**.

The clock starts when a customer writes and stops when a person replies. Automatic messages and order confirmations
don't stop it. In the inbox a waiting conversation shows **Due in** during its last 15 minutes and **Overdue** after
that. Use **Filters** › **Overdue only** to see them, and save it as a view.

Where reports are on for your workspace, **Reports** › **Team** shows **Answered late** and the first reply times for the
days you choose. See [Reports](./reports.md#agents).

A new target applies from each customer's next message.

## What each label means

| Label | What it means |
|---|---|
| **Always open** | Working hours are off: every hour counts as open. |
| **Open now** / **Closed now** | Whether this moment is inside your working hours. |
| **On shift** / **Off shift** | Whether the person's hours (their own, or the workspace's) include this moment. |
| **At capacity** | The person holds as many open conversations as their capacity allows. |
| **Set automatically** | Trik changed the status after the person was inactive. |
| **Overdue** | The customer has waited longer than the response target. |
| **Automatic** | A welcome or away message, or an assignment Trik made. |

## Common problems

### Conversations stay unassigned

Automatic assignment needs someone who is **Online**, on shift and under their capacity. Check **Team now**: people
start **Offline** until they set themselves **Online**.

### "No day has hours yet. Open at least one day, or turn working hours off."

Working hours can't be saved with every day closed. Open a day, or turn **Set working hours** off.

### "These hours overlap. Change one of them."

Two sets of hours on the same day cover the same time. Change one so the second starts when the first ends, or later.

### The away message isn't sent

It goes out only outside working hours, and never to customers who opted out. A customer who already got a welcome or an
away message within the **Don't repeat within** period doesn't get another. Check that **Set working hours** is on.

### I can't search by phone number

Some roles see phone numbers partly hidden (for example +2010••••5678) and can't search by number. Ask the owner or
an admin for a role that shows full numbers.

## Related guides

- [The inbox](./inbox.md)
- [Team and roles](./team-and-roles.md)
- [Workspace settings](./workspace-settings.md)
- [Reports](./reports.md)
