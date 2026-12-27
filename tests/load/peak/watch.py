"""Watches Trik's containers during the load test, and kills them when it is told to (docs/runbooks/load-test.md).

    watch.py <out.jsonl> [--way laravel] [--kill webhook-intake,message-writer,… --every 60 --first 60]

One line per look (about every 5 seconds): CPU, memory and disk writes per service, what waits in Redpanda and in PostgreSQL. A kill
is SIGKILL to the container's first process from outside, so Docker sees a crash and starts it again, as on a real server.
Runs in the folder of compose.yml until it is stopped.
"""
import argparse, json, os, re, subprocess, sys, time

a = argparse.ArgumentParser()
a.add_argument("out")
a.add_argument("--way", choices=("go", "laravel"), default="go")
a.add_argument("--kill", default="")
a.add_argument("--every", type=float, default=60)
a.add_argument("--first", type=float, default=60)
a = a.parse_args()
compose = ["docker", "compose", "--profile", "go"]
began = time.time()
LANES = {"messages": ("trik.whatsapp.deliveries", "message-writer"), "statuses": ("trik.whatsapp.statuses", "message-writer-statuses"), "campaigns": ("trik.whatsapp.sends", "trik-dispatcher")}


def out(*command, seconds=20):
    try:
        return subprocess.run(command, capture_output=True, text=True, timeout=seconds, check=True).stdout
    except (subprocess.SubprocessError, OSError):
        return ""


def size(text):
    m = re.match(r"([\d.]+)\s*([kKMGT]?)i?B", text.strip())
    return float(m[1]) * {"": 1, "k": 1e3, "K": 1e3, "M": 1e6, "G": 1e9, "T": 1e12}[m[2]] * (1.024 ** " KMGT".index(m[2].upper()) if "iB" in text and m[2] else 1) if m else 0


def machine():
    """Seconds this machine's CPUs worked, and all there were."""
    t = [int(x) for x in open("/proc/stat").readline().split()[1:9]]
    return sum(t) - t[3] - t[4], sum(t)


before = machine()


def look(line):
    global before
    now = machine()
    line["machine"], before = os.cpu_count() * (now[0] - before[0]) / max(1, now[1] - before[1]), now
    names = dict(l.split() for l in out(*compose, "ps", "--format", "{{.ID}} {{.Service}}").splitlines() if len(l.split()) == 2)
    names.update(l.split() for l in out("docker", "ps", "-f", "name=^trik-loadtest$", "--format", "{{.ID}} Meta(itself)").splitlines())  # CI: on the same machine
    if names:
        for l in out("docker", "stats", "--no-stream", "--format", "{{.ID}}|{{.CPUPerc}}|{{.MemUsage}}|{{.BlockIO}}", *names).splitlines():
            i, cpu, memory, disk = l.split("|")
            service = line["services"].setdefault(names.get(i, i), {"cpu": 0, "memory": 0, "written": 0})
            service["cpu"] += float(cpu.rstrip("%") or 0) / 100  # several workers are one line
            service["memory"] += size(memory.split("/")[0])
            service["written"] += size(disk.split("/")[1])
    if a.way == "laravel":  # no Redpanda: nothing can wait in it
        line["waiting"] = dict.fromkeys(LANES, 0)
    page = "" if a.way == "laravel" else out(*compose, "exec", "-T", "redpanda", "curl", "-fsS", "-m", "3", "http://127.0.0.1:9644/public_metrics")
    end, done, dead = {}, {}, 0
    for m in re.finditer(r"^redpanda_kafka_(max_offset|consumer_group_committed_offset)\{(.*)\} (\S+)$", page, re.M):
        label = dict(re.findall(r'redpanda_(\w+)="([^"]*)"', m[2]))
        if m[1] == "max_offset":
            end.setdefault(label["topic"], {})[label["partition"]] = float(m[3])
        else:
            done.setdefault((label["topic"], label["group"]), {})[label["partition"]] = float(m[3])
    if end:
        line["waiting"] = {lane: int(sum(max(0, n - done.get(key, {}).get(p, 0)) for p, n in end.get(key[0], {}).items())) for lane, key in LANES.items()}
        line["taken"] = int(sum(sum(end.get(LANES[lane][0], {}).values()) for lane in ("messages", "statuses")))
        line["dead"] = int(sum(sum(v.values()) for t, v in end.items() if t.endswith(".dead")))
    # counts only what waits, up to a line: a long backlog must not make the look itself the load
    rows = out(*compose, "exec", "-T", "postgres", "psql", "-U", "postgres", "-d", "trik", "-XAtc",
               "select (select count(*) from (select 1 from whatsapp_webhook_events where processed_at is null and not only_statuses limit 200000) x),"
               " (select count(*) from (select 1 from whatsapp_webhook_events where processed_at is null and only_statuses limit 200000) x),"
               " (select sum(queued) from whatsapp_broadcast_stats),"
               # statuses that came before their message's id: those that have it by now and wait to be applied, all that are kept, the
               # table's size, and how many were ever kept (PostgreSQL forgets that count in a crash: added up below)
               " (select count(*) from whatsapp_early_statuses e where exists (select 1 from whatsapp_broadcast_sends s where s.number_id = e.number_id and s.provider_message_id = e.provider_message_id)"
               # and those that will settle a "may have arrived" (they name Trik's own row)
               " or exists (select 1 from whatsapp_broadcast_sends s where s.id = (e.statuses ->> 'row')::uuid and s.status = 'failed' and s.provider_message_id is null)),"
               " (select count(*) from whatsapp_early_statuses), pg_total_relation_size('whatsapp_early_statuses'),"
               " (select n_tup_ins from pg_stat_user_tables where relname = 'whatsapp_early_statuses')").strip()
    if rows:
        messages, statuses, queued, early, kept, size_, ever = (int(float(x or 0)) for x in rows.split("|"))
        line["drain"] = {"messages": messages, "statuses": statuses, "early statuses": early}
        line["early"] = {"kept": kept, "bytes": size_, "ever": ever}
        line["queued"] = queued


kills = [k for k in a.kill.split(",") if k]
at = began + a.first
with open(a.out, "a", buffering=1) as f:
    while True:
        now = time.time()
        if kills and now >= at:
            service, at = kills.pop(0), at + a.every
            container = out(*compose, "ps", "-q", service).split()
            pid = out("docker", "inspect", "-f", "{{.State.Pid}}", container[0]).strip() if container else ""
            if pid.isdigit() and int(pid) > 1 and subprocess.run(["sudo", "-n", "kill", "-9", pid]).returncode == 0:
                f.write(json.dumps({"at": now, "killed": service}) + "\n")
                print(f"killed {service}", file=sys.stderr, flush=True)
            else:
                f.write(json.dumps({"at": now, "not_killed": service}) + "\n")
        line = {"at": now, "services": {}}
        look(line)
        f.write(json.dumps(line) + "\n")
        time.sleep(max(0.5, 5 - (time.time() - now)))
