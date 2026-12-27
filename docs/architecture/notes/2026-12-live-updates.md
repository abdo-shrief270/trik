# Live updates: how a change reaches the screens

Everything goes through one Centrifugo connection per browser tab. The server picks the channels when it signs the token
(`POST /v1/realtime/token`); a browser can't subscribe to anything itself.

| Channel | Who is on it | What it carries |
|---|---|---|
| `workspace:everyone` | every signed-in person | "this area changed", for everybody: announcements, maintenance, features |
| `workspace:{id}` | every member of the workspace | "this area changed": features, the workspace itself |
| `workspace:{id}:{area}` | members whose role can see that area (`config/live.php`) | "this area changed" |
| `inbox:{id}` | members who can see conversations or orders | events with ids (`conversation.updated`, `order.updated`…) |
| `user:{id}` | that person, in every workspace | badges, notifications |

**"This changed" (`App\Support\Realtime\Live`).** `{"type": "changed", "area": "features"}`: no id, no name, nobody's name. The screen
reads the API again, which answers what that person may see. In code: `Live::changed($workspaceId, 'features')`, `Live::everyone('notices')`,
`Live::person($userId, …)`. It is told after the commit of the outermost transaction, once per area.

**A burst is two messages** per channel and area every two seconds, however many workers write. The first change is told at once. The
second carries `again`: look once more when those two seconds are over, and everything until then is in that look. The rest says
nothing. So an import of 10,000 orders costs a message a second, not 10,000, and its last change is never missed.

**On the screen:** `useLive('features', refresh)` (`apps/web/layers/ui/composables/useLive.ts`). It reads soon after a message, one read at a
time, at most every three seconds during a burst; not while the tab is hidden (then when somebody looks again); after a gap that
Centrifugo's history didn't fill; and every minute only while there is no connection. A screen never sets a timer of its own beside it.
When live updates have been away for ten seconds, a quiet line above the page says so (`AppBanners`).

**What begins or ends by the clock** (a planned announcement, a planned release) is written by nobody at that moment:
`platform:features-tick` looks a minute ahead and queues a job for that very second (`Platform\Application\Turning`).

**A new area:** a line in `config/live.php` with the permissions that open it (null: every member), `Live::changed()` where it changes, and
`useLive()` where it shows. No new Centrifugo namespace: the server's `centrifugo.json` only changes with an Ansible run, and a token
with a channel of an unknown namespace is refused altogether (102), the person's other channels with it.
