"""Does check.py see what it should? Breaks what a finished run left, one thing at a time, and expects the line that is about it to fail.

    mutate.py <folder of the run>      in the folder of compose.yml, after trik.sh (CI: trik.sh mutate)

What Trik stored is changed in its database and put back; what Meta remembers and what was measured, in a copy of the run's files.
"""
import concurrent.futures, gzip, json, os, re, shutil, subprocess, sys, tempfile

folder, here = os.path.abspath(sys.argv[1]), os.path.dirname(os.path.abspath(__file__))
compose = ["docker", "compose", "--profile", "go"]
load = lambda name, at=folder: json.load(open(f"{at}/{name}"))
plan, state = load("plan.json"), load("state.json")
laravel = load("times.json").get("way") == "laravel"
run = plan["run"]
truth = gzip.open(f"{folder}/truth.gz", "rt").read().splitlines()
who = next(l.split()[1] for l in truth if l[0] == "c" and int(l.split()[2]) >= 4)
first, second = (f"wamid.load.{run}.{who}.{n}" for n in (1, 2))
refused = next((l for l in truth if l[0] == "s" and l.split()[2] == "0"), None)
kills = sum('"killed"' in l for l in open(f"{folder}/watch.jsonl"))


postgres = subprocess.run([*compose, "ps", "-q", "postgres"], capture_output=True, text=True, check=True).stdout.strip()


def sql(text):
    subprocess.run(["docker", "exec", postgres, "psql", "-U", "postgres", "-d", "trik", "-XqAt", "-v", "ON_ERROR_STOP=1", "-c", text], check=True, stdout=subprocess.DEVNULL)


# one campaign message that went as it should, for Meta and for Trik: the answer of one that was on its way at a kill never reached Trik, which has no id for it
known = set(subprocess.run(["docker", "exec", postgres, "psql", "-U", "postgres", "-d", "trik", "-XqAt", "-c", f"select provider_message_id from whatsapp_broadcast_sends s join workspaces w on w.id = s.workspace_id"
                            f" where w.name like 'Load test {run} %' and s.status = 'read' and s.attempts = 1"], check=True, capture_output=True, text=True).stdout.split())
read = next((l.split() for l in truth if l[0] == "s" and l.split()[4:] == ["1", "111", "0"] and l.split()[2] == "1" and l.split()[3] in known), None)
if plan["campaign_messages"] and not read:
    sys.exit("no campaign message was read: nothing to break")
read = read or ["s", "-", "0", "-"]


def check(at=folder):
    p = subprocess.run([sys.executable, f"{here}/check.py", at], capture_output=True, text=True)
    return p.returncode, re.findall(r"^\| (.*?) \| \*\*(?:FAILED|NO)\*\* \|", p.stdout, re.M), p.stdout[-1500:] + p.stderr[-1500:]


def files(change):
    """A copy of the run with something changed in it."""
    at = tempfile.mkdtemp()
    for name in ("plan.json", "state.json", "times.json", "watch.jsonl", "truth.gz"):
        shutil.copy(f"{folder}/{name}", at)
    change(at)
    return at


def edit(name, change):
    def do(at):
        data = load(name, at)
        change(data)
        json.dump(data, open(f"{at}/{name}", "w"))
    return do


def lines(name, change):
    opener = gzip.open if name.endswith(".gz") else open
    def do(at):
        text = change(opener(f"{at}/{name}", "rt").read().splitlines())
        opener(f"{at}/{name}", "wt").write("".join(line + "\n" for line in text))
    return do


msg, one = "whatsapp_messages", f"provider_message_id = '{first}'"
sent, its = "whatsapp_broadcast_sends", f"provider_message_id = '{read[3]}'"
swap = f"update {msg} m set provider_message_id = o.provider_message_id, body = o.body from {msg} o where (m.provider_message_id, o.provider_message_id) in (('{first}', '{second}'), ('{second}', '{first}'))"
mine = f"workspace_id in (select id from workspaces where name like 'Load test {run} %')"
receipt = "{entry,0,changes,0,value,statuses,0,id}"
events = lambda now, then: (f"update whatsapp_webhook_events set payload = jsonb_set(payload, '{receipt}', to_jsonb('{now}'::text)) where {mine} and only_statuses and payload #>> '{receipt}' = '{then}'"
                             " and payload #>> '{entry,0,changes,0,value,statuses,0,status}' = 'sent'")
one_of = lambda table, key: f"{key} = (select {key} from {table} where {mine} order by {key} limit 1)"
stats, meter = one_of("whatsapp_broadcast_stats", "broadcast_id"), one_of("message_costs_broadcasts", "broadcast_id")
many = 2 * plan["sends_per_second"] * kills + state["faults"].get("gateway", 0) + state["faults"].get("no answer", 0) + 1

LOST, TWICE, ORDER = "Every message a customer got a 200 for is in the inbox", "None is there twice", "Each customer's messages are in the order they were written"
PLACE, LIST, RIGHT = "Each is in the right seller's inbox, under the right customer, with its own text", "The list of conversations says the same", "Trik's outcome is what happened"
THROUGH = "All of it went through Laravel" if laravel else "All of it went through Redpanda and the Go services"
COST = "The cost meter counts each delivered message once"
stored = [  # what is broken, the line that must fail, how, and back
    ("a customer's message is gone", LOST, f"update {msg} set provider_message_id = 'x' || provider_message_id where {one}", f"update {msg} set provider_message_id = '{first}' where provider_message_id = 'x{first}'"),
    ("a customer's message is there twice", TWICE, f"update {msg} set provider_message_id = '{first}' where provider_message_id = '{second}'", f"update {msg} set provider_message_id = '{second}' where {one} and body->>'text' like 'Message 2 %'"),
    ("two messages changed places", ORDER, swap, swap),
    ("two messages change places on the seller's screen only", ORDER, f"update {msg} set created_at = created_at + interval '1 minute' where {one}", f"update {msg} set created_at = created_at - interval '1 minute' where {one}"),
    ("a message is with another customer", PLACE, f"update {msg} set contact_phone = '9' || contact_phone where {one}", f"update {msg} set contact_phone = substr(contact_phone, 2) where {one}"),
    ("a message has another's text", PLACE, f"update {msg} set body = jsonb_set(body, '{{text}}', to_jsonb('Message 77 '::text)) where {one}", f"update {msg} set body = jsonb_set(body, '{{text}}', to_jsonb('Message 1 '::text)) where {one}"),
    ("a conversation counts one message too many", LIST, f"update inbox_conversations set unread_count = unread_count + 1 where {one_of('inbox_conversations', 'id')}", f"update inbox_conversations set unread_count = unread_count - 1 where {one_of('inbox_conversations', 'id')}"),
    ("a delivery was never processed", "Nothing accepted is left undone", f"update whatsapp_webhook_events set processed_at = null where {one_of('whatsapp_webhook_events', 'id')}", f"update whatsapp_webhook_events set processed_at = now() where {one_of('whatsapp_webhook_events', 'id')}"),
]
if load("times.json").get("reactions"):
    hook = one_of("developer_webhook_deliveries", "id")
    stored.append(("a message set nothing off", "Each message set off what it should, once", f"update developer_webhook_deliveries set event = 'gone' where {hook}", "update developer_webhook_deliveries set event = 'message.received' where event = 'gone'"))
if plan["campaign_messages"]:
    stored += [
        ("a campaign message was forgotten", "Every campaign message has an outcome", f"update {sent} set status = 'queued' where {its}", f"update {sent} set status = 'read' where {its}"),
        ("\"failed\", and the customer has it", RIGHT, f"update {sent} set status = 'failed', error = '{{\"code\": \"131026\"}}' where {its}", f"update {sent} set status = 'read', error = null where {its}"),
        ("Trik says \"I don't know\" too often", "\"May have arrived\" is only said when Trik can't know",
         f"update {sent} set status = 'failed', error = '{{\"code\": \"send-outcome-unknown\", \"broken\": 1}}' where id in (select id from {sent} where {mine} and status = 'read' limit {many})",
         f"update {sent} set status = 'read', error = null where {mine} and error ? 'broken'"),
        ("\"may have arrived\", and Meta reported on it", "\"May have arrived\" is settled by the first receipt", f"update {sent} set status = 'failed', error = '{{\"code\": \"send-outcome-unknown\"}}' where {its}", f"update {sent} set status = 'read', error = null where {its}"),
        ("a \"read\" was not applied", "Every receipt that got a 200 is applied", f"update {sent} set status = 'delivered' where {its}", f"update {sent} set status = 'read' where {its}"),
        ("a receipt was never stored", "Every receipt that got a 200 was stored", events("x" + read[3], read[3]), events(read[3], "x" + read[3])),
        ("a campaign's counter is one off", "Each campaign's counters are its messages'", f"update whatsapp_broadcast_stats set read = read + 1 where {stats}", f"update whatsapp_broadcast_stats set read = read - 1 where {stats}"),
        ("the cost meter counts one twice", COST, f"update message_costs_broadcasts set free = free + 1 where {meter}", f"update message_costs_broadcasts set free = free - 1 where {meter}"),
        ("the cost is a little wrong", COST, f"update message_costs_broadcasts set cost_micros = cost_micros + 1 where {meter}", f"update message_costs_broadcasts set cost_micros = cost_micros - 1 where {meter}"),
        ("an early receipt was forgotten", "No receipt that came before its message's id is left waiting",
         f"insert into whatsapp_early_statuses (workspace_id, id, number_id, provider_message_id, statuses) select workspace_id, '00000000-0000-7000-8000-000000000000', number_id, provider_message_id, '{{}}' from {sent} where {its}",
         "delete from whatsapp_early_statuses where id = '00000000-0000-7000-8000-000000000000'"),
    ]


def halve(s):
    for x in (s["customers"]["per_second"], s["sends_per_second"]):
        x[:] = [n // 2 for n in x]


remembered = [
    ("Meta's list lacks a customer", "Meta's list is complete", lines("truth.gz", lambda t: [l for l in t if not l.startswith(f"c {who} ")])),
    ("there was no load at all", "Meta's list is complete", lambda at: (lines("truth.gz", lambda t: [])(at), edit("state.json", lambda s: s["customers"].update(acked=0))(at))),
    ("a service crashed by itself", "Nothing else crashed", edit("times.json", lambda t: t["restarts"].update(edge=1))),
    ("Trik took half of what was asked for", "Customers' messages: the rate asked for", edit("state.json", halve)),
    ("slow answers", "The ack p99 is under 50 ms", edit("state.json", lambda s: s["customers"].update(p99_ms=51))),
]
if laravel:
    remembered += [
        ("a Go service sent a campaign message", THROUGH, edit("state.json", lambda s: s.update(calls=s["calls"] + 1))),
        ("a Go service was left from a run before", THROUGH, edit("times.json", lambda t: t["restarts"].update({"message-writer": 0}))),
    ]
else:
    remembered += [
        ("a record was put aside", "Nothing was put aside (.dead)", lines("watch.jsonl", lambda t: [*t, '{"at": 0, "dead": 1}'])),
        ("some deliveries went past Redpanda", THROUGH, lines("watch.jsonl", lambda t: [re.sub(r'"taken": \d+', '"taken": 9', l) for l in t])),
        ("Laravel sent a campaign message itself", THROUGH, edit("state.json", lambda s: s.update(calls_by_laravel=1))),
    ]
if kills:
    remembered.append(("a kill that never happened", "Everything that was to be killed was, and came back", lines("watch.jsonl", lambda t: [l for i, l in enumerate(t) if i != max(j for j, k in enumerate(t) if '"killed"' in k)])))
if plan["campaign_messages"]:
    remembered += [
        ("a customer got a campaign message twice", "Nobody got a campaign message twice", lines("truth.gz", lambda t: [l.replace(f"s {read[1]} 1 ", f"s {read[1]} 2 ") for l in t])),
        ("Trik knows another id than Meta's", RIGHT, lines("truth.gz", lambda t: [l.replace(read[3], read[3] + "0") for l in t])),
        ("a number sent twice as fast as it may", "No number sent faster than Meta allows", edit("state.json", lambda s: s.update(busiest_number_per_second=152))),
    ]
if refused:
    remembered.append(("\"failed\", and Meta never said no", RIGHT, lines("truth.gz", lambda t: [l[:-1] + "0" if l == refused else l for l in t])))

# nobody may repair, or send, what is broken here
subprocess.run([*compose, "stop", "-t", "5", "scheduler", "wake", "worker", "dispatcher", "message-writer"], check=True, capture_output=True)
code, wrong, said = check()
if code == 1:
    sys.exit(f"The run itself didn't pass:\n{said}")
usual, missed = set(wrong), []


def expect(what, line, at=folder):
    code, failed, said = check(at)
    seen = line in failed and (code == 1 or line.startswith(("The ack", "Customers' messages:")))
    print(f"{'seen      ' if seen else 'NOT SEEN  '} {what}: {line}", flush=True)
    if not seen:
        missed.append(what)
        print(f"  ended with {code}; failed: {failed}\n{said if not failed else ''}")


for what, line, do, back in stored:
    sql(do)
    try:
        expect(what, line)
    finally:
        sql(back)


def in_a_copy(case):
    what, line, change = case
    at = files(change)
    expect(what, line, at)
    shutil.rmtree(at)


with concurrent.futures.ThreadPoolExecutor(4) as side_by_side:
    list(side_by_side.map(in_a_copy, [case for case in remembered if case[1] not in usual]))  # not a goal this small machine misses anyway
code, wrong, said = check()
if set(wrong) != usual:
    sys.exit(f"Not everything was put back: {wrong}\n{said}")
sys.exit(f"{len(missed)} NOT SEEN: {missed}" if missed else 0)
