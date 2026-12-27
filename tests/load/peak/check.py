"""Compares what Meta did (services/loadtest) with what Trik's database holds, and prints one table (docs/runbooks/load-test.md).

    check.py <folder of the run>      with plan.json, state.json, truth.gz, watch.jsonl, times.json

Runs in the folder of compose.yml. Ends with 1 when a message is lost, doubled, out of order or sent twice, and with 3 when nothing of that
happened but the machine was too slow for what was asked. Every rule here is broken on purpose by mutate.py, in CI, after each run.
"""
import collections, gzip, json, subprocess, sys

folder = sys.argv[1]
read = lambda name: json.load(open(f"{folder}/{name}"))
plan, state, times = read("plan.json"), read("state.json"), read("times.json")
run, seconds = plan["run"], plan["seconds"]
began, ramp = times["started"], min(10, seconds / 10)
laravel = times.get("way") == "laravel"  # the same load without the Go services
look = [json.loads(line) for line in open(f"{folder}/watch.jsonl")]


postgres = subprocess.run(["docker", "compose", "ps", "-q", "postgres"], capture_output=True, text=True).stdout.strip()


def rows(sql):
    p = subprocess.Popen(["docker", "exec", postgres, "psql", "-U", "postgres", "-d", "trik", "-XqAtc", f"copy ({sql}) to stdout"], stdout=subprocess.PIPE, text=True)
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
        got[f[0]] = (int(f[1]), f[2], f[3] == "1", f[4], f[5] == "1")

checks = []
def check(name, bad, detail):
    checks.append((name, bad == 0, detail if bad == 0 else f"{bad} wrong. {detail}"))

# ---- was there a load at all? An empty run has nothing wrong with it either
total, asked, planned = sum(wrote.values()), plan["customers_per_second"] * seconds, plan["campaign_messages"]
check("Meta's list is complete", abs(total - state["customers"]["acked"]) + (abs(asked - total) if times["on_time"] else 0), f"{total:,} of {asked:,} messages written and answered")

# ---- what customers wrote: each message once, each customer's in the order they were written
stored, shown, misplaced = collections.defaultdict(list), collections.defaultdict(list), 0
for wamid, phone, owner, text, at in rows("select m.provider_message_id, m.contact_phone, n.external_id, split_part(m.body->>'text', ' ', 2), extract(epoch from m.created_at) from whatsapp_messages m"
                                          f" join whatsapp_numbers n on n.id = m.number_id and n.workspace_id = m.workspace_id where m.direction = 'in' and m.provider_message_id like 'wamid.load.{run}.%' order by m.id"):
    number, contact, n = map(int, wamid.split(".")[3:])
    stored[f"{number}.{contact}"].append(n)
    shown[f"{number}.{contact}"].append((float(at), n))  # a seller's screen sorts by the second it was written, then by id
    misplaced += owner != plan["numbers"][number] or phone != f"2015{number:03}{contact:05}" or text != str(n)
lost = doubled = disordered = extra = 0
for who in wrote.keys() | stored.keys():
    acked, have = wrote.get(who, 0), stored.get(who, [])
    lost += len(set(range(1, acked + 1)) - set(have))
    doubled += len(have) - len(set(have))
    seen = [n for _, n in sorted(shown.get(who, []), key=lambda m: m[0])]
    disordered += have != sorted(have) or seen != sorted(seen)
    extra += len([n for n in set(have) if n > acked])
note = f" ({extra} more are stored whose 200 never reached Meta)" if extra else ""
check("Every message a customer got a 200 for is in the inbox", lost, f"{total:,} messages of {len(wrote):,} customers{note}")
check("None is there twice", doubled, f"{sum(map(len, stored.values())):,} rows; Meta sent {state['sent_again']:,} deliveries again after their 200")
check("Each customer's messages are in the order they were written", disordered, f"{len(stored):,} conversations, up to 4 messages one right after the other")
check("Each is in the right seller's inbox, under the right customer, with its own text", misplaced, f"{len(plan['numbers'])} sellers")
listed = {f"{int(phone[4:7])}.{int(phone[7:])}": (int(unread), last) for phone, unread, last in rows(
    "select c.phone, v.unread_count, split_part(v.last_message_preview, ' ', 2) from inbox_conversations v join contacts_contacts c on c.id = v.contact_id"
    f" join workspaces w on w.id = v.workspace_id where w.name like 'Load test {run} %'")}
check("The list of conversations says the same", sum(listed.get(who) != (len(have), str(max(have))) for who, have in stored.items()) + len(listed.keys() - stored.keys()), "unread messages, and the last one")

if times.get("reactions"):  # what a message sets off, after its commit or with it
    reacted = collections.Counter(m for (m,) in rows(f"select payload::jsonb #>> '{{data,message,id}}' from developer_webhook_deliveries d join workspaces w on w.id = d.workspace_id where w.name like 'Load test {run} %' and d.event = 'message.received'"))
    ids = {m for (m,) in rows(f"select m.id from whatsapp_messages m join workspaces w on w.id = m.workspace_id where w.name like 'Load test {run} %' and m.direction = 'in'")}
    check("Each message set off what it should, once", len(ids - reacted.keys()) + len(reacted.keys() - ids) + sum(n - 1 for n in reacted.values()), f"{len(ids):,} messages, {sum(reacted.values()):,} webhooks written down")

# ---- campaigns: nobody twice, and Trik knows what happened to each
twice, reached = sum(1 for taken, *_ in got.values() if taken > 1), sum(1 for taken, *_ in got.values() if taken)
check("Nobody got a campaign message twice", twice, f"{reached:,} people got one")
status, wrong, unread, unknown, unsettled, died, open_ = collections.Counter(), 0, 0, 0, 0, 0, 0
delivered = collections.Counter()  # by campaign: what the customers have, which the cost meter counts (each receipt's own check is below)
for phone, state_, wamid, code, campaign in rows("select contact_phone, status, provider_message_id, error->>'code', broadcast_id from whatsapp_broadcast_sends s join workspaces w on w.id = s.workspace_id"
                                       f" where w.name like 'Load test {run} %'"):
    taken, known, answered, receipts, refused = got.pop(phone, (0, "", False, "000", False))
    status[state_] += 1
    if state_ in ("queued", "sending"):
        open_ += 1
    elif state_ == "cancelled":  # by trik.sh, when a run is cut off
        died += taken > 0  # its worker did, with Meta's answer
    elif state_ == "failed":
        unknown += code == "send-outcome-unknown"
        unsettled += code == "send-outcome-unknown" and "1" in receipts  # Meta reported on it, and named Trik's row
        wrong += code != "send-outcome-unknown" and (taken > 0 or not refused)  # the customer has it, or Meta never said no
    else:
        wrong += taken == 0 or wamid != known
        # what Meta got a 200 for must show: the furthest of the three, whatever order they came in
        unread += ("sent", "delivered", "read").index(state_) < max((i for i in range(3) if receipts[i] == "1"), default=0) if state_ in ("sent", "delivered", "read") else 1
        delivered[campaign] += state_ in ("delivered", "read")
kills = [(l["killed"], l["at"] - began) for l in look if "killed" in l]
if planned:
    check("Every campaign message has an outcome", abs(planned - sum(status.values())) + open_ + (status["cancelled"] if times["on_time"] else 0), ", ".join(f"{n:,} {s}" for s, n in status.most_common()))
    check("Trik's outcome is what happened", wrong + (len(got) if times["on_time"] else 0), f"{status['failed'] - unknown:,} refused by Meta")
    # Trik may only say "I don't know" when Meta said nothing, or for what was on its way when something was killed: two seconds of it at most
    silent = state["faults"].get("gateway", 0) + state["faults"].get("no answer", 0) + state["faults"].get("hang", 0)
    check("\"May have arrived\" is only said when Trik can't know", max(0, unknown + died - silent - 2 * plan["sends_per_second"] * len(kills)), f"{unknown:,} are, and are not sent again; Meta left {silent:,} without an answer, the rest was on its way at a kill")
    check("\"May have arrived\" is settled by the first receipt", unsettled if times["on_time"] else 0, f"{unknown:,} are left, and Meta never reported on them")
    check("Every receipt that got a 200 is applied", unread, "each message is as far as its receipts")
    kept_ = next(rows("select count(distinct (e.payload #>> '{entry,0,changes,0,value,statuses,0,id}', e.payload #>> '{entry,0,changes,0,value,statuses,0,status}'))"
                      f" from whatsapp_webhook_events e join workspaces w on w.id = e.workspace_id where w.name like 'Load test {run} %' and e.only_statuses"
                      f" and e.payload #>> '{{entry,0,changes,0,value,statuses,0,id}}' like 'wamid.load.{run}.%'"))[0]
    check("Every receipt that got a 200 was stored", max(0, state["receipts"]["acked"] - int(kept_)), f"{state['receipts']['acked']:,} receipts")
    busiest = state["busiest_number_per_second"]
    check("No number sent faster than Meta allows", max(0, busiest - 80 * 1.5), f"{busiest} in its busiest second, on Meta's clock; 80 are allowed, 120 pass here because calls arrive in a bunch when a machine is full")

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
# after a kill: what customers wrote from two seconds before it on, for a minute and a half or until the next one
stalls = []
for i, (what, at) in enumerate(kills):
    until = min([at + 90] + [later - 2 for _, later in kills[i + 1:i + 2]])
    n, late, longest = next(rows("select count(*), count(*) filter (where processed_at - e.created_at > interval '5 seconds'), round(max(extract(epoch from processed_at - e.created_at))::numeric, 1)"
                                 f" from whatsapp_webhook_events e join workspaces w on w.id = e.workspace_id where w.name like 'Load test {run} %' and not e.only_statuses"
                                 f" and e.created_at between to_timestamp({began + at - 2}) and to_timestamp({began + until})"))
    stalls.append((what, f"{at:.0f} s", f"{longest or 0} s", f"{int(late):,} of {int(n):,}"))
# the old way would pass every other line too
acked, taken = state["customers"]["acked"] + state["receipts"]["acked"], max((l.get("taken", 0) for l in look), default=0)
if laravel:
    check("All of it went through Laravel", state["calls"] - state["calls_by_laravel"] + sum(s in times["restarts"] for s in ("webhook-intake", "message-writer", "dispatcher", "redpanda")),
          f"{acked:,} deliveries; {state['calls']:,} calls to Meta; no Go service was there")
else:
    check("All of it went through Redpanda and the Go services", max(0, acked - taken) + state["calls_by_laravel"], f"{taken:,} records for {acked:,} deliveries; {state['calls']:,} calls to Meta, {state['calls_by_laravel']} by Laravel itself")
    dead = max((l.get("dead", 0) for l in look), default=0)
    check("Nothing was put aside (.dead)", dead, "0 records")
to_kill = [v for v in times["victims"].split(",") if v]
check("Everything that was to be killed was, and came back", sum(max(0, to_kill.count(v) - min([k for k, _ in kills].count(v), times["restarts"].get(v, 0))) for v in set(to_kill)), ", ".join(k for k, _ in kills) or "nothing was killed")
# PHP's workers end by themselves now and then, and when the database goes; a Go service may end with what it needs
alone = {"worker", "wake", "lab-worker"} | set(to_kill) | ({"webhook-intake", "message-writer", "dispatcher"} if to_kill else set())
crashed = {s: n for s, n in times["restarts"].items() if n and s not in alone}
check("Nothing else crashed", len(crashed), ", ".join(f"{s} {n} ×" for s, n in crashed.items()))

# ---- the table
window = [l for l in look if "services" in l and began <= l["at"] <= began + seconds]
def rate(series):
    inside = (series + [0] * seconds)[:seconds]
    return sum(inside) / seconds, sorted(inside)[len(inside) * 95 // 100]
def calm(series, after):  # the average without the slow start and the seconds after a kill
    inside = [n for i, n in enumerate((series + [0] * seconds)[:seconds]) if i >= ramp and not any(at - 1 <= i <= at + after for _, at in kills)]
    return (sum(inside) / len(inside), len(inside)) if inside else (0, 0)
customers, receipts = state["customers"], state["receipts"]
series = [(x + [0] * seconds)[:seconds] for x in (customers["per_second"], receipts["per_second"], state["sends_per_second"])]
events = [sum(x) for x in zip(*series)]
c, r, s, e = map(rate, (*series, events))
ms = lambda f: tuple(f"{f[k]:.0f} ms" for k in ("p50_ms", "p95_ms", "p99_ms"))
print(f"\n### Load test {run}: {seconds} s, {len(plan['numbers'])} numbers, {times['machine']}, " + ("Laravel alone" if laravel else "the Go services") + "\n")
def table(head, body):
    print("| " + " | ".join(head) + " |\n|" + "---|" * len(head))
    for row in body:
        print("| " + " | ".join(str(x) for x in row) + " |")
    print()
table(["", "a second", "in its best seconds", "ack p50", "p95", "p99"], [
    ("Messages customers wrote", f"{c[0]:,.0f}", f"{c[1]:,.0f}", *ms(customers)),
    ("Receipts (sent, delivered, read)", f"{r[0]:,.0f}", f"{r[1]:,.0f}", *ms(receipts)),
    ("Campaign messages sent", f"{s[0]:,.0f}", f"{s[1]:,.0f}", "", "", ""),
    ("**All events**", f"**{e[0]:,.0f}**", f"**{e[1]:,.0f}**", "", "", "")])
measured = sum(not any(at - 1 <= i <= at + 20 for _, at in kills) for i in range(seconds))
print(f"The average includes the slow start of {ramp:.0f} s; \"best seconds\": one in twenty was better. An ack's time runs from when the delivery was due, also if it had to wait at Meta."
      + (f" Ack times are those of {measured} of the {seconds} seconds: without the 20 after each kill." if kills else "") + "\n")
print(f"Meta's machine: at most {state['calls_at_once']:,} calls at once (it makes no more than {state['calls_at_most']:,}), {state['cpus_most']:.1f} of its {state['cpus']} CPUs in the busiest seconds; one call in a hundred began more than"
      f" {state['late_p99_ms']:.0f} ms late" + (", those after a kill left out" if kills else "") + ".\n")
table(["From the 200 to the inbox", "p50", "p95", "p99"], [(k, *(f"{x} s" for x in w[1:])) for k, w in sorted(waits.items())])
if stalls:
    table(["Killed", "at", "the longest a customer's message waited for the inbox after it", "waited over 5 s"], stalls)
print(f"Everything was processed {max(0, times['drained'] - began - seconds):.0f} s after the last message was written.\n")
steps = [window[i * (len(window) - 1) // 7] for i in range(8)] if len(window) >= 8 else window
thousands = lambda n: f"{n:,}" + ("+" if n >= 200_000 else "")
table(["Waiting, over the run"] + [f"{l['at'] - began:.0f} s" for l in steps],
      [(f"Redpanda: {lane}", *(f"{l['waiting'][lane]:,}" if "waiting" in l else "–" for l in steps)) for lane in ("messages", "statuses", "campaigns") if not laravel]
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
# ---- what an event costs: the statements, plans and WAL don't depend on the machine, so two versions can be compared by them
whole = sum(events)
if whole:
    spent = lambda names: sum(x["cpu"] for l in window for n, x in l["services"].items() if n in names) / max(1, len(window)) * seconds / whole * 1e6  # µs
    table(["CPU for one event", "", ""], [(name, f"{spent([name]) / 1000:.2f} ms", "") for name in sorted(services, key=lambda n: -spent([n])) if spent([name]) >= 50]
          + [("all but Meta", f"{spent([n for n in services if n != 'Meta(itself)']) / 1000:.2f} ms", "")])
    if not any(k == "postgres" for k, _ in kills):  # its counts end with it
        calls, plans, planning, running, wal, records, commits = map(float, next(rows(
            "select sum(calls), sum(plans), sum(total_plan_time), sum(total_exec_time), sum(wal_bytes), sum(wal_records), coalesce(sum(calls) filter (where query ilike 'commit%'), 0)"
            " from pg_stat_statements s join pg_roles r on r.oid = s.userid where r.rolname in ('trik_api', 'trik_app', 'trik_ingest', 'trik_dispatch') and toplevel")))
        table(["What one event costs PostgreSQL", "statements", "plans made", "planning", "running", "WAL", "WAL records", "transactions of several statements"],
              [("", f"{calls / whole:.2f}", f"{plans / whole:.2f}", f"{planning / whole * 1000:.0f} µs", f"{running / whole * 1000:.0f} µs", f"{wal / whole:,.0f} bytes", f"{records / whole:.1f}", f"{commits / whole:.2f}")])
print(f"On disk at the end: {times['disk']}. Refused or unanswered calls, all sent again: " +
      (", ".join(f"{n:,} × {k if k != '0' else 'no answer'}" for f in (customers, receipts) for k, n in f["answers"].items() if k != "200") or "none") + "." + (" No answer because: " + ", ".join(f"{k} {n:,}" for k, n in state["errors"].items()) + "." if state["errors"] else "") + "\n")
table(["Proof", "", ""], [(name, "**ok**" if ok else "**FAILED**", detail) for name, ok, detail in checks])

# ---- was it fast enough? ADR 0017: the rate asked for, the ack under 50 ms, customers' messages not behind receipts
goals = [("Everything was processed in time", times["on_time"], "" if times["on_time"] else "this was more than the machine carries")]
for name, x, wanted in (("Customers' messages", series[0], plan["customers_per_second"]), ("Campaign messages", series[2], plan["sends_per_second"])):
    if wanted:
        reached_, over = calm(x, 60)  # a campaign whose job died goes on within a minute
        # Laravel sends as fast as it can: a campaign that is over early was fast enough, although nothing is sent afterwards
        reached_ = max(reached_, sum(x) / seconds)
        goals.append((f"{name}: the rate asked for", over >= 30 and reached_ >= .95 * wanted, f"{reached_:,.0f} of {wanted:,} a second, over the {over} s without the start and the minute after a kill" + ("" if over >= 30 else ": too short to say")))
slowest = max(f["p99_ms"] for f in (customers, receipts))
goals.append(("The ack p99 is under 50 ms", slowest < 50, f"{slowest:.0f} ms"))
if "messages" in waits:
    mine, theirs = float(waits["messages"][2]), float(waits.get("receipts", (0, 0, 0))[2])
    goals.append(("Customers' messages don't wait behind receipts", mine <= max(5, theirs), f"p95 {mine} s, receipts {theirs} s; up to 5 s is fine"))
table(["Fast enough?", "", ""], [(name, "**yes**" if ok else "**NO**", detail) for name, ok, detail in goals])

failed, missed = [name for name, ok, _ in checks if not ok], [name for name, ok, _ in goals if not ok]
if failed:
    print("## RESULT: FAILED. Something was lost, doubled, mixed up or wrong: " + "; ".join(failed) + ". Keep both servers.")
elif times["on_time"] and not times["goals"]:
    print("## RESULT: NOTHING LOST, doubled or out of order. This run is not there to say how fast Trik is.")
elif missed:
    print("## RESULT: NOTHING LOST, BUT NOT FAST ENOUGH: " + "; ".join(missed) + ". This machine doesn't carry this rate.")
else:
    print(f"## RESULT: PASSED. {e[0]:,.0f} events a second on average for {seconds} s, nothing lost, doubled or out of order.")
sys.exit(1 if failed else 3 if not times["on_time"] or (missed and times["goals"]) else 0)
