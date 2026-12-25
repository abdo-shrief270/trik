"""Compares what Meta did (services/loadtest) with what Trik's database holds, and prints one table (docs/runbooks/load-test.md).

    check.py <folder of the run>      with plan.json, state.json, truth.gz, watch.jsonl, times.json

Runs in the folder of compose.yml. Ends with 1 when a message is lost, doubled, out of order or sent twice.
"""
import collections, gzip, json, subprocess, sys

folder = sys.argv[1]
read = lambda name: json.load(open(f"{folder}/{name}"))
plan, state, times = read("plan.json"), read("state.json"), read("times.json")
run, seconds = plan["run"], plan["seconds"]


def rows(sql):
    p = subprocess.Popen(["docker", "compose", "--profile", "go", "exec", "-T", "postgres", "psql", "-U", "postgres", "-d", "trik", "-XqAtc", f"copy ({sql}) to stdout"], stdout=subprocess.PIPE, text=True)
    for line in p.stdout:
        yield ["" if x == "\\N" else x for x in line.rstrip("\n").split("\t")]
    if p.wait():
        sys.exit("the database can't be read")


strangers = next(rows("select (select count(*) from workspaces where name not like 'Load test %') + (select count(*) from users where email not like '%@load.test')"))[0]
if strangers != "0":
    sys.exit(f"Refused: {strangers} workspaces or people in the database are not this test's")

wrote, got = {}, {}
for line in gzip.open(f"{folder}/truth.gz", "rt"):
    kind, *f = line.split()
    if kind == "c":
        wrote[f[0]] = int(f[1])
    else:
        got[f[0]] = (int(f[1]), f[2], f[3] == "1", f[4])

checks = []
def check(name, bad, detail):
    checks.append((name, bad == 0, detail if bad == 0 else f"{bad} wrong. {detail}"))

# ---- what customers wrote: each message once, each customer's in the order they were written
stored = collections.defaultdict(list)
for (wamid,) in rows(f"select provider_message_id from whatsapp_messages where direction = 'in' and provider_message_id like 'wamid.load.{run}.%' order by id"):
    number, contact, n = wamid.split(".")[3:]
    stored[f"{number}.{contact}"].append(int(n))
lost = doubled = disordered = extra = 0
for who in wrote.keys() | stored.keys():
    acked, have = wrote.get(who, 0), stored.get(who, [])
    lost += len(set(range(1, acked + 1)) - set(have))
    doubled += len(have) - len(set(have))
    disordered += have != sorted(have)
    extra += len([n for n in set(have) if n > acked])
total = sum(wrote.values())
note = f" ({extra} more are stored whose 200 never reached Meta)" if extra else ""
check("Every message a customer got a 200 for is in the inbox", lost, f"{total:,} messages of {len(wrote):,} customers{note}")
check("None is there twice", doubled, f"{sum(map(len, stored.values())):,} rows")
check("Each customer's messages are in the order they were written", disordered, f"{len(stored):,} conversations")

# ---- campaigns: nobody twice, and Trik knows what happened to each
twice = sum(1 for taken, *_ in got.values() if taken > 1)
check("Nobody got a campaign message twice", twice, f"{len(got):,} people got one")
status, wrong, unread, unknown, open_ = collections.Counter(), 0, 0, 0, 0
delivered = collections.Counter()  # by campaign: what the customers have, which the cost meter counts (each receipt's own check is below)
for phone, state_, wamid, code, campaign in rows("select contact_phone, status, provider_message_id, error->>'code', broadcast_id from whatsapp_broadcast_sends s join workspaces w on w.id = s.workspace_id"
                                       f" where w.name like 'Load test {run} %'"):
    taken, known, answered, receipts = got.pop(phone, (0, "", False, "000"))
    status[state_] += 1
    if state_ in ("queued", "sending"):
        open_ += 1
    elif state_ == "failed":
        unknown += code == "send-outcome-unknown"
        wrong += taken > 0 and code != "send-outcome-unknown"  # Trik says it failed, and the customer has it
    else:
        wrong += taken == 0 or wamid != known
        # what Meta got a 200 for must show: the furthest of the three, whatever order they came in
        unread += ("sent", "delivered", "read").index(state_) < max((i for i in range(3) if receipts[i] == "1"), default=0) if state_ in ("sent", "delivered", "read") else 1
        delivered[campaign] += state_ in ("delivered", "read")
if status and times["on_time"]:
    check("Every campaign message has an outcome", open_, ", ".join(f"{n:,} {s}" for s, n in status.most_common()))
if status:
    check("Trik's outcome is what happened", wrong + (len(got) if times["on_time"] else 0), f"{unknown:,} are marked \"may have arrived\" and are not sent again")
    check("Every receipt that got a 200 is applied", unread, f"{state['receipts']['acked']:,} receipts")

    # the counters a seller sees, and what they are told it costs: made by other statements than the messages' own state
    names = ("queued", "sent", "delivered", "read", "failed", "cancelled")
    counted = {c: tuple(map(int, n)) for c, *n in rows(f"select broadcast_id, {', '.join(f'{chr(34)}{n}{chr(34)}' for n in names)} from whatsapp_broadcast_stats t join workspaces w on w.id = t.workspace_id where w.name like 'Load test {run} %'")}
    real = {c: tuple(map(int, n)) for c, *n in rows("select broadcast_id, " + ", ".join(f"count(*) filter (where status = '{n}')" for n in names) +
                                                    f" from whatsapp_broadcast_sends s join workspaces w on w.id = s.workspace_id where w.name like 'Load test {run} %' group by 1")}
    check("Each campaign's counters are its messages'", sum(counted.get(c) != n for c, n in real.items()), f"{len(real)} campaigns")
    meter = {c: (int(n), int(cost)) for c, n, cost in rows("select broadcast_id, billable + free, cost_micros - billable::bigint * (select rate_micros from message_costs_rates where market = 'egypt' and category = 'marketing'"
             f" and effective_from <= current_date order by effective_from desc limit 1) from message_costs_broadcasts b join workspaces w on w.id = b.workspace_id where w.name like 'Load test {run} %'")}
    off = sum(meter.get(c, (0, 0)) != (n, 0) for c, n in delivered.items())
    check("The cost meter counts each delivered message once", off, f"{sum(n for n, _ in meter.values()):,} counted, {sum(delivered.values()):,} delivered")
    left = int(next(rows("select count(*) from whatsapp_early_statuses e where exists (select 1 from whatsapp_broadcast_sends s where s.number_id = e.number_id and s.provider_message_id = e.provider_message_id)"))[0])
    check("No receipt that came before its message's id is left waiting", left, f"{state['early']:,} messages reported before their own answer")

# ---- the deliveries themselves, and how long they took from the 200 to the inbox
waits = {}
pending = 0
for only, n, unprocessed, p50, p95, p99 in rows("select only_statuses, count(*), count(*) filter (where processed_at is null), " + ", ".join(
        f"round((percentile_cont({p}) within group (order by extract(epoch from processed_at - e.created_at)))::numeric, 2)" for p in (.5, .95, .99)) +
        f" from whatsapp_webhook_events e join workspaces w on w.id = e.workspace_id where w.name like 'Load test {run} %' group by 1"):
    waits["receipts" if only == "t" else "messages"] = (int(n), p50, p95, p99)
    pending += int(unprocessed)
check("Nothing accepted is left undone", pending, f"{sum(w[0] for w in waits.values()):,} deliveries processed")
look = [json.loads(line) for line in open(f"{folder}/watch.jsonl")]
dead = max((l.get("dead", 0) for l in look), default=0)
check("Nothing was put aside (.dead)", dead, "0 records")
check("Everything was processed in time", not times["on_time"], "" if times["on_time"] else "this was more than the machine carries")
kills = [l["killed"] for l in look if "killed" in l]
check("Everything that was to be killed was", sum("not_killed" in l for l in look), ", ".join(kills) or "nothing was killed")

# ---- the table
began = times["started"]
window = [l for l in look if "services" in l and began <= l["at"] <= began + seconds]
def rate(series):
    inside = series[:seconds] or [0]
    return sum(inside) / seconds, sorted(inside)[len(inside) * 95 // 100]
customers, receipts = state["customers"], state["receipts"]
lines = [("", "a second", "in the best 5%", "ack p50", "p95", "p99")]
c, r, s = rate(customers["per_second"]), rate(receipts["per_second"]), rate(state["sends_per_second"])
ms = lambda f: tuple(f"{f[k]:.0f} ms" for k in ("p50_ms", "p95_ms", "p99_ms"))
print(f"\n### Load test {run}: {seconds} s, {len(plan['numbers'])} numbers, {times['machine']}\n")
def table(head, body):
    print("| " + " | ".join(head) + " |\n|" + "---|" * len(head))
    for row in body:
        print("| " + " | ".join(str(x) for x in row) + " |")
    print()
table(["", "a second", "at its peak", "ack p50", "p95", "p99"], [
    ("Messages customers wrote", f"{c[0]:,.0f}", f"{c[1]:,.0f}", *ms(customers)),
    ("Receipts (sent, delivered, read)", f"{r[0]:,.0f}", f"{r[1]:,.0f}", *ms(receipts)),
    ("Campaign messages sent", f"{s[0]:,.0f}", f"{s[1]:,.0f}", "", "", ""),
    ("**All events**", f"**{c[0] + r[0] + s[0]:,.0f}**", f"**{c[1] + r[1] + s[1]:,.0f}**", "", "", "")])
if kills:
    print("Ack times leave out the seconds after each kill.\n")
table(["From the 200 to the inbox", "p50", "p95", "p99"], [(k, *(f"{x} s" for x in w[1:])) for k, w in sorted(waits.items())])
print(f"Everything was processed {max(0, times['drained'] - began - seconds):.0f} s after the last message was written.\n")
steps = [window[i * (len(window) - 1) // 7] for i in range(8)] if len(window) >= 8 else window
thousands = lambda n: f"{n:,}" + ("+" if n >= 200_000 else "")
table(["Waiting, over the run"] + [f"{l['at'] - began:.0f} s" for l in steps],
      [(f"Redpanda: {lane}", *(f"{l['waiting'][lane]:,}" if "waiting" in l else "–" for l in steps)) for lane in ("messages", "statuses", "campaigns")]
      + [(f"PostgreSQL: {lane}", *(thousands(l["drain"][lane]) if "drain" in l else "–" for l in steps)) for lane in ("messages", "statuses", "early statuses")])
kept = [l["early"] for l in look if "early" in l]
if kept and state["early"]:
    ever = sum(max(0, b["ever"] - a["ever"]) if b["ever"] >= a["ever"] else b["ever"] for a, b in zip([{"ever": 0}] + kept, kept))
    print(f"Receipts that came before their message's id: {ever:,} kept for a moment, at most {max(k['kept'] for k in kept):,} at once, the table at most {max(k['bytes'] for k in kept) / 1e6:.1f} MB;"
          f" {times['early_jobs']} runs of ApplyEarlyStatuses. At the end {kept[-1]['kept']:,} are left, of messages whose id Trik never got.\n")
services = collections.defaultdict(list)
for l in window:
    for name, x in l["services"].items():
        services[name].append(x)
if services:
    table(["Service", "crashed", "CPUs, average", "most", "memory, most", "written to disk"], [
        (name, times["restarts"].get(name, 0), f"{sum(x['cpu'] for x in xs) / len(xs):.2f}", f"{max(x['cpu'] for x in xs):.2f}", f"{max(x['memory'] for x in xs) / 1e6:,.0f} MB", f"{(max(x['written'] for x in xs) - min(x['written'] for x in xs)) / 1e6:,.0f} MB")
        for name, xs in sorted({**services, "**the whole machine**": [{"cpu": l["machine"], "memory": sum(x["memory"] for x in l["services"].values()), "written": 0} for l in window]}.items(), key=lambda i: -sum(x["cpu"] for x in i[1]) / len(i[1]))])
print(f"On disk at the end: {times['disk']}. Refused or unanswered calls, all sent again: " +
      (", ".join(f"{n:,} × {k if k != '0' else 'no answer'}" for f in (customers, receipts) for k, n in f["answers"].items() if k != "200") or "none") + "." + (" No answer because: " + ", ".join(f"{k} {n:,}" for k, n in state["errors"].items()) + "." if state["errors"] else "") + "\n")
table(["Proof", "", ""], [(name, "**ok**" if ok else "**FAILED**", detail) for name, ok, detail in checks])
sys.exit(0 if all(ok for _, ok, _ in checks) else 1)
