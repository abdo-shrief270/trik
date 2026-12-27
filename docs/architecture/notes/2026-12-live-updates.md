# Live updates: how a change reaches the screens

Everything goes through one Centrifugo connection per browser tab. The server picks the channels when it signs the token
(`POST /v1/realtime/token`); a browser can't subscribe to anything itself.

| Channel | Who is on it | What it carries |
|---|---|---|
| `workspace:everyone` | every signed-in person | "this area changed", for everybody: announcements, maintenance, features |
| `workspace:{id}` | every member of the workspace | "this area changed": features, the workspace itself |
| `workspace:{id}:{area}` | members whose role can see that area (`config/live.php`) | "this area changed" |
| `inbox:{id}` | members who can see conversations and orders | events with ids (`conversation.updated`, `order.updated`, `message.status`…) |
| `inbox:{id}:chats`, `orders:{id}` | members who can see only one of the two | that half of the same events (`LiveChannels::withCopies()`) |
| `user:{id}` | that person, in every workspace | badges, notifications |
| `workspace:hq:{area}` | Trik staff whose role can see that area of HQ (`POST /v1/admin/realtime/token`) | "this area changed", never in which workspace |

**"This changed" (`App\Support\Realtime\Live`).** `{"type": "changed", "area": "features"}`: no id, no name, nobody's name. The screen
reads the API again, which answers what that person may see. It is told after the commit of the outermost transaction, once per area.

**Nobody has to remember it.** `config/live.php` says for every table which area it belongs to, and `TrikPostgresConnection` tells the area
of each write inside a workspace, whichever page, job, webhook or scheduled command it came from. A new table must be listed there
(`LiveTablesTest`), with an area or with why it has none. What isn't written inside the workspace, or isn't a table, says so itself:
`Live::changed($workspaceId, 'features')`, `Live::everyone('notices')`, `Live::person($userId, 'support')`. What a read (a GET of the API) writes down tells nothing, or a screen's own read would make it read again. Not seen are writes the database
does by itself (triggers, `security definer` functions) and what other programs write: the Go dispatcher's counters show with the receipts.

**A burst is two messages** per channel and area every two seconds, however many workers write. The first change is told at once. The
second carries `again`: look once more when those two seconds are over, and everything until then is in that look. The rest says
nothing. So an import of 10,000 orders costs a message a second, not 10,000, and its last change is never missed.

**On the screen:** what is read with `useAsyncData` is in `LIVE_DATA` (`apps/web/app/utils/liveData.ts`): its areas, or why it stands still
(a form is never replaced under the person who is typing). Anything else calls `useLive('features', refresh)`
(`apps/web/layers/ui/composables/useLive.ts`). `tests/unit/liveCoverage.spec.ts` fails for a screen that reads and does neither. It reads soon after a message, one read at a
time, at most every five seconds during a burst; not while the tab is hidden (then when somebody looks again); after a gap that
Centrifugo's history didn't fill; and every minute only while there is no connection. A screen never sets a timer of its own beside it.
When live updates have been away for ten seconds, a quiet line above the page says so (`AppBanners`).

**A read nobody asked for never takes anything away.** While it runs, and when it gets no answer (a lost network, a release, too many requests), the
screen keeps what it has: `refreshQuietly([key])` for a `useAsyncData` key (Nuxt alone empties it), and in a reader of your own an error only where
nothing is shown yet. Let the failure be thrown: `useLive` then tries again by itself after 5, 10, 20… seconds.

**What begins or ends by the clock** (a planned announcement, a planned release) is written by nobody at that moment:
`platform:features-tick` looks a minute ahead and queues a job for that very second (`Platform\Application\Turning`).

**Trik HQ** has the same (`hq` in `config/live.php`, `useHqLive`), over its own address: the edge passes `trikhq.cloud/connection/websocket` to
Centrifugo, behind Cloudflare Access. Every admin request is a row in the audit log, so HQ reads nothing by the clock while it is connected.
The state of the machines is the exception, because queues and memory are measured when they are asked for and a watch that has stopped tells nobody:
Health reads it every 15 seconds, any other page every five minutes (`every` of `useLive`). For the log an open screen is one view: a row per session, address and browser every 15
minutes (`AuditAdminRequest`). The area `health` is told when an alert or a scheduled task goes from one state to another, not by the watch's own writes every minute. A request made while nobody has touched the page for a
minute says so (`X-Unattended`) and doesn't extend the session's 30 idle minutes. Pages read are rows as well, so they don't tell the area `audit`.

**A role that changes** (`Live::accessChanged()`): the person's screens read what they may do again and ask for a new token, and Centrifugo takes
their open connections off the channels the role no longer opens. An app that keeps its old token has it for ten minutes at most.

**A new area:** a line in `config/live.php` with the permissions that open it (null: every member), its tables below, and `useLive()` where it shows. No new Centrifugo namespace: the server's `centrifugo.json` only changes with an Ansible run, and a token
with a channel of an unknown namespace is refused altogether (102), the person's other channels with it.
