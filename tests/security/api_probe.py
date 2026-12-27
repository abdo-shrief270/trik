#!/usr/bin/env python3
"""
Black-box security probe for the Trik API. Run it against local or staging, never production:

    python3 tests/security/api_probe.py http://localhost:8099 --db "host=127.0.0.1 port=5433 user=trik password=trik dbname=trik_dev"

Needs APP_ENV != production (it uses the fake WhatsApp provider) and direct database access to seed
members with chosen roles (there is no invitation endpoint yet). Each probe prints PASS (the API
defended itself) or FAIL (a finding), with the evidence. Exit code = number of FAILs.
"""
import argparse
import json
import os
import socket
import subprocess
import sys
import time
import urllib.parse
import uuid

import requests

ap = argparse.ArgumentParser()
ap.add_argument("base")
ap.add_argument("--db", required=True, help="libpq connection string for seeding members")
ap.add_argument("--shard-db", help="the probe workspaces' shard, for their data (ADR 0015; default: --db)")
ap.add_argument("--shopify-secret", default="probe-shopify-secret", help="SHOPIFY_CLIENT_SECRET of the app under test")
ap.add_argument("--redis", help="host:port of the app's queue instance (Redis), to expire a staff session's step-up; those probes are skipped without it")
ap.add_argument("--redis-password", help="the app's Redis password (default: REDIS_PASSWORD from the environment)")
args = ap.parse_args()
BASE = args.base.rstrip("/")
results = []


def check(name, ok, evidence=""):
    results.append((name, ok, evidence))
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else f"\n     ↳ {evidence}"))


def sql(q, db=None):
    return subprocess.run(["psql", db or args.db, "-tAc", q], capture_output=True, text=True, check=True).stdout.strip()



def redis_delete(pattern, suffix=""):
    """Deletes the keys that match (and, with a suffix, the same keys without it) on the app's queue instance, in every database (REDIS_DURABLE_DB and prefixes vary): a
    tiny RESP client, no extra package. Authenticates as the app (REDIS_PASSWORD) and uses SCAN: production's ACL (CI's
    Redis pair) refuses KEYS to the app."""
    host, port = args.redis.split(":")
    password = args.redis_password if args.redis_password is not None else os.environ.get("REDIS_PASSWORD")

    def read(f):
        line = f.readline().decode(errors="replace").rstrip("\r\n")
        kind, rest = line[:1], line[1:]
        if kind == "*":
            return [read(f) for _ in range(int(rest))] if int(rest) >= 0 else None
        if kind == "$":
            return None if int(rest) < 0 else f.read(int(rest) + 2)[:-2].decode(errors="replace")
        return line  # +OK, -ERR …, :1

    def cmd(sock, f, *parts):
        sock.sendall(("*%d\r\n" % len(parts) + "".join("$%d\r\n%s\r\n" % (len(p.encode()), p) for p in parts)).encode())
        return read(f)

    removed = 0
    with socket.create_connection((host, int(port)), timeout=5) as sock, sock.makefile("rb") as f:
        if password and password != "null":
            reply = cmd(sock, f, "AUTH", password)
            assert reply == "+OK", f"redis AUTH: {reply}"
        for db in range(16):  # the durable store's database (REDIS_DURABLE_DB, 2 by default) and prefixes vary: look in each
            if cmd(sock, f, "SELECT", str(db)) != "+OK":
                break
            cursor = "0"
            while True:
                reply = cmd(sock, f, "SCAN", cursor, "MATCH", pattern, "COUNT", "1000")
                assert isinstance(reply, list), f"redis SCAN: {reply}"
                cursor, keys = reply
                for key in keys:
                    removed += cmd(sock, f, "DEL", key) == ":1"
                    if suffix:
                        cmd(sock, f, "DEL", key.removesuffix(suffix))
                if cursor == "0":
                    break
    return removed


def fresh_limits(seconds=61):
    """Starts the rate limits' windows again, so the calls that follow are not refused for the ones before. With --redis
    their timers and counts are deleted (`<key>:timer`, `<key>`: only Laravel's rate limiter names keys so; a count left
    behind goes on from where it was); without it, waits them out.
    Never used by a check of a limit itself."""
    if args.redis:
        redis_delete("*:timer", suffix=":timer")
    else:
        time.sleep(seconds)


def wait_out(r):
    """After a 429 of a call that isn't about the limit: the probe makes more calls per minute than a person may."""
    fresh_limits(int(r.headers.get("Retry-After") or r.json().get("retry_after", 10)) + 1)


def data_sql(q):
    """Statements on the workspaces' own data: their shard's database (the catalog's with one database)."""
    return sql(q, args.shard_db)


def call(method, path, token=None, ws=None, body=None, headers=None, raw=None):
    h = {"Accept": "application/json"}
    if token:
        h["Authorization"] = f"Bearer {token}"
    if ws:
        h["X-Workspace-Id"] = ws
    h.update(headers or {})
    if raw is not None:
        h.setdefault("Content-Type", "application/json")
        return requests.request(method, BASE + path, headers=h, data=raw, timeout=60)
    return requests.request(method, BASE + path, headers=h, json=body, timeout=60)


def patient(m, path, token=None, ws=None, body=None, headers=None):
    """The probe makes more calls per minute than the global API limit (120/IP) allows: wait it out, then retry."""
    for _ in range(3):
        r = call(m, path, token, ws, body, headers)
        if r.status_code != 429:
            return r
        wait_out(r)
    return r


def signup(tag, verify=True):
    email = f"{tag}-{uuid.uuid4().hex[:8]}@probe.test"
    for _ in range(4):  # sign-ups are limited per address: wait the limit out
        r = call("POST", "/v1/auth/register", body={
            "name": tag, "email": email, "password": "Probe-pass-123", "password_confirmation": "Probe-pass-123",
            "workspace_name": f"{tag} store", "device_name": "probe",
            # mass-assignment attempts
            "email_verified_at": "2020-01-01", "id": str(uuid.uuid4()), "is_admin": True, "role": "owner",
        })
        if r.status_code != 429:
            break
        wait_out(r)
    assert r.status_code == 201, r.text
    j = r.json()
    if verify:  # as if the emailed link was opened
        sql(f"update users set email_verified_at = now() where id = '{j['user']['id']}'")
    return {"token": j["token"], "ws": j["workspace"]["id"], "id": j["user"]["id"], "email": email, "verified": j["user"]["email_verified"]}


def member(ws, role, custom_role=None):
    u = signup("member")
    sql(f"insert into workspaces_members (id, workspace_id, user_id, role, custom_role_id, created_at, updated_at) "
        f"values (gen_random_uuid(), '{ws}', '{u['id']}', '{role}', {('%s' % repr(custom_role)) if custom_role else 'null'}, now(), now())")
    return u


A = signup("alice")
B = signup("bob")
check("mass assignment on sign-up is ignored", A["verified"] is False, "email_verified_at was accepted")

r = call("POST", "/v1/whatsapp/numbers", A["token"], A["ws"], {"provider": "fake", "external_id": f"pn-{uuid.uuid4().hex[:6]}", "credentials": {"api_key": "k"}})
assert r.status_code == 201, r.text
NA = r.json()["data"]["id"]

# ---------------- tenant isolation (IDOR)
# the confirmation report (#142): only inside your own workspace
r = call("GET", "/v1/analytics/confirmation", B["token"], A["ws"])
check("cannot read another workspace's confirmation report", r.status_code in (403, 404), r.status_code)
# the help desk: a seller's request is theirs alone, and only diagnostic context is accepted
IDEM = lambda: {"Idempotency-Key": str(uuid.uuid4())}
r = call("POST", "/v1/support/tickets", A["token"], body={"subject": "Probe question", "body": "Hello"}, headers=IDEM())
check("a seller can contact support", r.status_code == 201, f"{r.status_code} {r.text[:120]}")
TK = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("GET", f"/v1/support/tickets/{TK}", B["token"])
check("cannot read another seller's support request", r.status_code == 404, r.status_code)
r = call("POST", f"/v1/support/tickets/{TK}/messages", B["token"], body={"body": "hi"}, headers=IDEM())
check("cannot reply to another seller's support request", r.status_code == 404, r.status_code)
r = call("POST", "/v1/support/tickets", A["token"], body={"subject": "x x x", "body": "x x x", "context": {"customer_phone": "201012345678"}}, headers=IDEM())
check("support requests refuse anything but diagnostic context", r.status_code == 422, r.status_code)
# support access (#428): another workspace's member can't see or grant it, and a forged request token is refused
r = call("GET", "/v1/workspace/support-access", B["token"], A["ws"])
check("cannot see another workspace's support access", r.status_code in (403, 404), f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/workspace/support-access/requests/" + "x" * 48, A["token"], A["ws"])
check("a forged support request token is refused", r.status_code == 410, f"{r.status_code} {r.text[:120]}")
# the setup steps (the home page): a member's own workspace only, and a role is told what it may not see, not the state
r = call("GET", "/v1/workspace/setup", B["token"], A["ws"])
check("cannot see another workspace's setup steps", r.status_code in (403, 404), f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/workspace/setup", A["token"], A["ws"])
check("setup steps say their state and nothing more", r.status_code == 200 and all(set(s) == {"id", "optional", "state"} for s in r.json()["data"]), f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/whatsapp/numbers", B["token"], A["ws"])
check("cannot act in a workspace you are not a member of", r.status_code == 403, r.status_code)
for method, path, body in [
    ("GET", f"/v1/whatsapp/numbers/{NA}/messages", None),
    ("POST", f"/v1/whatsapp/numbers/{NA}/messages", {"to": "01012345678", "type": "text", "text": "x"}),
    ("GET", f"/v1/whatsapp/numbers/{NA}/templates", None),
    ("DELETE", f"/v1/whatsapp/numbers/{NA}/templates/x", None),
]:
    r = call(method, path, B["token"], B["ws"], body, {"Idempotency-Key": str(uuid.uuid4())})
    check(f"IDOR {method} {path.replace(NA, '{A-number}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/workspace/members/{A['id']}", B["token"], B["ws"], {"role": "agent"})
check("cannot change a member of another workspace", r.status_code == 404, r.status_code)
for bad in ["not-a-uuid", "' or 1=1 --", A["ws"] + "' --"]:
    r = call("GET", "/v1/workspace", A["token"], bad)
    check(f"bad workspace header rejected ({bad[:12]})", r.status_code == 400, r.status_code)

# ---------------- privilege escalation
agent = member(A["ws"], "agent")
r = call("POST", "/v1/whatsapp/numbers", agent["token"], A["ws"], {"provider": "fake", "external_id": "x", "credentials": {"api_key": "k"}})
check("agent cannot connect numbers", r.status_code == 403, r.status_code)
r = call("PATCH", f"/v1/workspace/members/{agent['id']}", agent["token"], A["ws"], {"role": "owner"})
check("agent cannot promote themselves", r.status_code == 403, r.status_code)

r = call("POST", "/v1/workspace/roles", A["token"], A["ws"], {"name": f"role-editor-{uuid.uuid4().hex[:4]}", "permissions": ["workspace.roles.manage", "workspace.members.view"]})
role_editor = r.json()["data"]["id"]
editor = member(A["ws"], "custom", role_editor)
r = call("PATCH", f"/v1/workspace/roles/{role_editor}", editor["token"], A["ws"], {"permissions": ["workspace.roles.manage", "whatsapp.numbers.manage", "workspace.members.manage"]})
check("a role editor cannot grant their own role new powers", r.status_code in (403, 422), f"{r.status_code}: edited own role to add numbers.manage and members.manage")

admin = member(A["ws"], "admin")
r = call("POST", "/v1/workspace/roles", admin["token"], A["ws"], {"name": f"billing-{uuid.uuid4().hex[:4]}", "permissions": ["billing.*"]})
check("an admin cannot create a role with powers admins lack (billing)", r.status_code in (403, 422), f"{r.status_code}: created a billing.* role")

# ---------------- organizations (ADR 0012)
r = call("GET", "/v1/auth/me", A["token"])
org_a = r.json()["organizations"][0]["id"]
r = requests.get(BASE + "/v1/organization", headers={"Accept": "application/json", "Authorization": f"Bearer {B['token']}", "X-Organization-Id": org_a})
check("cannot open another person's organization", r.status_code == 403, r.status_code)
r = requests.post(BASE + f"/v1/organization/workspaces/{B['ws']}/members", json={"user_id": A["id"], "role": "agent"},
                  headers={"Accept": "application/json", "Authorization": f"Bearer {A['token']}", "X-Organization-Id": org_a})
check("cannot add people to another organization's workspace", r.status_code == 404, r.status_code)
r = call("POST", "/v1/workspace/roles", A["token"], A["ws"], {"name": "org-sneak", "permissions": ["organization.members.manage"]})
check("organization powers cannot go into a workspace role", r.status_code == 422, r.status_code)

# ---------------- inbox
CA, CB, CON, OLD = (str(uuid.uuid4()) for _ in range(4))
data_sql(f"insert into contacts_contacts (id, workspace_id, phone, name, created_at, updated_at) values "
    f"('{CA}', '{A['ws']}', '201000000001', 'probe', now(), now()), ('{CB}', '{A['ws']}', '201000000002', 'old', now(), now())")
data_sql(f"insert into inbox_conversations (id, workspace_id, contact_id, number_id, unread_count, last_message_at, last_message_direction, last_message_type, last_inbound_at, created_at, updated_at) values "
    f"('{CON}', '{A['ws']}', '{CA}', '{NA}', 1, now(), 'in', 'text', now(), now(), now()), "
    f"('{OLD}', '{A['ws']}', '{CB}', '{NA}', 1, now() - interval '2 days', 'in', 'text', now() - interval '2 days', now(), now())")
for method, path, body in [
    ("GET", f"/v1/inbox/conversations/{CON}", None),
    ("PATCH", f"/v1/inbox/conversations/{CON}", {"status": "closed"}),
    ("POST", f"/v1/inbox/conversations/{CON}/read", None),
    ("GET", f"/v1/inbox/conversations/{CON}/messages", None),
    ("POST", f"/v1/inbox/conversations/{CON}/messages", {"type": "text", "text": "x"}),
    ("POST", f"/v1/inbox/conversations/{CON}/messages", {"type": "template", "template": {"name": "x", "language": "ar"}}),
]:
    r = call(method, path, B["token"], B["ws"], body, {"Idempotency-Key": str(uuid.uuid4())})
    check(f"IDOR {method} {path.replace(CON, '{A-conversation}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/auth/me", B["token"])
check("badges in /me cover only your own workspaces", [w["id"] for w in r.json()["workspaces"]] == [B["ws"]] and r.json()["workspaces"][0]["badges"]["unread"] == 0, r.text[:200])
r = call("GET", "/v1/inbox/conversations", B["token"], B["ws"])
check("another workspace's inbox list is empty", r.status_code == 200 and r.json()["data"] == [], r.text[:200])
r = call("PATCH", f"/v1/inbox/conversations/{CON}", agent["token"], A["ws"], {"assignee_id": admin["id"]})
check("an agent cannot assign conversations to others", r.status_code == 403, r.status_code)
r = call("PATCH", f"/v1/inbox/conversations/{CON}", A["token"], A["ws"], {"assignee_id": B["id"]})
check("conversations cannot be assigned to someone outside the team", r.status_code == 422, r.status_code)
r = call("POST", f"/v1/inbox/conversations/{OLD}/messages", A["token"], A["ws"], {"type": "text", "text": "late"}, {"Idempotency-Key": str(uuid.uuid4())})
check("free-form reply refused after the 24-hour window", r.status_code == 409 and r.json().get("code") == "window-closed", f"{r.status_code} {r.text[:120]}")
# templates after the window (#60): only a template the number has approved goes out (the probe's Fake number has
# none: the sent case is in Pest, TemplateRepliesTest), never an authentication one from the inbox; a forged
# components shape is refused
r = call("POST", f"/v1/inbox/conversations/{OLD}/messages", agent["token"], A["ws"], {"type": "template", "template": {"name": "order_followup", "language": "ar", "components": [{"type": "body", "parameters": [{"type": "text", "text": "probe"}]}]}}, {"Idempotency-Key": str(uuid.uuid4())})
check("a template the number doesn't have approved is refused before it is queued", r.status_code == 422 and r.json().get("code") == "template-not-approved", f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/numbers/{NA}/messages", A["token"], A["ws"], {"to": "01012345678", "type": "template", "template": {"name": "not_on_this_number", "language": "ar"}}, {"Idempotency-Key": str(uuid.uuid4())})
check("the messages API refuses a template the number doesn't have approved", r.status_code == 422 and r.json().get("code") == "template-not-approved", f"{r.status_code} {r.text[:120]}")
# a role that can reply but not see templates can't send one (the picker's list is already 403 for it). The
# role editor's role becomes that role: no new sign-up, the auth limit (20 a minute per IP) is near in this script
r = call("PATCH", f"/v1/workspace/roles/{role_editor}", A["token"], A["ws"], {"permissions": ["inbox.conversations.view", "inbox.conversations.reply"]})
check("the owner can make a reply-only role", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/inbox/conversations/{OLD}/messages", editor["token"], A["ws"], {"type": "template", "template": {"name": "order_followup", "language": "ar"}}, {"Idempotency-Key": str(uuid.uuid4())})
check("sending a template needs whatsapp.templates.view", r.status_code == 403 and r.json().get("code") == "missing-permission", f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/inbox/conversations/{OLD}/messages", agent["token"], A["ws"], {"type": "template", "template": {"name": "x", "language": "ar", "components": "'; drop table whatsapp_messages; --"}}, {"Idempotency-Key": str(uuid.uuid4())})
check("template components must be a list", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
for label, tpl in [
    ("a template name with markup", {"name": "<img src=x onerror=alert(1)>", "language": "ar"}),
    ("a template value with a new line", {"name": "order_followup", "language": "ar", "components": [{"type": "body", "parameters": [{"type": "text", "text": "a\nb"}]}]}),
    ("a template component without a type", {"name": "order_followup", "language": "ar", "components": [{"parameters": []}]}),
]:
    r = call("POST", f"/v1/inbox/conversations/{OLD}/messages", agent["token"], A["ws"], {"type": "template", "template": tpl}, {"Idempotency-Key": str(uuid.uuid4())})
    check(f"{label} is refused (422)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/inbox/conversations?cursor=eyJsYXN0X21lc3NhZ2VfYXQiOiInIG9yIDE9MSAtLSIsImlkIjoieCIsIl9wb2ludHNUb05leHRJdGVtcyI6dHJ1ZX0", A["token"], A["ws"])
check("crafted inbox cursor answers 400", r.status_code == 400, r.status_code)

# inbox productivity (#57, #62–#64, #67–#69, #71): another workspace sees none of it, forged fields are ignored
r = call("POST", f"/v1/inbox/conversations/{CON}/notes", agent["token"], A["ws"], {"body": "probe note", "author_id": B["id"], "workspace_id": B["ws"], "mentions": [admin["id"]]}, IDEM())
check("an agent writes a note; forged author and workspace are ignored", r.status_code == 201 and r.json()["data"]["author_id"] == agent["id"], f"{r.status_code} {r.text[:160]}")
NOTE = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("POST", f"/v1/inbox/conversations/{CON}/notes", agent["token"], A["ws"], {"body": "x", "mentions": [B["id"]]}, IDEM())
check("a note cannot mention someone outside the team", r.status_code == 422 and r.json().get("code") == "mention-not-member", f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/inbox/notes/{NOTE}", admin["token"], A["ws"], {"body": "rewritten"})
check("only a note's author can change it", r.status_code == 403 and r.json().get("code") == "not-note-author", f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/inbox/tags", A["token"], A["ws"], {"name": f"probe-{uuid.uuid4().hex[:4]}", "color": "blue"})
TAG = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("POST", "/v1/inbox/quick-replies", A["token"], A["ws"], {"title": "probe", "shortcut": f"p{uuid.uuid4().hex[:6]}", "body_ar": "{{customer_name}}", "shared": True})
QR = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("POST", "/v1/inbox/views", A["token"], A["ws"], {"name": f"probe-{uuid.uuid4().hex[:4]}", "filters": {"assignee": "me"}})
VIEW = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
for method, path, body in [
    ("GET", f"/v1/inbox/conversations/{CON}/notes", None),
    ("POST", f"/v1/inbox/conversations/{CON}/notes", {"body": "x"}),
    ("PATCH", f"/v1/inbox/notes/{NOTE}", {"body": "x"}),
    ("DELETE", f"/v1/inbox/notes/{NOTE}", None),
    ("GET", f"/v1/inbox/conversations/{CON}/presence", None),
    ("POST", f"/v1/inbox/conversations/{CON}/presence", {"state": "viewing"}),
    ("POST", f"/v1/inbox/conversations/{CON}/snooze", {"preset": "tomorrow"}),
    ("DELETE", f"/v1/inbox/conversations/{CON}/snooze", None),
    ("POST", f"/v1/inbox/conversations/{CON}/quick-replies/{QR}/render", None),
    ("PATCH", f"/v1/inbox/quick-replies/{QR}", {"title": "x"}),
    ("DELETE", f"/v1/inbox/quick-replies/{QR}", None),
    ("PATCH", f"/v1/inbox/tags/{TAG}", {"name": "x"}),
    ("DELETE", f"/v1/inbox/tags/{TAG}", None),
    ("PATCH", f"/v1/inbox/views/{VIEW}", {"name": "x"}),
    ("DELETE", f"/v1/inbox/views/{VIEW}", None),
]:
    r = call(method, path, B["token"], B["ws"], body, IDEM())
    check(f"IDOR {method} {path.replace(CON, '{A-conversation}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/inbox/conversations/bulk", B["token"], B["ws"], {"action": "close", "conversation_ids": [CON]}, IDEM())
check("bulk actions never reach another workspace's conversations", r.status_code == 200 and r.json()["data"][0]["result"] == "not_found", f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/inbox/conversations/{CON}", A["token"], A["ws"], {"tag_ids": [str(uuid.uuid4())]})
check("unknown tags are refused", r.status_code == 422 and r.json().get("code") == "unknown-tag", f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/inbox/mentions", B["token"], B["ws"])
check("another workspace's mentions feed is empty", r.status_code == 200 and r.json()["data"] == [], r.text[:160])
for label, path in [("tags", "/v1/inbox/tags"), ("quick replies", "/v1/inbox/quick-replies"), ("views", "/v1/inbox/views")]:
    r = call("GET", path, B["token"], B["ws"])
    check(f"another workspace's {label} are not listed", r.status_code == 200 and r.json()["data"] == [], r.text[:160])
r = call("POST", "/v1/inbox/quick-replies", agent["token"], A["ws"], {"title": "x", "shortcut": "x", "body_ar": "x", "shared": True})
check("an agent cannot share a quick reply with the team", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/inbox/tags", agent["token"], A["ws"], {"name": "x", "color": "red"})
check("an agent cannot change the tag list", r.status_code == 403, r.status_code)
r = call("POST", "/v1/inbox/conversations/bulk", agent["token"], A["ws"], {"action": "assign", "conversation_ids": [CON], "assignee_id": admin["id"]}, IDEM())
check("bulk assign keeps the one-at-a-time rules", r.status_code == 200 and r.json()["data"][0].get("code") == "cannot-assign", f"{r.status_code} {r.text[:160]}")
r = call("POST", "/v1/inbox/views", A["token"], A["ws"], {"name": "inject", "filters": {"status": "open' or 1=1 --"}})
check("saved view filters are validated", r.status_code == 422, r.status_code)
for q in ["' or 1=1 --", "%", "_%_", "\\'); drop table contacts_contacts; --"]:
    r = call("GET", "/v1/inbox/conversations?q=" + requests.utils.quote(q), B["token"], B["ws"])
    check(f"search input stays data ({q[:10]})", r.status_code in (200, 422) and (r.status_code == 422 or r.json()["data"] == []), f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/inbox/conversations/{OLD}/quick-replies/{QR}/render", A["token"], A["ws"])
check("quick replies are not filled in outside the 24-hour window", r.status_code == 409 and r.json().get("code") == "window-closed", f"{r.status_code} {r.text[:120]}")

# ---------------- orders
r = call("POST", "/v1/orders", A["token"], A["ws"], {"customer_phone": "01000000001", "items": [{"title": "probe", "quantity": 1, "unit_price": 1000}],
         "address": {"raw": "x"}, "workspace_id": B["ws"], "status": "delivered", "total": 1, "contact_id": None}, {"Idempotency-Key": str(uuid.uuid4())})
check("order create ignores forged fields (status, total, workspace)", r.status_code == 201 and r.json()["data"]["status"] == "new" and r.json()["data"]["total"]["amount"] == 1000, f"{r.status_code} {r.text[:160]}")
OA = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
for method, path, body in [
    ("GET", f"/v1/orders/{OA}", None), ("PATCH", f"/v1/orders/{OA}", {"note": "x"}),
    ("POST", f"/v1/orders/{OA}/confirm", None), ("POST", f"/v1/orders/{OA}/cancel", None),
    ("GET", f"/v1/orders/{OA}/timeline", None), ("GET", f"/v1/inbox/conversations/{CON}/orders", None),
]:
    r = call(method, path, B["token"], B["ws"], body)
    check(f"IDOR {method} {path.replace(OA, '{A-order}').replace(CON, '{A-conversation}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/orders", B["token"], B["ws"], {"contact_id": CA, "items": [{"title": "x", "quantity": 1, "unit_price": 1}]}, {"Idempotency-Key": str(uuid.uuid4())})
check("cannot create an order for another workspace's contact", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/orders", A["token"], A["ws"], {"customer_phone": "01000000001", "items": [{"title": "x", "quantity": -5, "unit_price": 100}]}, {"Idempotency-Key": str(uuid.uuid4())})
check("negative quantities are refused", r.status_code == 422, r.status_code)

# ---------------- confirmation engine
r = call("PUT", "/v1/confirmation/settings", agent["token"], A["ws"], {"enabled": False})
check("an agent cannot change confirmation settings", r.status_code == 403, r.status_code)
r = call("PUT", "/v1/confirmation/settings", B["token"], B["ws"], {"number_id": NA})
check("confirmation cannot send from another workspace's number", r.status_code == 422, r.status_code)
r = call("PUT", "/v1/confirmation/settings", A["token"], A["ws"], {"template_name": "x'); drop table orders_orders; --"})
check("template names are restricted to Meta's format", r.status_code == 422, r.status_code)
r = call("GET", f"/v1/orders/{OA}/confirmation", B["token"], B["ws"])
check("IDOR GET /v1/orders/{A-order}/confirmation from another workspace", r.status_code == 404, r.status_code)

r = call("POST", "/v1/confirmation/bulk", B["token"], B["ws"], {"action": "cancel", "order_ids": [OA]}, {"Idempotency-Key": str(uuid.uuid4())})
check("bulk actions cannot touch another workspace's orders", r.status_code == 200 and r.json()["data"][0]["result"] == "not_found", f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/orders/board?governorate=C%27%20or%201%3D1--", A["token"], A["ws"])
check("board filters are validated", r.status_code == 422, r.status_code)
r = call("PATCH", f"/v1/orders/{OA}", A["token"], A["ws"], {"owner_id": B["id"]})
check("orders cannot be given to someone outside the team", r.status_code == 422, r.status_code)

# ---------------- addresses, address capture, local formats (#90 #108 #109 #110 #92)
r = call("GET", "/v1/addresses/districts?q=%27%20or%201%3D1--", A["token"], A["ws"])
check("district search treats quotes as text", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/addresses/districts?q=%25", A["token"], A["ws"])
check("district search needs two characters", r.status_code == 422, r.status_code)
r = call("GET", "/v1/addresses/districts?governorate=C")
check("districts need a signed-in user", r.status_code == 401, r.status_code)
r = call("POST", "/v1/addresses/parse", A["token"], A["ws"], {"text": "ش" * 600})
check("parse refuses oversized text", r.status_code == 422, r.status_code)
r = call("GET", f"/v1/orders/{OA}/address-request", B["token"], B["ws"])
check("IDOR GET /v1/orders/{A-order}/address-request from another workspace", r.status_code == 404, r.status_code)

# ---------------- Gulf regions on addresses (#296)
r = call("PATCH", f"/v1/orders/{OA}", B["token"], B["ws"], {"address": {"region": "KW-HA", "area": "x", "street": "y"}})
check("IDOR PATCH /v1/orders/{A-order} with a Gulf address from another workspace", r.status_code == 404, r.status_code)
for forged in [{"region": "SA-01", "country": "AE"}, {"region": "SA-01", "governorate": "SA-02"}, {"region": "SA-99"},
               {"region": "SA-01' or '1'='1"}, {"governorate": "C", "country": "KW"}, {"country": "XX"}, {"region": ["SA-01"]}]:
    r = call("PATCH", f"/v1/orders/{OA}", A["token"], A["ws"], {"address": {**forged, "area": "x", "street": "y"}})
    check(f"an order address refuses a forged region/country {str(forged)[:40]}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
check("the forged Gulf addresses left the order untouched",
      data_sql(f"select coalesce(address->>'region', '-') from orders_orders where id = '{OA}'") == "-", "changed")
r = call("GET", "/v1/orders/board?governorate=SA-01%27%20or%201%3D1--", A["token"], A["ws"])
check("the board's Gulf region filter is validated", r.status_code == 422, r.status_code)
r = call("GET", "/v1/couriers/scorecard?governorate=KW-ZZ", A["token"], A["ws"])
check("the scorecard takes known regions only", r.status_code in (403, 404, 422), r.status_code)
r = call("POST", "/v1/addresses/parse", A["token"], A["ws"], {"text": "السالمية", "country": "KW", "governorate": "SA-01"})
check("parse refuses a region of another country", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/addresses/regions?country=JO", A["token"], A["ws"])
check("regions are listed for known countries only", r.status_code == 422, r.status_code)
r = call("POST", f"/v1/orders/{OA}/address-request", B["token"], B["ws"], None, {"Idempotency-Key": str(uuid.uuid4())})
check("IDOR POST /v1/orders/{A-order}/address-request from another workspace", r.status_code == 404, r.status_code)
r = call("POST", f"/v1/orders/{OA}/address-request", A["token"], A["ws"])
check("asking for an address needs an Idempotency-Key", r.status_code == 400, r.status_code)
# ---------------- order ops in chat: create from chat, change requests, shipments, delivery updates (#111-#114)
r = call("POST", f"/v1/inbox/conversations/{CON}/orders", A["token"], A["ws"], {"items": [{"title": "probe", "quantity": 1, "unit_price": 1000}],
         "workspace_id": B["ws"], "status": "delivered", "total": 1, "conversation_id": str(uuid.uuid4()), "contact_id": str(uuid.uuid4()), "customer_phone": "01099999999"},
         {"Idempotency-Key": str(uuid.uuid4())})
check("chat order ignores forged fields (status, total, workspace, conversation, phone)", r.status_code == 201 and r.json()["data"]["status"] == "new"
      and r.json()["data"]["total"]["amount"] == 1000 and r.json()["data"]["conversation_id"] == CON and r.json()["data"]["customer"]["phone"] != "201099999999", f"{r.status_code} {r.text[:200]}")
CR = str(uuid.uuid4())
for method, path, body, hdr in [
    ("GET", f"/v1/inbox/conversations/{CON}/order-draft", None, None),
    ("POST", f"/v1/inbox/conversations/{CON}/orders", {"items": [{"title": "x", "quantity": 1, "unit_price": 1}]}, {"Idempotency-Key": str(uuid.uuid4())}),
    ("GET", f"/v1/orders/{OA}/change-requests", None, None),
    ("POST", f"/v1/orders/{OA}/change-requests/{CR}/approve", {"items": [{"title": "x", "quantity": 1, "unit_price": 1}]}, {"Idempotency-Key": str(uuid.uuid4())}),
    ("POST", f"/v1/orders/{OA}/change-requests/{CR}/reject", None, None),
    ("GET", f"/v1/orders/{OA}/shipment", None, None),
    ("POST", f"/v1/orders/{OA}/shipment", {"provider": "fake"}, {"Idempotency-Key": str(uuid.uuid4())}),
]:
    r = call(method, path, B["token"], B["ws"], body, hdr)
    check(f"IDOR {method} {path.replace(OA, '{A-order}').replace(CON, '{A-conversation}').replace(CR, '{id}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/orders/{OA}/change-requests/{CR}/approve", A["token"], A["ws"], {})
check("approving a change needs an Idempotency-Key", r.status_code == 400, r.status_code)
r = call("POST", f"/v1/orders/{OA}/shipment", agent["token"], A["ws"], {"provider": "fake"}, {"Idempotency-Key": str(uuid.uuid4())})
check("an agent cannot book shipments", r.status_code == 403, r.status_code)
r = call("PUT", "/v1/couriers/settings", agent["token"], A["ws"], {"review": {"enabled": True}})
check("an agent cannot change delivery update settings", r.status_code == 403, r.status_code)
r = call("PUT", "/v1/couriers/settings", B["token"], B["ws"], {"number_id": NA})
check("delivery updates cannot send from another workspace's number", r.status_code == 422, r.status_code)
r = call("PUT", "/v1/couriers/settings", A["token"], A["ws"], {"review": {"link": "javascript:alert(1)"}})
check("the review link must be https", r.status_code == 422, r.status_code)
r = call("PUT", "/v1/couriers/settings", A["token"], A["ws"], {"updates": {"delivered": {"template_name": "x'); drop table orders_orders; --"}}})
check("delivery update template names are restricted to Meta's format", r.status_code == 422, r.status_code)
r = call("POST", "/webhooks/couriers/fake", body={"events": [{"id": "p", "tracking_number": "FAKEPROBE", "status": "DELIVERED"}]})
check("courier webhooks without a valid signature are refused", r.status_code in (401, 404), r.status_code)
r = call("POST", "/webhooks/couriers/nope", body={"events": []})
check("unknown couriers answer 404", r.status_code == 404, r.status_code)
r = call("PATCH", "/v1/workspace/settings", agent["token"], A["ws"], {"currency": "USD"})
check("an agent cannot change the workspace's time zone or currency", r.status_code == 403, r.status_code)
r = call("PATCH", "/v1/workspace/settings", A["token"], A["ws"], {"timezone": "../../etc/passwd"})
check("workspace time zones must be real IANA zones", r.status_code == 422, r.status_code)
r = call("PATCH", "/v1/workspace/settings", B["token"], A["ws"], {"currency": "USD"})
check("workspace settings cannot be changed from outside the team", r.status_code in (403, 404), r.status_code)

# ---------------- features, built-in roles, audit filters, language, phone search (#32 #83 #87 #89 #91)
r = call("GET", "/v1/workspace/features", A["token"], A["ws"])
feats = (r.json().get("data") or {}).get("features") if r.status_code == 200 else None
check("a member reads the workspace's features, as booleans only", isinstance(feats, dict) and feats and all(isinstance(v, bool) for v in feats.values()), f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/workspace/features", B["token"], A["ws"])
check("cannot read another workspace's features", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
roles = call("GET", "/v1/workspace/roles", A["token"], A["ws"]).json().get("data", [])
check("the roles list has the new built-in roles with Arabic and English labels",
      {"supervisor", "confirmation_agent", "marketer", "read_only"} <= {x["id"] for x in roles if x.get("built_in")}
      and all(set((x.get("label") or {})) == {"ar", "en"} for x in roles if x.get("built_in")), [x.get("id") for x in roles])
# the agent from above, as read-only then as a confirmation agent (set in the database, then put back)
set_role = lambda role: sql(f"update workspaces_members set role = '{role}' where workspace_id = '{A['ws']}' and user_id = '{agent['id']}'")
set_role("read_only")
r = call("GET", "/v1/orders", agent["token"], A["ws"])
check("read-only sees the orders", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
for method, path, body in [("PATCH", "/v1/workspace/settings", {"currency": "USD"}), ("PUT", "/v1/confirmation/settings", {"enabled": False}),
                           ("POST", f"/v1/orders/{OA}/cancel", {"reason": "probe"}), ("PATCH", f"/v1/orders/{OA}", {"note": "probe"}),
                           ("POST", "/v1/workspace/roles", {"name": "sneak", "permissions": ["orders.orders.view"]}),
                           ("PATCH", f"/v1/workspace/members/{agent['id']}", {"role": "supervisor"}),
                           ("POST", "/v1/workspace/invitations", {"email": "x@probe.test", "role": "read_only"})]:
    r = call(method, path, agent["token"], A["ws"], body, IDEM())
    check(f"read-only cannot {method} {path.replace(OA, '{order}').replace(agent['id'], '{self}')}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
set_role("confirmation_agent")
for method, path, body in [("PUT", "/v1/confirmation/settings", {"enabled": False}), ("GET", f"/v1/inbox/conversations/{CON}/order-draft", None),
                           ("PATCH", f"/v1/workspace/members/{agent['id']}", {"role": "supervisor"}), ("GET", "/v1/workspace/audit", None)]:
    r = call(method, path, agent["token"], A["ws"], body, IDEM())
    check(f"a confirmation agent cannot {method} {path.replace(CON, '{conversation}').replace(agent['id'], '{self}')}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
set_role("agent")
# the audit log: filters are checked, and stay inside the workspace
for q in ["action=" + requests.utils.quote("member.%' or 1=1 --"), "actor=' or 1=1 --", "from=not-a-date", "action=*"]:
    r = call("GET", "/v1/workspace/audit?" + q, A["token"], A["ws"])
    check(f"the audit filter refuses {q[:24]}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("GET", f"/v1/workspace/audit?actor={A['id']}", B["token"], B["ws"])
check("another workspace's audit, filtered by this one's owner, shows none of this workspace", r.status_code == 200 and A["ws"] not in r.text, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/workspace/audit/actions", B["token"], A["ws"])
check("cannot read the audit actions of another workspace", r.status_code == 403, r.status_code)
r = call("GET", "/v1/workspace/audit/actions", agent["token"], A["ws"])
check("an agent cannot read the audit actions", r.status_code == 403, r.status_code)
# language: only the language changes
r = call("PATCH", "/v1/auth/me", agent["token"], body={"locale": "en", "email": "evil@probe.test", "email_verified_at": None, "name": "x", "id": B["id"]})
me = r.json().get("user", {}) if r.status_code == 200 else {}
check("changing your language changes nothing else", me.get("locale") == "en" and me.get("email") == agent["email"] and me.get("id") == agent["id"], f"{r.status_code} {r.text[:160]}")
r = call("PATCH", "/v1/auth/me", agent["token"], body={"locale": "<script>"})
check("an unknown language is refused", r.status_code == 422, r.status_code)
r = call("PATCH", "/v1/auth/me", body={"locale": "en"})
check("changing a language needs a session", r.status_code == 401, r.status_code)
# phone search: workspace-scoped, normalised, no injection
r = call("GET", "/v1/orders?phone=" + requests.utils.quote("٠١٠٠٠٠٠٠٠٠١"), A["token"], A["ws"])
check("the orders phone search reads Arabic-Indic digits", r.status_code == 200 and any(o["id"] == OA for o in r.json()["data"]), f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/orders?phone=01000000001", B["token"], B["ws"])
check("the orders phone search stays in the workspace", r.status_code == 200 and OA not in r.text, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/contacts?phone=01000000001", A["token"], A["ws"])
check("the contacts list finds a customer by phone", r.status_code == 200 and any(c["phone"] == "201000000001" for c in r.json()["data"]), f"{r.status_code} {r.text[:160]}")
for who, ws in [(B, A["ws"])]:
    r = call("GET", "/v1/contacts", who["token"], ws)
    check("cannot list another workspace's contacts", r.status_code == 403, r.status_code)
r = call("GET", "/v1/contacts?phone=01000000001", B["token"], B["ws"])
check("the contacts phone search stays in the workspace", r.status_code == 200 and "201000000001" not in r.text, f"{r.status_code} {r.text[:120]}")
for bad in ["' or 1=1 --", "%", "0" * 41]:
    r = call("GET", "/v1/contacts?phone=" + requests.utils.quote(bad), A["token"], A["ws"])
    check(f"the contacts phone search refuses {bad[:12]!r}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/contacts?phone=" + requests.utils.quote("0100' or '1'='1"), A["token"], A["ws"])
check("quotes in a phone search are dropped, not run", r.status_code == 200 and all(c["phone"].startswith("20100111") for c in r.json()["data"]), f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/contacts", editor["token"], A["ws"])
check("a custom role without contacts.contacts.view cannot list contacts", r.status_code == 403, r.status_code)
for query in ["tier=' or 1=1 --", "flag=%25", "consent[marketing]=granted' --", "consent[sms]=granted", "consent=granted"]:
    r = call("GET", "/v1/contacts?" + query, A["token"], A["ws"])
    check(f"the contacts list filters are validated ({query[:16]})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/contacts?tier=new&flag=any&consent[marketing]=none", B["token"], B["ws"])
check("the contacts list filters stay in the workspace (#555)", r.status_code == 200 and "201000000001" not in r.text, f"{r.status_code} {r.text[:120]}")

# ---------------- teams, working hours, assignment, response targets, data masking (#84 #86 #59 #58 #132 #231 #85)
forged = str(uuid.uuid4())
r = call("POST", "/v1/team/teams", A["token"], A["ws"], {"name": "Probe team", "member_ids": [agent["id"]], "workspace_id": B["ws"], "id": forged})
TEAM = r.json().get("data", {}).get("id") if r.status_code == 201 else None
check("an owner creates a team; a forged workspace and id are ignored",
      TEAM is not None and TEAM != forged and data_sql(f"select workspace_id from team_teams where id = '{TEAM}'") == A["ws"], f"{r.status_code} {r.text[:160]}")
BT = call("POST", "/v1/team/teams", B["token"], B["ws"], {"name": "Bob team"}).json()["data"]["id"]
for method, path, body in [("PATCH", f"/v1/team/teams/{TEAM}", {"name": "stolen"}), ("DELETE", f"/v1/team/teams/{TEAM}", None),
                           ("GET", f"/v1/inbox/conversations/{CON}/assignments", None), ("PATCH", f"/v1/team/agents/{agent['id']}", {"capacity": 1})]:
    r = call(method, path, B["token"], B["ws"], body)
    check(f"IDOR {method} {path.replace(str(TEAM), '{A-team}').replace(CON, '{A-conversation}').replace(agent['id'], '{A-agent}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/inbox/conversations/{CON}", A["token"], A["ws"], {"team_id": BT})
check("a conversation cannot join another workspace's team", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/inbox/conversations/bulk", A["token"], A["ws"], {"action": "team", "conversation_ids": [CON], "team_id": BT}, IDEM())
check("bulk team refuses another workspace's team (#553)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/inbox/conversations/bulk", B["token"], B["ws"], {"action": "team", "conversation_ids": [CON], "team_id": BT}, IDEM())
check("bulk team never reaches another workspace's conversations", r.status_code == 200 and r.json()["data"][0]["result"] == "not_found", f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/team/teams", B["token"], B["ws"])
check("another workspace's teams stay hidden", r.status_code == 200 and [t["id"] for t in r.json()["data"]] == [BT], r.text[:160])
r = call("GET", "/v1/team/rules", agent["token"], A["ws"])
check("an agent reads the inbox rules (workspace.teams.view, #553)", r.status_code == 200, r.status_code)
r = call("GET", "/v1/team/agents/me", agent["token"], A["ws"])
check("an agent reads their own status and load (#553)", r.status_code == 200 and r.json()["data"]["user_id"] == agent["id"], f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/team/agents/me", B["token"], A["ws"])
check("another workspace's owner cannot read /team/agents/me here", r.status_code == 403, r.status_code)
r = call("GET", "/v1/team/agents/me", None, A["ws"])
check("/team/agents/me needs a session", r.status_code == 401, r.status_code)
r = call("PATCH", "/v1/team/rules", A["token"], A["ws"], {"assignment": {"default_capacity": "1; drop table team_settings"}})
check("the default capacity is validated", r.status_code == 422, r.status_code)
for method, path, body in [("PATCH", "/v1/team/rules", {"assignment": {"strategy": "round_robin"}}),
                           ("POST", "/v1/team/teams", {"name": "sneak"}), ("PATCH", f"/v1/team/agents/{agent['id']}", {"capacity": 999, "status": "online"})]:
    r = call(method, path, agent["token"], A["ws"], body)
    check(f"an agent cannot {method} {path.replace(agent['id'], '{self}')}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("PUT", "/v1/team/agents/me/status", agent["token"], A["ws"], {"status": "online", "user_id": A["id"]})
check("an agent sets only their own status (a forged user is ignored)", r.status_code == 200 and r.json()["data"]["user_id"] == agent["id"]
      and data_sql(f"select count(*) from team_agents where user_id = '{A['id']}'") == "0", f"{r.status_code} {r.text[:120]}")
for body in [{"hours": {"enabled": True, "days": {"mon": [{"from": "09:00' or 1=1 --", "to": "17:00"}]}}},
             {"hours": {"days": {"funday": []}}}, {"messages": {"welcome": {"enabled": True, "text": {"ar": "x" * 1001}}}},
             {"response_targets": {"first_response_minutes": -5}}, {"assignment": {"strategy": "everyone"}}]:
    r = call("PATCH", "/v1/team/rules", A["token"], A["ws"], body)
    check(f"bad inbox rules are refused: {json.dumps(body)[:60]}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", "/v1/team/rules", A["token"], A["ws"], {"workspace_id": B["ws"], "auto_away_minutes": 15})
check("inbox rules stay in their workspace (a forged workspace is ignored)", r.status_code == 200
      and data_sql(f"select count(*) from team_settings where workspace_id = '{B['ws']}'") == "0", f"{r.status_code} {r.text[:120]}")
set_role("read_only")
masked = [call("GET", "/v1/inbox/conversations", agent["token"], A["ws"]).json()["data"][0]["contact"]["phone"],
          call("GET", "/v1/contacts", agent["token"], A["ws"]).json()["data"][0]["phone"]]
check("read-only sees customers' phones masked (#85)", all("•" in p and "201000000001" not in p for p in masked), masked)
for path in ["/v1/contacts?phone=2010000", "/v1/orders?phone=01000000001"]:
    r = call("GET", path, agent["token"], A["ws"])
    check(f"read-only cannot search by phone (would unmask digit by digit): {path}", r.status_code == 403 and r.json().get("code") == "pii-required", f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/contacts?q=" + requests.utils.quote("2010000"), agent["token"], A["ws"])
check("read-only: the contacts name search never matches phones (#555)", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:120]}")
prof = call("GET", f"/v1/contacts/{CA}", agent["token"], A["ws"]).json().get("data", {})
panel = call("GET", f"/v1/inbox/conversations/{CON}/customer", agent["token"], A["ws"]).json().get("data", {}).get("contact", {})
check("read-only sees the contact profile and the inbox side panel masked (#85)",
      all("•" in str(x.get("phone")) and "201000000001" not in str(x.get("phone")) for x in (prof, panel)), f"{prof.get('phone')} {panel.get('phone')}")
r = requests.post(BASE + "/v1/contacts/imports", headers={"Accept": "application/json", "Authorization": f"Bearer {agent['token']}", "X-Workspace-Id": A["ws"], **IDEM()},
                  data={"dry_run": "1"}, files={"file": ("c.csv", b"phone\n01000000001\n", "text/csv")}, timeout=60)
check("read-only cannot preview a contact import (and so can't read numbers back from it)", r.status_code == 403, r.status_code)
r = call("GET", "/v1/inbox/conversations?q=01000000001", agent["token"], A["ws"])
check("read-only's inbox search doesn't match phone numbers", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:120]}")
set_role("agent")
r = call("GET", "/v1/inbox/conversations", agent["token"], A["ws"])
check("an agent sees customers' phones in full", any(c["contact"]["phone"] == "201000000001" for c in r.json()["data"]), r.text[:160])

# ---------------- authentication
r = call("POST", "/v1/auth/login", body={"email": "' OR 1=1 --", "password": "x", "device_name": "p"})
check("SQL-ish email rejected by validation", r.status_code == 422, r.status_code)
# Rotating X-Forwarded-For: through the real proxy it is overwritten; probing from loopback (a trusted
# proxy address) it is honoured, so the per-account limit (20 failures/hour, any IP) must still stop it.
codes = [call("POST", "/v1/auth/login", body={"email": B["email"], "password": "wrong", "device_name": "p"},
              headers={"X-Forwarded-For": f"10.0.{i // 250}.{i % 250}"}).status_code for i in range(22)]
check("lockout not bypassed by rotating IPs", codes[-1] == 429, codes)
C = signup("carol", verify=False)
r = call("POST", "/v1/whatsapp/numbers", C["token"], C["ws"], {"provider": "fake", "external_id": f"u-{uuid.uuid4().hex[:6]}", "credentials": {"api_key": "k"}})
check("unverified email cannot connect a WhatsApp number", r.status_code == 403, f"{r.status_code}: unverified account connected a number")

# ---------------- contacts core (#73 #72 #79 #77 #55 #78 #61): the account above, now verified, for the outside checks
# (no new sign-up: the per-IP sign-in limit is near full by the 2FA checks; B's tokens are needed below) and the admin
# for the inside ones
sql(f"update users set email_verified_at = now() where id = '{C['id']}'")
for method, path, body in [
    ("GET", f"/v1/contacts/{CA}", None), ("PATCH", f"/v1/contacts/{CA}", {"name": "pwned"}),
    ("PUT", f"/v1/contacts/{CA}/block", {"reason": "x"}), ("DELETE", f"/v1/contacts/{CA}/block", None),
    ("PUT", f"/v1/contacts/{CA}/flag", {"reason": "x"}), ("GET", f"/v1/contacts/{CA}/timeline", None),
    ("GET", f"/v1/inbox/conversations/{CON}/customer", None),
]:
    r = call(method, path, C["token"], C["ws"], body)
    check(f"{method} {path.split(CA)[0].split(CON)[0]}… of another workspace's contact is not found", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = call(method, path, C["token"], A["ws"], body)
    check(f"{method} on a contact, naming a workspace you are not in, is refused", r.status_code == 403, r.status_code)
r = call("PATCH", f"/v1/contacts/{CA}", editor["token"], A["ws"], {"name": "x"})
check("a custom role without contacts.contacts.update cannot edit a contact", r.status_code == 403, r.status_code)
r = call("PATCH", f"/v1/contacts/{CA}", agent["token"], A["ws"], {"name": "Probe Edit", "phone": "201999999999", "workspace_id": C["ws"], "blocked_at": "2020-01-01", "attributes": {"x": "1"}})
check("contact edits refuse unknown attributes", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/contacts/{CA}", agent["token"], A["ws"], {"name": "Probe Edit", "phone": "201999999999", "workspace_id": C["ws"], "blocked_at": "2020-01-01"})
row = data_sql(f"select phone || '/' || workspace_id || '/' || coalesce(blocked_at::text, 'none') from contacts_contacts where id = '{CA}'")
check("forged phone, workspace or block fields are ignored on a contact edit", r.status_code == 200 and row == f"201000000001/{A['ws']}/none", f"{r.status_code} {row}")
r = call("GET", f"/v1/contacts/{CA}/timeline?cursor=forged", admin["token"], A["ws"])
check("a forged timeline cursor answers 400", r.status_code == 400, r.status_code)
r = call("PUT", "/v1/contacts/attributes", agent["token"], A["ws"], {"attributes": []})
check("an agent cannot change the contact attribute schema", r.status_code == 403, r.status_code)
r = call("PUT", "/v1/contacts/attributes", admin["token"], A["ws"], {"attributes": [{"key": "x'; drop table contacts_contacts;--", "label": "x", "type": "text"}]})
check("attribute keys are validated", r.status_code == 422, r.status_code)
r = call("POST", "/v1/contacts/exports", agent["token"], A["ws"], {}, IDEM())
check("an agent cannot export contacts", r.status_code == 403, r.status_code)
r = call("POST", "/v1/contacts/exports", admin["token"], A["ws"], {"phone": "0100' or '1'='1"}, IDEM())
check("export filters are validated", r.status_code in (202, 422) and "or '1'" not in json.dumps(r.json().get("data", {}).get("filters", {})), f"{r.status_code} {r.text[:120]}")
exp = data_sql(f"select id from contacts_exports where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
r = call("GET", f"/v1/contacts/exports/{exp}/download", C["token"], C["ws"])
check("another workspace's contact export cannot be downloaded", r.status_code == 404, r.status_code)
r = requests.post(BASE + "/v1/contacts/imports", headers={"Accept": "application/json", "Authorization": f"Bearer {C['token']}", "X-Workspace-Id": A["ws"], **IDEM()},
                  files={"file": ("c.csv", b"phone\n01000000009\n", "text/csv")}, timeout=60)
check("cannot import contacts into another workspace", r.status_code == 403, r.status_code)
r = requests.post(BASE + "/v1/contacts/imports", headers={"Accept": "application/json", "Authorization": f"Bearer {agent['token']}", "X-Workspace-Id": A["ws"], **IDEM()},
                  files={"file": ("c.csv", b"phone\n01000000009\n", "text/csv")}, timeout=60)
check("an agent cannot import contacts", r.status_code == 403, r.status_code)
r = requests.post(BASE + "/v1/contacts/imports", headers={"Accept": "application/json", "Authorization": f"Bearer {admin['token']}", "X-Workspace-Id": A["ws"], **IDEM()},
                  data={"marketing_consent": "1"}, files={"file": ("c.csv", b"phone\n01000000009\n", "text/csv")}, timeout=60)
check("an import cannot grant consent without the attestation (or the campaigns feature)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/inbox/conversations?contact_id=" + requests.utils.quote("x' or 1=1--"), admin["token"], A["ws"])
check("the inbox contact filter takes ids only", r.status_code == 422, r.status_code)

key = str(uuid.uuid4())
login_body = {"email": A["email"], "password": "Probe-pass-123", "device_name": "p"}
r1 = call("POST", "/v1/auth/login", body=login_body, headers={"Idempotency-Key": key})
r2 = call("POST", "/v1/auth/login", body=login_body, headers={"Idempotency-Key": key})
check("sign-in tokens are never replayed from the idempotency cache", r2.headers.get("Idempotent-Replayed") != "true", "login response with token was cached and replayed")

# ---------------- input handling
r = call("GET", f"/v1/whatsapp/numbers/{NA}/messages?contact=1'%20or%20'1'='1", A["token"], A["ws"])
check("bad contact filter answers 422, not 500", r.status_code == 422, r.status_code)
r = call("GET", f"/v1/whatsapp/numbers/{NA}/messages?per_page=100000", A["token"], A["ws"])
check("per_page capped", r.status_code == 200 and r.json()["meta"]["per_page"] == 100, f"{r.status_code} {r.text[:100]}")
r = call("GET", f"/v1/whatsapp/numbers/{NA}/messages?cursor=garbage", A["token"], A["ws"])
check("garbage cursor answers 400", r.status_code == 400, f"{r.status_code} {r.text[:100]}")
r = call("POST", "/v1/whatsapp/numbers", A["token"], A["ws"], {"provider": "meta_cloud", "external_id": "123/../../me?fields=x", "waba_id": "1", "credentials": {"access_token": "t"}})
check("provider ids are validated (no path injection into provider URLs)", r.status_code == 422 and r.json().get("code") == "validation-failed", f"{r.status_code} {r.text[:120]}")

import base64
evil_cursor = base64.urlsafe_b64encode(json.dumps({"created_at": "x' or 1=1 --", "id": "nope", "_pointsToNextItems": True}).encode()).decode().rstrip("=")
r = call("GET", f"/v1/whatsapp/numbers/{NA}/messages?cursor={evil_cursor}", A["token"], A["ws"])
check("crafted pagination cursor answers 4xx, not 500", 400 <= r.status_code < 500, f"{r.status_code} {r.text[:120]}")
nested = "[" * 5000 + "]" * 5000
r = call("POST", "/v1/auth/login", raw=nested)
check("deeply nested JSON is refused cleanly", 400 <= r.status_code < 500, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/workspaces", A["token"], body={"name": "x"}, headers={"X-HTTP-Method-Override": "DELETE"})
check("method override is refused", r.status_code == 400, r.status_code)
r = call("DELETE", "/v1/auth/me", A["token"])
check("wrong method answers 405 problem+json", r.status_code == 405 and r.headers.get("Content-Type", "").startswith("application/problem+json"), f"{r.status_code} {r.headers.get('Content-Type')}")

# ---------------- webhooks
r = call("POST", f"/webhooks/whatsapp/fake/{NA}", body={"entry": []})
check("webhook without secret rejected", r.status_code == 401, r.status_code)
r = call("POST", f"/webhooks/whatsapp/fake/{NA}", body={}, headers={"X-Trik-Webhook-Secret": "guess"})
check("webhook with wrong secret rejected", r.status_code == 401, r.status_code)
# System Lab fence (ADR 0014): a real number is never reachable through the lab provider's route
r = call("POST", f"/webhooks/whatsapp/lab/{NA}", body={"entry": []}, headers={"X-Trik-Webhook-Secret": "guess"})
check("a real number is not reachable through the lab webhook route", r.status_code == 404, r.status_code)
r = call("POST", "/webhooks/whatsapp/meta_cloud", body={"entry": []})
check("Meta webhook without signature rejected", r.status_code == 401, r.status_code)
r = call("GET", "/webhooks/whatsapp/meta_cloud?hub.mode=subscribe&hub.verify_token=&hub.challenge=1")
check("Meta handshake refused when no verify token is configured", r.status_code == 403, r.status_code)
# a seller's own Meta app: its own address, which says nothing about whether it exists
r = call("POST", f"/webhooks/whatsapp/meta_app/{uuid.uuid4()}", body={"object": "whatsapp_business_account", "entry": []}, headers={"X-Hub-Signature-256": "sha256=" + "0" * 64})
check("an unknown Meta app address is refused as a wrong signature is", r.status_code == 401 and r.json().get("code") == "invalid-signature", f"{r.status_code} {r.text[:80]}")
r = call("POST", f"/webhooks/whatsapp/meta_app/{NA}", body={"entry": []}, headers={"X-Hub-Signature-256": "sha256=" + "0" * 64})
check("a number's id is not a Meta app address", r.status_code == 401, r.status_code)
for q in ["hub.mode=subscribe&hub.verify_token=&hub.challenge=1", "hub.mode=subscribe&hub.verify_token[]=x&hub.challenge=1", "hub.mode=subscribe&hub.verify_token=x&hub.challenge=%3Cscript%3E"]:
    r = call("GET", f"/webhooks/whatsapp/meta_app/{uuid.uuid4()}?{q}")
    check("handshake at an unknown Meta app address refused, nothing echoed", r.status_code == 403 and "script" not in r.text, f"{r.status_code} {r.text[:80]}")
r = call("GET", "/webhooks/whatsapp/meta_app/1%27%20or%201=1?hub.mode=subscribe&hub.verify_token=x&hub.challenge=1")
check("a Meta app address must be an id", r.status_code == 404, r.status_code)
# WhatsApp webhooks take up to 5 MiB (Meta batches changes in one delivery), the other webhooks 1 MiB (F-04)
big = '{"entry":[{"x":"' + "A" * (5 * 1024 * 1024) + '"}]}'
r = call("POST", f"/webhooks/whatsapp/fake/{uuid.uuid4()}", raw=big)
check("oversized WhatsApp webhook body refused before any work", r.status_code == 413, f"{r.status_code} for a 5 MiB+ body")
r = call("POST", "/webhooks/shopify", raw='{"x":"' + "A" * (1024 * 1024) + '"}')
check("oversized store webhook body refused before any work", r.status_code == 413, f"{r.status_code} for a 1 MiB+ body")
codes = {call("POST", f"/webhooks/whatsapp/fake/{uuid.uuid4()}", body={}).status_code for _ in range(400)}
check("webhook endpoint throttles floods of bad requests", 429 in codes, f"400 junk requests got {sorted(codes)}")

# ---------------- store connectors (Shopify)
import base64 as _b64
import hashlib
import hmac as _hmac
import time

SHOP = f"probe-{uuid.uuid4().hex[:8]}.myshopify.com"
AGENT = member(A["ws"], "agent")


def shopify_hook(topic, payload, shop=SHOP, secret=None, delivery=None):
    raw = json.dumps(payload)
    sig = _b64.b64encode(_hmac.new((secret or args.shopify_secret).encode(), raw.encode(), hashlib.sha256).digest()).decode()
    return call("POST", "/webhooks/shopify", raw=raw, headers={
        "X-Shopify-Topic": topic, "X-Shopify-Shop-Domain": shop, "X-Shopify-Hmac-Sha256": sig,
        "X-Shopify-Webhook-Id": delivery or str(uuid.uuid4())})


r = call("POST", "/v1/commerce/shopify/install", AGENT["token"], A["ws"], {"shop": SHOP})
check("an agent cannot connect a store", r.status_code == 403, r.status_code)
for evil in ["x.myshopify.com.evil.io", "evil.io", "x.myshopify.com@evil.io", "x.myshopify.com:444", "127.0.0.1", "169.254.169.254"]:
    r = call("POST", "/v1/commerce/shopify/install", A["token"], A["ws"], {"shop": evil})
    check(f"install refuses a non-Shopify host ({evil})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/commerce/shopify/install", A["token"], A["ws"], {"shop": SHOP})
check("install returns Shopify's consent URL for the shop only", r.status_code == 200 and r.json()["data"]["authorize_url"].startswith(f"https://{SHOP}/admin/oauth/authorize?"), f"{r.status_code} {r.text[:160]}")

q = f"code=c&shop={SHOP}&state=forged&timestamp={int(time.time())}&hmac=" + "0" * 64
r = requests.get(BASE + "/webhooks/shopify/oauth/callback?" + q, allow_redirects=False, timeout=30)
check("forged OAuth callback is refused", r.status_code in (302, 303) and "shopify_error=invalid-signature" in r.headers.get("Location", ""), f"{r.status_code} {r.headers.get('Location')}")
r = requests.get(BASE + f"/webhooks/shopify/app?shop={SHOP}&timestamp={int(time.time())}&hmac=" + "0" * 64, allow_redirects=False, timeout=30)
check("forged app launch is refused", "shopify_error=invalid-signature" in r.headers.get("Location", ""), f"{r.status_code} {r.headers.get('Location')}")

store_id = str(uuid.uuid4())
data_sql(f"insert into commerce_stores (id, workspace_id, platform, shop_domain, scopes, status, backfill, created_at, updated_at) "
    f"values ('{store_id}', '{A['ws']}', 'shopify', '{SHOP}', 'read_orders', 'active', '{{}}', now(), now())")

r = call("GET", "/v1/commerce/stores", B["token"], B["ws"])
check("another workspace does not see the store", r.status_code == 200 and all(s["id"] != store_id for s in r.json()["data"]), r.text[:160])
r = call("GET", "/v1/commerce/stores", B["token"], A["ws"])
check("a non-member cannot list a workspace's stores", r.status_code in (403, 404), r.status_code)
r = call("DELETE", f"/v1/commerce/stores/{store_id}", B["token"], B["ws"])
check("another workspace cannot disconnect the store (IDOR)", r.status_code == 404, r.status_code)
r = call("POST", f"/v1/commerce/stores/{store_id}/backfill", B["token"], B["ws"], {}, headers={"Idempotency-Key": str(uuid.uuid4())})
check("another workspace cannot re-import the store (IDOR)", r.status_code == 404, r.status_code)
r = call("DELETE", f"/v1/commerce/stores/{store_id}", AGENT["token"], A["ws"])
check("an agent cannot disconnect the store", r.status_code == 403, r.status_code)
r = call("GET", "/v1/commerce/stores", A["token"], A["ws"])
check("store listing never returns the token", r.status_code == 200 and "access_token" not in r.text, r.text[:160])
r = call("PATCH", f"/v1/commerce/stores/{store_id}", B["token"], B["ws"], {"settings": {"cancel_in_store": True}})
check("another workspace cannot change a store's write-back (IDOR)", r.status_code == 404, r.status_code)
r = call("PATCH", f"/v1/commerce/stores/{store_id}", AGENT["token"], A["ws"], {"settings": {"cancel_in_store": True}})
check("an agent cannot turn on cancelling orders in the store", r.status_code == 403, r.status_code)
r = call("PATCH", f"/v1/commerce/stores/{store_id}", A["token"], A["ws"], {"settings": {"access_token": "x", "status": "active"}})
check("store settings refuse unknown fields (no mass assignment)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")

order = {"id": 990000000 + int(uuid.uuid4().int % 1000000), "name": "#P1", "created_at": "2026-11-27T10:00:00Z", "updated_at": "2026-11-27T10:00:00Z",
         "financial_status": "pending", "currency": "EGP", "current_total_price": "100.00",
         "shipping_address": {"phone": "01012345678", "address1": "x", "city": "y", "province_code": "C", "country_code": "EG"},
         "line_items": [{"id": 1, "title": "t", "quantity": 1, "price": "100.00"}]}
r = shopify_hook("orders/create", order, secret="attacker")
check("Shopify webhook with a wrong signature is refused", r.status_code == 401, r.status_code)
r = call("POST", "/webhooks/shopify", raw=json.dumps(order), headers={"X-Shopify-Topic": "orders/create", "X-Shopify-Shop-Domain": SHOP})
check("Shopify webhook without a signature is refused", r.status_code == 401, r.status_code)
r = shopify_hook("orders/create", order, shop="evil.io")
check("Shopify webhook with a forged shop header is refused", r.status_code == 400, r.status_code)
delivery = str(uuid.uuid4())
r1 = shopify_hook("orders/create", order, delivery=delivery)
r2 = shopify_hook("orders/create", order, delivery=delivery)
stored = data_sql(f"select count(*) || ' ' || coalesce(string_agg(distinct workspace_id::text, ','), '') from commerce_webhook_events where store_id = '{store_id}'")
check("a signed delivery is stored once, in the store's workspace, however often it is sent",
      r1.status_code == 200 and r2.status_code == 200 and stored == f"1 {A['ws']}", f"{r1.status_code} {r2.status_code} stored={stored}")
time.sleep(3)
landed = data_sql(f"select string_agg(distinct workspace_id::text, ',') from orders_orders where source = 'shopify' and external_id = '{order['id']}'")
# processed only where a queue worker runs: never in another workspace
check("the order never lands in another workspace", landed in ("", A["ws"]), f"landed in {landed}")

# ---------------- EasyOrders
r = call("POST", "/v1/commerce/easyorders/install", AGENT["token"], A["ws"])
check("an agent cannot start an EasyOrders install", r.status_code == 403, r.status_code)
r = call("POST", f"/webhooks/easyorders/install/{uuid.uuid4().hex}{uuid.uuid4().hex[:16]}", body={"api_key": "attacker", "store_id": str(uuid.uuid4())})
check("a forged EasyOrders install callback is refused", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/webhooks/easyorders/{uuid.uuid4().hex}{uuid.uuid4().hex[:16]}", body={"id": str(uuid.uuid4())})
check("an unknown EasyOrders webhook URL is refused", r.status_code == 404, r.status_code)
r = call("POST", "/v1/commerce/easyorders/install", A["token"], A["ws"])
eo_url = r.json().get("data", {}).get("install_url", "") if r.status_code == 200 else ""
check("the EasyOrders install link only points at EasyOrders", eo_url.startswith("https://app.easy-orders.net/#/install-app?"), eo_url[:80])
eo_store = str(uuid.uuid4())
data_sql(f"insert into commerce_stores (id, workspace_id, platform, shop_domain, scopes, status, backfill, settings, created_at, updated_at) "
    f"values ('{eo_store}', '{A['ws']}', 'easyorders', '{uuid.uuid4()}', 'orders:read', 'active', '{{}}', '{{}}', now(), now())")
r = call("PATCH", f"/v1/commerce/stores/{eo_store}", A["token"], A["ws"], {"settings": {"cancel_in_store": True}})
check("a setting of another platform is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/commerce/stores/{eo_store}", B["token"], B["ws"], {"settings": {"write_status": False}})
check("another workspace cannot change an EasyOrders store (IDOR)", r.status_code == 404, r.status_code)

# ---------------- WooCommerce, Google Sheets, the custom store API and outbound webhooks (#118 #120 #121)
# Its own outsider and patient calls: the sections above already spent B's per-user budget.
SC_OUT = signup("stores-outsider")


def pcall(m, path, token=None, ws=None, body=None, headers=None, raw=None):
    for _ in range(3):
        r = call(m, path, token, ws, body, headers=headers, raw=raw)
        if r.status_code != 429 or path.startswith("/v1/store-api"):
            return r
        wait_out(r)
    return r


r = pcall("POST", "/v1/commerce/woocommerce/connect", AGENT["token"], A["ws"], {"url": "https://shop.example.com", "consumer_key": "ck_" + "a" * 40, "consumer_secret": "cs_" + "b" * 40})
check("an agent cannot connect a WooCommerce store", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/commerce/woocommerce/authorize", SC_OUT["token"], A["ws"], {"url": "https://shop.example.com"})
check("a non-member cannot start a WooCommerce connection in another workspace", r.status_code == 403, r.status_code)
for evil in ["http://shop.example.com", "https://127.0.0.1", "https://169.254.169.254/latest/meta-data", "https://localhost", "https://10.0.0.5",
             "https://[::1]", "https://user:pass@shop.example.com", "https://shop.example.com:8443", "https://0x7f000001", "file:///etc/passwd"]:
    r = pcall("POST", "/v1/commerce/woocommerce/authorize", A["token"], A["ws"], {"url": evil})
    check(f"WooCommerce refuses an unsafe store address ({evil})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/webhooks/woocommerce/{uuid.uuid4().hex}{uuid.uuid4().hex[:16]}", raw=json.dumps({"id": 1}),
          headers={"X-WC-Webhook-Topic": "order.created", "X-WC-Webhook-Signature": "AAAA"})
check("an unknown WooCommerce webhook URL is refused", r.status_code == 404, r.status_code)
r = pcall("POST", f"/webhooks/woocommerce/keys/{uuid.uuid4().hex}{uuid.uuid4().hex[:16]}",
          body={"key_id": 1, "user_id": "1", "consumer_key": "ck_" + "a" * 40, "consumer_secret": "cs_" + "b" * 40, "key_permissions": "read_write"})
check("a forged WooCommerce key callback is refused", r.status_code == 404, f"{r.status_code} {r.text[:120]}")

r = requests.get(BASE + "/webhooks/google/oauth/callback?state=forged&code=c", allow_redirects=False, timeout=30)
check("a forged Google OAuth callback connects nothing", r.status_code in (302, 303) and "sheets_error=" in r.headers.get("Location", ""), f"{r.status_code} {r.headers.get('Location')}")
r = pcall("POST", "/v1/commerce/sheets/connect", AGENT["token"], A["ws"], {})
check("an agent cannot connect Google Sheets", r.status_code == 403, r.status_code)

# Consent links bound to the browser that started them (#564 review): the connect call sets an HttpOnly, Secure,
# SameSite=Lax nonce cookie; a callback without it (a forwarded link) connects nothing and never calls the platform.
def consent_cookie(resp, name):
    """The raw value of a Set-Cookie and whether it is HttpOnly, Secure, SameSite=Lax and path-scoped."""
    for part in resp.raw.headers.getlist("Set-Cookie"):
        if part.startswith(name + "="):
            attrs = part.lower()
            return part.split(";", 1)[0].split("=", 1)[1], ("httponly" in attrs and "secure" in attrs and "samesite=lax" in attrs and "path=/" in attrs)
    return None, False


def shopify_query(params):
    params = {**params, "timestamp": str(int(time.time()))}
    msg = "&".join(f"{k}={params[k]}" for k in sorted(params))
    params["hmac"] = _hmac.new(args.shopify_secret.encode(), msg.encode(), hashlib.sha256).hexdigest()
    return "&".join(f"{k}={requests.utils.quote(str(v), safe='')}" for k, v in params.items())


r = pcall("POST", "/v1/commerce/shopify/install", A["token"], A["ws"], {"shop": SHOP})
nonce, flags = consent_cookie(r, "trik_consent_shopify")
check("the Shopify install sets an HttpOnly, Secure, SameSite=Lax consent cookie", r.status_code == 200 and nonce and flags, f"{r.status_code} {r.headers.get('Set-Cookie')}")
if r.status_code == 200:
    state = dict(x.split("=", 1) for x in r.json()["data"]["authorize_url"].split("?", 1)[1].split("&"))["state"]
    fwd = requests.get(BASE + "/webhooks/shopify/oauth/callback?" + shopify_query({"code": "probe", "shop": SHOP, "state": state}), allow_redirects=False, timeout=30)
    check("a forwarded Shopify consent link (no browser cookie) connects nothing", fwd.status_code == 403 and "text/html" in fwd.headers.get("Content-Type", ""), f"{fwd.status_code} {fwd.headers.get('Location')}")
    again = requests.get(BASE + "/webhooks/shopify/oauth/callback?" + shopify_query({"code": "probe", "shop": SHOP, "state": state}), allow_redirects=False, timeout=30,
                         headers={"Cookie": f"trik_consent_shopify={nonce}"})
    check("the refused Shopify consent can't be finished afterwards, even by the member's browser", "shopify_error=expired" in again.headers.get("Location", ""), f"{again.status_code} {again.headers.get('Location')}")
launch = requests.get(BASE + "/webhooks/shopify/app?" + shopify_query({"shop": "probe-unclaimed.myshopify.com"}), allow_redirects=False, timeout=30)
_, flags = consent_cookie(launch, "trik_consent_shopify")
check("an install started in Shopify goes to OAuth bound to that browser", launch.status_code in (302, 303) and launch.headers.get("Location", "").startswith("https://probe-unclaimed.myshopify.com/admin/oauth/authorize?") and flags,
      f"{launch.status_code} {launch.headers.get('Location')}")
r = pcall("POST", "/v1/commerce/shopify/claim", AGENT["token"], A["ws"], {"shop": SHOP})
check("an agent cannot claim a Shopify install", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/commerce/shopify/claim", SC_OUT["token"], A["ws"], {"shop": SHOP})
check("a non-member cannot claim a Shopify install into another workspace", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/commerce/shopify/claim", A["token"], A["ws"], {"shop": SHOP, "workspace_id": SC_OUT["ws"], "token": "shpat_forged"},
         headers={"Cookie": "trik_consent_shopify_claim=" + "A" * 43})
check("a forged claim cookie (or none) claims nothing", r.status_code == 404 and r.json().get("code") == "install-not-found", f"{r.status_code} {r.text[:120]}")

# Trik's pages inside the Shopify admin: Shopify's own token on every request, never a member's session
PAGE_SHOP = f"probe-page-{uuid.uuid4().hex[:8]}.myshopify.com"


def shopify_jwt(secret="probe-embedded-secret", shop=PAGE_SHOP, **claims):
    def b64(raw):
        return _b64.urlsafe_b64encode(raw).decode().rstrip("=")

    now = int(time.time())
    body = {"iss": f"https://{shop}/admin", "dest": f"https://{shop}", "aud": "probe-embedded", "sub": "42", "exp": now + 60, "nbf": now, "iat": now, "jti": str(uuid.uuid4()), **claims}
    signing = b64(json.dumps({"alg": "HS256", "typ": "JWT"}).encode()) + "." + b64(json.dumps({k: v for k, v in body.items() if v is not None}).encode())
    return signing + "." + b64(_hmac.new(secret.encode(), signing.encode(), hashlib.sha256).digest())


r = pcall("GET", "/v1/shopify-page/session", shopify_jwt())
check("a Shopify staff token opens the page's session, unlinked", r.status_code == 200 and r.json()["data"] == {"state": "unlinked", "shop": None}, f"{r.status_code} {r.text[:120]}")
for what, bad in {"signed by somebody else": shopify_jwt("attacker"), "for another app": shopify_jwt(aud="probe-client"), "expired": shopify_jwt(exp=int(time.time()) - 60),
                  "of a shopper": shopify_jwt(iss=None, dest=PAGE_SHOP), "of a host that is no shop": shopify_jwt(shop="evil.io"), "of a member of Trik": A["token"]}.items():
    r = pcall("GET", "/v1/shopify-page/session", bad)
    check(f"a Shopify page token {what} is refused", r.status_code == 401, r.status_code)
    r = pcall("GET", "/v1/store-pages/summary", bad)
    check(f"the store pages refuse a token {what}", r.status_code == 401, r.status_code)
r = pcall("GET", "/v1/store-pages/summary", shopify_jwt())
check("a shop no workspace has reads nothing", r.status_code == 401, r.status_code)
r = pcall("POST", "/v1/shopify-page/link", shopify_jwt())
code = r.json()["data"]["url"].split("link=")[1] if r.status_code == 201 else "x" * 40
r = pcall("POST", "/v1/commerce/shopify/link", AGENT["token"], A["ws"], {"shop": PAGE_SHOP, "link": code})
check("an agent cannot agree to link a shop", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/commerce/shopify/link", SC_OUT["token"], A["ws"], {"shop": PAGE_SHOP, "link": code})
check("a non-member cannot link a shop into another workspace", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/commerce/shopify/link", SC_OUT["token"], SC_OUT["ws"], {"shop": PAGE_SHOP, "link": code})
check("a stranger with the address gets digits only", r.status_code == 200 and list(r.json()["data"]) == ["digits", "shop_domain"], f"{r.status_code} {r.text[:120]}")
if r.status_code == 200:
    r = pcall("POST", "/v1/shopify-page/link/finish", shopify_jwt(sub="43"), None, {"digits": r.json()["data"]["digits"]})
    check("digits typed by another Shopify user link nothing", r.status_code == 404, r.status_code)
connected = data_sql(f"select count(*) from commerce_stores where shop_domain = '{PAGE_SHOP}'")
check("no half-finished link connected a store", connected == "0", connected)
r = requests.get(BASE + f"/shopify-page?shop={PAGE_SHOP}", timeout=30)
check("the embedded document is not served on the API's own host", r.status_code == 404 and r.headers.get("X-Frame-Options") == "DENY", f"{r.status_code} {r.headers.get('X-Frame-Options')}")
r = requests.get(BASE + f"/shopify-page?shop={PAGE_SHOP}&hmac=" + "0" * 64, headers={"Host": "embed.probe.test"}, timeout=30)
check("an unsigned embedded document can be framed by nobody", r.status_code == 403 and "frame-ancestors 'none'" in r.headers.get("Content-Security-Policy", ""), f"{r.status_code} {r.headers.get('Content-Security-Policy')}")

r = pcall("POST", "/v1/commerce/woocommerce/authorize", A["token"], A["ws"], {"url": "https://example.com"})
nonce, flags = consent_cookie(r, "trik_consent_woocommerce")
check("WooCommerce's approval sets an HttpOnly, Secure, SameSite=Lax consent cookie", r.status_code == 200 and nonce and flags, f"{r.status_code} {r.headers.get('Set-Cookie')}")
if r.status_code == 200:
    q = dict(x.split("=", 1) for x in r.json()["data"]["authorize_url"].split("?", 1)[1].split("&"))
    token = q["user_id"]
    keys = pcall("POST", f"/webhooks/woocommerce/keys/{token}", body={"key_id": 1, "user_id": token, "consumer_key": "ck_" + "a" * 40, "consumer_secret": "cs_" + "b" * 40, "key_permissions": "read_write"})
    check("WooCommerce's keys are taken but not used yet", keys.status_code == 200 and data_sql(f"select count(*) from commerce_stores where workspace_id = '{A['ws']}' and platform = 'woocommerce'") == "0", f"{keys.status_code} {keys.text[:120]}")
    back = requests.get(BASE + f"/webhooks/woocommerce/return?success=1&user_id={token}", allow_redirects=False, timeout=30)
    check("a forwarded WooCommerce approval (no browser cookie) connects nothing", back.status_code == 403, f"{back.status_code} {back.headers.get('Location')}")
    back = requests.get(BASE + f"/webhooks/woocommerce/return?success=1&user_id={token}", allow_redirects=False, timeout=30, headers={"Cookie": f"trik_consent_woocommerce={nonce}"})
    check("the member can't finish it afterwards: the first return decided", "woocommerce_error=expired" in back.headers.get("Location", "")
          and data_sql(f"select count(*) from commerce_stores where workspace_id = '{A['ws']}' and platform = 'woocommerce'") == "0", f"{back.status_code} {back.headers.get('Location')}")

r = pcall("POST", "/v1/commerce/sheets/connect", A["token"], A["ws"], {})
if r.status_code == 200:
    nonce, flags = consent_cookie(r, "trik_consent_sheets")
    check("the Google sign-in sets an HttpOnly, Secure, SameSite=Lax consent cookie", bool(nonce) and flags, r.headers.get("Set-Cookie"))
    url = r.json()["data"]["authorize_url"]
    if url.startswith(BASE) or "/webhooks/google/oauth/callback?" in url:  # the fake driver: its consent page answers at once
        back = requests.get(BASE + "/webhooks/google/oauth/callback?" + url.split("?", 1)[1], allow_redirects=False, timeout=30)
        check("a forwarded Google consent link (no browser cookie) connects nothing", back.status_code == 403
              and data_sql(f"select count(*) from commerce_stores where workspace_id = '{A['ws']}' and platform = 'sheets'") == "0", f"{back.status_code} {back.headers.get('Location')}")
else:
    check("connecting Google Sheets answers 503 until it is configured", r.status_code == 503, f"{r.status_code} {r.text[:120]}")

r = pcall("POST", "/v1/commerce/custom/stores", AGENT["token"], A["ws"], {"name": "Agent store"})
check("an agent cannot create a custom store", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/commerce/custom/stores", A["token"], A["ws"], {"name": "Probe store", "workspace_id": SC_OUT["ws"], "platform": "shopify", "status": "active"})
check("creating a custom store works and ignores forged fields", r.status_code == 201 and r.json()["data"]["platform"] == "custom", f"{r.status_code} {r.text[:160]}")
custom = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("the custom store was not written to another workspace", data_sql(f"select count(*) from commerce_stores where workspace_id = '{SC_OUT['ws']}'") == "0")
r = pcall("POST", "/v1/commerce/custom/stores", SC_OUT["token"], SC_OUT["ws"], {"name": "Outsider store"})
out_store = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())

for m, path, body in [("GET", "api-keys", None), ("POST", "api-keys", {"name": "x", "scopes": ["orders:write"]}), ("GET", "webhooks", None),
                      ("POST", "webhooks", {"url": "https://example.com/hook", "events": ["order.created"]})]:
    r = pcall(m, f"/v1/commerce/stores/{custom}/{path}", SC_OUT["token"], SC_OUT["ws"], body)
    check(f"IDOR: another workspace cannot {m} a store's {path}", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = pcall(m, f"/v1/commerce/stores/{custom}/{path}", AGENT["token"], A["ws"], body)
    check(f"an agent cannot {m} a store's {path}", r.status_code == 403, r.status_code)
r = pcall("POST", f"/v1/commerce/stores/{custom}/api-keys", A["token"], A["ws"], {"name": "x", "scopes": ["orders:write", "admin:*"]})
check("a key cannot get a scope that does not exist", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/commerce/stores/{custom}/api-keys", A["token"], A["ws"], {"name": "probe", "scopes": ["orders:write"], "key_hash": "0" * 64, "workspace_id": SC_OUT["ws"]})
key = r.json()["data"].get("key", "") if r.status_code == 201 else ""
check("a new key is shown once, with a fresh secret", r.status_code == 201 and key.startswith("trk_live_"), f"{r.status_code} {r.text[:120]}")
key_id = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = pcall("GET", f"/v1/commerce/stores/{custom}/api-keys", A["token"], A["ws"])
check("listing keys never returns the key or its hash", r.status_code == 200 and key and key not in r.text and "hash" not in r.text, r.text[:160])
r = pcall("POST", f"/v1/commerce/stores/{out_store}/api-keys/{key_id}/rotate", SC_OUT["token"], SC_OUT["ws"], {})
check("IDOR: another workspace cannot rotate a key through its own store", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = pcall("DELETE", f"/v1/commerce/stores/{out_store}/api-keys/{key_id}", SC_OUT["token"], SC_OUT["ws"])
check("IDOR: another workspace cannot revoke a key through its own store", r.status_code == 404, f"{r.status_code} {r.text[:120]}")

for bad in [None, "Bearer ", "Bearer trk_live_" + "A" * 40, "Basic " + _b64.b64encode(b"x:y").decode(), f"Bearer {key[:-1]}"]:
    r = call("GET", "/v1/store-api/ping", headers={"Authorization": bad} if bad else {})
    check(f"the store API refuses a missing or wrong key ({(bad or 'none')[:14]}…)", r.status_code in (401, 429), f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/store-api/orders/P-1", key, None)
check("a key without orders:read cannot read orders", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/store-api/products", key, None, {"products": []})
check("a key without products:write cannot send products", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
api_order = {"external_id": f"P-{uuid.uuid4().hex[:8]}", "number": "P1", "customer": {"phone": "01012345678", "name": "Probe"},
             "address": {"line": "12 Tahrir St", "governorate": "GZ"}, "items": [{"title": "t", "quantity": 1, "unit_price": 10000}],
             "updated_at": "2026-12-15T10:00:00Z"}
r = call("POST", "/v1/store-api/orders", key, None, api_order)
check("the store API needs an idempotency key to record an order", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/store-api/orders", key, SC_OUT["ws"], {**api_order, "workspace_id": SC_OUT["ws"]}, headers={"Idempotency-Key": str(uuid.uuid4())})
check("the store API refuses forged fields in an order", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
idem = str(uuid.uuid4())
r1 = call("POST", "/v1/store-api/orders", key, SC_OUT["ws"], api_order, headers={"Idempotency-Key": idem})
r2 = call("POST", "/v1/store-api/orders", key, None, api_order, headers={"Idempotency-Key": idem})
landed = data_sql(f"select count(*) || ' ' || coalesce(string_agg(distinct workspace_id::text, ','), '') from orders_orders where source = 'custom' and number = 'P1' and workspace_id in ('{A['ws']}', '{SC_OUT['ws']}')")
check("a pushed order lands once, in the key's workspace, whatever X-Workspace-Id says",
      r1.status_code == 201 and r2.status_code == 201 and r2.headers.get("Idempotent-Replayed") == "true" and landed == f"1 {A['ws']}", f"{r1.status_code} {r2.status_code} {landed}")
r = call("POST", "/v1/store-api/orders", key, None, {**api_order, "number": "P2"}, headers={"Idempotency-Key": idem})
check("an idempotency key cannot be reused for another body", r.status_code == 422, f"{r.status_code} {r.text[:120]}")

r = pcall("POST", f"/v1/commerce/stores/{out_store}/api-keys", SC_OUT["token"], SC_OUT["ws"], {"name": "reader", "scopes": ["orders:read"]})
out_key = r.json()["data"].get("key", "") if r.status_code == 201 else ""
r = call("GET", f"/v1/store-api/orders/{api_order['external_id']}", out_key)
check("IDOR: another store's key cannot read the order", r.status_code == 404, f"{r.status_code} {r.text[:120]}")

# the store pages (Trik's pages inside a store): the caller is the store's key, never a member
r = pcall("POST", f"/v1/commerce/stores/{custom}/api-keys", A["token"], A["ws"], {"name": "pages", "scopes": ["pages:read", "pages:write"]})
pages_key = r.json()["data"].get("key", "") if r.status_code == 201 else ""
r = pcall("POST", f"/v1/commerce/stores/{out_store}/api-keys", SC_OUT["token"], SC_OUT["ws"], {"name": "pages", "scopes": ["pages:read", "pages:write"]})
out_pages = r.json()["data"].get("key", "") if r.status_code == 201 else ""
r = call("GET", "/v1/store-pages/summary", pages_key)
check("a store reads its own page, and nothing keeps the answer", r.status_code == 200 and "no-store" in r.headers.get("Cache-Control", ""), f"{r.status_code} {r.text[:160]}")
for bad in [None, f"Bearer {pages_key[:-1]}", f"Bearer {A['token']}"]:
    r = call("GET", "/v1/store-pages/summary", ws=A["ws"], headers={"Authorization": bad} if bad else {})
    check("the store pages refuse a missing or wrong key, and a member's own token", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
for m, path, body in [("GET", "summary", None), ("GET", "settings", None), ("PUT", "settings", {"expected_revision": "x", "enabled": False}), ("POST", "orders/lookup", {"external_ids": ["1"]}),
                      ("POST", f"orders/{api_order['external_id']}/send-again", {}), ("POST", "test-message", {"phone": "01012345678"}), ("GET", "shopper/confirm-link?order=1", None)]:
    r = call(m, f"/v1/store-pages/{path}", key, None, body, headers={"Idempotency-Key": str(uuid.uuid4())})
    check(f"a key without the pages scopes cannot {m} store-pages/{path.split('?')[0]}", r.status_code == 403 and "insufficient-scope" in r.text, f"{r.status_code} {r.text[:120]}")
mine = call("POST", "/v1/store-pages/orders/lookup", pages_key, SC_OUT["ws"], {"external_ids": [api_order["external_id"]]})
theirs = call("POST", "/v1/store-pages/orders/lookup", out_pages, A["ws"], {"external_ids": [api_order["external_id"]]})
check("IDOR: a store finds its own order, and another store only learns that it has none, whatever X-Workspace-Id says",
      mine.status_code == 200 and mine.json()["data"][0]["found"] is True and theirs.json().get("data") == [{"external_id": api_order["external_id"], "found": False}], f"{mine.text[:120]} {theirs.text[:120]}")
check("an order's box never carries the customer's phone or address", "1012345678" not in mine.text and "Tahrir" not in mine.text, mine.text[:200])
r = call("POST", f"/v1/store-pages/orders/{api_order['external_id']}/send-again", out_pages, None, {}, headers={"Idempotency-Key": str(uuid.uuid4())})
check("IDOR: another store cannot have the order's customer written to", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
rev = call("GET", "/v1/store-pages/settings", pages_key).json().get("data", {}).get("revision", "")
r = call("PUT", "/v1/store-pages/settings", pages_key, None, {"expected_revision": rev, "risk_actions": {"hold_at": 1}, "workspace_id": SC_OUT["ws"]})
check("a store page cannot change what stays in Trik (forged fields)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PUT", "/v1/store-pages/settings", pages_key, None, {"expected_revision": "0" * 24, "remind_after": 60})
check("a store page cannot save over a change it has not seen", r.status_code == 409 and "settings-changed" in r.text, f"{r.status_code} {r.text[:120]}")
real = call("GET", f"/v1/store-pages/shopper/confirm-link?order={api_order['external_id']}", pages_key)
fake = call("GET", "/v1/store-pages/shopper/confirm-link?order=no-such-order", pages_key)
check("the thank-you page's link answers the same for an order that exists and one that doesn't",
      real.status_code == fake.status_code and real.json().get("code") == fake.json().get("code"), f"{real.status_code} {fake.status_code} {real.text[:120]}")

# the WordPress plugin connects with one button: a member approves, the shop's server swaps a one-time code
wp_ask = {"site": "https://example.com", "return_url": "https://example.com/wp-admin/admin.php?page=trik-woocommerce", "state": "s" * 40, "challenge": "c" * 43}
r = pcall("POST", "/v1/commerce/woocommerce/plugin/approve", AGENT["token"], A["ws"], wp_ask)
check("an agent cannot approve the WordPress plugin", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/commerce/woocommerce/plugin/approve", SC_OUT["token"], A["ws"], wp_ask)
check("IDOR: a non-member cannot approve the plugin for another workspace", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
for evil_back in ["https://evil.example/wp-admin/admin.php?page=trik-woocommerce", "https://example.com@evil.example/wp-admin/admin.php?page=trik-woocommerce",
                  "https://example.com/wp-admin/admin.php?page=trik-woocommerce&next=//evil.example", "http://example.com/wp-admin/admin.php?page=trik-woocommerce", "javascript:alert(1)"]:
    r = pcall("POST", "/v1/commerce/woocommerce/plugin/approve", A["token"], A["ws"], {**wp_ask, "return_url": evil_back})
    check(f"the plugin's code never goes to another address ({evil_back[:44]})", r.status_code == 422 and "trik_code" not in r.text, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/commerce/woocommerce/plugin/approve", A["token"], A["ws"], {**wp_ask, "site": "https://169.254.169.254", "return_url": "https://169.254.169.254/wp-admin/admin.php?page=trik-woocommerce"})
check("the plugin cannot connect a site on an unsafe address", r.status_code == 422 and "unsafe-url" in r.text, f"{r.status_code} {r.text[:120]}")
wp_swap = {"code": "x" * 48, "verifier": "v" * 43, "site": "https://example.com", "consumer_key": "ck_" + "a" * 40, "consumer_secret": "cs_" + "b" * 40}
r = call("POST", "/v1/commerce/woocommerce/plugin/connect", None, None, wp_swap)
check("a guessed plugin code connects nothing", r.status_code == 404 and "connect-expired" in r.text, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/commerce/woocommerce/plugin/approve", A["token"], A["ws"], wp_ask)
if r.status_code == 200:  # needs public DNS for example.com
    back = r.json()["data"]["redirect_url"]
    code = back.split("trik_code=")[1].split("&")[0]
    check("approving puts a one-time code in the address, never a key", back.startswith(wp_ask["return_url"] + "&trik_code=") and "trk_live_" not in r.text, r.text[:160])
    r = call("POST", "/v1/commerce/woocommerce/plugin/connect", None, None, {**wp_swap, "code": code})
    check("a plugin code is worth nothing without the shop's verifier", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
# a key can always end itself, whatever its scopes, and never the store or another key
r = pcall("POST", f"/v1/commerce/stores/{custom}/api-keys", A["token"], A["ws"], {"name": "ends itself", "scopes": ["carts:write"]})
weak = r.json()["data"]["key"] if r.status_code == 201 else ""
r = call("DELETE", "/v1/store-pages/connection", weak)
check("a key without the pages scopes ends only itself: the store stays connected", r.status_code == 200 and r.json()["data"]["store_disconnected"] is False
      and call("GET", "/v1/store-api/ping", weak).status_code == 401, f"{r.status_code} {r.text[:120]}")
check("and the store's other keys go on working", call("GET", "/v1/store-api/ping", key).status_code == 200 and call("GET", "/v1/store-pages/summary", pages_key).status_code == 200)
r = call("DELETE", "/v1/store-pages/connection", A["token"])
check("a member's own token cannot use the plugin's disconnect", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = call("DELETE", "/v1/store-pages/connection", out_pages)
r2 = call("GET", "/v1/store-pages/summary", pages_key)
check("the plugin's disconnect ends its own key and nobody else's", r.status_code == 200 and call("GET", "/v1/store-pages/summary", out_pages).status_code == 401 and r2.status_code == 200, f"{r.status_code} {r2.status_code}")

for evil in ["http://example.com/hook", "https://127.0.0.1/hook", "https://169.254.169.254/latest", "https://localhost/hook", "https://10.1.2.3/hook",
             "https://[::ffff:127.0.0.1]/hook", "https://metadata.google.internal/hook"]:
    r = pcall("POST", f"/v1/commerce/stores/{custom}/webhooks", A["token"], A["ws"], {"url": evil, "events": ["order.created"]})
    check(f"a webhook endpoint cannot point at an unsafe address ({evil})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/commerce/stores/{custom}/webhooks", A["token"], A["ws"], {"url": "https://example.com/hook", "events": ["order.created", "order.everything"]})
check("a webhook endpoint cannot subscribe to an unknown event", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/commerce/stores/{custom}/webhooks", A["token"], A["ws"], {"url": "https://example.com/hook", "events": ["order.created"]})
if r.status_code == 201:  # needs public DNS for example.com
    endpoint, secret = r.json()["data"]["id"], r.json()["data"]["secret"]
    r = pcall("GET", f"/v1/commerce/stores/{custom}/webhooks", A["token"], A["ws"])
    check("listing webhook endpoints never returns the signing secret", r.status_code == 200 and secret not in r.text and "secret\"" not in r.text, r.text[:160])
    r = pcall("DELETE", f"/v1/commerce/stores/{out_store}/webhooks/{endpoint}", SC_OUT["token"], SC_OUT["ws"])
    left = data_sql(f"select count(*) from commerce_webhook_endpoints where id = '{endpoint}'")
    check("IDOR: another workspace cannot delete an endpoint through its own store", r.status_code == 404 and left == "1", f"{r.status_code} left={left}")
    for m, path in [("GET", "deliveries"), ("POST", "rotate-secret"), ("POST", "test")]:
        r = pcall(m, f"/v1/commerce/stores/{out_store}/webhooks/{endpoint}/{path}", SC_OUT["token"], SC_OUT["ws"], {} if m == "POST" else None,
                  headers={"Idempotency-Key": str(uuid.uuid4())})
        check(f"IDOR: another workspace cannot {m} {path} of an endpoint through its own store", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = pcall("PATCH", f"/v1/commerce/stores/{custom}/webhooks/{endpoint}", A["token"], A["ws"], {"url": "https://169.254.169.254/x"})
    check("a webhook endpoint cannot be moved to an unsafe address", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
else:
    check("a webhook endpoint can be added for a public https address", r.status_code == 422 and "unsafe-url" in r.text, f"{r.status_code} {r.text[:120]} (no DNS?)")

r = pcall("DELETE", f"/v1/commerce/stores/{custom}/api-keys/{key_id}", A["token"], A["ws"])
r2 = call("GET", "/v1/store-api/ping", key)
check("a revoked key stops working at once", r.status_code in (200, 204) and r2.status_code == 401, f"{r.status_code} {r2.status_code}")
r = pcall("GET", "/v1/commerce/stores", A["token"], A["ws"])
check("store listing never returns WooCommerce keys, Google tokens or webhook secrets",
      r.status_code == 200 and not any(s in r.text for s in ("consumer_secret", "refresh_token", "access_token", "whsec_", "webhook_secret")), r.text[:160])

# ---------------- refusal risk
r = call("PUT", "/v1/risk/settings", AGENT["token"], A["ws"], {"threshold": 99})
check("an agent cannot change the risk threshold", r.status_code == 403, r.status_code)
r = call("PUT", "/v1/risk/settings", A["token"], A["ws"], {"weights": {"first_order": 500, "is_admin": 1}})
check("risk weights are bounded and unknown rules refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PUT", "/v1/risk/settings", B["token"], A["ws"], {"threshold": 1})
check("a non-member cannot change another workspace's risk settings", r.status_code in (403, 404), r.status_code)
risk_order = data_sql(f"select id from orders_orders where workspace_id = '{A['ws']}' limit 1")
if risk_order:
    r = call("GET", f"/v1/orders/{risk_order}/risk", B["token"], B["ws"])
    check("another workspace cannot read an order's risk (IDOR)", r.status_code == 404, r.status_code)

# ---------------- consent ledger (#76) and the opt-in import
def consent_import(token, ws, content, attested="1", key=True):
    h = {"Accept": "application/json", "Authorization": f"Bearer {token}", "X-Workspace-Id": ws}
    if key:
        h["Idempotency-Key"] = str(uuid.uuid4())
    data = {"attested": attested} if attested is not None else {}
    return requests.post(BASE + "/v1/contacts/consent/imports", headers=h, data={**data, "source": "stop_word", "actor_id": B["id"]},
                         files={"file": ("numbers.csv", content, "text/csv")}, timeout=60)


r = consent_import(A["token"], A["ws"], "201077770001\n201077770002\nnot-a-phone\n")
check("a seller imports opted-in numbers with a report", r.status_code == 200 and r.json()["data"]["granted"] == 2 and r.json()["data"]["rejected"] == 1, f"{r.status_code} {r.text[:160]}")
stored = data_sql(f"select string_agg(distinct source || '/' || coalesce(actor_id::text, ''), ',') from contacts_consents where workspace_id = '{A['ws']}'")
check("an import ignores a forged source and actor", stored == f"csv_import/{A['id']}", stored)
r = consent_import(A["token"], A["ws"], "201077770003\n", attested=None)
check("an import needs the opt-in attestation", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = consent_import(A["token"], A["ws"], "201077770003\n", key=False)
check("an import needs an Idempotency-Key", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = consent_import(AGENT["token"], A["ws"], "201077770003\n")
check("an agent cannot import consent", r.status_code == 403, r.status_code)
r = consent_import(B["token"], A["ws"], "201077770003\n")
check("a non-member cannot import into another workspace", r.status_code == 403, r.status_code)
r = consent_import(A["token"], A["ws"], "1\n" * 50001)
check("an import refuses more than 50,000 rows", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
CONTACT = data_sql(f"select id from contacts_contacts where workspace_id = '{A['ws']}' and phone = '201077770001'") or str(uuid.uuid4())
r = call("GET", f"/v1/contacts/{CONTACT}/consent", AGENT["token"], A["ws"])
check("an agent can see a contact's consent", r.status_code == 200 and r.json()["data"]["may_receive"]["marketing"] is True, f"{r.status_code} {r.text[:120]}")
r = call("PUT", f"/v1/contacts/{CONTACT}/consent", AGENT["token"], A["ws"], {"purpose": "marketing", "status": "revoked"})
check("an agent cannot change a contact's consent", r.status_code == 403, r.status_code)
for method, path, body in [
    ("GET", f"/v1/contacts/{CONTACT}/consent", None),
    ("GET", f"/v1/contacts/{CONTACT}/consent/history", None),
    ("PUT", f"/v1/contacts/{CONTACT}/consent", {"purpose": "marketing", "status": "revoked"}),
]:
    r = call(method, path, B["token"], B["ws"], body)
    check(f"IDOR {method} {path.replace(CONTACT, '{A-contact}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("PUT", f"/v1/contacts/{CONTACT}/consent", A["token"], A["ws"], {"purpose": "utility", "status": "granted"})
check("a manual grant needs the attestation", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PUT", f"/v1/contacts/{CONTACT}/consent", A["token"], A["ws"], {"purpose": "marketing", "status": "revoked", "source": "api", "actor_id": B["id"], "workspace_id": B["ws"]})
row = data_sql(f"select source || '/' || actor_id || '/' || workspace_id from contacts_consents where contact_id = '{CONTACT}' order by id desc limit 1")
check("a manual change ignores forged source, actor and workspace", r.status_code == 200 and row == f"manual/{A['id']}/{A['ws']}", f"{r.status_code} {row}")
r = call("GET", f"/v1/contacts/{CONTACT}/consent/history?cursor=forged", A["token"], A["ws"])
check("a forged consent history cursor is refused", r.status_code == 400, r.status_code)

# ---------------- campaigns (#123): owners and admins only, workspace-scoped, behind the `campaigns` flag
CAMPAIGN = str(uuid.uuid4())
data_sql(f"insert into campaigns_campaigns (id, workspace_id, name, number_id, template_name, template_language, template_category) "
         f"values ('{CAMPAIGN}', '{A['ws']}', 'Probe sale', '{NA}', 'summer_sale', 'ar', 'marketing')")
r = call("GET", "/v1/campaigns", A["token"], A["ws"])
check("an owner lists the workspace's campaigns", r.status_code == 200 and any(c["id"] == CAMPAIGN for c in r.json()["data"]), f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/campaigns?cursor=forged", A["token"], A["ws"])
check("a forged campaigns cursor is refused", r.status_code == 400, r.status_code)
r = call("POST", "/v1/campaigns", A["token"], A["ws"], {"name": "x", "number_id": NA, "template": {"name": "not_on_this_number", "language": "ar"}})
check("a campaign needs a template approved on its number", r.status_code == 422 and r.json().get("code") == "template-not-approved", f"{r.status_code} {r.text[:120]}")
NB = data_sql(f"select id from whatsapp_numbers where workspace_id = '{B['ws']}' limit 1") or str(uuid.uuid4())
r = call("POST", "/v1/campaigns", A["token"], A["ws"], {"name": "x", "number_id": NB, "template": {"name": "summer_sale", "language": "ar"}})
check("a campaign can't use another workspace's number", r.status_code == 422 and r.json().get("code") == "validation-failed", f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/campaigns/{CAMPAIGN}", A["token"], A["ws"], {"name": "Renamed", "status": "sending", "workspace_id": B["ws"], "audience_count": 9, "created_by": B["id"]})
row = data_sql(f"select name || '/' || status || '/' || workspace_id || '/' || coalesce(audience_count::text, '-') from campaigns_campaigns where id = '{CAMPAIGN}'")
check("editing a campaign ignores forged state, workspace and counts", r.status_code == 200 and row == f"Renamed/draft/{A['ws']}/-", f"{r.status_code} {row}")
r = call("POST", f"/v1/campaigns/{CAMPAIGN}/preview", A["token"], A["ws"])
check("an owner previews a campaign's audience", r.status_code == 200 and isinstance(r.json()["data"]["audience_count"], int), f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/campaigns/{CAMPAIGN}/send", A["token"], A["ws"], {})
check("sending a campaign needs an Idempotency-Key", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/campaigns/{CAMPAIGN}/send", A["token"], A["ws"], {"schedule_at": None}, {"Idempotency-Key": str(uuid.uuid4())})
status = data_sql(f"select status from campaigns_campaigns where id = '{CAMPAIGN}'")
check("a send the number can't make is refused and the campaign stays a draft", r.status_code == 422 and status == "draft", f"{r.status_code} {status} {r.text[:120]}")
for method, path, body, extra in [
    ("GET", "/v1/campaigns", None, None),
    ("GET", f"/v1/campaigns/{CAMPAIGN}", None, None),
    ("POST", "/v1/campaigns", {"name": "x", "number_id": NA, "template": {"name": "summer_sale", "language": "ar"}}, None),
    ("PATCH", f"/v1/campaigns/{CAMPAIGN}", {"name": "agent"}, None),
    ("POST", f"/v1/campaigns/{CAMPAIGN}/preview", None, None),
    ("POST", f"/v1/campaigns/{CAMPAIGN}/send", {}, {"Idempotency-Key": str(uuid.uuid4())}),
    ("POST", f"/v1/campaigns/{CAMPAIGN}/cancel", None, None),
    ("POST", f"/v1/campaigns/{CAMPAIGN}/cancel-remaining", None, None),
]:
    r = call(method, path, AGENT["token"], A["ws"], body, extra)
    check(f"an agent cannot {method} {path.replace(CAMPAIGN, '{id}')}", r.status_code == 403, r.status_code)
    if path != "/v1/campaigns":
        r = call(method, path, B["token"], B["ws"], body, extra)
        check(f"IDOR {method} {path.replace(CAMPAIGN, '{A-campaign}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("GET", f"/v1/campaigns/{CAMPAIGN}", B["token"], A["ws"])
check("a non-member cannot read a workspace's campaign", r.status_code == 403, r.status_code)
r = call("POST", f"/v1/campaigns/{CAMPAIGN}/cancel", A["token"], A["ws"])
check("an owner cancels a draft campaign", r.status_code == 200 and r.json()["data"]["status"] == "cancelled", f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/campaigns/{CAMPAIGN}/cancel", A["token"], A["ws"])
check("a cancelled campaign can't be cancelled again", r.status_code == 409 and r.json().get("code") == "campaign-state", f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/campaigns/{CAMPAIGN}/cancel-remaining", A["token"], A["ws"], {"remaining_count": 0, "workspace_id": B["ws"]})
check("a campaign that is not sending has no remaining parts to cancel", r.status_code == 409 and r.json().get("code") == "campaign-state", f"{r.status_code} {r.text[:120]}")

# ---------------- billing (#147–#153, #371): owners manage, admins view, nobody reaches another workspace's money
r = call("GET", "/v1/billing/plans")
check("the plan catalogue is public and in whole piastres", r.status_code == 200 and all(isinstance(p["monthly_price"], int) for p in r.json()["data"]), f"{r.status_code} {r.text[:120]}")
STARTER = next((p["monthly_price"] for p in r.json()["data"] if p["key"] == "starter"), 0) if r.status_code == 200 else 0
r = call("GET", "/v1/billing/subscription", A["token"], A["ws"])
check("a new workspace is on its trial", r.status_code == 200 and r.json()["data"]["status"] == "trialing", f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/billing/subscription", A["token"], A["ws"], {"plan": "starter", "start_now": True, "status": "active", "workspace_id": B["ws"],
         "trial_ends_at": "2099-01-01", "monthly_price": 1, "amount_due": 0}, IDEM())
BILL = r.json()["data"] if r.status_code == 200 else {}
# start_now: the trial goes on until the first invoice is paid, which then starts the plan chosen
row = data_sql(f"select s.status || '/' || s.workspace_id || '/' || i.plan || '/' || i.total from billing_subscriptions s "
               f"join billing_invoices i on i.workspace_id = s.workspace_id where s.workspace_id = '{A['ws']}'")
check("choosing a plan ignores forged status, workspace and prices", r.status_code == 200 and STARTER > 1 and row == f"trialing/{A['ws']}/starter/{STARTER}", f"{r.status_code} {row} {r.text[:160]}")
INVOICE = (BILL.get("invoice") or {}).get("id") or str(uuid.uuid4())
PAYMENT = (BILL.get("checkout") or {}).get("payment_id") or str(uuid.uuid4())
call("GET", "/v1/billing/subscription", B["token"], B["ws"])
for method, path, body in [
    ("GET", f"/v1/billing/invoices/{INVOICE}", None),
    ("GET", f"/v1/billing/invoices/{INVOICE}/html", None),
    ("POST", f"/v1/billing/invoices/{INVOICE}/pay", {}),
    ("POST", f"/v1/billing/payments/{PAYMENT}/fake-complete", {"outcome": "paid"}),
]:
    r = call(method, path, B["token"], B["ws"], body, IDEM())
    check(f"IDOR {method} {path.replace(INVOICE, '{A-invoice}').replace(PAYMENT, '{A-payment}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
status = data_sql(f"select status from billing_invoices where id = '{INVOICE}'")
check("another workspace's fake checkout leaves the invoice open", status == "open", status)
r = call("GET", "/v1/billing/invoices", B["token"], A["ws"])
check("a non-member cannot list a workspace's invoices", r.status_code == 403, r.status_code)
r = call("GET", "/v1/billing/subscription", AGENT["token"], A["ws"])
check("an agent cannot see billing", r.status_code == 403, r.status_code)
r = call("GET", "/v1/billing/subscription", admin["token"], A["ws"])
check("an admin can see billing", r.status_code == 200, r.status_code)
statuses = {f"{m} {path}": call(m, path, admin["token"], A["ws"], body, IDEM()).status_code for m, path, body in [
    ("POST", "/v1/billing/subscription", {"plan": "pro"}), ("POST", "/v1/billing/subscription/cancel", {}),
    ("POST", f"/v1/billing/invoices/{INVOICE}/pay", {}), ("POST", "/v1/billing/exports", {}), ("GET", "/v1/billing/exports", None)]}
check("an admin cannot change the plan, pay, cancel or export the workspace", set(statuses.values()) == {403}, statuses)
r = requests.post(BASE + "/webhooks/billing/fake", data=json.dumps({"payment_id": PAYMENT, "status": "paid"}),
                  headers={"Content-Type": "application/json", "X-Fake-Signature": "0" * 64}, timeout=30)
status = data_sql(f"select status from billing_invoices where id = '{INVOICE}'")
check("a gateway webhook with a bad signature is refused and pays nothing", r.status_code == 401 and status == "open", f"{r.status_code} {status}")
# follow-up 2026-12-22: the billing webhook is throttled per IP like the payment and courier webhooks
check("the billing webhook is rate limited (600 a minute)", r.headers.get("X-RateLimit-Limit") == "600", dict(r.headers))
# follow-up 2026-12-22: the payer is only sent to an allow-listed checkout page (the fake gateway's is the web app's own)
CHECKOUT_URL = urllib.parse.urlsplit((BILL.get("checkout") or {}).get("url") or "")
check("the checkout URL is the gateway's allow-listed page, with no user info",
      CHECKOUT_URL.scheme in ("http", "https") and CHECKOUT_URL.username is None and CHECKOUT_URL.path == "/settings/billing/fake-checkout"
      and data_sql(f"select coalesce(checkout_url, '') from billing_payments where id = '{PAYMENT}'") == CHECKOUT_URL.geturl(), CHECKOUT_URL.geturl())
r = requests.post(BASE + "/webhooks/billing/stripe", data="{}", headers={"Content-Type": "application/json"}, timeout=30)
check("an unknown gateway's webhook is 404", r.status_code == 404, r.status_code)
r = call("POST", f"/v1/billing/payments/{PAYMENT}/fake-complete", A["token"], A["ws"], {"outcome": "paid", "save_method": True})
row = data_sql(f"select s.status || '/' || i.status from billing_subscriptions s join billing_invoices i on i.workspace_id = s.workspace_id where i.id = '{INVOICE}'")
check("the owner's (fake) checkout pays the invoice and starts the plan", r.status_code == 200 and row == "active/paid", f"{r.status_code} {row} {r.text[:120]}")
token = data_sql(f"select token from billing_payment_methods where workspace_id = '{A['ws']}' limit 1")
check("a saved payment token is encrypted at rest", token != "" and "fake_" not in token, token[:40])
METHOD = data_sql(f"select id from billing_payment_methods where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
r = call("DELETE", f"/v1/billing/payment-methods/{METHOD}", B["token"], B["ws"])
check("IDOR DELETE a payment method from another workspace", r.status_code == 404, r.status_code)
r = call("POST", "/v1/billing/exports", A["token"], A["ws"], {}, IDEM())
EXPORT = r.json()["data"]["id"] if r.status_code == 202 else str(uuid.uuid4())
check("an owner can ask for a data export", r.status_code == 202, f"{r.status_code} {r.text[:120]}")
r = call("GET", f"/v1/billing/exports/{EXPORT}/download", B["token"], B["ws"])
check("IDOR GET an export's download from another workspace", r.status_code == 404, r.status_code)
r = call("GET", f"/v1/billing/exports/{EXPORT}/download", admin["token"], A["ws"])
check("an admin cannot download the workspace's export", r.status_code == 403, r.status_code)
for who, token in (("another person", B["token"]), ("a workspace agent", AGENT["token"])):
    r = requests.get(BASE + "/v1/organization/billing", headers={"Accept": "application/json", "Authorization": f"Bearer {token}", "X-Organization-Id": org_a}, timeout=30)
    check(f"{who} cannot open the organization's billing", r.status_code == 403, r.status_code)
r = requests.put(BASE + "/v1/organization/billing/contact", json={"email": "x@probe.test"}, headers={"Accept": "application/json", "Authorization": f"Bearer {admin['token']}", "X-Organization-Id": org_a}, timeout=30)
check("a workspace admin cannot change the organization's billing contact", r.status_code == 403, r.status_code)
r = requests.get(BASE + "/v1/organization/billing", headers={"Accept": "application/json", "Authorization": f"Bearer {A['token']}", "X-Organization-Id": org_a}, timeout=30)
check("the organization owner sees every workspace's billing", r.status_code == 200 and any(w["workspace"]["id"] == A["ws"] for w in r.json()["data"]["workspaces"]), f"{r.status_code} {r.text[:120]}")
# plans per currency and the overage setting (#147): the offer and the setting are the workspace's own, owners only
r = call("GET", "/v1/billing/plans?currency=KWD")
check("the public catalogue refuses a currency plans can't be priced in", r.status_code == 422, r.status_code)
# the visitor's country (CF-IPCountry, set by Cloudflare's edge) picks the currency only as two letters; forged values
# fall back to EGP, never an error; ?currency= wins; a list chosen by country is never cached by a shared cache
for bad in ("EG' OR 1=1--", "SAU", "XX", "<script>", "../../etc"):
    r = call("GET", "/v1/billing/plans", headers={"CF-IPCountry": bad})
    meta = r.json().get("meta", {}) if r.status_code == 200 else {}
    check(f"the public catalogue ignores a forged visitor country {bad!r}", r.status_code == 200 and meta.get("currency") == "EGP" and meta.get("country") is None,
          f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/billing/plans", headers={"CF-IPCountry": "SA"})
check("a list chosen by the visitor's country varies with it and is private to the browser",
      r.status_code == 200 and "CF-IPCountry" in r.headers.get("Vary", "") and "private" in r.headers.get("Cache-Control", "")
      and r.json()["meta"]["country"] == "SA", f"{r.status_code} {r.headers.get('Vary')} {r.headers.get('Cache-Control')}")
r = call("GET", "/v1/billing/plans?currency=EGP", headers={"CF-IPCountry": "SA"})
check("?currency= wins over the visitor's country", r.status_code == 200 and r.json()["meta"]["currency"] == "EGP" and r.json()["meta"]["currency_source"] == "query",
      f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/billing/usage", B["token"], A["ws"])
check("a non-member cannot read another workspace's usage (held-back orders)", r.status_code == 403, r.status_code)
r = call("GET", "/v1/billing/offer", AGENT["token"], A["ws"])
check("an agent cannot see the workspace's plan offer", r.status_code == 403, r.status_code)
r = call("GET", "/v1/billing/offer", B["token"], A["ws"])
check("a non-member cannot see another workspace's plan offer", r.status_code == 403, r.status_code)
for who, token, ws in (("an admin", admin["token"], A["ws"]), ("another workspace's owner", B["token"], A["ws"]), ("an agent", AGENT["token"], A["ws"])):
    r = call("PUT", "/v1/billing/overage", token, ws, {"mode": "block"})
    check(f"{who} cannot block the workspace's extra orders", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("PUT", "/v1/billing/overage", B["token"], B["ws"], {"mode": "cap", "cap": 5, "workspace_id": A["ws"], "overage_mode": "block"})
mode_a = data_sql(f"select overage_mode from billing_subscriptions where workspace_id = '{A['ws']}'")
check("the overage setting ignores a forged workspace", r.status_code == 200 and mode_a == "allow", f"{r.status_code} {mode_a} {r.text[:120]}")
for bad in ({"mode": "cap"}, {"mode": "cap", "cap": -1}, {"mode": "cap", "cap": "5"}, {"mode": "unlimited"}):
    r = call("PUT", "/v1/billing/overage", A["token"], A["ws"], bad)
    check(f"the overage setting refuses {json.dumps(bad)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")

# ---------------- pilot results
r = call("GET", "/v1/analytics/pilot", AGENT["token"], A["ws"])
check("an agent cannot see the pilot results", r.status_code == 403, r.status_code)
r = call("GET", "/v1/analytics/pilot/weekly.csv", B["token"], A["ws"])
check("a non-member cannot download another workspace's results", r.status_code in (403, 404), r.status_code)
r = call("PUT", "/v1/analytics/pilot", A["token"], A["ws"], {"live_at": "2099-01-01T00:00:00Z"})
check("the go-live date cannot be in the future", r.status_code == 422, f"{r.status_code} {r.text[:100]}")

# ---------------- message costs and reports (#133–#136, #125, #140–#145, #226, #227): behind `reports`
SUP = member(A["ws"], "supervisor")
# its own outsider (another workspace): B's per-user API budget (120/min) is still needed by the sections below
OUT = signup("costs-outsider")
r = patient("PUT", "/v1/message-costs/budget", A["token"], A["ws"], {"monthly_micros": 5000000, "categories": {"marketing": 1000000}, "hard_stop_marketing": True,
         "workspace_id": OUT["ws"], "alerted": {"total": 100}, "updated_by": OUT["id"]})
row = data_sql(f"select monthly_micros || '/' || coalesce(updated_by::text, '-') || '/' || alerted::text from message_costs_budgets where workspace_id = '{A['ws']}'")
check("setting the budget ignores forged workspace, alerts and author", r.status_code == 200 and row == f"5000000/{A['id']}/{{}}", f"{r.status_code} {row}")
check("nothing was written for the other workspace", data_sql(f"select count(*) from message_costs_budgets where workspace_id = '{OUT['ws']}'") == "0")
for body in [{"monthly_micros": -1}, {"categories": {"sms": 1}}, {"monthly_micros": "1e9"}, {"categories": ["marketing"]}, {"hard_stop_marketing": "yes please"}]:
    r = patient("PUT", "/v1/message-costs/budget", A["token"], A["ws"], body)
    check(f"a malformed budget is refused: {json.dumps(body)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", "/v1/message-costs/budget", SUP["token"], A["ws"], {"monthly_micros": 1})
check("a supervisor cannot set the budget", r.status_code == 403, r.status_code)
r = patient("GET", "/v1/message-costs/budget", SUP["token"], A["ws"])
check("a supervisor reads the budget", r.status_code == 200 and r.json()["data"]["monthly_micros"] == 5000000, f"{r.status_code} {r.text[:120]}")
for path in ["/v1/message-costs/meter", "/v1/message-costs/rates", "/v1/message-costs/budget", "/v1/analytics/dashboard", "/v1/analytics/funnel",
             "/v1/analytics/campaigns", f"/v1/analytics/campaigns/{CAMPAIGN}/results", "/v1/analytics/costs", "/v1/analytics/exports/costs",
             "/v1/analytics/digest", "/v1/analytics/schedules"]:
    r = patient("GET", path, AGENT["token"], A["ws"])
    check(f"an agent cannot GET {path.replace(CAMPAIGN, '{id}')}", r.status_code == 403, r.status_code)
    r = patient("GET", path, OUT["token"], A["ws"])
    check(f"a non-member cannot GET {path.replace(CAMPAIGN, '{id}')} of another workspace", r.status_code == 403, r.status_code)
r = patient("GET", f"/v1/analytics/campaigns/{CAMPAIGN}/results", OUT["token"], OUT["ws"])
check("IDOR: another workspace's campaign results are not found", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/message-costs/budget", OUT["token"], OUT["ws"])
check("IDOR: another workspace's budget is not visible", r.status_code == 200 and r.json()["data"]["monthly_micros"] is None, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/analytics/agents", AGENT["token"], A["ws"])
rows = r.json()["data"]["agents"] if r.status_code == 200 else None
check("an agent sees only their own performance row", rows is not None and r.json()["data"]["scope"] == "own" and all(x["user_id"] == AGENT["id"] for x in rows), f"{r.status_code} {r.text[:160]}")
r = patient("GET", "/v1/analytics/agents", SUP["token"], A["ws"])
check("a supervisor sees every agent", r.status_code == 200 and r.json()["data"]["scope"] == "all", f"{r.status_code} {r.text[:120]}")
AN_RO = member(A["ws"], "read_only")
r = patient("GET", "/v1/analytics/agents", AN_RO["token"], A["ws"])
rows = r.json()["data"]["agents"] if r.status_code == 200 else None
check("read-only sees every agent's counts but no other agent's confirmed revenue",
      rows is not None and all(x["confirmed_revenue_minor"] is None for x in rows if x["user_id"] != AN_RO["id"]), f"{r.status_code} {r.text[:160]}")
r = patient("GET", "/v1/analytics/exports/agents", AN_RO["token"], A["ws"])
import csv as _csv, io as _io
_lines = [row for row in _csv.reader(_io.StringIO(r.text.lstrip("\ufeff"))) if row] if r.status_code == 200 else []
_col = _lines[0].index("confirmed_revenue") if _lines and "confirmed_revenue" in _lines[0] else None
_uid = _lines[0].index("user_id") if _lines and "user_id" in _lines[0] else None
check("read-only's agents export has no other agent's revenue",
      r.status_code == 200 and (len(_lines) <= 1 or (_col is not None and _uid is not None and all(row[_col] == "" for row in _lines[1:] if row[_uid] != AN_RO["id"]))),
      f"{r.status_code} {r.text[:160]}")
r = patient("GET", f"/v1/analytics/campaigns/{CAMPAIGN}/results?days=365", A["token"], A["ws"])
check("campaign attribution is capped at 30 days", r.status_code == 422, r.status_code)
r = patient("GET", "/v1/analytics/funnel?from=2020-01-01&to=2026-01-01", A["token"], A["ws"])
check("a report range longer than a year is refused", r.status_code == 422, r.status_code)
r = patient("GET", "/v1/analytics/exports/../../users", A["token"], A["ws"])
check("an export names a known report only", r.status_code in (404, 422), r.status_code)
r = patient("POST", "/v1/analytics/schedules", A["token"], A["ws"], {"report": "costs", "frequency": "weekly", "recipients": [OUT["id"]]})
check("a schedule can't email someone outside the workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/analytics/schedules", A["token"], A["ws"], {"report": "costs", "frequency": "weekly", "recipients": [AGENT["id"]]})
check("a schedule can't email a member who may not see reports", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/analytics/schedules", A["token"], A["ws"], {"report": "costs", "frequency": "weekly", "recipients": [A["id"]], "workspace_id": OUT["ws"],
         "next_run_at": "2000-01-01T00:00:00Z", "created_by": OUT["id"]})
SCHED = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || created_by || '/' || (next_run_at > now())::text from analytics_report_schedules where id = '{SCHED}'")
check("a schedule ignores forged workspace, author and next run", r.status_code == 201 and row == f"{A['ws']}/{A['id']}/true", f"{r.status_code} {row}")
for method, body in [("PATCH", {"enabled": False}), ("DELETE", None)]:
    r = patient(method, f"/v1/analytics/schedules/{SCHED}", OUT["token"], OUT["ws"], body)
    check(f"IDOR {method} another workspace's schedule", r.status_code == 404, r.status_code)
    r = patient(method, f"/v1/analytics/schedules/{SCHED}", SUP["token"], A["ws"], body)
    check(f"a supervisor cannot {method} a schedule", r.status_code == 403, r.status_code)
for q in [f"u={A['id']}&w={A['ws']}", f"u={A['id']}&w={A['ws']}&signature=" + "0" * 64, ""]:
    r = patient("POST", f"/v1/analytics/digest/unsubscribe?{q}")
    check(f"the digest unsubscribe needs a valid signature ({q[-20:] or 'none'})", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/analytics/digest/unsubscribe?u={A['id']}&w={A['ws']}", body={"frequency": "weekly"})
check("\"send it weekly instead\" needs the signature too", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
# this section spends a good part of alice's and the outsider's per-user API budget (120/min) and one more sign-up of
# the per-IP auth budget (20/min): let both windows pass so the sections below start fresh (no 429s, no checks relaxed)
fresh_limits()


# ---------------- privacy requests (Shopify's mandatory webhooks)
def privacy_hook(topic, payload, secret=None, delivery=None):
    raw = json.dumps({"shop_id": 1, "shop_domain": SHOP, **payload})
    sig = _b64.b64encode(_hmac.new((secret or args.shopify_secret).encode(), raw.encode(), hashlib.sha256).digest()).decode()
    return call("POST", "/webhooks/shopify/compliance", raw=raw, headers={
        "X-Shopify-Topic": topic, "X-Shopify-Shop-Domain": SHOP, "X-Shopify-Hmac-Sha256": sig,
        "X-Shopify-Webhook-Id": delivery or str(uuid.uuid4())})


r = privacy_hook("customers/redact", {"customer": {"phone": "01012345678"}, "orders_to_redact": []}, secret="attacker")
check("privacy webhook with a wrong signature is refused", r.status_code == 401, r.status_code)
r = call("POST", "/webhooks/shopify/compliance", raw=json.dumps({"shop_domain": SHOP}), headers={"X-Shopify-Topic": "shop/redact", "X-Shopify-Shop-Domain": SHOP})
check("privacy webhook without a signature is refused", r.status_code == 401, r.status_code)
r = privacy_hook("customers/data_request", {"customer": {"phone": "01012345678"}, "orders_requested": [order["id"]], "data_request": {"id": 1}})
pr = data_sql(f"select string_agg(workspace_id::text || ':' || id::text, ',') from compliance_requests where origin_ref = '{SHOP}'")
check("a signed privacy request lands in the store's workspace only", r.status_code == 200 and pr.count(",") == 0 and pr.startswith(A["ws"] + ":"), f"{r.status_code} {pr}")
PR_ID = pr.split(":")[1] if ":" in pr else str(uuid.uuid4())
r = call("GET", f"/v1/compliance/requests/{PR_ID}/export", B["token"], B["ws"])
check("another workspace cannot read a privacy export (IDOR)", r.status_code == 404, r.status_code)
r = call("GET", "/v1/compliance/requests", B["token"], B["ws"])
check("another workspace does not see the privacy request", r.status_code == 200 and PR_ID not in r.text, r.text[:160])
r = call("GET", f"/v1/compliance/requests/{PR_ID}/export", AGENT["token"], A["ws"])
check("an agent cannot download a customer's data export", r.status_code == 403, r.status_code)
r = call("GET", "/v1/compliance/requests", A["token"], A["ws"])
check("privacy requests never name the customer", r.status_code == 200 and "01012345678" not in r.text and "201012345678" not in r.text, r.text[:160])

# ---------------- team invitations (#36)
def invite_as(user, email, role="agent", extra=None, ws=None):
    return call("POST", "/v1/workspace/invitations", user["token"], ws or user["ws"],
                {"email": email, "role": role, **(extra or {})}, {"Idempotency-Key": str(uuid.uuid4())})

inv_email = f"invitee-{uuid.uuid4().hex[:8]}@probe.test"
r = invite_as(A, inv_email, extra={
    # forged fields: must all be ignored
    "workspace_id": B["ws"], "accepted_at": "2020-01-01", "token_hash": "0" * 64, "status": "accepted", "invited_by": B["id"],
})
check("an owner can invite", r.status_code == 201 and r.json()["data"]["url"].count("/invite/") == 1, f"{r.status_code} {r.text[:160]}")
INV_TOKEN = r.json()["data"]["url"].rsplit("/", 1)[1] if r.status_code == 201 else "x" * 43
INV_ID = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = sql(f"select workspace_id::text || '|' || coalesce(accepted_at::text, '-') || '|' || (token_hash = repeat('0', 64))::text || '|' || invited_by::text from workspaces_invitations where id = '{INV_ID}'")
check("forged fields on an invitation are ignored", row == f"{A['ws']}|-|false|{A['id']}", row)

r = call("GET", "/v1/workspace/invitations", B["token"], B["ws"])
check("another workspace does not see the invitations", r.status_code == 200 and inv_email not in r.text, r.text[:160])
r = call("DELETE", f"/v1/workspace/invitations/{INV_ID}", B["token"], B["ws"])
check("another workspace cannot withdraw an invitation (IDOR)", r.status_code == 404, r.status_code)
r = invite_as(B, inv_email, ws=A["ws"])
check("cannot invite into a workspace you are not a member of", r.status_code == 403, r.status_code)
r = invite_as(AGENT, f"x-{uuid.uuid4().hex[:6]}@probe.test", ws=A["ws"])
check("an agent cannot invite", r.status_code == 403, r.status_code)
r = invite_as(admin, f"x-{uuid.uuid4().hex[:6]}@probe.test", role="owner", ws=A["ws"])
check("an admin cannot invite an owner", r.status_code == 403, r.status_code)
r = invite_as(B, f"x-{uuid.uuid4().hex[:6]}@probe.test", role="custom", extra={"custom_role_id": role_editor})
check("cannot offer another workspace's custom role", r.status_code == 422, r.status_code)

r = call("GET", f"/v1/invitations/{INV_TOKEN}")
check("an invitation link's page needs no sign-in and shows no secret",
      r.status_code == 200 and "token" not in r.text and "hash" not in r.text and r.headers.get("Cache-Control", "").startswith("no-store"),
      f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/invitations/" + "A" * 43)
check("a made-up invitation token is not found", r.status_code == 404, r.status_code)
r = call("POST", f"/v1/invitations/{INV_TOKEN}/accept", B["token"])
check("another account cannot use someone's invitation", r.status_code == 403, r.status_code)
r = call("POST", "/v1/auth/register", body={
    "name": "thief", "email": f"thief-{uuid.uuid4().hex[:6]}@probe.test", "password": "Probe-pass-123",
    "password_confirmation": "Probe-pass-123", "invitation": INV_TOKEN, "device_name": "probe"})
check("cannot sign up into a workspace with someone else's invitation", r.status_code == 422, r.status_code)
r = call("POST", "/v1/auth/register", body={
    "name": "invitee", "email": inv_email, "password": "Probe-pass-123", "password_confirmation": "Probe-pass-123",
    "invitation": INV_TOKEN, "device_name": "probe", "workspace_name": "ignored", "role": "owner"})
joined = r.status_code == 201 and r.json()["workspace"]["id"] == A["ws"] and r.json()["workspace"]["role"] == "agent"
check("the invited address signs up into the workspace with the offered role only", joined, f"{r.status_code} {r.text[:160]}")
r = call("POST", f"/v1/invitations/{INV_TOKEN}/accept", r.json().get("token") if r.status_code == 201 else None)
check("an invitation link works once", r.status_code == 409, r.status_code)

# ---------------- two-step sign-in (#36)
import base64 as _b64, hashlib as _hl, hmac as _hm, struct as _st, time as _t


def totp(secret, at=None):
    key = _b64.b32decode(secret + "=" * (-len(secret) % 8))
    h = _hm.new(key, _st.pack(">Q", int((at or _t.time()) // 30)), _hl.sha1).digest()
    o = h[-1] & 15
    return f"{(int.from_bytes(h[o:o + 4], 'big') & 0x7FFFFFFF) % 1000000:06d}"


fresh_limits()  # sign-in takes 20 a minute per address, and the sections above spent most of them
T = signup("twofactor")
r = call("POST", "/v1/auth/two-factor/setup", T["token"], body={"password": "Probe-pass-123", "two_factor_confirmed_at": "2020-01-01"})
TSECRET = r.json()["data"]["secret"] if r.status_code == 200 else ""
r = call("POST", "/v1/auth/login", body={"email": T["email"], "password": "Probe-pass-123", "device_name": "probe"})
check("setup alone (and a forged confirmed_at) doesn't turn two-step sign-in on", r.status_code == 200 and "token" in r.json(), r.text[:120])
r = call("POST", "/v1/auth/two-factor/confirm", T["token"], body={"code": totp(TSECRET)})
check("two-step sign-in turns on with a code", r.status_code == 200 and len(r.json()["data"]["recovery_codes"]) == 10, r.status_code)
r = call("GET", "/v1/auth/me", T["token"])
check("the 2FA secret is never returned", TSECRET not in r.text and "two_factor_secret" not in r.text, r.text[:120])
r = call("POST", "/v1/auth/login", body={"email": T["email"], "password": "Probe-pass-123", "device_name": "probe"})
j = r.json()
check("with 2FA on, the password alone gives no token, only a challenge", r.status_code == 200 and j.get("two_factor") is True and "token" not in j and "user" not in j and len(j.get("challenge", "")) == 64, r.text[:120])
CH = j.get("challenge", "")
r = call("POST", "/v1/auth/two-factor/challenge", body={"challenge": "0" * 64, "code": totp(TSECRET), "device_name": "probe"})
check("a made-up 2FA challenge is refused", r.status_code == 410, r.status_code)
r = call("POST", "/v1/auth/two-factor/challenge", body={"challenge": CH, "code": "000000", "device_name": "probe"})
check("a wrong 2FA code is refused", r.status_code == 422, r.status_code)
_t.sleep(max(0, 30 - _t.time() % 30) + 1)  # the confirm used this step: wait for the next one
r = call("POST", "/v1/auth/two-factor/challenge", body={"challenge": CH, "code": totp(TSECRET), "device_name": "probe"})
check("the right code finishes signing in", r.status_code == 200 and "token" in r.json(), f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/auth/two-factor/challenge", body={"challenge": CH, "code": totp(TSECRET), "device_name": "probe"})
check("a 2FA challenge works once", r.status_code == 410, r.status_code)
r = call("DELETE", "/v1/auth/two-factor", T["token"], body={"password": "Probe-pass-123", "code": "000000"})
check("turning 2FA off needs a valid code", r.status_code == 422, r.status_code)
# ---------------- disconnecting WhatsApp numbers
r = call("DELETE", f"/v1/whatsapp/numbers/{NA}", B["token"], B["ws"])
check("another workspace cannot disconnect a number (IDOR)", r.status_code == 404, r.status_code)
r = call("DELETE", f"/v1/whatsapp/numbers/{NA}", AGENT["token"], A["ws"])
check("an agent cannot disconnect a number", r.status_code == 403, r.status_code)
r = call("POST", "/v1/whatsapp/numbers", B["token"], B["ws"], {"provider": "fake", "external_id": data_sql(f"select external_id from whatsapp_numbers where id = '{NA}'"), "credentials": {"api_key": "k"}})
check("connecting another workspace's number is a clean conflict, not a takeover", r.status_code == 409 and "workspace" not in r.text.lower().replace("trik workspace", ""), f"{r.status_code} {r.text[:120]}")
# ---------------- WhatsApp onboarding, number settings, health, test number, templates (#48, #52, #53, #54, #267, #268)
r = call("POST", "/v1/whatsapp/onboarding", AGENT["token"], A["ws"], {}, IDEM())
check("an agent cannot start connecting a number", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/whatsapp/onboarding", A["token"], A["ws"], {"provider": "lab"}, IDEM())
check("onboarding refuses the System Lab's provider", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
ONB = T  # a workspace with no number (A is at its plan's number limit; a new sign-up hits the register limit). T, not B,
# also plays the other workspace below: B's 120 requests a minute are needed by the probes after this block
r = call("POST", "/v1/whatsapp/onboarding", A["token"], A["ws"], {}, IDEM())
check("a workspace at its plan's number limit cannot start another", r.status_code in (402, 409) and r.json().get("code") in ("plan-number-limit", "number-limit"), f"{r.status_code} {r.text[:160]}")
r = call("POST", "/v1/whatsapp/onboarding", ONB["token"], ONB["ws"], {}, IDEM())
check("an owner starts an onboarding (state returned once)", r.status_code == 201 and len(r.json()["data"].get("state", "")) == 48, f"{r.status_code} {r.text[:160]}")
OB, OB_STATE = (r.json()["data"]["id"], r.json()["data"]["state"]) if r.status_code == 201 else (str(uuid.uuid4()), "x" * 48)
check("the onboarding state is stored hashed, never in the clear", data_sql(f"select count(*) from whatsapp_onboardings where id = '{OB}' and state_hash <> '{OB_STATE}'") == "1")
r = call("GET", f"/v1/whatsapp/onboarding/{OB}", A["token"], A["ws"])
check("IDOR: another workspace cannot read an onboarding", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/onboarding/{OB}/complete", A["token"], A["ws"], {"state": OB_STATE, "phone": "201055550000"}, IDEM())
check("IDOR: another workspace cannot complete an onboarding, even with its state", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/onboarding/{OB}/complete", ONB["token"], ONB["ws"], {"state": "x" * 48, "phone": "201055550000"}, IDEM())
check("a forged onboarding state is refused (CSRF) and changes nothing", r.status_code == 403 and r.json().get("code") == "onboarding-state-invalid" and data_sql(f"select status from whatsapp_onboardings where id = '{OB}'") == "pending", f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/onboarding/{OB}/complete", ONB["token"], ONB["ws"], {"phone": "201055550000"}, IDEM())
check("completing without the state is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/onboarding/{OB}/complete", ONB["token"], ONB["ws"], {"state": OB_STATE, "error": "cancelled"}, IDEM())
check("a cancelled signup answers its stable code", r.status_code == 409 and r.json().get("code") == "onboarding-cancelled", f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/onboarding/{OB}/complete", ONB["token"], ONB["ws"], {"state": OB_STATE, "phone": "201055550000"}, IDEM())
check("a closed onboarding cannot be completed later", r.status_code == 409 and r.json().get("code") == "onboarding-closed", f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/team/teams", T["token"], T["ws"], {"name": f"probe-{uuid.uuid4().hex[:4]}"})
B_TEAM = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("PATCH", f"/v1/whatsapp/numbers/{NA}", T["token"], T["ws"], {"label": "taken"})
check("IDOR: another workspace cannot label a number", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/whatsapp/numbers/{NA}", AGENT["token"], A["ws"], {"label": "x"})
check("an agent cannot change a number's settings", r.status_code == 403, r.status_code)
r = call("PATCH", f"/v1/whatsapp/numbers/{NA}", A["token"], A["ws"], {"default_team_id": B_TEAM})
check("a number's default team cannot be another workspace's team", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/whatsapp/numbers/{NA}", A["token"], A["ws"], {"label": "Probe", "status": "disconnected", "is_test": True, "provider": "lab", "workspace_id": B["ws"], "credentials": {"api_key": "stolen"}})
check("forged number fields are ignored (status, test flag, provider, workspace, credentials)", r.status_code == 200 and data_sql(f"select status || provider || is_test::text || workspace_id from whatsapp_numbers where id = '{NA}'") == f"activefakefalse{A['ws']}", f"{r.status_code} {r.text[:120]}")
for method, path in [("GET", f"/v1/whatsapp/numbers/{NA}/health"), ("POST", f"/v1/whatsapp/numbers/{NA}/health"), ("POST", f"/v1/whatsapp/numbers/{NA}/test-message")]:
    r = call(method, path, T["token"], T["ws"], {"to": "01012345678"}, IDEM())
    check(f"IDOR {method} {path.replace(NA, '{A-number}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/numbers/{NA}/health", AGENT["token"], A["ws"])
check("an agent cannot force a health refresh", r.status_code == 403, r.status_code)
r = call("POST", f"/v1/whatsapp/numbers/{NA}/test-message", AGENT["token"], A["ws"], {"to": "01012345678"}, IDEM())
check("an agent cannot send a test message", r.status_code == 403, r.status_code)
# the seller's own Meta app (own_meta_app); every request here is refused before Meta would be asked anything
OWN_APP = {"app_id": "4440001", "app_secret": "a" * 32, "access_token": "EAAB" + "x" * 24}
for method, path, body in [("PUT", f"/v1/whatsapp/numbers/{NA}/own-app", OWN_APP), ("POST", f"/v1/whatsapp/numbers/{NA}/own-app/callback", None)]:
    r = call(method, path, T["token"], T["ws"], body)
    check(f"IDOR {method} {path.replace(NA, '{A-number}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = call(method, path, AGENT["token"], A["ws"], body)
    check(f"an agent cannot {method} a number's own Meta app", r.status_code == 403, r.status_code)
r = call("PUT", f"/v1/whatsapp/numbers/{NA}/own-app", A["token"], A["ws"], {**OWN_APP, "workspace_id": T["ws"], "meta_app_id": str(uuid.uuid4()), "own_app_verified_at": "2026-01-01"})
check("a number of another kind can't be put on a Meta app, forged fields or not", r.status_code == 422 and r.json().get("code") == "own-app-unsupported" and "a" * 32 not in r.text, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/numbers/{NA}/own-app/callback", A["token"], A["ws"])
check("no own Meta app, no verify token", r.status_code == 409 and r.json().get("code") == "own-app-missing", f"{r.status_code} {r.text[:120]}")
for field, value in [("app_id", "4440001/../me"), ("app_secret", "x?access_token=y"), ("access_token", "EAAB\r\nHost: evil.example"), ("pin", "12345a")]:
    r = call("PUT", f"/v1/whatsapp/numbers/{NA}/own-app", A["token"], A["ws"], {**OWN_APP, field: value})
    check(f"own Meta app: a malformed {field} is refused", r.status_code == 422 and field in r.json().get("errors", {}), f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/whatsapp/numbers", AGENT["token"], A["ws"], {"provider": "meta_cloud", "external_id": "5550001", "waba_id": "7770001", "credentials": OWN_APP})
check("an agent cannot connect a number on a Meta app", r.status_code == 403, r.status_code)
r = call("POST", "/v1/whatsapp/numbers", A["token"], A["ws"], {"provider": "meta_cloud", "external_id": "5550001", "waba_id": "7770001/../../me", "credentials": {**OWN_APP, "webhook_secret": "mine"}})
check("own Meta app: a path in an id and an unknown credential are refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/whatsapp/test-number/inbound", T["token"], T["ws"], {"from": "01012345678", "text": "hi"}, IDEM())
check("no test number, no simulated inbound", r.status_code == 404 and r.json().get("code") == "test-number-not-found", f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/whatsapp/test-number", AGENT["token"], A["ws"], {}, IDEM())
check("an agent cannot create the test number", r.status_code == 403, r.status_code)
r = call("POST", "/v1/whatsapp/test-number", A["token"], A["ws"], {"provider": "fake", "is_test": False}, IDEM())
check("the test number is always the Lab's, flagged as a test", r.status_code == 201 and r.json()["data"]["provider"] == "lab" and r.json()["data"]["test"] is True, f"{r.status_code} {r.text[:160]}")
r = call("POST", "/v1/whatsapp/templates", A["token"], A["ws"], {"number_id": NA, "name": "probe_tpl", "language": "ar", "category": "utility", "body": "أهلاً {{1}}، طلبك جاهز.", "examples": ["منى"], "status": "approved", "provider_template_id": "999", "workspace_id": B["ws"]}, IDEM())
check("forged template fields are ignored (a new template is a draft of its own workspace)", r.status_code == 201 and r.json()["data"]["status"] == "draft" and r.json()["data"]["provider_template_id"] is None, f"{r.status_code} {r.text[:160]}")
TPL = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
for method, path in [("GET", f"/v1/whatsapp/templates/{TPL}"), ("PATCH", f"/v1/whatsapp/templates/{TPL}"), ("POST", f"/v1/whatsapp/templates/{TPL}/submit"), ("DELETE", f"/v1/whatsapp/templates/{TPL}")]:
    r = call(method, path, T["token"], T["ws"], {"body": "x"}, IDEM())
    check(f"IDOR {method} /v1/whatsapp/templates/{{A-template}} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/whatsapp/templates", T["token"], T["ws"], {"number_id": NA, "name": "probe_tpl_b", "language": "ar", "category": "utility", "body": "hi"}, IDEM())
check("IDOR: a template cannot be made on another workspace's number", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/whatsapp/template-library/order_confirmation.ar_eg/use", T["token"], T["ws"], {"number_id": NA}, IDEM())
check("IDOR: a library template cannot be copied to another workspace's number", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/whatsapp/templates", AGENT["token"], A["ws"], {"number_id": NA, "name": "probe_agent", "language": "ar", "category": "utility", "body": "hi"}, IDEM())
check("an agent cannot create templates", r.status_code == 403, r.status_code)
r = call("POST", f"/v1/whatsapp/templates/{TPL}/submit", AGENT["token"], A["ws"])
check("an agent cannot submit templates", r.status_code == 403, r.status_code)
for method, path in [("POST", f"/v1/whatsapp/templates/{TPL}/submit"), ("DELETE", f"/v1/whatsapp/templates/{TPL}"), ("DELETE", f"/v1/whatsapp/numbers/{NA}/templates/probe_tpl")]:
    r = call(method, path, A["token"], A["ws"])
    check(f"{method} {path.replace(TPL, '{template}').replace(NA, '{number}')} needs an Idempotency-Key (it reaches the provider)", r.status_code == 400 and r.json().get("code") == "idempotency-key-required", f"{r.status_code} {r.text[:120]}")
# number health alerts dismissed per person (#556 review)
ALERT = str(uuid.uuid4())
data_sql(f"insert into whatsapp_number_alerts (id, workspace_id, number_id, kind, data, created_at) values ('{ALERT}', '{A['ws']}', '{NA}', 'quality_dropped', '{{}}', now())")
r = call("POST", f"/v1/whatsapp/numbers/{NA}/alerts/{ALERT}/dismiss", T["token"], T["ws"])
check("IDOR: cannot dismiss another workspace's number alert", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/whatsapp/numbers/{NA}/alerts/{ALERT}/dismiss", B["token"], A["ws"])
check("cannot dismiss an alert in a workspace you are not a member of", r.status_code in (403, 404), r.status_code)
r = call("POST", f"/v1/whatsapp/numbers/{NA}/alerts/{ALERT}/dismiss", AGENT["token"], A["ws"], {"user_id": A["id"], "workspace_id": B["ws"], "alert_id": str(uuid.uuid4())})
rows = data_sql(f"select user_id || ':' || workspace_id from whatsapp_number_alert_dismissals where alert_id = '{ALERT}'")
check("a dismissal is the caller's own (forged user, workspace and alert ignored)", r.status_code == 204 and rows.split() == [f"{AGENT['id']}:{A['ws']}"], f"{r.status_code} {rows}")
r = call("POST", "/v1/whatsapp/template-library/..%2F..%2Fetc.en/use", A["token"], A["ws"], {"number_id": NA}, IDEM())
check("a library key outside the catalogue is refused", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
# ---------------- real-time connection tokens (#98)
r = call("POST", "/v1/realtime/token", B["token"], A["ws"])
check("cannot get a real-time token for another workspace", r.status_code == 403, r.status_code)
r = call("POST", "/v1/realtime/token", B["token"], B["ws"], {"channels": [f"inbox:{A['ws']}", "inbox:*"], "sub": A["id"]})
if r.status_code == 200:
    j = r.json()["data"]
    import base64 as _b64
    claims = json.loads(_b64.urlsafe_b64decode(j["token"].split(".")[1] + "=="))
    check("a real-time token only names your own channels (forged fields ignored)",
          claims["sub"] == B["id"] and {f"user:{B['id']}", "workspace:everyone", f"workspace:{B['ws']}", f"inbox:{B['ws']}"} <= set(claims["channels"])
          and all(c in (f"user:{B['id']}", "workspace:everyone") or c.split(":")[1] == B["ws"] for c in claims["channels"]), claims)
    # a role hears nothing of a part of the workspace it can't see
    r = call("POST", "/v1/realtime/token", AGENT["token"], A["ws"])
    open_ = json.loads(_b64.urlsafe_b64decode(r.json()["data"]["token"].split(".")[1] + "=="))["channels"] if r.status_code == 200 else []
    check("an agent's real-time token has no channel of money, campaigns or the developer tools", f"workspace:{A['ws']}:orders" in open_
          and not [c for c in open_ if c.split(":")[-1] in ("billing", "campaigns", "costs", "profit", "developer", "store_tools", "settlements", "payments", "order_exports", "contact_exports")], open_)
else:
    check("real-time tokens are refused cleanly when not configured", r.status_code == 503, f"{r.status_code} {r.text[:120]}")

# ---------------- platform administration (ADR 0013)
ADMIN_ROUTES = [("GET", "/v1/admin/me"), ("GET", "/v1/admin/audit"), ("GET", "/v1/admin/staff"),
                ("POST", "/v1/admin/step-up"), ("DELETE", "/v1/admin/session"), ("POST", "/v1/admin/realtime/token"),
                # System Lab (ADR 0014)
                ("GET", "/v1/admin/lab/scenarios"), ("GET", "/v1/admin/lab/environments"), ("POST", "/v1/admin/lab/environments"),
                ("DELETE", f"/v1/admin/lab/environments/{uuid.uuid4()}"), ("GET", "/v1/admin/lab/runs"), ("POST", "/v1/admin/lab/runs"),
                ("GET", f"/v1/admin/lab/runs/{uuid.uuid4()}"), ("GET", "/v1/admin/lab/journeys"), ("GET", "/v1/admin/lab/checks"),
                ("POST", "/v1/admin/lab/checks"), ("GET", f"/v1/admin/lab/checks/{uuid.uuid4()}"),
                ("GET", "/v1/admin/lab/loads"), ("POST", "/v1/admin/lab/loads"), ("GET", f"/v1/admin/lab/loads/{uuid.uuid4()}"),
                ("POST", f"/v1/admin/lab/loads/{uuid.uuid4()}/stop"),
                # viewing and flags (#419, #420, #422)
                ("GET", "/v1/admin/overview"), ("GET", "/v1/admin/site-visits"), ("GET", "/v1/admin/workspaces"), ("GET", f"/v1/admin/workspaces/{A['ws']}"),
                ("PUT", f"/v1/admin/workspaces/{A['ws']}/features/commerce"), ("GET", "/v1/admin/users"), ("GET", f"/v1/admin/users/{A['id']}"),
                ("GET", f"/v1/admin/users/{A['id']}/audit"), ("GET", f"/v1/admin/audit?target_type=user&target_id={A['id']}"),
                ("GET", f"/v1/admin/workspaces/{A['ws']}/timeline"), ("GET", f"/v1/admin/workspaces/{A['ws']}/diagnostics"),
                # control (#423, #424)
                ("POST", f"/v1/admin/workspaces/{A['ws']}/suspend"), ("POST", f"/v1/admin/workspaces/{A['ws']}/reactivate"),
                ("POST", f"/v1/admin/workspaces/{A['ws']}/numbers/{uuid.uuid4()}/disconnect"), ("POST", f"/v1/admin/workspaces/{A['ws']}/stores/{uuid.uuid4()}/disconnect"),
                ("POST", f"/v1/admin/users/{A['id']}/suspend"), ("POST", f"/v1/admin/users/{A['id']}/reactivate"),
                ("POST", f"/v1/admin/users/{A['id']}/revoke-sessions"), ("POST", f"/v1/admin/users/{A['id']}/resend-verification"),
                ("POST", f"/v1/admin/users/{A['id']}/reset-two-factor"), ("POST", f"/v1/admin/users/{A['id']}/change-email"),
                # deleting a workspace (#427)
                ("GET", "/v1/admin/deletions"), ("POST", f"/v1/admin/workspaces/{A['ws']}/deletion"),
                ("POST", f"/v1/admin/deletions/{uuid.uuid4()}/approve"), ("POST", f"/v1/admin/deletions/{uuid.uuid4()}/cancel"),
                # system health, failed jobs, replay (#425)
                ("GET", "/v1/admin/health"), ("GET", "/v1/admin/operations"),
                # the help desk (D1, D2)
                ("GET", "/v1/admin/desk/tickets"), ("GET", f"/v1/admin/desk/tickets/{uuid.uuid4()}"), ("POST", f"/v1/admin/desk/tickets/{uuid.uuid4()}/messages"),
                ("PATCH", f"/v1/admin/desk/tickets/{uuid.uuid4()}"), ("GET", "/v1/admin/desk/agents"),
                # support access requests and internal notes (#428, #429)
                ("POST", f"/v1/admin/workspaces/{A['ws']}/support-access/request"), ("GET", f"/v1/admin/notes?subject_type=workspace&subject_id={A['ws']}"),
                ("POST", f"/v1/admin/notes?subject_type=workspace&subject_id={A['ws']}"),
                # the status page's incidents (#440)
                ("GET", "/v1/admin/status/incidents"), ("POST", "/v1/admin/status/incidents"), ("POST", f"/v1/admin/status/incidents/{uuid.uuid4()}/updates"),
                # announcements and maintenance mode (#434)
                ("GET", "/v1/admin/announcements"), ("POST", "/v1/admin/announcements"), ("POST", f"/v1/admin/announcements/{uuid.uuid4()}/end"),
                ("GET", "/v1/admin/maintenance"), ("PUT", "/v1/admin/maintenance"), ("GET", "/v1/admin/failed-jobs"), ("POST", "/v1/admin/failed-jobs/retry"),
                ("POST", "/v1/admin/failed-jobs/forget"), ("POST", f"/v1/admin/workspaces/{A['ws']}/webhooks/replay"),
                # feature flags v2
                ("GET", "/v1/admin/features"), ("GET", "/v1/admin/features/gulf"), ("PATCH", "/v1/admin/features/gulf"),
                ("POST", "/v1/admin/features/gulf/preview"), ("PUT", f"/v1/admin/features/gulf/picks/{A['ws']}"),
                ("DELETE", f"/v1/admin/features/gulf/picks/{A['ws']}"), ("POST", "/v1/admin/features/gulf/emergency-off"),
                ("POST", "/v1/admin/features/gulf/pause"), ("PATCH", f"/v1/admin/features/gulf/changes/{uuid.uuid4()}"),
                ("GET", "/v1/admin/features/releases"), ("POST", "/v1/admin/features/releases/pause"), ("GET", "/v1/admin/features/plans"),
                ("PUT", "/v1/admin/features/plans"), ("GET", f"/v1/admin/workspaces/{A['ws']}/features"),
                ("GET", f"/v1/admin/workspaces/{A['ws']}/start"), ("POST", f"/v1/admin/workspaces/{A['ws']}/start"),
                # the refreshed HQ screens (ui-refresh API-HQ)
                ("GET", f"/v1/admin/workspaces/{A['ws']}/audit"), ("GET", f"/v1/admin/workspaces/{A['ws']}/support-access"),
                ("POST", f"/v1/admin/users/{A['id']}/unlock"), ("GET", "/v1/admin/audit/export"), ("GET", "/v1/admin/staff/roles"),
                ("GET", f"/v1/admin/deletions/{uuid.uuid4()}/impact"), ("GET", "/v1/admin/billing/coupons/uses"),
                ("GET", "/v1/admin/whats-new"), ("POST", "/v1/admin/whats-new"), ("POST", f"/v1/admin/whats-new/{uuid.uuid4()}/withdraw"),
                ("POST", f"/v1/admin/desk/tickets/{uuid.uuid4()}/support-access"), ("GET", "/v1/admin/desk/saved-replies"),
                ("POST", "/v1/admin/desk/saved-replies"), ("PATCH", f"/v1/admin/desk/saved-replies/{uuid.uuid4()}"),
                ("DELETE", f"/v1/admin/desk/saved-replies/{uuid.uuid4()}")]
for who, token in (("signed out", None), ("a seller", A["token"]), ("another workspace", B["token"])):
    statuses = {f"{m} {path}": patient(m, path, token, A["ws"] if token else None, {"code": "123456"}).status_code for m, path in ADMIN_ROUTES}
    check(f"the admin API answers 404 to {who}", set(statuses.values()) == {404}, statuses)
# the public status (#440): anyone can read it; it names no host, email or error
r = call("GET", "/v1/status")
body = r.text.lower()
check("the public status answers signed out, cacheable", r.status_code == 200 and "max-age=30" in r.headers.get("Cache-Control", ""), r.status_code)
check("the public status shows no internals", not any(x in body for x in ("@", "exception", "sqlstate", "127.0.0.1", "redis", "postgres", "trik_app")), body[:200])
# its history and one incident (ui-refresh C10, C11): public, staff-written text only, strict filters
r = call("GET", "/v1/status/incidents")
check("the public incident history answers signed out, cacheable, with no internals",
      r.status_code == 200 and "max-age=60" in r.headers.get("Cache-Control", "") and not any(x in r.text.lower() for x in ("@", "created_by", "sqlstate", "127.0.0.1")), f"{r.status_code} {r.text[:160]}")
for bad in ("kind=incident'%20or%201=1--", "kind=all"):
    r = call("GET", f"/v1/status/incidents?{bad}")
    check(f"the incident history refuses a forged kind ({bad[:20]})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
for path in (f"/v1/status/incidents/{uuid.uuid4()}", "/v1/status/incidents/1%20or%201=1"):
    r = call("GET", path)
    check(f"an unknown or forged incident id is a 404 ({path[-12:]})", r.status_code == 404 and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:120]}")
# what's new (ui-refresh A11): any signed-in user reads it; marking it read touches only the caller, whatever the body says
r = call("GET", "/v1/whats-new")
check("what's new needs a sign-in", r.status_code == 401, r.status_code)
r = call("POST", "/v1/whats-new/seen", A["token"], A["ws"], {"user_id": B["id"], "seen_at": "1999-01-01"})
check("marking what's new read ignores a forged user and time", r.status_code == 200 and r.json()["meta"]["unread"] == 0
      and sql(f"select count(*) from platform_whats_new_reads where user_id = '{B['id']}'") == "0"
      and sql(f"select count(*) from platform_whats_new_reads where user_id = '{A['id']}' and seen_at > now() - interval '1 hour'") == "1", f"{r.status_code} {r.text[:120]}")
# System Lab fence: sellers can't pick the lab provider
r = call("POST", "/v1/whatsapp/numbers", A["token"], A["ws"], {"provider": "lab", "external_id": f"lab-{uuid.uuid4().hex[:6]}", "credentials": {}})
check("a seller cannot connect a number on the System Lab's provider", r.status_code == 422, f"{r.status_code} {r.text[:160]}")
r = patient("POST", "/v1/admin/session", body={"email": A["email"], "password": "Probe-pass-123", "code": "123456"})
check("a seller's real password at admin sign-in gets the same 422 as anything else", r.status_code == 422 and "invalid-credentials" in r.text, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/admin/session", body={"email": "nobody@probe.test", "password": "x", "code": "123456"})
check("admin sign-in doesn't reveal whether an account exists", r.status_code == 422 and "invalid-credentials" in r.text, r.status_code)

# ---------------- Trik HQ as staff: account actions and limit overrides (#423, #424)
# Staff are made the way the trik:staff command does it (a platform_admins row) on accounts with two-step sign-in on.
def staff(role):
    u = signup(f"staff-{role}")
    r = call("POST", "/v1/auth/two-factor/setup", u["token"], body={"password": "Probe-pass-123"})
    u["secret"] = r.json()["data"]["secret"]
    r = call("POST", "/v1/auth/two-factor/confirm", u["token"], body={"code": totp(u["secret"])})
    assert r.status_code == 200, r.text
    sql(f"insert into platform_admins (id, user_id, role, granted_by, granted_at, created_at, updated_at) "
        f"values (gen_random_uuid(), '{u['id']}', '{role}', 'api_probe', now(), now(), now())")
    return u


def staff_session(u):
    r = patient("POST", "/v1/admin/session", body={"email": u["email"], "password": "Probe-pass-123", "code": totp(u["secret"])})
    assert r.status_code == 201, r.text
    u["admin"] = r.json()["data"]["token"]
    return u


def redis_del_step_up(token):
    """Expires a staff session's step-up (the app keeps it on its durable store, the queue instance)."""
    return redis_delete(f"*platform:step-up:{token.split('|')[0]}")


HQ_ADMIN, HQ_SUPPORT, HQ_OWNER, HQ_FINANCE = staff("admin"), staff("support"), staff("owner"), staff("finance")
_t.sleep(max(0, 30 - _t.time() % 30) + 1)  # the confirm codes used this step: sign in with the next one
for u in (HQ_ADMIN, HQ_SUPPORT, HQ_OWNER, HQ_FINANCE):
    staff_session(u)
C = signup("carol")  # the account the actions are tried on (not A or B: their tokens are still needed below)
r = call("POST", "/v1/whatsapp/numbers", C["token"], C["ws"], {"provider": "fake", "external_id": f"pn-{uuid.uuid4().hex[:6]}", "credentials": {"api_key": "k"}})
NC = r.json()["data"]["id"]
C_ORG = sql(f"select organization_id from workspaces where id = '{C['ws']}'")
REASON = {"reason": "api probe"}

# "Start a shop": staff who may change features, a fresh step-up; the set and the workspace are the server's, never the body's
START = f"/v1/admin/workspaces/{C['ws']}/start"
r = patient("GET", START, HQ_SUPPORT["admin"])
check("support staff see where a shop stands, with no address, name or configuration value", r.status_code == 200 and C["email"] not in r.text and all(set(c) == {"id", "ready"} for c in r.json()["data"]["connections"]), f"{r.status_code} {r.text[:200]}")
r = patient("POST", START, HQ_SUPPORT["admin"], body={"store": "easyorders", **REASON})
check("support staff cannot start a shop", r.status_code == 403, r.status_code)
for bad in ({"store": "easyorders"}, {"store": "shopify", **REASON}, {"store": ["none"], **REASON}, REASON):
    r = patient("POST", START, HQ_OWNER["admin"], body=bad)
    check(f"starting a shop refuses {json.dumps(bad)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
# one of the set is off for everyone for a moment, so there is something to turn on whatever this server's settings give
r = patient("PATCH", "/v1/admin/features/call_queue", HQ_OWNER["admin"], body={"state": "off", **REASON})
assert r.status_code == 200, r.text
r = patient("POST", START, HQ_OWNER["admin"], body={"store": "easyorders", **REASON, "features": ["outbox", "go_dispatcher"], "workspace_id": B["ws"], "enabled": False, "ends_at": "2099-01-01T00:00:00Z"})
rows = sql(f"select count(*) || ' ' || count(*) filter (where workspace_id <> '{C['ws']}' or feature in ('outbox', 'go_dispatcher') or not enabled or ends_at is not null) from workspace_features where workspace_id in ('{B['ws']}', '{C['ws']}')")
check("a shop is started in the path's workspace with the server's own set", r.status_code == 200 and rows.split()[1] == "0" and int(rows.split()[0]) > 0 and "call_queue" in r.json()["data"]["result"]["turned_on"], f"{r.status_code} {rows} {r.text[:160]}")
before = sql(f"select count(*) from platform_audit_events where action = 'flags.changed' and workspace_id = '{C['ws']}'")
r = patient("POST", START, HQ_OWNER["admin"], body={"store": "easyorders", **REASON})
after = sql(f"select count(*) from platform_audit_events where action = 'flags.changed' and workspace_id = '{C['ws']}'")
check("starting a shop twice changes and records nothing more", r.status_code == 200 and r.json()["data"]["result"]["turned_on"] == [] and before == after != "0", f"{r.status_code} {before} {after}")
patient("PATCH", "/v1/admin/features/call_queue", HQ_OWNER["admin"], body={"state": "default", **REASON})

# HQ billing (#151, #149): staff with the billing permission, a fresh step-up, audited; the workspace from the path
BILL_ACTIONS = [("POST", f"/v1/admin/workspaces/{C['ws']}/billing/trial", {**REASON, "days": 3}),
                ("POST", f"/v1/admin/workspaces/{C['ws']}/billing/credits", {**REASON, "amount": 100}),
                ("POST", f"/v1/admin/workspaces/{C['ws']}/billing/coupon", {**REASON, "code": "NOPE"}),
                ("POST", "/v1/admin/billing/coupons", {**REASON, "code": "PROBE", "kind": "percent", "value": 10, "duration": "once"})]
statuses = {f"{m} {path}": patient(m, path, HQ_SUPPORT["admin"], body=body).status_code for m, path, body in BILL_ACTIONS}
check("support staff cannot extend trials, grant credit or make codes", set(statuses.values()) == {403}, statuses)
r = patient("GET", f"/v1/admin/workspaces/{C['ws']}/billing", HQ_SUPPORT["admin"])
check("support staff can view a workspace's billing", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/admin/workspaces/{C['ws']}/billing", C["token"])
check("HQ billing answers 404 to a seller", r.status_code == 404, r.status_code)
r = patient("POST", f"/v1/admin/workspaces/{C['ws']}/billing/credits", HQ_OWNER["admin"], body={**REASON, "amount": 2500, "workspace_id": B["ws"], "created_by": HQ_SUPPORT["id"]})
row = data_sql(f"select workspace_id || ' ' || amount || ' ' || coalesce(created_by::text, '-') from billing_credits where workspace_id in ('{C['ws']}', '{B['ws']}')")
check("a credit goes to the workspace in the path, by the signed-in staff member", r.status_code == 200 and row == f"{C['ws']} 2500 {HQ_OWNER['id']}", f"{r.status_code} {row} {r.text[:120]}")
for bad in ({"reason": "api probe", "amount": "100"}, {"reason": "api probe", "amount": -5}, {"reason": "api probe", "amount": 0}, {"amount": 100}):
    r = patient("POST", f"/v1/admin/workspaces/{C['ws']}/billing/credits", HQ_OWNER["admin"], body=bad)
    check(f"a credit refuses {json.dumps(bad)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
audit = sql(f"select count(*) from platform_audit_events where action = 'billing.credit_granted' and workspace_id = '{C['ws']}'")
check("a credit is in the HQ audit log", audit == "1", audit)

# plans and prices: the owner only (platform.plans.manage), a fresh step-up, audited; forged fields refused
for u, who in ((HQ_SUPPORT, "support"), (HQ_ADMIN, "admin")):
    statuses = [patient("GET", "/v1/admin/billing/plans", u["admin"]).status_code,
                patient("PATCH", "/v1/admin/billing/plans/starter", u["admin"], body={**REASON, "monthly_price": 100}).status_code]
    check(f"{who} staff cannot read or change plans", statuses == [403, 403], statuses)
statuses = [patient("GET", "/v1/admin/billing/plans", C["token"]).status_code, patient("PATCH", "/v1/admin/billing/plans/starter", C["token"], body={**REASON, "monthly_price": 100}).status_code]
check("HQ plan editing answers 404 to a seller", statuses == [404, 404], statuses)
r = patient("GET", "/v1/admin/billing/plans", HQ_OWNER["admin"])
check("owner staff see the plans", r.status_code == 200 and {p["key"] for p in r.json()["data"]} >= {"starter", "growth", "pro"}, f"{r.status_code} {r.text[:120]}")
for bad in ({"version": 99}, {"key": "free"}, {"updated_by": HQ_SUPPORT["id"]}, {"monthly_price": "100"}, {"monthly_price": -1}, {"seats": 0}, {"active": "false"}):
    r = patient("PATCH", "/v1/admin/billing/plans/starter", HQ_OWNER["admin"], body={**REASON, **bad})
    check(f"a plan change refuses {json.dumps(bad)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("PATCH", "/v1/admin/billing/plans/growth", HQ_OWNER["admin"], body={**REASON, "active": False})
check("the trial plan can't be hidden", r.status_code == 409 and r.json().get("code") == "plan-trial-hidden", f"{r.status_code} {r.text[:120]}")
before = sql("select sort_order from billing_plans where key = 'starter'")
r = patient("PATCH", "/v1/admin/billing/plans/starter", HQ_OWNER["admin"], body={**REASON, "sort_order": int(before) + 1})
audit = sql("select count(*) from platform_audit_events where action = 'billing.plan_changed' and target_id = 'starter'")
check("an owner changes a plan, audited", r.status_code == 200 and r.json()["data"]["sort_order"] == int(before) + 1 and audit == "1", f"{r.status_code} {audit} {r.text[:120]}")
patient("PATCH", "/v1/admin/billing/plans/starter", HQ_OWNER["admin"], body={**REASON, "sort_order": int(before)})
# prices per currency (#147): strict, EGP can't go, other staff can't
for bad in ({"prices": {"EGP": None}}, {"prices": {"KWD": {"monthly_price": 100, "overage_price": 1}}}, {"prices": {"SAR": {"monthly_price": 100}}},
            {"prices": {"SAR": {"monthly_price": "100", "overage_price": 1}}}, {"prices": {"SAR": {"monthly_price": 100, "overage_price": 1, "currency": "EGP"}}},
            {"prices": "SAR"}, {"monthly_price": 100, "prices": {"EGP": {"monthly_price": 200, "overage_price": 150}}}):
    r = patient("PATCH", "/v1/admin/billing/plans/starter", HQ_OWNER["admin"], body={**REASON, **bad})
    check(f"a plan price change refuses {json.dumps(bad)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("PATCH", "/v1/admin/billing/plans/starter", HQ_SUPPORT["admin"], body={**REASON, "prices": {"SAR": {"monthly_price": 1, "overage_price": 1}}})
sar = sql("select count(*) from billing_plan_prices where plan_key = 'starter' and currency = 'SAR'")
check("support staff cannot set plan prices", r.status_code == 403 and sar == "0", f"{r.status_code} {sar}")
r = patient("POST", f"/v1/admin/workspaces/{C['ws']}/billing/credits", HQ_OWNER["admin"], body={**REASON, "amount": 100, "currency": "KWD"})
check("a credit refuses a currency plans can't be billed in", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
# the billing currency's override (#147): owner staff only (platform.billing.currency), the workspace from the path
CUR_PATH = f"/v1/admin/workspaces/{C['ws']}/billing/currency"
statuses = {who: patient("PUT", CUR_PATH, u["admin"], body={**REASON, "currency": "USD"}).status_code
            for u, who in ((HQ_SUPPORT, "support"), (HQ_ADMIN, "admin"), (HQ_FINANCE, "finance"))}
check("only owner staff override a billing currency (support, admin and finance cannot)", set(statuses.values()) == {403}, statuses)
r = patient("PUT", CUR_PATH, C["token"], body={**REASON, "currency": "USD"})
check("the billing-currency override answers 404 to a seller", r.status_code == 404, r.status_code)
for bad in ({"currency": "KWD"}, {"currency": "sar"}, {"currency": 840}, {"currency": ["SAR"]}, {}, {"currency": "SAR", "reason": ""}):
    r = patient("PUT", CUR_PATH, HQ_OWNER["admin"], body={**REASON, **bad} if "reason" not in bad else bad)
    check(f"the billing-currency override refuses {json.dumps(bad)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
check("nothing was overridden by a refused request", data_sql(f"select count(*) from billing_subscriptions where billing_currency_override is not null and workspace_id = '{C['ws']}'") == "0")
r = patient("PUT", CUR_PATH, HQ_OWNER["admin"], body={**REASON, "currency": "SAR", "workspace_id": B["ws"], "billing_currency_locked_at": None, "override_at": "2000-01-01T00:00:00Z"})
row = data_sql(f"select workspace_id || ' ' || billing_currency_override from billing_subscriptions where billing_currency_override is not null and workspace_id in ('{C['ws']}', '{B['ws']}')")
audit = sql(f"select count(*) from platform_audit_events where action = 'billing.currency_overridden' and workspace_id = '{C['ws']}'")
check("an owner overrides the billing currency of the workspace in the path only, audited",
      r.status_code == 200 and r.json()["data"]["billing_currency"]["currency"] == "SAR" and row == f"{C['ws']} SAR" and audit == "1", f"{r.status_code} {row} {audit} {r.text[:160]}")
r = patient("PUT", CUR_PATH, HQ_OWNER["admin"], body={**REASON, "currency": None})
row = data_sql(f"select coalesce(billing_currency_override, '-') from billing_subscriptions where workspace_id = '{C['ws']}'")
check("an owner clears the override", r.status_code == 200 and row == "-" and r.json()["data"]["billing_currency"]["source"] != "override", f"{r.status_code} {row}")
# a workspace without a subscription: the override waits for it, no trial is started (#591 follow-up)
NOSUB = signup("billing-nosub")
NOSUB_PATH = f"/v1/admin/workspaces/{NOSUB['ws']}/billing/currency"
r = patient("PUT", NOSUB_PATH, HQ_FINANCE["admin"], body={**REASON, "currency": "USD"})
check("finance staff cannot set a waiting override either", r.status_code == 403, r.status_code)
r = patient("PUT", NOSUB_PATH, HQ_OWNER["admin"], body={**REASON, "currency": "AED", "workspace_id": C["ws"], "set_at": "2000-01-01T00:00:00Z"})
subs = data_sql(f"select count(*) from billing_subscriptions where workspace_id = '{NOSUB['ws']}'")
waiting = data_sql(f"select workspace_id || ' ' || currency from billing_currency_overrides where workspace_id in ('{NOSUB['ws']}', '{C['ws']}')")
check("an override on a workspace without a subscription starts no trial and waits for the one in the path",
      r.status_code == 200 and r.json()["data"]["subscription"] is None and r.json()["data"]["billing_currency"]["source"] == "override" and subs == "0"
      and waiting == f"{NOSUB['ws']} AED", f"{r.status_code} {subs} {waiting} {r.text[:160]}")
r = call("GET", "/v1/billing/subscription", NOSUB["token"], NOSUB["ws"])
waiting = data_sql(f"select count(*) from billing_currency_overrides where workspace_id = '{NOSUB['ws']}'")
check("the subscription takes the waiting override when it starts", r.status_code == 200 and r.json()["data"]["billing_currency"] == {"currency": "AED", "source": "override"} and waiting == "0",
      f"{r.status_code} {waiting} {r.text[:160]}")
r = patient("GET", f"/v1/admin/workspaces/{NOSUB['ws']}/billing", HQ_SUPPORT["admin"])
check("HQ billing shows the country check (declared country against the WhatsApp numbers)",
      r.status_code == 200 and r.json()["data"]["country_check"] == {"declared": "EG", "numbers": [], "mismatch": False}, f"{r.status_code} {r.text[:160]}")

# the five account actions, plus the limit routes: support may not, staff accounts are the owner's, never yourself
ACTIONS = [("POST", f"/v1/admin/users/{C['id']}/revoke-sessions", REASON),
           ("POST", f"/v1/admin/users/{C['id']}/resend-verification", REASON),
           ("POST", f"/v1/admin/users/{C['id']}/reset-two-factor", {**REASON, "identity_checks": {"email_code": True, "whatsapp_code": True}}),
           ("POST", f"/v1/admin/users/{C['id']}/change-email", {**REASON, "email": f"carol-{uuid.uuid4().hex[:6]}@probe.test"}),
           ("POST", f"/v1/admin/workspaces/{C['ws']}/numbers/{NC}/disconnect", REASON),
           ("POST", f"/v1/admin/workspaces/{C['ws']}/stores/{uuid.uuid4()}/disconnect", REASON),
           ("PUT", f"/v1/admin/workspaces/{C['ws']}/limits/max_open_invitations", {**REASON, "value": 5}),
           ("PUT", f"/v1/admin/organizations/{C_ORG}/limits/max_workspaces_per_organization", {**REASON, "value": 5})]
statuses = {f"{m} {path}": patient(m, path, HQ_SUPPORT["admin"], body=body).status_code for m, path, body in ACTIONS}
check("support staff cannot run account actions or change limits", set(statuses.values()) == {403}, statuses)
for path in (f"/v1/admin/workspaces/{C['ws']}/limits", f"/v1/admin/organizations/{C_ORG}/limits"):
    r = patient("GET", path, HQ_SUPPORT["admin"])
    check(f"support staff can read {path.split('/')[3]} limits", r.status_code == 200 and len(r.json()["data"]) >= 1, f"{r.status_code} {r.text[:120]}")
for who in ("a seller", "signed out"):
    token = C["token"] if who == "a seller" else None
    statuses = {path: patient("GET", path, token).status_code for path in (f"/v1/admin/workspaces/{C['ws']}/limits", f"/v1/admin/organizations/{C_ORG}/limits")}
    check(f"limit pages answer 404 to {who}", set(statuses.values()) == {404}, statuses)

for action in ("revoke-sessions", "resend-verification", "change-email"):
    body = {**REASON, "email": f"x-{uuid.uuid4().hex[:6]}@probe.test"} if action == "change-email" else REASON
    r = patient("POST", f"/v1/admin/users/{HQ_SUPPORT['id']}/{action}", HQ_ADMIN["admin"], body=body)
    check(f"an admin cannot {action} on another staff member's account", r.status_code == 403 and "staff-account" in r.text, f"{r.status_code} {r.text[:120]}")
    r = patient("POST", f"/v1/admin/users/{HQ_ADMIN['id']}/{action}", HQ_ADMIN["admin"], body=body)
    check(f"an admin cannot {action} on their own account", r.status_code in (403, 409), f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/admin/users/{HQ_SUPPORT['id']}/reset-two-factor", HQ_ADMIN["admin"], body={**REASON, "identity_checks": {"email_code": True, "whatsapp_code": True}})
check("an admin cannot reset another staff member's two-step sign-in", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
# resend-verification: a few per target account per hour, whoever asks (no mail-bombing through HQ)
fresh_limits()  # before the loop, never in it: it would forget the limit under test
codes = []
for _ in range(8):
    r = call("POST", f"/v1/admin/users/{C['id']}/resend-verification", HQ_ADMIN["admin"], body=REASON)
    if r.status_code == 429 and "resend-throttled" not in r.text:  # the global per-IP limiter: wait it out
        time.sleep(int(r.json().get("retry_after", 10)) + 1)
        continue
    codes.append(r.status_code)
    if r.status_code == 429:
        break
check("resend-verification is throttled per target account", codes[-1:] == [429] and codes.count(200) <= 3 and "Retry-After" in r.headers, codes)

# forged fields and other workspaces' ids
r = patient("POST", f"/v1/admin/users/{C['id']}/reset-two-factor", HQ_ADMIN["admin"], body={**REASON, "identity_checks": {"email_code": True, "whatsapp_code": True, "skip": True}})
check("reset-two-factor refuses unknown identity checks", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/admin/users/{C['id']}/reset-two-factor", HQ_ADMIN["admin"], body={**REASON, "identity_checks": {"email_code": True}})
check("reset-two-factor needs both identity checks answered", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/admin/users/{C['id']}/change-email", HQ_ADMIN["admin"], body={**REASON, "email": A["email"]})
check("change-email cannot take another account's address", r.status_code in (409, 422), f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/admin/workspaces/{B['ws']}/numbers/{NA}/disconnect", HQ_ADMIN["admin"], body=REASON)
check("force-disconnect refuses a number of another workspace (path mismatch)", r.status_code == 404 and data_sql(f"select status from whatsapp_numbers where id = '{NA}'") == "active", f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/admin/workspaces/{B['ws']}/stores/{uuid.uuid4()}/disconnect", HQ_ADMIN["admin"], body=REASON)
check("force-disconnect refuses an unknown store", r.status_code == 404, f"{r.status_code} {r.text[:120]}")

LIM = f"/v1/admin/workspaces/{C['ws']}/limits/max_open_invitations"
r = patient("PUT", LIM, HQ_ADMIN["admin"], body={**REASON, "value": 3, "workspace_id": B["ws"], "key": "broadcast_daily_cap", "updated_by": HQ_OWNER["id"], "scope": "organization"})
row = sql(f"select coalesce(workspace_id::text, '-') || ' ' || key || ' ' || coalesce(updated_by::text, '-') from platform_limit_overrides where workspace_id in ('{C['ws']}', '{B['ws']}')")
check("a limit override ignores forged fields (subject, key, author)", r.status_code == 200 and row == f"{C['ws']} max_open_invitations {HQ_ADMIN['id']}", f"{r.status_code} {row}")
for bad in ({"reason": "api probe", "value": "12"}, {"reason": "api probe", "value": True}, {"reason": "api probe", "value": -1},
            {"reason": "api probe", "value": 1000001}, {"value": 5}, {"reason": "api probe"}):
    r = patient("PUT", LIM, HQ_ADMIN["admin"], body=bad)
    check(f"a limit override refuses {json.dumps(bad)}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", f"/v1/admin/workspaces/{C['ws']}/limits/max_workspaces_per_organization", HQ_ADMIN["admin"], body={**REASON, "value": 5})
check("a workspace has no organization-scope limit keys", r.status_code == 404 and "unknown-limit-key" in r.text, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", f"/v1/admin/organizations/{C['ws']}/limits/max_workspaces_per_organization", HQ_ADMIN["admin"], body={**REASON, "value": 5})
check("a workspace id is not an organization", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", LIM, HQ_ADMIN["admin"], body={**REASON, "value": 501})
check("an admin cannot set a limit above its ceiling", r.status_code == 403 and "limit-above-ceiling" in r.text, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", LIM, HQ_OWNER["admin"], body={**REASON, "value": 501})
check("the owner can set a limit above its ceiling", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
audits = sql("select count(*) from platform_audit_events where action = 'limit.changed' and target_id = '" + C["ws"] + "'")
check("every limit change is audited once", audits == "2", audits)

# the failed-jobs search (#504): staff with platform.maintenance.manage only; a page answers in about 2 seconds, partial
# rather than a 503; forged cursors are refused, never put into SQL
FJ = "/v1/admin/failed-jobs?job=ProbeNoSuchJob&per_page=5"
r = patient("GET", FJ, HQ_SUPPORT["admin"])
check("support staff cannot search failed jobs", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
started = _t.time()
r = patient("GET", FJ, HQ_ADMIN["admin"])
meta = r.json().get("meta", {}) if r.status_code == 200 else {}
check("the failed-jobs search answers with its window and whether it stopped early",
      r.status_code == 200 and isinstance(meta.get("partial"), bool) and meta.get("searched_back_to") and (meta["partial"] or meta.get("next_cursor") is None),
      f"{r.status_code} {r.text[:160]}")
check("a failed-jobs search page holds the worker for at most a few seconds", _t.time() - started < 5, round(_t.time() - started, 2))
b64 = lambda d: base64.urlsafe_b64encode(json.dumps(d).encode()).decode().rstrip("=")
for name, cur in (("garbage", "garbage"), ("SQL in failed_at", b64({"failed_at": "' or 1=1 --", "id": 1, "_pointsToNextItems": True})),
                  ("a non-integer id", b64({"failed_at": "2026-12-01 00:00:00", "id": "1) or (1=1", "_pointsToNextItems": True})),
                  ("a previous-page cursor", b64({"failed_at": "2026-12-01 00:00:00", "id": 1, "_pointsToNextItems": False}))):
    r = patient("GET", f"{FJ}&cursor={cur}", HQ_ADMIN["admin"])
    check(f"the failed-jobs search refuses a forged cursor ({name})", r.status_code == 400 and "invalid-cursor" in r.text, f"{r.status_code} {r.text[:120]}")
r = patient("GET", FJ + "&cursor=" + b64({"failed_at": "2026-12-01 00:00:00", "id": 1, "slice": "1; drop table failed_jobs", "_pointsToNextItems": True}), HQ_ADMIN["admin"])
check("the failed-jobs search ignores a forged slice size in its cursor", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
# HQ views for support (#515): the audit by target, and one user's security changes for support (platform.users.audit)
r = patient("GET", f"/v1/admin/audit?target_type=user&target_id={C['id']}", HQ_SUPPORT["admin"])
check("support staff cannot read the full audit log, even filtered to one user", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/admin/audit?target_type=user&target_id={C['id']}", HQ_ADMIN["admin"])
rows = r.json().get("data", []) if r.status_code == 200 else []
check("the audit filters by target, with an allow-listed plain-text data summary",
      r.status_code == 200 and len(rows) >= 1 and all((x.get("target") or {}).get("id") == C["id"] for x in rows)
      and all(x["data_summary"] is None or (set(x["data_summary"]) <= {"from", "to", "identity_checks", "role", "status"} and all(isinstance(v, str) for v in x["data_summary"].values())) for x in rows),
      f"{r.status_code} {r.text[:160]}")
r = patient("GET", f"/v1/admin/audit?target_id={'x' * 65}", HQ_ADMIN["admin"])
check("the audit's target filter refuses an over-long id", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/admin/users/{C['id']}/audit?target_id={A['id']}&staff_user_id={HQ_ADMIN['id']}", HQ_SUPPORT["admin"])
rows = r.json().get("data", []) if r.status_code == 200 else []
check("support reads one user's security changes: no request details, no raw data, forged filters ignored",
      r.status_code == 200 and len(rows) >= 1 and all(set(x) == {"id", "at", "actor", "action", "reason", "data_summary"} and x["action"].startswith("user.") for x in rows)
      and "user_agent" not in r.text and "127.0.0.1" not in r.text, f"{r.status_code} {r.text[:160]}")
for bad in ("note.added", "request", "staff.granted"):
    r = patient("GET", f"/v1/admin/users/{C['id']}/audit?action={bad}", HQ_SUPPORT["admin"])
    check(f"a user's security changes refuse the action filter {bad}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/admin/users/{uuid.uuid4()}/audit", HQ_SUPPORT["admin"])
check("a user's security changes answer 404 for an unknown user", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
# the refreshed HQ screens (ui-refresh API-HQ): permissions, strict filters, one workspace's rows only, no full IPs
statuses = {f"{m} {path}": patient(m, path, HQ_SUPPORT["admin"], body=body).status_code for m, path, body in [
    ("GET", "/v1/admin/audit/export", None), ("GET", "/v1/admin/staff/roles", None), ("GET", "/v1/admin/billing/coupons/uses", None),
    ("GET", "/v1/admin/whats-new", None), ("POST", "/v1/admin/whats-new", {"kind": "new", "title_ar": "xxx", "title_en": "xxx", "body_ar": "xxx", "body_en": "xxx", "reason": "probe"}),
    ("POST", f"/v1/admin/users/{C['id']}/unlock", REASON), ("DELETE", f"/v1/admin/desk/saved-replies/{uuid.uuid4()}", None),
    ("GET", f"/v1/admin/deletions/{uuid.uuid4()}/impact", None)]}
check("support staff cannot export the audit, read the role map, coupon uses or what's new, publish, unlock, remove saved replies or count a deletion",
      set(statuses.values()) == {403}, statuses)
r = patient("POST", f"/v1/admin/desk/tickets/{uuid.uuid4()}/support-access", HQ_ADMIN["admin"], body={"mode": "view", "duration": "1h"})
check("an admin without support sessions cannot put an access link on a ticket", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
FORGED_PLAN = requests.utils.quote("growth' or 1=1--")
for path in (f"/v1/admin/workspaces?plan={FORGED_PLAN}", "/v1/admin/workspaces?state=everything",
             "/v1/admin/users?filter=all", f"/v1/admin/workspaces/{C['ws']}/audit?who=everyone", f"/v1/admin/workspaces/{C['ws']}/audit?action=x'%20or%201=1",
             f"/v1/admin/workspaces/{C['ws']}/timeline?group=x", "/v1/admin/audit?step_up=maybe"):
    r = patient("GET", path, HQ_ADMIN["admin"])
    check(f"HQ refuses a forged filter ({path.split('/v1/admin/')[1][:40]})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
for path in (f"/v1/admin/workspaces/{uuid.uuid4()}/audit", f"/v1/admin/workspaces/{uuid.uuid4()}/support-access", "/v1/admin/workspaces/not-a-uuid/audit"):
    r = patient("GET", path, HQ_ADMIN["admin"])
    check(f"an unknown workspace's HQ tab is a 404 ({path.split('/')[-1]})", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/admin/workspaces/{C['ws']}/audit?per_page=100", HQ_ADMIN["admin"])
check("a workspace's audit list holds its own rows only, with networks, never a full IP or user agent",
      r.status_code == 200 and "127.0.0.1" not in r.text and "user_agent" not in r.text
      and all(x["source"] in ("staff", "team") for x in r.json()["data"]), f"{r.status_code} {r.text[:160]}")
r = patient("GET", "/v1/admin/staff/roles", HQ_ADMIN["admin"])
perms = {p["key"]: p["roles"] for p in r.json()["data"]["permissions"]} if r.status_code == 200 else {}
check("the role map matches the gate: support may not manage plans, the owner may do everything",
      r.status_code == 200 and perms.get("platform.plans.manage", {}).get("support") is False and all(v.get("owner") for v in perms.values()), f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/admin/workspaces/{C['ws']}/support-access", HQ_SUPPORT["admin"])
check("the support access history shows no token", r.status_code == 200 and "token" not in r.text.lower(), f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/admin/users/{C['id']}", HQ_SUPPORT["admin"])
check("the user page shows the last password reset, email change and two-step reset",
      r.status_code == 200 and all(k in r.json()["data"] for k in ("password_reset_at", "email_changed_at", "two_factor_reset_at")), f"{r.status_code} {r.text[:120]}")

if args.redis:
    removed = redis_del_step_up(HQ_ADMIN["admin"])
    statuses = {f"{m} {path}": patient(m, path, HQ_ADMIN["admin"], body=body).status_code for m, path, body in ACTIONS}
    check("account actions and limit changes need a fresh step-up code", removed == 1 and set(statuses.values()) == {401}, (removed, statuses))
else:
    print("SKIP the step-up probes (no --redis)")

# ---------------- feature flags v2: HQ decides who gets a feature; sellers see only what the screens show
FF_CHANGE = {"state": "picked", "seller_view": "coming_soon", "reason": "api probe"}
r = patient("GET", "/v1/admin/features", HQ_SUPPORT["admin"])
check("support may read the feature list", r.status_code == 200 and any(f["feature"] == "gulf" for f in r.json()["data"]["features"]), f"{r.status_code} {r.text[:120]}")
for m, path, body in [("PATCH", "/v1/admin/features/gulf", FF_CHANGE), ("POST", "/v1/admin/features/gulf/preview", FF_CHANGE),
                      ("PUT", f"/v1/admin/features/gulf/picks/{C['ws']}", REASON), ("POST", "/v1/admin/features/gulf/emergency-off", REASON),
                      ("POST", "/v1/admin/features/releases/pause", REASON)]:
    for who, u in (("support", HQ_SUPPORT), ("finance", HQ_FINANCE)):
        r = patient(m, path, u["admin"], body=body)
        check(f"{who} cannot change features: {m} {path}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", "/v1/admin/features/plans", HQ_ADMIN["admin"], body={"changes": [{"feature": "gulf", "plan": "pro", "included": True}], "keep": "lock", **REASON})
check("only the owner changes which plans include a feature", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
if args.redis:
    for m, path, body in [("PATCH", "/v1/admin/features/gulf", FF_CHANGE), ("POST", "/v1/admin/features/gulf/emergency-off", REASON),
                          ("PUT", f"/v1/admin/features/gulf/picks/{C['ws']}", REASON), ("DELETE", f"/v1/admin/features/gulf/picks/{C['ws']}", REASON),
                          ("POST", "/v1/admin/features/releases/pause", REASON)]:
        r = patient(m, path, HQ_ADMIN["admin"], body=body)
        check(f"a feature change or a pick needs a fresh step-up code: {m} {path}", r.status_code == 401 and "step-up-required" in r.text, f"{r.status_code} {r.text[:120]}")
for forged in [{"state": "sideways", **REASON}, {"percent": 500, **REASON}, {"state": "plans", "plans": ["platinum"], **REASON},
               {"steps": [{"percent": 50}, {"percent": 20}], **REASON}, {"state": "everyone", "reason": "x"}, {"seller_view": "<script>", **REASON}]:
    r = patient("POST", "/v1/admin/features/gulf/preview", HQ_ADMIN["admin"], body=forged)
    check(f"a forged feature change is refused ({list(forged)[0]}: {str(list(forged.values())[0])[:20]})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", f"/v1/admin/features/gulf/picks/{uuid.uuid4()}", HQ_OWNER["admin"], body=REASON)
check("picking an unknown workspace is a 404", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", f"/v1/admin/features/gulf/picks/{C['ws']}", HQ_OWNER["admin"], body={})
check("picking a customer needs a reason", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", f"/v1/admin/features/gulf/picks/{C['ws']}", HQ_OWNER["admin"], body=REASON)
check("staff pick a customer for a feature, audited", r.status_code == 200
      and sql(f"select count(*) from platform_audit_events where action = 'features.picked' and target_id = 'gulf' and workspace_id = '{C['ws']}'") == "1", f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/admin/features/teleport", HQ_ADMIN["admin"])
check("an unknown feature is a 404 in HQ", r.status_code == 404, r.status_code)
# the seller's side: no rule, percent, reason or other customer; marks stay in their own workspace
r = call("GET", "/v1/workspace/features", C["token"], C["ws"])
items = (r.json().get("data") or {}).get("items") if r.status_code == 200 else None
check("sellers see what the screens show and nothing of HQ's", isinstance(items, list) and not any(k in json.dumps(items) for k in ('"rule"', '"percent"', '"reason"', '"workspaces"', "api probe")), f"{r.status_code} {r.text[:160]}")
r = call("PUT", "/v1/workspace/features/branches/team-visibility", B["token"], C["ws"], {"hidden": True})
check("cannot hide a feature in another workspace", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("PUT", "/v1/workspace/features/branches/team-visibility", C["token"], C["ws"], {"hidden": "yes please"})
check("a forged visibility value is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PUT", "/v1/workspace/features/inbox/team-visibility", C["token"], C["ws"], {"hidden": True})
check("the inbox can never be hidden from the team", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/workspace/features/teleport/seen", C["token"], C["ws"])
check("marking an unknown feature seen is a 404", r.status_code == 404, r.status_code)
r = call("POST", "/v1/workspace/features/branches/seen", B["token"], C["ws"])
check("cannot mark a feature seen in another workspace", r.status_code == 403, r.status_code)
r = call("POST", "/v1/workspace/features/branches/upgrade-request", C["token"], C["ws"])
check("asking the owner to upgrade needs an Idempotency-Key", r.status_code == 400, f"{r.status_code} {r.text[:120]}")

# campaigns behind their flag: a fresh workspace with the feature turned off (at the end: a sign-up counts against the
# per-IP auth limit, which the two-step sign-in probes above need)
D = signup("dana")
sql(f"insert into workspace_features (workspace_id, feature, enabled, reason) values ('{D['ws']}', 'campaigns', false, 'probe')")
for method, path in [("GET", "/v1/campaigns"), ("POST", "/v1/campaigns"), ("GET", f"/v1/campaigns/{CAMPAIGN}"), ("POST", f"/v1/campaigns/{CAMPAIGN}/cancel")]:
    r = call(method, path, D["token"], D["ws"], {} if method == "POST" else None)
    check(f"campaigns are 404 where the feature is off: {method} {path.replace(CAMPAIGN, '{id}')}", r.status_code == 404, r.status_code)

# ---------------- click-to-chat (#139, #128, #129, #243): chat links, the public redirects, the website button
BROWSER = {"User-Agent": "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148"}


def public(path, headers=None):
    """A public link as a phone opens it: no token, no workspace, redirects not followed."""
    for _ in range(3):
        r = requests.get(BASE + path, headers={**BROWSER, **(headers or {})}, allow_redirects=False, timeout=60)
        if r.status_code != 429:
            return r
        wait_out(r)
    return r


r = patient("POST", "/v1/chat-links", A["token"], A["ws"], {"name": "Probe bio", "message": {"ar": "عايز أعرف أكتر"}, "source": "instagram",
            "code": "aaaaaaaaaa", "workspace_id": B["ws"], "stats": {"clicks": 999}, "created_by": B["id"], "active": True})
LINK = r.json()["data"] if r.status_code == 201 else {"id": str(uuid.uuid4()), "code": "zzzzzzzzzz"}
check("an owner makes a chat link", r.status_code == 201, f"{r.status_code} {r.text[:160]}")
row = data_sql(f"select code || '/' || workspace_id from channels_chat_links where id = '{LINK['id']}'")
check("a chat link ignores a forged code, workspace and counts", row == f"{LINK['code']}/{A['ws']}" and LINK["code"] != "aaaaaaaaaa" and LINK.get("stats", {}).get("clicks") == 0, row)
check("a chat link's attribution window is the server's, never the request's (review 2026-12-22)",
      isinstance(LINK.get("stats", {}).get("attribution_days"), int) and LINK["stats"]["attribution_days"] >= 1, LINK.get("stats"))
NB = data_sql(f"select id from whatsapp_numbers where workspace_id = '{B['ws']}' limit 1") or str(uuid.uuid4())
r = patient("POST", "/v1/chat-links", A["token"], A["ws"], {"name": "x", "message": {"ar": "x"}, "number_id": NB})
check("a chat link can't use another workspace's number", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
for method, path, body in [("GET", f"/v1/chat-links/{LINK['id']}", None), ("PATCH", f"/v1/chat-links/{LINK['id']}", {"name": "taken"}), ("DELETE", f"/v1/chat-links/{LINK['id']}", None)]:
    r = patient(method, path, B["token"], B["ws"], body)
    check(f"IDOR {method} /v1/chat-links/{{A-link}} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = patient(method, path, AGENT["token"], A["ws"], body)
    check(f"an agent cannot {method} a chat link", r.status_code == 403, r.status_code)
r = patient("GET", "/v1/chat-links", B["token"], A["ws"])
check("a non-member cannot list a workspace's chat links", r.status_code == 403, r.status_code)

# the public redirect: always wa.me, always the workspace's own number, whatever the request adds
phone = "".join(ch for ch in data_sql(f"select display_phone_number from whatsapp_numbers where id = '{NA}'") if ch.isdigit())
for suffix in ("", "?url=https://evil.example", "?to=201000000000&text=x", "?v=q&l=en", "?next=//evil.example"):
    r = public(f"/c/{LINK['code']}{suffix}")
    loc = r.headers.get("Location", "")
    check(f"a chat link opens only wa.me with the workspace's number ({suffix or 'plain'})", r.status_code == 302 and loc.startswith(f"https://wa.me/{phone}?text=") and "evil" not in loc, f"{r.status_code} {loc[:120]}")
check("the redirect sets no cookie and isn't cached", "Set-Cookie" not in public(f"/c/{LINK['code']}").headers and "no-store" in r.headers.get("Cache-Control", ""), dict(r.headers))
check("a click stores no IP address", data_sql(f"select count(*) from channels_clicks where chat_link_id = '{LINK['id']}' and visitor ~ '^[0-9a-f]{{32}}$'") != "0"
      and data_sql("select count(*) from information_schema.columns where table_name = 'channels_clicks' and column_name ilike '%ip%'") == "0")
before = data_sql(f"select count(*) from channels_clicks where chat_link_id = '{LINK['id']}'")
public(f"/c/{LINK['code']}", {"User-Agent": "facebookexternalhit/1.1"})
requests.head(BASE + f"/c/{LINK['code']}", headers=BROWSER, allow_redirects=False, timeout=60)
check("previews and HEAD requests are not counted as clicks", data_sql(f"select count(*) from channels_clicks where chat_link_id = '{LINK['id']}'") == before)

# no enumeration: unknown, malformed and turned-off links all answer the same HTML page, never JSON
unknown = public("/c/zzzzzzzzzz", {"Accept": "application/json"})
check("an unknown chat link answers an HTML 404, not JSON", unknown.status_code == 404 and unknown.headers.get("Content-Type", "").startswith("text/html") and "default-src 'none'" in unknown.headers.get("Content-Security-Policy", ""), f"{unknown.status_code} {unknown.headers.get('Content-Type')}")
patient("PATCH", f"/v1/chat-links/{LINK['id']}", A["token"], A["ws"], {"active": False})
off = public(f"/c/{LINK['code']}")
check("a turned-off link answers exactly like an unknown one", off.status_code == 404 and off.text == unknown.text, f"{off.status_code}")
check("the 404 page names no workspace", "alice store" not in off.text.lower(), off.text[:120])
patient("PATCH", f"/v1/chat-links/{LINK['id']}", A["token"], A["ws"], {"active": True})
for path in ("/c/' or 1=1 --", "/c/..%2f..%2fv1%2fworkspace", "/r/zzzzzzzzzz" + "A" * 22, f"/r/{LINK['code']}" + "A" * 22, "/r/short", "/w/zzzzzzzzzzzzzzzz.js"):
    r = public(path)
    check(f"a forged public path leads nowhere ({path[:24]})", r.status_code == 404 and "Location" not in r.headers and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.headers.get('Location')}")

# the website button: only your own links; the script carries no secrets
r = patient("POST", "/v1/chat-links", B["token"], B["ws"], {"name": "B link", "message": {"ar": "x"}})
B_LINK = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = patient("PUT", "/v1/website-button", A["token"], A["ws"], {"chat_link_id": B_LINK})
check("the website button can't open another workspace's link", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("PUT", "/v1/website-button", AGENT["token"], A["ws"], {"chat_link_id": LINK["id"]})
check("an agent cannot change the website button", r.status_code == 403, r.status_code)
r = patient("PUT", "/v1/website-button", A["token"], A["ws"], {"chat_link_id": LINK["id"], "greeting": {"en": "</script><img src=x onerror=alert(1)>"}, "key": "forged-key", "workspace_id": B["ws"]})
script_url = (r.json()["data"].get("script_url") or "") if r.status_code == 200 else ""
check("an owner saves the website button, its key made by the server", r.status_code == 200 and "forged-key" not in script_url and script_url.endswith(".js"), f"{r.status_code} {r.text[:160]}")
if script_url:
    js = public("/w/" + script_url.rsplit("/w/", 1)[1])
    check("the button script is served cross-origin without cookies", js.status_code == 200 and js.headers.get("Cross-Origin-Resource-Policy") == "cross-origin" and "Set-Cookie" not in js.headers, dict(js.headers))
    check("the button script escapes the greeting and holds no ids", "</script>" not in js.text and A["ws"] not in js.text and LINK["id"] not in js.text, js.text[:200])
r = patient("DELETE", f"/v1/chat-links/{LINK['id']}", A["token"], A["ws"])
check("a link the website button uses can't be deleted", r.status_code == 409, f"{r.status_code} {r.text[:120]}")

# a conversation's source and a campaign's clicks: workspace-scoped
CONV = data_sql(f"select id from inbox_conversations where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
r = patient("GET", f"/v1/inbox/conversations/{CONV}/source", B["token"], B["ws"])
check("IDOR: another workspace cannot read where a conversation came from", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/campaigns/{CAMPAIGN}/clicks", B["token"], B["ws"])
check("IDOR: another workspace cannot read a campaign's clicks", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("GET", f"/v1/campaigns/{CAMPAIGN}/clicks", AGENT["token"], A["ws"])
check("an agent cannot read a campaign's clicks", r.status_code == 403, r.status_code)
r = patient("GET", f"/v1/campaigns/{CAMPAIGN}/clicks?cursor=forged", A["token"], A["ws"])
check("a forged clicks cursor is refused", r.status_code == 400, r.status_code)

# ---------------- confirmation power-ups (#188, #190–#194, #198): the call queue, holds, deposits, attempts
# its own outsider and its own agents: the per-user budgets of the people above are spent
import threading
PW_OUT = signup("powerups-outsider")
PW_A1, PW_A2, PW_MKT = member(A["ws"], "confirmation_agent"), member(A["ws"], "agent"), member(A["ws"], "marketer")
r = call("POST", "/v1/orders", A["token"], A["ws"], {"customer_phone": "01055500011", "items": [{"title": "power", "quantity": 1, "unit_price": 50000}], "address": {"raw": "12 street, Dokki, Giza"}}, {"Idempotency-Key": str(uuid.uuid4())})
check("an order for the power-up probes", r.status_code == 201, f"{r.status_code} {r.text[:160]}")
PW_ORDER = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
PW_CALL = data_sql(f"insert into confirmation_calls (id, workspace_id, order_id, status, reason, order_total, queued_at, due_at, attempts, created_at, updated_at) "
                   f"values (gen_random_uuid(), '{A['ws']}', '{PW_ORDER}', 'queued', 'no_reply', 50000, now(), now(), 0, now(), now()) "
                   f"on conflict (order_id) do update set status = 'queued', claimed_by = null returning id").splitlines()[0]

# IDOR: another workspace sees no call, no attempt, no deposit, no hold of A's
r = patient("GET", "/v1/calls?scope=all", PW_OUT["token"], PW_OUT["ws"])
check("the call queue lists only your own workspace's calls", r.status_code == 200 and PW_CALL not in r.text and PW_ORDER not in r.text, f"{r.status_code} {r.text[:120]}")
for method, path, body in [
    ("POST", f"/v1/calls/{PW_CALL}/claim", None), ("POST", f"/v1/calls/{PW_CALL}/release", None), ("POST", f"/v1/calls/{PW_CALL}/dial", None),
    ("POST", f"/v1/calls/{PW_CALL}/outcome", {"outcome": "confirmed"}), ("GET", f"/v1/orders/{PW_ORDER}/attempts", None),
    ("POST", f"/v1/orders/{PW_ORDER}/hold/release", None), ("GET", f"/v1/orders/{PW_ORDER}/deposit", None),
    ("POST", f"/v1/orders/{PW_ORDER}/deposit/waive", {"reason": "probe"}), ("GET", f"/v1/orders/{PW_ORDER}/deposit/proof", None),
]:
    r = patient(method, path, PW_OUT["token"], PW_OUT["ws"], body)
    check(f"IDOR {method} {path.replace(PW_CALL, '{call}').replace(PW_ORDER, '{order}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/orders/{PW_ORDER}/deposit", PW_OUT["token"], PW_OUT["ws"], {"method": "manual"}, {"Idempotency-Key": str(uuid.uuid4())})
check("IDOR POST /v1/orders/{order}/deposit from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/calls", PW_OUT["token"], A["ws"])
check("the call queue of a workspace you are not in is refused", r.status_code == 403, r.status_code)

# permission escalation: who works the queue, who releases holds and waives deposits
r = patient("GET", "/v1/calls", PW_MKT["token"], A["ws"])
check("a marketer cannot work the call queue", r.status_code == 403, r.status_code)
r = patient("POST", f"/v1/orders/{PW_ORDER}/hold/release", PW_A2["token"], A["ws"])
check("an agent cannot release a held order", r.status_code == 403, r.status_code)
r = patient("POST", f"/v1/orders/{PW_ORDER}/deposit/waive", PW_A2["token"], A["ws"], {"reason": "probe"})
check("an agent cannot waive a deposit", r.status_code == 403, r.status_code)
r = patient("PUT", "/v1/confirmation/settings", PW_A2["token"], A["ws"], {"risk_actions": {"hold_at": 1}})
check("an agent cannot change the risk actions", r.status_code == 403, r.status_code)
r = patient("PUT", "/v1/confirmation/settings", A["token"], A["ws"], {"risk_actions": {"hold_at": 1, "workspace_id": B["ws"]}, "calls": {"team_id": str(uuid.uuid4())}})
check("forged keys and a team from nowhere are refused in the settings", r.status_code == 422, f"{r.status_code} {r.text[:120]}")

# the lock: two agents race for the same call, exactly one wins; the loser can't dial or record it
race = []
def grab(who):
    race.append(call("POST", f"/v1/calls/{PW_CALL}/claim", who["token"], A["ws"]).status_code)
threads = [threading.Thread(target=grab, args=(who,)) for who in (PW_A1, PW_A2)]
[t.start() for t in threads]
[t.join() for t in threads]
check("two agents racing for one call: exactly one gets it", sorted(race) == [200, 409], race)
holder = PW_A1 if data_sql(f"select claimed_by from confirmation_calls where id = '{PW_CALL}'") == PW_A1["id"] else PW_A2
other = PW_A2 if holder is PW_A1 else PW_A1
r = patient("POST", f"/v1/calls/{PW_CALL}/dial", other["token"], A["ws"])
check("only the agent holding a call gets the number", r.status_code == 409 and "tel:" not in r.text, f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/calls/{PW_CALL}/outcome", other["token"], A["ws"], {"outcome": "cancelled"})
check("only the agent holding a call records its result", r.status_code == 409, f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/calls/{PW_CALL}/outcome", holder["token"], A["ws"], {"outcome": "call_back", "callback_at": "2020-01-01T00:00:00Z", "claimed_by": other["id"], "status": "done"})
check("a call-back in the past (and forged fields) is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/calls/{PW_CALL}/dial", holder["token"], A["ws"])
check("the holder dials with a tel: link and nothing else", r.status_code == 200 and r.json().get("data", {}).get("tel", "").startswith("tel:+20"), f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/calls/not-a-uuid/claim", holder["token"], A["ws"])
check("a malformed call id is a 404", r.status_code == 404, r.status_code)

# deposits: the proof must be an image by its bytes; the fake gateway refuses forged tokens and signatures
r = call("POST", f"/v1/orders/{PW_ORDER}/deposit", PW_A1["token"], A["ws"], {"method": "manual", "mode": "percent", "value": 500, "status": "paid"}, {"Idempotency-Key": str(uuid.uuid4())})
check("a deposit share over 100% is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/orders/{PW_ORDER}/deposit", PW_A1["token"], A["ws"], {"method": "manual", "mode": "fixed", "value": 10000, "status": "paid", "amount": 1}, {"Idempotency-Key": str(uuid.uuid4())})
check("an agent asks for a deposit; forged status and amount are ignored", r.status_code == 201 and r.json()["data"]["status"] == "requested" and r.json()["data"]["amount"]["amount"] == 10000, f"{r.status_code} {r.text[:160]}")
h = {"Authorization": f"Bearer {PW_A1['token']}", "X-Workspace-Id": A["ws"], "Accept": "application/json"}
r = requests.post(BASE + f"/v1/orders/{PW_ORDER}/deposit/received", headers=h, data={"via": "instapay"}, files={"proof": ("proof.png", b"<?php system($_GET[1]); ?>", "image/png")}, timeout=60)
check("a deposit proof that isn't an image is refused, whatever its name and type say", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = requests.post(BASE + f"/v1/orders/{PW_ORDER}/deposit/received", headers=h, data={"via": "bitcoin"}, files={"proof": ("p.svg", b"<svg onload=alert(1)>", "image/svg+xml")}, timeout=60)
check("an SVG proof and an unknown payment route are refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = requests.get(BASE + "/v1/pay/fake/" + "A" * 40, timeout=60)
check("a forged payment link token leads nowhere", r.status_code == 404, r.status_code)
r = requests.post(BASE + "/webhooks/payments/fake", data=json.dumps({"deposit_id": str(uuid.uuid4()), "status": "paid"}), headers={"Content-Type": "application/json", "X-Fake-Signature": "0" * 64}, timeout=60)
check("a deposit webhook with a forged signature is refused", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = requests.post(BASE + "/webhooks/payments/paymob", data="{}", headers={"Content-Type": "application/json"}, timeout=60)
check("an unknown payment gateway is a 404", r.status_code == 404, r.status_code)

# ---------------- automations (WP21): owners, admins and marketers manage; supervisors view; workspace-scoped
KW = {"trigger": {"type": "keyword", "keywords": ["probe"]}, "steps": [{"id": "a", "type": "send_text", "text": {"en": "hi"}}]}
r = call("POST", "/v1/automations", A["token"], A["ws"], {"name": "Probe", "definition": KW, "workspace_id": B["ws"], "status": "active", "published_version_id": str(uuid.uuid4()), "created_by": B["id"]})
AUTO = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || status || '/' || coalesce(published_version_id::text, '-') || '/' || created_by from automations_automations where id = '{AUTO}'")
check("creating an automation ignores forged workspace, status, version and author", r.status_code == 201 and row == f"{A['ws']}/draft/-/{A['id']}", f"{r.status_code} {row} {r.text[:120]}")
r = call("GET", "/v1/automations?cursor=forged", A["token"], A["ws"])
check("a forged automations cursor is refused", r.status_code == 400, r.status_code)
r = call("POST", "/v1/automations", A["token"], A["ws"], {"name": "Big", "definition": {"steps": [{"id": f"s{i}", "type": "wait", "minutes": 1} for i in range(60)]}})
check("an automation over the step limit is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/automations", A["token"], A["ws"], {"name": "Loop", "definition": {"trigger": {"type": "message_received"}, "steps": [{"id": "a", "type": "wait", "minutes": 1, "next": "b"}, {"id": "b", "type": "wait", "minutes": 1, "next": "a"}]}})
LOOP = r.json()["data"]["id"] if r.status_code == 201 else AUTO
r = call("POST", f"/v1/automations/{LOOP}/publish", A["token"], A["ws"])
check("a looping automation can't be published", r.status_code == 422 and r.json().get("code") == "definition-invalid", f"{r.status_code} {r.text[:120]}")
for url in ["http://127.0.0.1/", "https://169.254.169.254/latest/meta-data/", "https://localhost:8080/", "file:///etc/passwd"]:
    r = call("PATCH", f"/v1/automations/{LOOP}", A["token"], A["ws"], {"definition": {"trigger": {"type": "message_received"}, "steps": [{"id": "h", "type": "webhook", "url": url}]}})
    if r.status_code == 200:
        r = call("POST", f"/v1/automations/{LOOP}/publish", A["token"], A["ws"])
    check(f"a webhook step to {url} is refused (SSRF)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/automations", PW_MKT["token"], A["ws"], {"name": "Mkt", "definition": {"trigger": {"type": "message_received"}, "steps": [{"id": "f", "type": "set_field", "key": "probe_field", "value": "x"}]}})
MKT_AUTO = r.json()["data"]["id"] if r.status_code == 201 else AUTO
r = call("POST", f"/v1/automations/{MKT_AUTO}/publish", PW_MKT["token"], A["ws"])
check("a marketer can't publish a step beyond their own permissions (editing customers)", r.status_code == 403 and r.json().get("code") == "missing-permission", f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/automations/{AUTO}/test", A["token"], A["ws"], {"contact_id": str(uuid.uuid4())})
check("a test run needs a customer of this workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/automations/recipes/..%2F..%2Fetc/install", A["token"], A["ws"])
check("a recipe key is only a key", r.status_code == 404, r.status_code)
for method, path, body in [
    ("GET", "/v1/automations", None),
    ("POST", "/v1/automations", {"name": "x"}),
    ("GET", "/v1/automations/recipes", None),
    ("POST", "/v1/automations/recipes/welcome/install", {}),
    ("GET", f"/v1/automations/{AUTO}", None),
    ("PATCH", f"/v1/automations/{AUTO}", {"name": "agent"}),
    ("POST", f"/v1/automations/{AUTO}/publish", None),
    ("POST", f"/v1/automations/{AUTO}/pause", None),
    ("POST", f"/v1/automations/{AUTO}/resume", None),
    ("GET", f"/v1/automations/{AUTO}/versions", None),
    ("POST", f"/v1/automations/{AUTO}/versions/1/restore", None),
    ("POST", f"/v1/automations/{AUTO}/test", {"contact_id": str(uuid.uuid4())}),
    ("GET", f"/v1/automations/{AUTO}/runs", None),
    ("GET", f"/v1/automations/{AUTO}/runs/{uuid.uuid4()}", None),
    ("GET", f"/v1/automations/{AUTO}/stats", None),
    ("DELETE", f"/v1/automations/{AUTO}", None),
]:
    r = call(method, path, AGENT["token"], A["ws"], body)
    check(f"an agent cannot {method} {path.replace(AUTO, '{id}')}", r.status_code == 403, r.status_code)
    if method != "GET":
        r = call(method, path, SUP["token"], A["ws"], body)
        check(f"a supervisor cannot {method} {path.replace(AUTO, '{id}')}", r.status_code == 403, r.status_code)
    if AUTO in path:
        r = patient(method, path, OUT["token"], OUT["ws"], body)
        check(f"IDOR {method} {path.replace(AUTO, '{A-automation}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("GET", f"/v1/automations/{AUTO}", B["token"], A["ws"])
check("a non-member cannot read a workspace's automation", r.status_code == 403, r.status_code)
r = call("GET", f"/v1/automations/{AUTO}/runs", SUP["token"], A["ws"])
check("a supervisor sees an automation's runs", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
# review 2026-12-22: someone who may build automations but not see customers reads their names masked
r = call("POST", "/v1/workspace/roles", A["token"], A["ws"], {"name": f"auto-builder-{uuid.uuid4().hex[:4]}", "permissions": ["automations.automations.view", "automations.automations.manage"]})
AUTO_ROLE = r.json()["data"]["id"] if r.status_code == 201 else None
if AUTO_ROLE:
    AUTO_BUILDER = member(A["ws"], "custom", AUTO_ROLE)
    r = call("GET", f"/v1/automations/{AUTO}/runs", AUTO_BUILDER["token"], A["ws"])
    _names = [((x.get("contact") or {}).get("name")) for x in (r.json().get("data") or [])] if r.status_code == 200 else []
    check("run history masks customers' names without contacts.contacts.view", r.status_code == 200 and all(n is None or n.endswith("•••") for n in _names), f"{r.status_code} {_names[:3]}")
    r = call("GET", f"/v1/automations/{AUTO}/runs", AUTO_BUILDER["token"], OUT["ws"])
    check("a custom-role member cannot read another workspace's runs", r.status_code in (403, 404), r.status_code)
    r = call("POST", f"/v1/automations/{AUTO}/test", AUTO_BUILDER["token"], A["ws"], {"contact_id": str(uuid.uuid4()), "reveal_names": True})
    check("a forged reveal flag on a test run is ignored (unknown customer: 404, nothing revealed)", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
else:
    check("a custom role for automations can be made", False, f"{r.status_code} {r.text[:120]}")

# ---------------- CRM depth (WP27, the `crm` flag): segments, pipeline, tasks, duplicates and merge
# Agents work their own deals and tasks; segments are the marketers'; merging is the supervisors'; another workspace
# sees none of it. Its own outsider: OUT's budget was spent above.
CRM_OUT = signup("crm-outsider")
idem = lambda: {"Idempotency-Key": str(uuid.uuid4())}
r = call("POST", "/v1/crm/segments", A["token"], A["ws"], headers=idem(), body={"name": f"Probe {uuid.uuid4().hex[:6]}", "workspace_id": CRM_OUT["ws"], "last_count": 999, "created_by": B["id"],
         "definition": {"match": "all", "rules": [{"field": "name", "op": "contains", "value": "x'); drop table contacts_contacts; --"}]}})
SEG = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || coalesce(created_by::text, '-') from contacts_segments where id = '{SEG}'")
check("creating a segment ignores forged workspace and author, and binds its values", r.status_code == 201 and row == f"{A['ws']}/{A['id']}" and data_sql("select to_regclass('contacts_contacts') is not null") == "t", f"{r.status_code} {row} {r.text[:160]}")
for bad in [{"field": "phone) or (1=1", "op": "eq", "value": 1}, {"field": "orders.count", "op": "> 0 or 1=1 --", "value": 1}, {"field": "attribute.x\"; drop", "op": "eq", "value": 1}, {"field": "orders.governorate", "op": "in", "value": ["C') or ('1'='1"]}]:
    r = call("POST", "/v1/crm/segments/preview", A["token"], A["ws"], {"definition": {"match": "all", "rules": [bad]}})
    check(f"a segment field or operator outside the allow-list is refused ({bad['field'][:20]})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/crm/segments/preview", A["token"], A["ws"], {"definition": {"match": "all", "rules": [{"field": "tag", "op": "has", "value": str(uuid.uuid4())}]}})
check("a segment naming another workspace's tag is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/campaigns", A["token"], A["ws"], {"name": "Seg", "number_id": NA, "template": {"name": "x", "language": "ar"}, "segment_id": data_sql(f"select id from contacts_segments where workspace_id <> '{A['ws']}' limit 1") or str(uuid.uuid4())})
check("a campaign can't use another workspace's segment", r.status_code in (404, 422), f"{r.status_code} {r.text[:120]}")

r = call("POST", "/v1/crm/deals", A["token"], A["ws"], headers=idem(), body={"contact_id": CONTACT, "title": "Probe deal", "workspace_id": CRM_OUT["ws"], "status": "won", "created_by": B["id"]})
DEAL = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || status || '/' || coalesce(created_by::text, '-') from contacts_deals where id = '{DEAL}'")
check("creating a deal ignores forged workspace, status and author", r.status_code == 201 and row == f"{A['ws']}/open/{A['id']}", f"{r.status_code} {row} {r.text[:160]}")
r = call("POST", "/v1/crm/deals", A["token"], A["ws"], headers=idem(), body={"contact_id": CONTACT, "title": "x", "owner_id": CRM_OUT["id"]})
check("a deal can't be given to someone outside the workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/crm/tasks", A["token"], A["ws"], headers=idem(), body={"title": "Probe task", "due_at": "2030-01-01T10:00:00Z", "contact_id": CONTACT, "workspace_id": CRM_OUT["ws"], "status": "done", "reminded_at": "2020-01-01T00:00:00Z"})
TASK = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || status || '/' || coalesce(reminded_at::text, '-') from contacts_tasks where id = '{TASK}'")
check("creating a task ignores forged workspace, status and reminder", r.status_code == 201 and row == f"{A['ws']}/open/-", f"{r.status_code} {row} {r.text[:160]}")
r = call("POST", "/v1/crm/tasks", AGENT["token"], A["ws"], headers=idem(), body={"title": "x", "due_at": "2030-01-01T10:00:00Z", "owner_id": A["id"]})
check("an agent can't give a task to someone else", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/crm/tasks/{TASK}", AGENT["token"], A["ws"], {"status": "done"})
check("an agent can't complete someone else's task", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/contacts/{CONTACT}/merge", A["token"], A["ws"], headers=idem(), body={"source_id": data_sql(f"select id from contacts_contacts where workspace_id = '{CRM_OUT['ws']}' limit 1") or str(uuid.uuid4())})
check("a customer can't be merged with another workspace's", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/crm/deals?cursor=forged", A["token"], A["ws"])
check("a forged deals cursor is refused", r.status_code == 400, r.status_code)

PAIR, MERGE = str(uuid.uuid4()), str(uuid.uuid4())
for method, path, body, agent_ok, marketer_ok in [
    ("GET", "/v1/crm/segments", None, False, True),
    ("POST", "/v1/crm/segments/preview", {"definition": {"match": "all", "rules": []}}, False, True),
    ("GET", f"/v1/crm/segments/{SEG}", None, False, True),
    ("PATCH", f"/v1/crm/segments/{SEG}", {"name": "agent"}, False, True),
    ("GET", f"/v1/crm/segments/{SEG}/contacts", None, False, True),
    ("DELETE", f"/v1/crm/segments/{uuid.uuid4()}", None, False, None),
    ("PUT", "/v1/crm/pipeline/stages", {"stages": [{"name": "x", "kind": "open"}]}, False, False),
    ("PUT", "/v1/crm/pipeline/lost-reasons", {"reasons": []}, False, False),
    ("GET", f"/v1/crm/deals/{DEAL}", None, True, True),
    ("PATCH", f"/v1/crm/deals/{DEAL}", {"title": "x"}, True, False),
    ("GET", f"/v1/crm/tasks/{TASK}", None, True, False),
    ("GET", "/v1/crm/duplicates", None, False, False),
    ("POST", "/v1/crm/duplicates/scan", None, False, False),
    ("POST", f"/v1/crm/duplicates/{PAIR}/dismiss", None, False, False),
    ("GET", "/v1/crm/merges", None, False, False),
    ("POST", f"/v1/crm/merges/{MERGE}/undo", None, False, False),
    ("GET", f"/v1/contacts/{CONTACT}/duplicates", None, False, False),
    ("POST", f"/v1/inbox/conversations/{CONV}/merge", {"conversation_id": str(uuid.uuid4())}, False, False),
]:
    hdr = idem() if path.endswith("/merge") else None
    if agent_ok is False:
        r = call(method, path, AGENT["token"], A["ws"], body, headers=hdr)
        check(f"an agent cannot {method} {path.split('/v1/')[1][:40]}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
    if marketer_ok is False:
        r = call(method, path, PW_MKT["token"], A["ws"], body, headers=hdr)
        check(f"a marketer cannot {method} {path.split('/v1/')[1][:40]}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
    if any(x in path for x in (SEG, DEAL, TASK, CONTACT, CONV)):
        r = patient(method, path, CRM_OUT["token"], CRM_OUT["ws"], body, idem() if hdr else None)
        check(f"IDOR {method} {path.split('/v1/')[1][:40]} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/crm/segments", B["token"], A["ws"])
check("a non-member cannot read a workspace's segments", r.status_code == 403, r.status_code)

# ---------------- team supervision (WP27, the `supervision` flag): live view, take-over, coaching, quality, targets, activity
SUP = member(A["ws"], "supervisor")
SUPV_OUT = signup("team-outsider")
r = call("POST", f"/v1/team/supervision/agents/{AGENT['id']}/notes", SUP["token"], A["ws"], headers=idem(),
         body={"body": "Probe note", "author_id": A["id"], "workspace_id": SUPV_OUT["ws"], "agent_id": SUP["id"]})
NOTE = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || author_id || '/' || agent_id from team_coaching_notes where id = '{NOTE}'")
check("a coaching note ignores forged workspace, author and agent", r.status_code == 201 and row == f"{A['ws']}/{SUP['id']}/{AGENT['id']}", f"{r.status_code} {row} {r.text[:160]}")
r = call("POST", f"/v1/team/supervision/agents/{SUPV_OUT['id']}/notes", SUP["token"], A["ws"], headers=idem(), body={"body": "x"})
check("a coaching note can't be about someone outside the workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/team/quality/checklists", A["token"], A["ws"], {"name": "Probe", "items": [{"key": "greeting", "label": "Greets", "weight": 1}], "workspace_id": SUPV_OUT["ws"]})
CHECKLIST = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("POST", "/v1/team/quality/reviews", SUP["token"], A["ws"], headers=idem(),
         body={"checklist_id": CHECKLIST, "agent_id": AGENT["id"], "answers": {"greeting": False}, "score": 100, "reviewer_id": A["id"], "workspace_id": SUPV_OUT["ws"]})
row = data_sql(f"select workspace_id || '/' || score || '/' || reviewer_id from team_quality_reviews where id = '{r.json()['data']['id'] if r.status_code == 201 else uuid.uuid4()}'")
check("a quality review computes its score and ignores forged reviewer and workspace", r.status_code == 201 and row == f"{A['ws']}/0/{SUP['id']}", f"{r.status_code} {row} {r.text[:160]}")
r = call("POST", "/v1/team/quality/reviews", SUP["token"], A["ws"], headers=idem(), body={"checklist_id": CHECKLIST, "agent_id": SUP["id"], "answers": {"greeting": True}})
check("a supervisor can't review themselves", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/team/supervision/conversations/{CONV}/reassign", SUP["token"], A["ws"], {"assignee_id": SUPV_OUT["id"]})
check("a conversation can't be reassigned to someone outside the workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PUT", f"/v1/team/targets/{AGENT['id']}/2030-01", A["token"], A["ws"], {"confirmed_orders": 5, "commission_rate_bp": 100000})
check("a commission rate over 100% is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("PUT", f"/v1/team/targets/{SUPV_OUT['id']}/2030-01", A["token"], A["ws"], {"confirmed_orders": 5})
check("a target can't be set for someone outside the workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
# commission visibility (owner decision 2026-12-18): everyone's rows only with team.commission.view_all (owners, admins,
# supervisors); read-only (team.targets.view without it) sees only their own row, whatever the query asks for
r = call("PUT", f"/v1/team/targets/{AGENT['id']}/2030-01", A["token"], A["ws"], {"confirmed_orders": 5, "commission_per_delivered": 1000})
check("an owner sets an agent's target and commission", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
TGT_RO = member(A["ws"], "read_only")
r = call("GET", f"/v1/team/targets?month=2030-01&user_id={AGENT['id']}&scope=all", TGT_RO["token"], A["ws"])
rows = r.json().get("data", []) if r.status_code == 200 else None
check("read-only sees only their own targets and commission, not the agents'",
      rows is not None and all(x["user_id"] == TGT_RO["id"] for x in rows) and r.json().get("meta", {}).get("scope") == "own", f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/team/targets?month=2030-01", SUP["token"], A["ws"])
check("a supervisor sees every agent's targets and commission",
      r.status_code == 200 and any(x["user_id"] == AGENT["id"] for x in r.json()["data"]) and r.json()["meta"]["scope"] == "all", f"{r.status_code} {r.text[:160]}")
r = call("POST", "/v1/workspace/roles", A["token"], A["ws"], {"name": f"target-setter-{uuid.uuid4().hex[:4]}", "permissions": ["team.targets.manage"]})
TGT_SETTER = member(A["ws"], "custom", r.json()["data"]["id"]) if r.status_code == 201 else None
r = call("PUT", f"/v1/team/targets/{AGENT['id']}/2030-01", TGT_SETTER["token"] if TGT_SETTER else A["token"], A["ws"], {"confirmed_orders": 6})
d = r.json().get("data", {}) if r.status_code == 200 else {}
check("setting an agent's target without team.commission.view_all answers no results or commission amount",
      TGT_SETTER is not None and r.status_code == 200 and d.get("results") is None and d.get("progress") is None and d.get("commission", {}).get("amount") is None
      and d.get("targets", {}).get("confirmed_orders") == 6, f"{r.status_code} {r.text[:160]}")
r = call("GET", "/v1/team/me/targets?month=2030-01", AGENT["token"], A["ws"])
check("an agent reads only their own target", r.status_code == 200 and r.json()["data"]["user_id"] == AGENT["id"], f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/team/targets?month=2030-01", SUPV_OUT["token"], SUPV_OUT["ws"])
check("another workspace sees none of these targets", r.status_code in (200, 403, 404) and AGENT["id"] not in r.text, f"{r.status_code} {r.text[:120]}")
for method, path, body, agent_ok, sup_ok, marketer_ok in [
    ("GET", "/v1/team/supervision/live", None, False, True, False),
    ("POST", f"/v1/team/supervision/conversations/{CONV}/take-over", None, False, None, False),
    ("POST", f"/v1/team/supervision/conversations/{CONV}/reassign", {"assignee_id": None}, False, None, False),
    ("GET", f"/v1/team/supervision/agents/{AGENT['id']}/notes", None, False, True, False),
    ("POST", f"/v1/team/supervision/agents/{AGENT['id']}/notes", {"body": "x"}, False, None, False),
    ("DELETE", f"/v1/team/supervision/notes/{NOTE}", None, False, None, False),
    ("GET", "/v1/team/activity", None, False, True, False),
    ("GET", "/v1/team/quality/checklists", None, False, True, False),
    ("POST", "/v1/team/quality/checklists", {"name": "x", "items": [{"key": "a", "label": "A"}]}, False, None, False),
    ("PUT", f"/v1/team/quality/checklists/{CHECKLIST}", {"name": "x", "items": [{"key": "a", "label": "A"}]}, False, None, False),
    ("GET", "/v1/team/quality/reviews", None, False, True, False),
    ("POST", "/v1/team/quality/reviews", {"checklist_id": CHECKLIST, "agent_id": SUP["id"], "answers": {"greeting": True}}, False, None, False),
    ("GET", "/v1/team/quality/scores", None, False, True, False),
    ("GET", "/v1/team/targets", None, False, True, False),
    ("PUT", f"/v1/team/targets/{AGENT['id']}/2030-01", {"confirmed_orders": 1}, False, False, False),
]:
    hdr = idem() if (method == "POST" and ("/notes" in path or path.endswith("/reviews"))) else None
    for who, ok, label in ((AGENT, agent_ok, "an agent"), (SUP, sup_ok, "a supervisor"), (PW_MKT, marketer_ok, "a marketer")):
        if ok is False:
            r = call(method, path, who["token"], A["ws"], body, headers=hdr)
            check(f"{label} cannot {method} {path.split('/v1/')[1][:44]}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
    if any(x in path for x in (NOTE, CHECKLIST, CONV)):
        r = patient(method, path, SUPV_OUT["token"], SUPV_OUT["ws"], body, idem() if hdr else None)
        check(f"IDOR {method} {path.split('/v1/')[1][:44]} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/team/me/coaching-notes", AGENT["token"], A["ws"])
check("an agent reads only their own coaching notes", r.status_code == 200 and all(n["agent_id"] == AGENT["id"] for n in r.json()["data"]), f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/team/me/coaching-notes", PW_MKT["token"], A["ws"])
check("a marketer (doesn't answer customers) has no coaching notes page", r.status_code == 403, r.status_code)
r = call("GET", "/v1/team/supervision/live", B["token"], A["ws"])
check("a non-member cannot see a workspace's live view", r.status_code == 403, r.status_code)

# ---------------- couriers (WP20: #195–#197, #202–#204): accounts, handoff, labels, settlements, scorecard, returns
import datetime
import hmac
CP_OUT = signup("couriers-outsider")
CP_AG, CP_SUP, CP_RO = member(A["ws"], "agent"), member(A["ws"], "supervisor"), member(A["ws"], "read_only")
idem = lambda: {"Idempotency-Key": str(uuid.uuid4())}
r = call("POST", "/v1/couriers/accounts", A["token"], A["ws"], {"provider": "fake", "credentials": {"api_key": "probe-key-123"}, "workspace_id": B["ws"], "status": "disconnected", "webhook_secret": "mine"}, idem())
CP_ACC = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
CP_SECRET = r.json()["data"].get("webhook_secret", "") if r.status_code == 201 else ""
row = data_sql(f"select workspace_id || '/' || status || '/' || (credentials like '%probe-key-123%')::text || '/' || (webhook_secret like '%mine%')::text from couriers_accounts where id = '{CP_ACC}'")
check("connecting a courier ignores forged workspace, status and secret, and stores the credentials encrypted",
      r.status_code == 201 and row == f"{A['ws']}/active/false/false" and CP_SECRET not in ("", "mine") and "credentials" not in r.json()["data"], f"{r.status_code} {row} {r.text[:160]}")
r = call("GET", "/v1/couriers/accounts", A["token"], A["ws"])
check("listing courier accounts never shows credentials or the webhook secret", r.status_code == 200 and "probe-key-123" not in r.text and (not CP_SECRET or CP_SECRET not in r.text), f"{r.status_code} {r.text[:160]}")
r = call("POST", "/v1/couriers/accounts", A["token"], A["ws"], {"provider": "../fake", "credentials": {"api_key": "probe-key-123"}}, idem())
check("a courier key is only a key", r.status_code == 422, r.status_code)
r = call("POST", "/v1/couriers/accounts", CP_OUT["token"], CP_OUT["ws"], {"provider": "fake", "credentials": {"api_key": "outsider-key-1"}}, idem())
CP_OUT_ACC = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
CP_OUT_SECRET = r.json()["data"].get("webhook_secret", "") if r.status_code == 201 else ""

# a confirmed order and a delivered one in A
r = call("POST", "/v1/orders", A["token"], A["ws"], {"customer_phone": "01055500021", "items": [{"title": "courier", "quantity": 2, "unit_price": 30000}], "address": {"raw": "12 street, Dokki, Giza"}}, idem())
CP_ORDER = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
data_sql(f"update orders_orders set status = 'confirmed' where id = '{CP_ORDER}'")
r = call("POST", f"/v1/orders/{CP_ORDER}/shipment", A["token"], A["ws"], {"account_id": CP_OUT_ACC}, idem())
check("booking on another workspace's courier account is refused", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/orders/{CP_ORDER}/shipment", A["token"], A["ws"], {"account_id": CP_ACC, "provider": "fake", "tracking_number": "FORGED", "status": "delivered"}, idem())
CP_TRACK = r.json()["data"]["tracking_number"] if r.status_code == 201 else "none"
check("booking ignores a forged tracking number and status", r.status_code == 201 and CP_TRACK != "FORGED" and r.json()["data"].get("status") is None, f"{r.status_code} {r.text[:160]}")

# the account's tracking webhook: its own secret only, its own workspace only
body = json.dumps({"events": [{"id": "cp1", "tracking_number": CP_TRACK, "status": "DELIVERED", "at": "2026-12-15T10:00:00Z"}]})
sig = lambda s: "sha256=" + hmac.new(s.encode(), body.encode(), hashlib.sha256).hexdigest()
r = requests.post(BASE + f"/webhooks/couriers/fake/{CP_ACC}", data=body, headers={"Content-Type": "application/json", "X-Fake-Courier-Signature": "sha256=" + "0" * 64}, timeout=60)
check("a courier account webhook with a forged signature is refused", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = requests.post(BASE + f"/webhooks/couriers/fake/{uuid.uuid4()}", data=body, headers={"Content-Type": "application/json", "X-Fake-Courier-Signature": sig(CP_SECRET or "x")}, timeout=60)
check("a webhook for an unknown courier account is a 404", r.status_code == 404, r.status_code)
r = requests.post(BASE + f"/webhooks/couriers/fake/{CP_OUT_ACC}", data=body, headers={"Content-Type": "application/json", "X-Fake-Courier-Signature": sig(CP_OUT_SECRET or "x")}, timeout=60)
check("another workspace's courier account can't move this workspace's parcel", r.status_code == 200 and r.json().get("accepted") == 0 and r.json().get("unknown") == 1, f"{r.status_code} {r.text[:120]}")
r = requests.post(BASE + f"/webhooks/couriers/fake/{CP_ACC}", data=body, headers={"Content-Type": "application/json", "X-Fake-Courier-Signature": sig(CP_SECRET or "x")}, timeout=60)
check("the account's own signed webhook moves its parcel", r.status_code == 200 and r.json().get("accepted") == 1, f"{r.status_code} {r.text[:120]}")

# returns: photos are images by their bytes; requests and decisions stay in the workspace (the tracking above is queued:
# no worker runs here, so the order is marked delivered directly)
data_sql(f"update orders_orders set status = 'delivered' where id = '{CP_ORDER}'")
h = {"Authorization": f"Bearer {CP_AG['token']}", "X-Workspace-Id": A["ws"], "Accept": "application/json"}
r = requests.post(BASE + f"/v1/orders/{CP_ORDER}/returns", headers=h, data={"kind": "return", "reason_code": "damaged"}, files={"photos[]": ("p.png", b"<?php system($_GET[1]); ?>", "image/png")}, timeout=60)
check("a return photo that isn't an image is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/orders/{CP_ORDER}/returns", CP_AG["token"], A["ws"], {"kind": "return", "reason_code": "damaged", "status": "refunded", "refund_amount": 1, "workspace_id": B["ws"]})
CP_RET = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("an agent records a return; forged status, refund and workspace are ignored", r.status_code == 201 and r.json()["data"]["status"] == "requested" and r.json()["data"]["refund"] is None, f"{r.status_code} {r.text[:160]}")
r = call("POST", f"/v1/returns/{CP_RET}/resolve", A["token"], A["ws"], {"resolution": "refunded", "refund_amount": 1, "refund_method": "cash"})
check("a requested return can't jump to refunded", r.status_code == 409, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/couriers/settlements?cursor=forged", A["token"], A["ws"])
check("a forged settlements cursor is refused", r.status_code == 400, r.status_code)
csv = f"tracking_number,cod_collected\n{CP_TRACK},600.00\n=cmd|' /C calc'!A0,1\n"
r = requests.post(BASE + "/v1/couriers/settlements", headers={"Authorization": f"Bearer {A['token']}", "X-Workspace-Id": A["ws"], "Accept": "application/json"},
                  data={"account_id": CP_ACC}, files={"file": ("s.csv", csv.encode(), "text/csv")}, timeout=60)
CP_SET = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("a settlement sheet is imported and matched", r.status_code == 201 and r.json()["data"]["matched"] == 1, f"{r.status_code} {r.text[:160]}")
r = requests.post(BASE + "/v1/couriers/settlements", headers={"Authorization": f"Bearer {CP_OUT['token']}", "X-Workspace-Id": CP_OUT["ws"], "Accept": "application/json"},
                  data={"account_id": CP_ACC}, files={"file": ("s.csv", csv.encode(), "text/csv")}, timeout=60)
check("a settlement sheet can't be imported onto another workspace's account", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/couriers/handoffs", A["token"], A["ws"], {"order_ids": [CP_ORDER]}, idem())
CP_HAND = r.json()["data"]["id"] if r.status_code == 202 else str(uuid.uuid4())

# permission escalation and IDOR across every new endpoint
D = (datetime.date.today() + datetime.timedelta(days=2)).isoformat()
TODAY = (datetime.datetime.now(datetime.timezone.utc).date() - datetime.timedelta(days=1)).isoformat()
for method, path, body, agent_ok, sup_ok in [
    ("GET", "/v1/couriers/accounts", None, False, True),
    ("GET", "/v1/couriers/providers", None, False, False),
    ("POST", "/v1/couriers/accounts", {"provider": "fake", "credentials": {"api_key": "escalate-1"}}, False, False),
    ("PATCH", f"/v1/couriers/accounts/{CP_ACC}", {"label": "x", "rotate_webhook_secret": True}, False, False),
    ("DELETE", f"/v1/couriers/accounts/{CP_ACC}", None, False, False),
    ("POST", f"/v1/couriers/accounts/{CP_ACC}/settlements/sync", {"from": TODAY, "to": TODAY}, False, False),
    ("POST", "/v1/couriers/handoffs", {"order_ids": [CP_ORDER]}, False, False),
    ("GET", f"/v1/couriers/handoffs/{CP_HAND}", None, False, False),
    ("POST", "/v1/couriers/labels", {"order_ids": [CP_ORDER]}, False, False),
    ("GET", f"/v1/orders/{CP_ORDER}/shipment/label", None, False, False),
    ("POST", f"/v1/orders/{CP_ORDER}/shipment/reschedule", {"date": D}, False, False),
    ("POST", f"/v1/orders/{CP_ORDER}/shipment/address", None, False, False),
    ("GET", f"/v1/orders/{CP_ORDER}/courier-suggestion", None, True, True),
    ("GET", "/v1/couriers/scorecard", None, False, True),
    ("GET", "/v1/couriers/settlements", None, False, False),
    ("GET", f"/v1/couriers/settlements/{CP_SET}", None, False, False),
    ("GET", f"/v1/orders/{CP_ORDER}/returns", None, True, True),
    ("GET", "/v1/returns", None, True, True),
    ("GET", f"/v1/returns/{CP_RET}", None, True, True),
    ("GET", f"/v1/returns/{CP_RET}/photos/1", None, True, True),
    ("POST", f"/v1/returns/{CP_RET}/approve", {}, False, True),
    ("POST", f"/v1/returns/{CP_RET}/reject", {"note": "x"}, False, True),
    ("POST", f"/v1/returns/{CP_RET}/cancel", None, False, True),
    ("POST", f"/v1/returns/{CP_RET}/pickup", {}, False, True),
    ("POST", f"/v1/returns/{CP_RET}/receive", None, False, True),
    ("POST", f"/v1/returns/{CP_RET}/resolve", {"resolution": "closed"}, False, True),
]:
    shown = path.replace(CP_ACC, "{account}").replace(CP_ORDER, "{order}").replace(CP_RET, "{return}").replace(CP_SET, "{settlement}").replace(CP_HAND, "{handoff}")
    hdr = idem() if method == "POST" else None
    if not agent_ok:
        r = call(method, path, CP_AG["token"], A["ws"], body, hdr)
        check(f"an agent cannot {method} {shown}", r.status_code == 403, r.status_code)
    if not sup_ok and method != "GET":
        r = call(method, path, CP_SUP["token"], A["ws"], body, hdr)
        check(f"a supervisor cannot {method} {shown}", r.status_code == 403, r.status_code)
    if method != "GET":
        r = call(method, path, CP_RO["token"], A["ws"], body, hdr)
        check(f"a read-only member cannot {method} {shown}", r.status_code == 403, r.status_code)
    if any(x in path for x in (CP_ACC, CP_ORDER, CP_RET, CP_SET, CP_HAND)):
        r = patient(method, path, CP_OUT["token"], CP_OUT["ws"], body) if hdr is None else call(method, path, CP_OUT["token"], CP_OUT["ws"], body, hdr)
        check(f"IDOR {method} {shown} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
# the couriers to book with (code review): only for those who book, nothing about the accounts, never another workspace's
r = call("GET", "/v1/couriers/providers", A["token"], A["ws"])
check("the courier list shows keys and names only: no credentials, secrets or accounts",
      r.status_code == 200 and "probe-key-123" not in r.text and (not CP_SECRET or CP_SECRET not in r.text) and CP_ACC not in r.text
      and all(set(p) == {"key", "name", "enabled", "connected"} for p in r.json()["data"]), f"{r.status_code} {r.text[:160]}")
for who, tok in (("a supervisor", CP_SUP["token"]), ("a read-only member", CP_RO["token"])):
    r = call("GET", "/v1/couriers/providers", tok, A["ws"])
    check(f"{who} cannot list the couriers to book with", r.status_code == 403, r.status_code)
r = patient("GET", "/v1/couriers/providers", CP_OUT["token"], A["ws"])
check("another workspace's member cannot list this workspace's couriers with a forged X-Workspace-Id", r.status_code in (403, 404), f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/couriers/providers", CP_OUT["token"], CP_OUT["ws"])
check("the courier list shows only your own workspace's connections", r.status_code == 200 and CP_ACC not in r.text, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/couriers/labels", CP_OUT["token"], CP_OUT["ws"], {"order_ids": [CP_ORDER]})
check("another workspace can't print this workspace's labels", r.status_code in (400, 422) and CP_TRACK not in r.text, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/couriers/scorecard", CP_OUT["token"], CP_OUT["ws"])
check("the scorecard holds only your own workspace's shipments", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/returns", CP_OUT["token"], CP_OUT["ws"])
check("the returns queue holds only your own workspace's returns", r.status_code == 200 and CP_RET not in r.text, f"{r.status_code} {r.text[:120]}")

# ---------------- payments (WP20: #205, #215, #189, #191): gateway accounts, payment links, refunds
PY_OUT = signup("payments-outsider")
PY_AG, PY_SUP = member(A["ws"], "agent"), member(A["ws"], "supervisor")
r = call("POST", "/v1/payments/accounts", A["token"], A["ws"], {"provider": "fake", "credentials": {"api_key": "probe-pay-key"}, "workspace_id": B["ws"], "status": "disconnected"}, {"Idempotency-Key": str(uuid.uuid4())})
PY_ACC = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
PY_SECRET = r.json()["data"].get("webhook_secret", "") if r.status_code == 201 else ""
row = data_sql(f"select workspace_id || '/' || status || '/' || (credentials like '%probe-pay-key%')::text from payments_accounts where id = '{PY_ACC}'")
check("connecting a gateway ignores forged workspace and status, and stores the credentials encrypted", r.status_code == 201 and row == f"{A['ws']}/active/false" and PY_SECRET != "", f"{r.status_code} {row} {r.text[:160]}")
r = call("POST", "/v1/payments/accounts", PY_OUT["token"], PY_OUT["ws"], {"provider": "fake", "credentials": {"api_key": "outsider-pay-1"}}, {"Idempotency-Key": str(uuid.uuid4())})
PY_OUT_ACC = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
PY_OUT_SECRET = r.json()["data"].get("webhook_secret", "") if r.status_code == 201 else ""
r = call("POST", "/v1/orders", A["token"], A["ws"], {"customer_phone": "01055500031", "items": [{"title": "pay", "quantity": 1, "unit_price": 40000}], "address": {"raw": "12 street, Dokki, Giza"}}, {"Idempotency-Key": str(uuid.uuid4())})
PY_ORDER = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("POST", f"/v1/orders/{PY_ORDER}/payment-links", A["token"], A["ws"], {"purpose": "order", "account_id": PY_OUT_ACC}, {"Idempotency-Key": str(uuid.uuid4())})
check("a link on another workspace's gateway account is refused", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/orders/{PY_ORDER}/payment-links", PY_AG["token"], A["ws"], {"purpose": "order", "amount": 1, "discount": 39999, "status": "paid"}, {"Idempotency-Key": str(uuid.uuid4())})
PY_LINK = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("an agent makes a link; forged amount, discount and status are ignored", r.status_code == 201 and r.json()["data"]["status"] == "open" and r.json()["data"]["discount"] == 0 and r.json()["data"]["amount"] > 1, f"{r.status_code} {r.text[:160]}")
body = json.dumps({"id": "py1", "link_id": PY_LINK, "type": "paid", "transaction_id": "tx-probe"})
r = requests.post(BASE + f"/webhooks/payments/fake/{PY_ACC}", data=body, headers={"Content-Type": "application/json", "X-Fake-Signature": "0" * 64}, timeout=60)
check("a payment webhook with a forged signature is refused", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = requests.post(BASE + f"/webhooks/payments/fake/{uuid.uuid4()}", data=body, headers={"Content-Type": "application/json", "X-Fake-Signature": hmac.new((PY_SECRET or "x").encode(), body.encode(), hashlib.sha256).hexdigest()}, timeout=60)
check("a payment webhook for an unknown account is a 404", r.status_code == 404, r.status_code)
r = requests.post(BASE + f"/webhooks/payments/fake/{PY_OUT_ACC}", data=body, headers={"Content-Type": "application/json", "X-Fake-Signature": hmac.new((PY_OUT_SECRET or "x").encode(), body.encode(), hashlib.sha256).hexdigest()}, timeout=60)
st = data_sql(f"select status from payments_links where id = '{PY_LINK}'")
check("another workspace's gateway account can't pay this workspace's link", r.status_code == 200 and r.json().get("outcome") == "unknown" and st == "open", f"{r.status_code} {st} {r.text[:120]}")
r = requests.post(BASE + f"/webhooks/payments/fake/{PY_ACC}", data=body, headers={"Content-Type": "application/json", "X-Fake-Signature": hmac.new((PY_SECRET or "x").encode(), body.encode(), hashlib.sha256).hexdigest()}, timeout=60)
st = data_sql(f"select status from payments_links where id = '{PY_LINK}'")
check("a correctly signed payment without its amount and currency pays nothing", r.status_code == 200 and r.json().get("outcome") == "amount_mismatch" and st == "open", f"{r.status_code} {st} {r.text[:120]}")
r = requests.post(BASE + f"/webhooks/payments/paymob/{PY_ACC}", data="{}", headers={"Content-Type": "application/json"}, timeout=60)
check("a wrong gateway on a real account answers like an unknown account", r.status_code == 404 and "unknown-account" in r.text, f"{r.status_code} {r.text[:120]}")
r = requests.post(BASE + "/v1/pay/link/" + "A" * 40, data={"result": "paid"}, timeout=60)
check("a made-up fake payment page token pays nothing", r.status_code == 404, r.status_code)
for method, path, body, agent_ok, sup_ok in [
    ("GET", "/v1/payments/accounts", None, False, True),
    ("POST", "/v1/payments/accounts", {"provider": "fake", "credentials": {"api_key": "escalate-1"}}, False, False),
    ("PATCH", f"/v1/payments/accounts/{PY_ACC}", {"label": "x", "rotate_webhook_secret": True}, False, False),
    ("DELETE", f"/v1/payments/accounts/{PY_ACC}", None, False, False),
    ("GET", "/v1/payments/settings", None, False, True),
    ("PUT", "/v1/payments/settings", {"prepaid": {"enabled": True, "discount_type": "fixed", "discount_value": 100}}, False, False),
    ("GET", f"/v1/orders/{PY_ORDER}/payment-links", None, True, True),
    ("POST", f"/v1/orders/{PY_ORDER}/payment-links", {"purpose": "order"}, True, True),
    ("POST", f"/v1/payment-links/{PY_LINK}/send", None, True, True),
    ("POST", f"/v1/payment-links/{PY_LINK}/refund", {"amount": 1}, False, False),
    ("POST", f"/v1/payment-links/{PY_LINK}/cancel", None, True, True),
]:
    shown = path.replace(PY_ACC, "{account}").replace(PY_ORDER, "{order}").replace(PY_LINK, "{link}")
    hdr = {"Idempotency-Key": str(uuid.uuid4())} if method == "POST" else None
    if not agent_ok:
        r = call(method, path, PY_AG["token"], A["ws"], body, hdr)
        check(f"an agent cannot {method} {shown}", r.status_code == 403, r.status_code)
    if not sup_ok and method != "GET":
        r = call(method, path, PY_SUP["token"], A["ws"], body, hdr)
        check(f"a supervisor cannot {method} {shown}", r.status_code == 403, r.status_code)
    if any(x in path for x in (PY_ACC, PY_ORDER, PY_LINK)):
        r = call(method, path, PY_OUT["token"], PY_OUT["ws"], body, hdr) if hdr else patient(method, path, PY_OUT["token"], PY_OUT["ws"], body)
        check(f"IDOR {method} {shown} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
# ---------------- organisations, privacy and localisation (WP28: #290 #291 #293 #294 #296 #372 #373)
def ocall(method, path, token, org, body=None, headers=None):
    h = {"Accept": "application/json", "Authorization": f"Bearer {token}", "X-Organization-Id": org}
    h.update(headers or {})
    return requests.request(method, BASE + path, headers=h, json=body, timeout=60)


# branches (#291): agents read, managers change; another workspace's branch and team are out of reach
r = call("POST", "/v1/team/teams", A["token"], A["ws"], {"name": f"probe-{uuid.uuid4().hex[:4]}"})
TEAM_A = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("POST", "/v1/team/branches", A["token"], A["ws"], {"name": f"Giza {uuid.uuid4().hex[:4]}", "team_id": TEAM_A, "regions": ["GZ"], "workspace_id": B["ws"], "id": str(uuid.uuid4())})
BR = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id from team_branches where id = '{BR}'")
check("creating a branch ignores a forged workspace and id", r.status_code == 201 and row == A["ws"], f"{r.status_code} {row} {r.text[:120]}")
r = call("POST", "/v1/team/branches", A["token"], A["ws"], {"name": "Bad", "regions": ["' or 1=1 --"]})
check("a branch takes only known place codes", r.status_code == 422, r.status_code)
r = patient("POST", "/v1/team/teams", OUT["token"], OUT["ws"], {"name": f"out-{uuid.uuid4().hex[:4]}"})
TEAM_OUT = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("PATCH", f"/v1/team/branches/{BR}", A["token"], A["ws"], {"team_id": TEAM_OUT})
check("a branch can't point at another workspace's team", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
for method, body in [("PATCH", {"name": "mine"}), ("DELETE", None)]:
    r = patient(method, f"/v1/team/branches/{BR}", OUT["token"], OUT["ws"], body)
    check(f"IDOR {method} /v1/team/branches/{{A-branch}} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = call(method, f"/v1/team/branches/{BR}", AGENT["token"], A["ws"], body)
    check(f"an agent cannot {method} a branch", r.status_code == 403, r.status_code)
r = call("GET", "/v1/team/branches", AGENT["token"], A["ws"])
check("an agent sees the branches", r.status_code == 200, r.status_code)
r = call("GET", f"/v1/orders?branch_id={BR}", OUT["token"], OUT["ws"])
check("filtering orders by another workspace's branch finds nothing", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:120]}")

# data requests (#293): owners and admins, verified requesters, never another workspace's requests
r = call("POST", "/v1/compliance/requests", AGENT["token"], A["ws"], {"kind": "customer_erase", "phone": "01012345678", "verification": {"method": "whatsapp_chat"}}, IDEM())
check("an agent cannot ask to erase a customer", r.status_code == 403, r.status_code)
r = call("POST", "/v1/compliance/requests", A["token"], A["ws"], {"kind": "customer_erase", "phone": "01055501234", "verification": {"method": "whatsapp_chat"}}, IDEM())
check("an erase request from a number that never wrote needs another verification", r.status_code == 422 and r.json().get("code") == "requester-not-verified", f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/compliance/requests", A["token"], A["ws"], {"kind": "shop_redact", "phone": "01055501234", "verification": {"method": "in_person", "reference": "seen", "checked": {"last_message_at": "forged"}}}, IDEM())
check("a direct request can't be a store redaction or forge the check", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/compliance/requests", A["token"], A["ws"], {"kind": "data_request", "phone": "01055501234", "verification": {"method": "in_person", "reference": "ID seen at the shop"}, "status": "done", "origin": "shopify", "requested_by": B["id"]}, IDEM())
PR = r.json()["data"]["id"] if r.status_code in (200, 201) else str(uuid.uuid4())
row = data_sql(f"select origin || '/' || requested_by from compliance_requests where id = '{PR}'")
check("a direct request ignores forged origin, status and requester", r.status_code == 201 and row == f"direct/{A['id']}", f"{r.status_code} {row} {r.text[:120]}")
r = patient("GET", f"/v1/compliance/requests/{PR}/export", OUT["token"], OUT["ws"])
check("IDOR GET /v1/compliance/requests/{A-request}/export from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/compliance/requests", A["token"], A["ws"], {"kind": "data_request", "phone": "01055501234", "verification": {"method": "in_person", "reference": "x x x"}})
check("a direct request needs an Idempotency-Key", r.status_code == 400, r.status_code)

# retention (#294): owners and admins change it, within the limits; each workspace its own
r = call("PUT", "/v1/compliance/retention", AGENT["token"], A["ws"], {"conversations_days": 30})
check("an agent cannot change retention", r.status_code == 403, r.status_code)
r = call("PUT", "/v1/compliance/retention", A["token"], A["ws"], {"conversations_days": 1, "logs_days": -5})
check("retention below the minimum is refused", r.status_code == 422, r.status_code)
r = call("PUT", "/v1/compliance/retention", A["token"], A["ws"], {"logs_days": 365, "workspace_id": B["ws"], "last_run_at": "2020-01-01"})
row = data_sql(f"select coalesce(max(logs_days)::text, '-') || '/' || count(*) from compliance_retention where workspace_id = '{B['ws']}'")
check("retention ignores a forged workspace", r.status_code == 200 and row == "-/0", f"{r.status_code} {row}")

# Gulf settings (#296) and personal preferences (#290)
r = call("PATCH", "/v1/workspace/settings", AGENT["token"], A["ws"], {"country": "SA"})
check("an agent cannot change the workspace's country", r.status_code == 403, r.status_code)
r = call("PATCH", "/v1/workspace/settings", A["token"], A["ws"], {"country": "XX", "calendar": "<script>"})
check("unknown countries and calendars are refused", r.status_code == 422, r.status_code)
r = call("PATCH", "/v1/auth/me", A["token"], body={"last_workspace_id": B["ws"]})
check("cannot remember a workspace you are not in", r.status_code == 422, r.status_code)
r = call("PATCH", "/v1/auth/me", A["token"], body={"calendar": "hijri", "email": "x@evil.example", "is_admin": True})
check("preferences change only the preferences", r.status_code == 200 and r.json()["user"]["email"] == A["email"], f"{r.status_code} {r.text[:120]}")

# organization reports (#372), audit (#373) and moving a workspace between organizations (#373)
org_b = call("GET", "/v1/auth/me", B["token"]).json()["organizations"][0]["id"]
r = ocall("GET", "/v1/organization/reports/brands", B["token"], org_a)
check("cannot read another organization's report", r.status_code == 403, r.status_code)
r = ocall("GET", "/v1/organization/reports/brands", A["token"], org_a)
names = [x["name"] for x in r.json()["data"]["brands"]] if r.status_code == 200 else []
check("the organization report shows only the organization's brands", r.status_code == 200 and B["ws"] not in [x["workspace_id"] for x in r.json()["data"]["brands"]], f"{r.status_code} {names}")
org_member = signup("org-member")
sql(f"insert into workspaces_organization_members (id, organization_id, user_id, role, created_at, updated_at) values (gen_random_uuid(), '{org_a}', '{org_member['id']}', 'member', now(), now())")
r = ocall("GET", "/v1/organization/reports/brands", org_member["token"], org_a)
check("an organization member without report rights gets no report", r.status_code == 403, r.status_code)
r = ocall("GET", "/v1/organization/audit?action=' or 1=1 --", A["token"], org_a)
check("a forged audit action filter is refused", r.status_code == 422, r.status_code)
r = ocall("GET", f"/v1/organization/audit?workspace={B['ws']}", A["token"], org_a)
check("the organization log never shows another organization's events", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:120]}")
r = ocall("POST", f"/v1/organization/workspaces/{B['ws']}/transfer", A["token"], org_a, {"to_organization_id": org_a, "memberships": "keep"}, IDEM())
check("cannot move another organization's workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = ocall("POST", f"/v1/organization/workspaces/{A['ws']}/transfer", org_member["token"], org_a, {"to_organization_id": org_b, "memberships": "keep"}, IDEM())
check("an organization member cannot move a workspace", r.status_code == 403, r.status_code)
r = ocall("POST", f"/v1/organization/workspaces/{A['ws']}/transfer", A["token"], org_a, {"to_organization_id": org_b, "memberships": "keep", "status": "accepted"}, IDEM())
TR = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("asking to move a workspace stays pending whatever is sent", r.status_code == 201 and r.json()["data"]["status"] == "pending", f"{r.status_code} {r.text[:120]}")
r = ocall("POST", f"/v1/organization/transfers/{TR}/accept", A["token"], org_a)
check("the asking organization cannot accept its own transfer", r.status_code == 404, r.status_code)
r = ocall("POST", f"/v1/organization/transfers/{TR}/accept", OUT["token"], call("GET", "/v1/auth/me", OUT["token"]).json()["organizations"][0]["id"])
check("a third organization cannot accept a transfer", r.status_code == 404, r.status_code)
r = ocall("DELETE", f"/v1/organization/transfers/{TR}", A["token"], org_a)
check("the asking owner can cancel the transfer", r.status_code == 200 and r.json()["data"]["status"] == "cancelled", f"{r.status_code} {r.text[:120]}")
# ---------------- media (#94, #65, #66): private files, workspace-scoped, signed links, typed by their bytes
PNG = bytes.fromhex("89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d49444154789c63f8cfc0f01f0005000201a5f6e3a20000000049454e44ae426082")
MEDIA_OUT = signup("media-outsider")
MEDIA_RO = member(A["ws"], "read_only")


def media_upload(user, ws, name, content, ctype, data=None, key=True):
    h = {"Authorization": f"Bearer {user['token']}", "X-Workspace-Id": ws, "Accept": "application/json"}
    if key:
        h["Idempotency-Key"] = str(uuid.uuid4())
    for _ in range(3):
        r = requests.post(BASE + "/v1/media", headers=h, data=data or {}, files={"file": (name, content, ctype)}, timeout=60)
        if r.status_code != 429:
            return r
        wait_out(r)
    return r


r = media_upload(A, A["ws"], "menu.png", PNG, "image/png", {"workspace_id": MEDIA_OUT["ws"], "uploaded_by": MEDIA_OUT["id"], "status": "clean", "purpose": "deposit_proof"})
MEDIA = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || uploaded_by || '/' || purpose from media_files where id = '{MEDIA}'")
check("an upload ignores forged workspace, uploader and purpose", r.status_code == 201 and row == f"{A['ws']}/{A['id']}/message", f"{r.status_code} {row} {r.text[:120]}")
r = media_upload(A, A["ws"], "photo.png", b"<html><script>alert(document.cookie)</script></html>", "image/png")
check("an HTML page named and typed as a PNG is refused", r.status_code == 415, f"{r.status_code} {r.text[:120]}")
r = media_upload(A, A["ws"], "logo.svg", b"<svg xmlns='http://www.w3.org/2000/svg' onload='alert(1)'/>", "image/svg+xml", {"kind": "document"})
check("an SVG is refused even as a document", r.status_code == 415, f"{r.status_code} {r.text[:120]}")
r = media_upload(A, A["ws"], "a.png", PNG, "image/png", key=False)
check("an upload needs an idempotency key", r.status_code in (400, 422, 428), f"{r.status_code} {r.text[:120]}")
r = media_upload(MEDIA_RO, A["ws"], "a.png", PNG, "image/png")
check("a read-only member cannot upload", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = media_upload(B, A["ws"], "a.png", PNG, "image/png")
check("a non-member cannot upload into a workspace", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
for path in (f"/v1/media/{MEDIA}", f"/v1/media/{MEDIA}/url"):
    r = patient("GET", path, MEDIA_OUT["token"], MEDIA_OUT["ws"])
    check(f"IDOR GET {path.replace(MEDIA, '{A-file}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = patient("GET", path, B["token"], A["ws"])
    check(f"a non-member cannot GET {path.replace(MEDIA, '{file}')}", r.status_code == 403, r.status_code)
    r = patient("GET", path, AGENT["token"], A["ws"])
    check(f"a teammate cannot GET another person's unsent upload ({path.replace(MEDIA, '{file}')})", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/media/not-a-uuid", A["token"], A["ws"])
check("a malformed file id is a 404", r.status_code == 404, r.status_code)
for _ in range(10):  # the scan runs on the queue
    r = patient("GET", f"/v1/media/{MEDIA}/url", A["token"], A["ws"])
    if r.status_code != 409:
        break
    time.sleep(1)
if r.status_code == 200:
    url = r.json()["data"]["url"]
    path = "/" + url.split("/", 3)[3]
    got = requests.get(BASE + path, timeout=60)
    check("a signed link serves the bytes with nosniff and a sandboxing CSP", got.status_code == 200 and got.content == PNG
          and got.headers.get("X-Content-Type-Options") == "nosniff" and "sandbox" in got.headers.get("Content-Security-Policy", ""), f"{got.status_code} {dict(got.headers)}")
    bad = requests.get(BASE + path[:-1] + ("0" if path[-1] != "0" else "1"), timeout=60)
    check("a tampered link signature is refused", bad.status_code == 403, bad.status_code)
    other = requests.get(BASE + path.replace(A["ws"], MEDIA_OUT["ws"]), timeout=60)
    check("a signed link moved to another workspace is refused", other.status_code == 403, other.status_code)
    nosig = requests.get(BASE + path.split("?")[0], timeout=60)
    check("a file link without a signature is refused", nosig.status_code == 403, nosig.status_code)
else:
    check("a clean upload gets a signed link (the scan may be queued)", r.status_code == 409 and r.json().get("code") == "media-not-ready", f"{r.status_code} {r.text[:120]}")
r = media_upload(MEDIA_OUT, MEDIA_OUT["ws"], "theirs.png", PNG, "image/png")
THEIRS = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = call("POST", f"/v1/inbox/conversations/{CON}/messages", A["token"], A["ws"], {"type": "media", "media": {"file_id": THEIRS}}, {"Idempotency-Key": str(uuid.uuid4())})
check("another workspace's file can't be sent", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/inbox/conversations/{CON}/messages", A["token"], A["ws"], {"type": "reaction", "reaction": {"message_id": str(uuid.uuid4()), "emoji": "👍"}}, {"Idempotency-Key": str(uuid.uuid4())})
check("a reaction needs one of this customer's messages", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/inbox/conversations/{CON}/messages", A["token"], A["ws"], {"type": "cta_url", "body": "x", "cta": {"text": "Go", "url": "javascript:alert(1)"}}, {"Idempotency-Key": str(uuid.uuid4())})
check("a link button takes https links only", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/inbox/conversations/{CON}/messages", A["token"], A["ws"], {"type": "product", "product": {"product_id": str(uuid.uuid4())}}, {"Idempotency-Key": str(uuid.uuid4())})
check("a product card needs a product of this workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", f"/v1/inbox/conversations/{CON}/messages", MEDIA_RO["token"], A["ws"], {"type": "media", "media": {"file_id": MEDIA}}, {"Idempotency-Key": str(uuid.uuid4())})
check("a read-only member cannot send a file", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("PATCH", f"/v1/whatsapp/numbers/{NA}", A["token"], A["ws"], {"catalog_id": "1; drop table whatsapp_numbers"})
check("a catalogue id is digits only", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
# ---------------- selling in chat (WP23): the catalogue, carts, discounts, shipping rates, stock alerts, receipts
SELL_OUT = signup("selling-outsider")
SELL_RO = member(A["ws"], "read_only")
r = pcall("POST", "/v1/catalog/products", A["token"], A["ws"], {"title": "Probe mug", "price": 9900})
check("a built-in product needs an idempotency key", r.status_code in (400, 428), f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/catalog/products", A["token"], A["ws"], {"title": "Probe mug", "price": 9900, "stock": 0, "workspace_id": SELL_OUT["ws"], "source": "store", "store_id": str(uuid.uuid4())}, headers=IDEM())
check("a product refuses forged workspace, source and store", r.status_code == 422 and data_sql(f"select count(*) from commerce_products where workspace_id = '{SELL_OUT['ws']}'") == "0", f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/catalog/products", A["token"], A["ws"], {"title": "Probe mug", "price": 9900, "stock": 0, "image_url": "javascript:alert(1)"}, headers=IDEM())
check("a product image must be an https link", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/catalog/products", A["token"], A["ws"], {"title": "Probe mug", "price": 9900, "stock": 0, "media_id": THEIRS}, headers=IDEM())
check("a product can't take another workspace's image", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/catalog/products", A["token"], A["ws"], {"title": "Probe mug", "sku": "PROBE-1", "price": 9900, "stock": 0}, headers=IDEM())
PROD = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("an owner adds a built-in product, stamped with their workspace", r.status_code == 201
      and data_sql(f"select workspace_id || '/' || source || '/' || coalesce(store_id::text, '-') from commerce_products where id = '{PROD}'") == f"{A['ws']}/builtin/-", f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/catalog/collections", A["token"], A["ws"], {"name": "Probe gifts", "product_ids": [PROD]}, headers=IDEM())
COLL = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = pcall("POST", "/v1/selling/discounts", A["token"], A["ws"], {"code": "PROBE", "name": "Probe", "kind": "fixed", "value": 100, "used_count": -5}, headers=IDEM())
check("a discount refuses a forged use count", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/selling/discounts", A["token"], A["ws"], {"code": "PROBE", "name": "Probe", "kind": "percent", "value": 10}, headers=IDEM())
DISC = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = pcall("POST", "/v1/selling/shipping-rates", A["token"], A["ws"], {"governorate": "GZ", "base_fee": 5000}, headers=IDEM())
RATE = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
r = pcall("POST", f"/v1/inbox/conversations/{CON}/stock-alerts", A["token"], A["ws"], {"product_id": PROD}, headers=IDEM())
check("a back-in-stock alert needs the customer's request (consent)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/inbox/conversations/{CON}/stock-alerts", A["token"], A["ws"], {"product_id": PROD, "customer_asked": True, "consent_source": "customer_tap"}, headers=IDEM())
check("a back-in-stock alert refuses a forged consent source", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/inbox/conversations/{CON}/stock-alerts", A["token"], A["ws"], {"product_id": PROD, "customer_asked": True}, headers=IDEM())
ALERT = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("an agent-recorded alert keeps who recorded it", r.status_code == 201
      and data_sql(f"select consent_source || '/' || recorded_by from selling_stock_alerts where id = '{ALERT}'") == f"agent/{A['id']}", f"{r.status_code} {r.text[:120]}")
pcall("POST", f"/v1/catalog/products/{PROD}/stock", A["token"], A["ws"], {"set": 5}, headers=IDEM())
r = pcall("POST", f"/v1/inbox/conversations/{CON}/cart/items", A["token"], A["ws"], {"product_id": PROD, "quantity": 1, "unit_price": 1}, headers=IDEM())
check("a cart line refuses a forged price", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/inbox/conversations/{CON}/cart/items", A["token"], A["ws"], {"product_id": PROD, "quantity": 2}, headers=IDEM())
check("an owner fills a conversation's cart at the catalogue's price", r.status_code == 200 and r.json()["data"]["subtotal"] == 19800, f"{r.status_code} {r.text[:160]}")
# the order form in a chat (#112): prices are the server's, one form is one order, pictures by product id only
FORM = f"/v1/inbox/conversations/{CON}/order-form"
LINE = {"items": [{"product_id": PROD, "quantity": 1}], "shipping": 0}
r = pcall("POST", f"{FORM}/quote", A["token"], A["ws"], {"items": [{"product_id": PROD, "quantity": 1, "unit_price": 1}], "shipping": 0})
check("the order form refuses a price for a catalogue product", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"{FORM}/quote", A["token"], A["ws"], {**LINE, "total": 1, "workspace_id": SELL_OUT["ws"]})
check("the order form refuses a forged total and workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"{FORM}/quote", A["token"], A["ws"], LINE)
FORM_V = r.json()["data"]["version"] if r.status_code == 200 else ""
check("the order form prices from the catalogue", r.status_code == 200 and r.json()["data"]["subtotal"] == 9900, f"{r.status_code} {r.text[:160]}")
r = pcall("POST", FORM, A["token"], A["ws"], {**LINE, "form_id": str(uuid.uuid4()), "version": "forged"}, headers=IDEM())
check("an order isn't placed on a price nobody was shown", r.status_code == 409 and r.json()["code"] == "order-form-changed", f"{r.status_code} {r.text[:120]}")
r = pcall("POST", FORM, A["token"], A["ws"], {**LINE, "form_id": str(uuid.uuid4()), "version": FORM_V, "status": "confirmed"}, headers=IDEM())
check("the order form refuses a forged status", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", "/v1/catalog/pictures?ids=http://169.254.169.254/latest/meta-data", A["token"], A["ws"])
check("product pictures take ids, never an address", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", f"/v1/catalog/pictures?ids={'-' * 36}", A["token"], A["ws"])
check("product pictures refuse what only looks like an id", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", f"/v1/catalog/pictures?ids={PROD}", SELL_OUT["token"], SELL_OUT["ws"])
check("another workspace learns nothing of a product's picture", r.status_code == 200 and r.json()["data"][PROD]["state"] == "none", f"{r.status_code} {r.text[:120]}")
r = pcall("PATCH", f"/v1/inbox/conversations/{CON}/cart", A["token"], A["ws"], {"status": "checked_out", "order_id": str(uuid.uuid4())})
check("a cart refuses a forged status or order", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
A_SELL_ORDER = data_sql(f"select id from orders_orders where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
for m, path, body in [
    ("GET", f"/v1/catalog/products/{PROD}", None), ("PATCH", f"/v1/catalog/products/{PROD}", {"price": 1}), ("DELETE", f"/v1/catalog/products/{PROD}", None),
    ("POST", f"/v1/catalog/products/{PROD}/stock", {"set": 999}), ("PATCH", f"/v1/catalog/collections/{COLL}", {"name": "x"}), ("DELETE", f"/v1/catalog/collections/{COLL}", None),
    ("PATCH", f"/v1/selling/discounts/{DISC}", {"value": 100}), ("DELETE", f"/v1/selling/discounts/{DISC}", None),
    ("PATCH", f"/v1/selling/shipping-rates/{RATE}", {"base_fee": 0}), ("DELETE", f"/v1/selling/shipping-rates/{RATE}", None),
    ("POST", f"/v1/selling/stock-alerts/{ALERT}/cancel", {}), ("GET", f"/v1/selling/products/{PROD}/availability", None),
    ("GET", f"/v1/inbox/conversations/{CON}/cart", None), ("PATCH", f"/v1/inbox/conversations/{CON}/cart", {"note": "x"}),
    ("POST", f"/v1/inbox/conversations/{CON}/cart/items", {"product_id": PROD}), ("POST", f"/v1/inbox/conversations/{CON}/cart/checkout", {}),
    ("GET", FORM, None), ("POST", f"{FORM}/quote", {"items": []}), ("POST", FORM, {**LINE, "form_id": str(uuid.uuid4()), "version": "x"}),
    ("DELETE", f"/v1/inbox/conversations/{CON}/cart", None), ("GET", f"/v1/inbox/conversations/{CON}/reorder", None),
    ("POST", f"/v1/inbox/conversations/{CON}/stock-reply", {"product_id": PROD}), ("POST", f"/v1/inbox/conversations/{CON}/stock-alerts", {"product_id": PROD, "customer_asked": True}),
    ("GET", f"/v1/orders/{A_SELL_ORDER}/receipt", None), ("POST", f"/v1/orders/{A_SELL_ORDER}/receipt", {}), ("GET", f"/v1/orders/{A_SELL_ORDER}/stock", None),
]:
    r = pcall(m, path, SELL_OUT["token"], SELL_OUT["ws"], body, headers=IDEM() if m == "POST" else None)
    check(f"IDOR: another workspace cannot {m} {path.split('/v1/')[1].split('/')[0]}/…/{path.rstrip('/').split('/')[-1][:12]}", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = pcall(m, path, SELL_OUT["token"], A["ws"], body, headers=IDEM() if m == "POST" else None)
    check(f"a non-member cannot {m} {path.split('/v1/')[1].split('/')[0]}/…/{path.rstrip('/').split('/')[-1][:12]}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
check("the product, discount and stock are untouched by the IDOR attempts",
      data_sql(f"select status || '/' || price || '/' || stock from commerce_products where id = '{PROD}'") == "active/9900/5"
      and data_sql(f"select value from selling_discounts where id = '{DISC}'") == "10", "changed")
r = pcall("GET", "/v1/catalog/products", SELL_OUT["token"], SELL_OUT["ws"])
check("another workspace's catalogue doesn't list this one's products", r.status_code == 200 and PROD not in r.text, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/catalog/collections", SELL_OUT["token"], SELL_OUT["ws"], {"name": "Steal", "product_ids": [PROD]}, headers=IDEM())
check("a collection can't take another workspace's product", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", "/v1/selling/discounts", SELL_OUT["token"], SELL_OUT["ws"])
check("another workspace's discounts are not listed", r.status_code == 200 and "PROBE" not in r.text, f"{r.status_code} {r.text[:120]}")
for m, path, body in [("POST", "/v1/catalog/products", {"title": "x", "price": 1}), ("PATCH", f"/v1/catalog/products/{PROD}", {"price": 1}),
                      ("POST", "/v1/selling/discounts", {"name": "x", "kind": "fixed", "value": 1}), ("POST", "/v1/selling/shipping-rates", {"base_fee": 1}),
                      ("PUT", "/v1/selling/settings", {"receipts_enabled": False})]:
    r = pcall(m, path, AGENT["token"], A["ws"], body, headers=IDEM() if m == "POST" else None)
    check(f"an agent cannot {m} {path.split('/v1/')[1]}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
for m, path, body in [("POST", f"/v1/inbox/conversations/{CON}/cart/items", {"product_id": PROD}), ("POST", f"/v1/inbox/conversations/{CON}/cart/checkout", {}),
                      ("POST", FORM, {**LINE, "form_id": str(uuid.uuid4()), "version": "x"}), ("POST", f"{FORM}/quote", LINE),
                      ("POST", f"/v1/inbox/conversations/{CON}/reorder", {}), ("POST", f"/v1/selling/stock-alerts/{ALERT}/cancel", {})]:
    r = pcall(m, path, SELL_RO["token"], A["ws"], body, headers=IDEM())
    check(f"a read-only member cannot {m} {path.split('/v1/')[1][:48]}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = pcall("PUT", "/v1/selling/settings", A["token"], A["ws"], {"receipts_enabled": True, "workspace_id": SELL_OUT["ws"]})
check("the selling settings refuse a forged workspace", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("PUT", "/v1/selling/settings", A["token"], A["ws"], {"back_in_stock_template": "x'); drop table selling_settings; --"})
check("a back-in-stock template name is letters, digits and underscores only", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/selling/shipping/quote", A["token"], A["ws"], {"governorate": "GZ'--"})
check("a shipping quote takes a known governorate only", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/selling/shipping/quote", A["token"], A["ws"], {"governorate": "SA-01'--"})
check("a shipping quote takes a known Gulf region only (#296)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/selling/shipping-rates", A["token"], A["ws"], {"governorate": "SA-02", "district": "SA-01.olaya", "base_fee": 1}, headers=IDEM())
check("a Gulf shipping rate refuses a place of another region", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("PATCH", f"/v1/selling/shipping-rates/{RATE}", SELL_OUT["token"], SELL_OUT["ws"], {"governorate": "KW-HA"})
check("IDOR: another workspace cannot move a rate to a Gulf region", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", "/v1/catalog/products/not-a-uuid", A["token"], A["ws"])
check("a malformed product id is a 404", r.status_code == 404, r.status_code)
r = pcall("GET", "/v1/catalog/products?cursor=forged", A["token"], A["ws"])
check("a forged catalogue cursor is refused", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/inbox/conversations/{CON}/messages", A["token"], A["ws"], {"type": "products", "body": "x", "products": {"collection_id": str(uuid.uuid4())}}, headers=IDEM())
check("a products message can't name another workspace's (or no) collection", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
# ---------------- developer platform: keys, webhooks, the public API, one-time codes, order tracking (WP24)
DEV_OUT = signup("developer-outsider")
r = pcall("POST", "/v1/developer/keys", AGENT["token"], A["ws"], {"name": "agent", "scopes": ["orders:read"]})
check("an agent cannot create a developer key", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/developer/keys", DEV_OUT["token"], A["ws"], {"name": "outsider", "scopes": ["orders:read"]})
check("a non-member cannot create a developer key in another workspace", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/developer/keys", A["token"], A["ws"], {"name": "x", "scopes": ["orders:read", "admin:*"]})
check("a developer key cannot get a scope that does not exist", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/developer/keys", A["token"], A["ws"], {"name": "probe", "scopes": ["webhooks:read", "webhooks:write", "otp:write", "messages:write"],
                                                              "key_hash": "0" * 64, "workspace_id": DEV_OUT["ws"], "revoked_at": None, "prefix": "trk_dev_00000000"})
dkey = r.json()["data"].get("key", "") if r.status_code == 201 else ""
dkey_id = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("a developer key is shown once, fresh, and forged fields are ignored",
      r.status_code == 201 and dkey.startswith("trk_dev_") and not dkey.startswith("trk_dev_00000000")
      and data_sql(f"select count(*) from developer_api_keys where workspace_id = '{DEV_OUT['ws']}'") == "0", f"{r.status_code} {r.text[:160]}")
r = pcall("GET", "/v1/developer/keys", A["token"], A["ws"])
check("listing developer keys never returns a key or its hash", r.status_code == 200 and dkey and dkey not in r.text and "key_hash" not in r.text, r.text[:160])
for m, path, body in [("PATCH", f"keys/{dkey_id}", {"scopes": ["contacts.pii"]}), ("POST", f"keys/{dkey_id}/rotate", {}), ("DELETE", f"keys/{dkey_id}", None)]:
    r = pcall(m, f"/v1/developer/{path}", DEV_OUT["token"], DEV_OUT["ws"], body)
    check(f"IDOR: another workspace cannot {m} a developer key", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
check("the developer key is untouched by the IDOR attempts", data_sql(f"select count(*) from developer_api_keys where id = '{dkey_id}' and revoked_at is null and expires_at is null") == "1")

for bad in [None, "Bearer ", "Bearer trk_dev_00000000_" + "A" * 40, f"Bearer {dkey[:-1]}", f"Bearer {dkey.replace('trk_dev_', 'trk_live_')}"]:
    r = call("GET", "/v1/public/me", headers={"Authorization": bad} if bad else {})
    check(f"the public API refuses a missing or wrong key ({(bad or 'none')[:16]}…)", r.status_code in (401, 429), f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/public/me", dkey, DEV_OUT["ws"])
check("a developer key stays in its workspace whatever X-Workspace-Id says", r.status_code == 200 and r.json()["data"]["workspace"]["id"] == A["ws"], f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/developer/keys", dkey, A["ws"])
check("a developer key cannot manage keys (member routes need a session)", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/messages", dkey, None, {"to": "+201012345678", "type": "text", "text": {"body": "x"}})
check("the public API needs an idempotency key to send", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/messages", dkey, None, {"to": "+201012345678", "type": "text", "text": {"body": "x"}, "workspace_id": DEV_OUT["ws"]}, headers=IDEM())
check("the public API refuses forged fields in a message", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/otp", dkey, None, {"to": "+201012345678", "channel": "sms", "workspace_id": DEV_OUT["ws"]}, headers=IDEM())
check("the public API refuses forged fields in a one-time code", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/otp", dkey, None, {"to": "+201012345678", "channel": "sms"}, headers=IDEM())
otp = r.json()["data"]["id"] if r.status_code == 202 else str(uuid.uuid4())
check("a one-time code is sent, and stored only as a hash", r.status_code == 202
      and data_sql(f"select count(*) from developer_otp_codes where id = '{otp}' and length(code_hash) = 64") == "1", f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/developer/keys", DEV_OUT["token"], DEV_OUT["ws"], {"name": "outsider", "scopes": ["otp:write", "webhooks:write"]})
out_dkey = r.json()["data"].get("key", "") if r.status_code == 201 else ""
r = call("POST", f"/v1/public/otp/{otp}/verify", out_dkey, None, {"code": "123456"})
check("IDOR: another workspace's key cannot verify a one-time code", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
for evil in ["http://example.com/hook", "https://127.0.0.1/hook", "https://169.254.169.254/latest", "https://localhost/hook", "https://[::ffff:127.0.0.1]/hook"]:
    r = call("POST", "/v1/public/hooks", dkey, None, {"target_url": evil, "event": "automation.run_failed"})
    check(f"a REST hook cannot point at an unsafe address ({evil})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/hooks", dkey, None, {"target_url": "https://example.com/hook", "event": "order.created"})
check("a REST hook needs the scope that reads its events", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/hooks", dkey, None, {"target_url": "https://example.com/hook", "event": "automation.run_failed"})
if r.status_code == 201:  # needs public DNS for example.com
    hook = r.json()["data"]["id"]
    r = call("DELETE", f"/v1/public/hooks/{hook}", out_dkey)
    check("IDOR: another workspace's key cannot remove a REST hook", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    for m, path in [("GET", "deliveries"), ("POST", "rotate-secret"), ("POST", "test"), ("DELETE", "")]:
        r = pcall(m, f"/v1/developer/webhooks/{hook}/{path}".rstrip("/"), DEV_OUT["token"], DEV_OUT["ws"], {} if m == "POST" else None, headers=IDEM() if m == "POST" else None)
        check(f"IDOR: another workspace cannot {m} {path or 'a'} webhook", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
    r = pcall("GET", "/v1/developer/webhooks", A["token"], A["ws"])
    check("listing webhooks never returns a signing secret", r.status_code == 200 and "whsec_" not in r.text, r.text[:160])
# the public REST resources (#284): scopes, isolation between workspaces, forged fields, masked phones
A_ORDER = data_sql(f"select id from orders_orders where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
A_CONTACT = data_sql(f"select id from contacts_contacts where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
A_CONV = data_sql(f"select id from inbox_conversations where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
A_CAMPAIGN = data_sql(f"select id from campaigns_campaigns where workspace_id = '{A['ws']}' limit 1") or str(uuid.uuid4())
r = pcall("POST", "/v1/developer/keys", DEV_OUT["token"], DEV_OUT["ws"], {"name": "outsider-all", "scopes": [
    "contacts:read", "contacts:write", "conversations:read", "conversations:write", "messages:read", "orders:read", "orders:write", "campaigns:read", "campaigns:write"]})
out_all = r.json()["data"].get("key", "") if r.status_code == 201 else ""
for m, path, body in [("GET", f"contacts/{A_CONTACT}", None), ("PATCH", f"contacts/{A_CONTACT}", {"name": "x"}), ("GET", f"conversations/{A_CONV}", None),
                      ("GET", f"conversations/{A_CONV}/messages", None), ("POST", f"conversations/{A_CONV}/close", {}), ("POST", f"conversations/{A_CONV}/assign", {"assignee_id": None}),
                      ("GET", f"orders/{A_ORDER}", None), ("PATCH", f"orders/{A_ORDER}", {"note": "x"}), ("POST", f"orders/{A_ORDER}/cancel", {}),
                      ("GET", f"campaigns/{A_CAMPAIGN}", None), ("POST", f"campaigns/{A_CAMPAIGN}/start", {})]:
    r = call(m, f"/v1/public/{path}", out_all, A["ws"], body)
    check(f"IDOR: another workspace's key cannot {m} {path.split('/')[0]} ({path.split('/')[-1][:8]})", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/public/orders", out_all, A["ws"])
check("a key lists only its own workspace's orders", r.status_code == 200 and A_ORDER not in r.text, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/developer/keys", A["token"], A["ws"], {"name": "reader", "scopes": ["contacts:read", "orders:read"]})
a_read = r.json()["data"].get("key", "") if r.status_code == 201 else ""
r = call("GET", "/v1/public/contacts", a_read)
check("customers' phones are masked without contacts.pii", r.status_code == 200 and "201077770001" not in r.text, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/public/contacts?phone=%2B201077770001", a_read)
check("a key without contacts.pii cannot test phone numbers with the phone filter", r.status_code == 403 and "pii-required" in r.text, f"{r.status_code} {r.text[:120]}")
for m, path, body in [("POST", "contacts", {"phone": "+201012345670"}), ("PATCH", f"contacts/{A_CONTACT}", {"name": "x"}), ("POST", "orders", {"customer": {"phone": "+201012345670"}, "items": [{"title": "x", "quantity": 1, "unit_price": 100}]}),
                      ("POST", f"orders/{A_ORDER}/cancel", {}), ("GET", "conversations", None), ("GET", "campaigns", None), ("GET", "reports/dashboard", None), ("GET", "templates", None)]:
    r = call(m, f"/v1/public/{path}", a_read, None, body, headers=IDEM())
    check(f"a key without the scope cannot {m} /public/{path.split('/')[0]}", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/developer/keys", A["token"], A["ws"], {"name": "writer", "scopes": ["contacts:write", "orders:write"]})
a_write = r.json()["data"].get("key", "") if r.status_code == 201 else ""
r = call("POST", "/v1/public/contacts", a_write, None, {"phone": "+201012345670", "workspace_id": DEV_OUT["ws"], "blocked": True}, headers=IDEM())
check("the public API refuses forged fields on a customer", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/orders", a_write, None, {"customer": {"phone": "+201012345670"}, "items": [{"title": "x", "quantity": 1, "unit_price": 100}],
                                                      "workspace_id": DEV_OUT["ws"], "status": "delivered", "total": 1}, headers=IDEM())
check("the public API refuses forged fields on an order", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/public/orders", a_write, None, {"customer": {"phone": "+201012345670"}, "items": [{"title": "x", "quantity": 1, "unit_price": 100}]})
check("creating an order through the public API needs an idempotency key", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = call("GET", "/v1/public/orders/not-a-uuid", a_read)
check("a malformed id is a 404, not a database error", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = pcall("DELETE", f"/v1/developer/keys/{dkey_id}", A["token"], A["ws"])
r2 = call("GET", "/v1/public/me", dkey)
check("a revoked developer key stops working at once", r.status_code == 204 and r2.status_code == 401, f"{r.status_code} {r2.status_code}")
r = call("GET", "/v1/track/" + "A" * 59)
check("a forged order-tracking token shows nothing", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
codes = [call("GET", "/v1/track/" + f"{i:059d}").status_code for i in range(305)]
check("guessing order-tracking tokens ends at 300 a minute", codes[0] == 404 and codes[-1] == 429 and codes.count(404) <= 300, codes[-10:])
r = requests.get(BASE + "/v1/public/openapi.json", headers={"Origin": "https://evil.example"}, timeout=30)
check("the public OpenAPI document is readable from any site, without credentials",
      r.status_code == 200 and r.headers.get("Access-Control-Allow-Origin") == "*" and r.headers.get("Access-Control-Allow-Credentials") is None, dict(r.headers))

# ---------------- AI assistant and agent (WP22): owners and admins configure; supervisors view and review; agents assist
AI_RO = MEDIA_RO  # a read-only member of A (no new sign-up: the per-IP limit)


def ai_create(token, ws, body, key=True):
    """POST /v1/ai/knowledge, waiting out the global per-IP limit like patient()."""
    for _ in range(3):
        r = call("POST", "/v1/ai/knowledge", token, ws, body, headers=IDEM() if key else None)
        if r.status_code != 429:
            return r
        wait_out(r)
    return r


r = patient("PUT", "/v1/ai/settings", A["token"], A["ws"], {"agent_enabled": False, "tone": "formal", "workspace_id": OUT["ws"], "updated_by": OUT["id"]})
row = data_sql(f"select workspace_id || '/' || updated_by from ai_settings where workspace_id = '{A['ws']}'")
check("saving the AI settings ignores a forged workspace and author", r.status_code == 200 and row == f"{A['ws']}/{A['id']}", f"{r.status_code} {row} {r.text[:120]}")
check("the AI settings stay in their workspace", data_sql(f"select count(*) from ai_settings where workspace_id = '{OUT['ws']}'") == "0", "a row appeared in the other workspace")
for body in [{"monthly_budget_micros": -1}, {"allowed_actions": ["refund_everything"]}, {"max_turns": 1000}, {"handoff_team_id": str(uuid.uuid4())}, {"tone": "<script>"}]:
    r = patient("PUT", "/v1/ai/settings", A["token"], A["ws"], body)
    check(f"invalid AI settings are refused: {list(body)[0]}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
for who, name in [(AGENT, "an agent"), (SUP, "a supervisor"), (AI_RO, "a read-only member")]:
    r = patient("PUT", "/v1/ai/settings", who["token"], A["ws"], {"agent_enabled": True, "monthly_budget_micros": 100000000000, "allowed_actions": ["create_order"]})
    check(f"{name} cannot change the AI settings or budget", r.status_code == 403, r.status_code)
for url in ["http://127.0.0.1/", "https://169.254.169.254/latest/meta-data/", "https://localhost/", "https://10.0.0.1/", "file:///etc/passwd", "https://user:pass@example.com/"]:
    r = ai_create(A["token"], A["ws"], {"kind": "url", "url": url})
    check(f"knowledge from {url} is refused (SSRF)", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = ai_create(A["token"], A["ws"], {"kind": "faq", "question": "Probe shipping?", "answer": "Probe answer.", "workspace_id": OUT["ws"], "status": "ready", "chunk_count": 99, "created_by": OUT["id"]})
AI_SRC = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || created_by || '/' || kind from ai_knowledge_sources where id = '{AI_SRC}'")
check("adding knowledge ignores a forged workspace, status, count and author", r.status_code == 201 and row == f"{A['ws']}/{A['id']}/faq" and r.json()["data"]["chunk_count"] != 99, f"{r.status_code} {row} {r.text[:120]}")
r = ai_create(A["token"], A["ws"], {"kind": "faq", "question": "q?", "answer": "a"}, key=False)
check("adding knowledge needs an idempotency key", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = ai_create(A["token"], A["ws"], {"kind": "answer", "question": "q?", "answer": "a"})
check("a reviewed answer can't be posted as knowledge directly", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/ai/knowledge?cursor=forged", A["token"], A["ws"])
check("a forged knowledge cursor is refused", r.status_code == 400, r.status_code)
r = patient("GET", "/v1/ai/answers?cursor=forged", A["token"], A["ws"])
check("a forged answers cursor is refused", r.status_code == 400, r.status_code)
r = patient("POST", "/v1/ai/knowledge/search", OUT["token"], OUT["ws"], {"query": "Probe shipping?"})
check("knowledge search never returns another workspace's pieces", r.status_code in (200, 404) and AI_SRC not in r.text, f"{r.status_code} {r.text[:120]}")
AI_MSG = data_sql(f"select id from whatsapp_messages where workspace_id = '{A['ws']}' and direction = 'in' limit 1") or str(uuid.uuid4())
for method, path, body in [
    ("GET", "/v1/ai/settings", None), ("GET", "/v1/ai/usage", None), ("GET", "/v1/ai/knowledge", None),
    ("POST", f"/v1/ai/knowledge/{AI_SRC}/refresh", None), ("DELETE", f"/v1/ai/knowledge/{AI_SRC}", None),
    ("GET", "/v1/ai/answers", None), ("POST", f"/v1/ai/answers/{uuid.uuid4()}/review", {"status": "approved"}), ("GET", "/v1/ai/actions", None),
    ("GET", "/v1/ai/results", None),
]:
    r = patient(method, path, AGENT["token"], A["ws"], body)
    check(f"an agent cannot {method} {path.replace(AI_SRC, '{id}')}", r.status_code == 403, r.status_code)
for method, path, body in [
    ("POST", f"/v1/ai/knowledge/{AI_SRC}/refresh", None), ("DELETE", f"/v1/ai/knowledge/{AI_SRC}", None),
    ("GET", f"/v1/ai/conversations/{CONV}", None), ("POST", f"/v1/ai/conversations/{CONV}/pause", None), ("POST", f"/v1/ai/conversations/{CONV}/resume", None),
    ("POST", f"/v1/ai/assist/conversations/{CONV}/suggestion", None), ("POST", f"/v1/ai/assist/conversations/{CONV}/summary", None),
    ("GET", f"/v1/ai/assist/messages/{AI_MSG}/transcript", None), ("POST", f"/v1/ai/assist/messages/{AI_MSG}/transcript", None),
]:
    r = patient(method, path, OUT["token"], OUT["ws"], body)
    check(f"IDOR {method} {path.replace(AI_SRC, '{A-source}').replace(CONV, '{A-conversation}').replace(AI_MSG, '{A-message}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
check("the other workspace changed nothing in A's AI state", data_sql(f"select count(*) from ai_knowledge_sources where id = '{AI_SRC}'") == "1"
      and data_sql(f"select count(*) from ai_conversations where conversation_id = '{CONV}' and workspace_id <> '{A['ws']}'") == "0", "a row changed")
for method, path, body in [("POST", f"/v1/ai/conversations/{CONV}/pause", None), ("POST", "/v1/ai/assist/compose", {"operation": "spelling", "text": "x"}),
                           ("POST", f"/v1/ai/assist/conversations/{CONV}/suggestion", None), ("POST", f"/v1/ai/answers/{uuid.uuid4()}/review", {"status": "approved"})]:
    r = patient(method, path, AI_RO["token"], A["ws"], body)
    check(f"a read-only member cannot {method} {path.replace(CONV, '{id}')}", r.status_code == 403, r.status_code)
r = patient("GET", "/v1/ai/results", AI_RO["token"], A["ws"])
check("a read-only member sees the AI results", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
r = patient("POST", f"/v1/ai/answers/{uuid.uuid4()}/review", SUP["token"], A["ws"], {"status": "approved"})
check("reviewing an unknown answer is a 404", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/ai/assist/compose", AGENT["token"], A["ws"], {"operation": "exec", "text": "x"})
check("an unknown assistant operation is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/ai/assist/compose", AGENT["token"], A["ws"], {"operation": "spelling", "text": "x" * 5000})
check("an oversized text for the assistant is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/ai/assist/conversations/not-a-uuid/summary", AGENT["token"], A["ws"])
check("a malformed conversation id is a 404, not a database error", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/ai/assist/template-category", AGENT["token"], A["ws"], {"body": "x" * 2000})
check("an oversized template body is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/ai/assist/template-category", AGENT["token"], A["ws"], {"body": "Hi {{1}}, your order {{2}} shipped", "category": "utility"})
check("an agent gets template category advice", r.status_code == 200 and r.json()["data"]["likely_category"] == "utility", f"{r.status_code} {r.text[:120]}")
r = patient("POST", "/v1/ai/results?from=2020-01-01&to=2026-01-01", A["token"], A["ws"])
check("results are read only", r.status_code == 405, r.status_code)
r = patient("GET", "/v1/ai/results?from=2020-01-01&to=2026-01-01", A["token"], A["ws"])
check("a results period over a year is refused", r.status_code == 422, f"{r.status_code} {r.text[:120]}")

# ---------------- true profit and ad spend (#220-#224): finance data for owners and admins only, isolation, forged fields
def profit_upload(user, ws, path, content, data=None, key=True):
    h = {"Accept": "application/json", "Authorization": f"Bearer {user['token']}", "X-Workspace-Id": ws}
    if key:
        h["Idempotency-Key"] = str(uuid.uuid4())
    for _ in range(3):
        r = requests.post(BASE + path, headers=h, data=data or {}, files={"file": ("data.csv", content, "text/csv")}, timeout=60)
        if r.status_code != 429:
            return r
        wait_out(r)
    return r


r = call("POST", "/v1/profit/product-costs", A["token"], A["ws"], {"sku": "PROBE-1", "cost": 1000, "workspace_id": B["ws"], "id": str(uuid.uuid4()),
                                                                     "source": "csv", "created_by": B["id"]}, headers=IDEM())
check("an owner enters a product cost", r.status_code == 201, f"{r.status_code} {r.text[:160]}")
P_COST = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("a product cost ignores forged workspace, id, source and author",
      data_sql(f"select workspace_id || '/' || source || '/' || coalesce(created_by::text, '') from profit_product_costs where id = '{P_COST}'") == f"{A['ws']}/manual/{A['id']}",
      data_sql(f"select workspace_id || '/' || source from profit_product_costs where sku = 'PROBE-1'"))
r = call("POST", "/v1/profit/ad-accounts", A["token"], A["ws"], {"platform": "meta", "external_id": "act_99887766", "name": "Probe ads", "currency": "USD",
                                                                  "access_token": "EAAB-probe-secret-token", "workspace_id": B["ws"], "status": "error",
                                                                  "last_synced_at": "2020-01-01T00:00:00Z", "created_by": B["id"]}, headers=IDEM())
check("an owner connects an ad account", r.status_code == 201, f"{r.status_code} {r.text[:160]}")
P_ACCOUNT = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
check("connecting an ad account never echoes its token", "EAAB-probe-secret-token" not in r.text and "access_token" not in r.text, r.text[:200])
check("an ad account ignores forged workspace, status and author",
      data_sql(f"select workspace_id || '/' || created_by from profit_ad_accounts where id = '{P_ACCOUNT}'") == f"{A['ws']}/{A['id']}", "forged fields stored")
check("an ad account's token is encrypted at rest", data_sql("select count(*) from profit_ad_accounts where access_token like '%EAAB-probe%'") == "0", "plain token in the database")
r = patient("GET", "/v1/profit/ad-accounts", A["token"], A["ws"])
check("listing ad accounts never returns a token", r.status_code == 200 and "EAAB-probe" not in r.text and "access_token" not in r.text, r.text[:200])
r = profit_upload(A, A["ws"], "/v1/profit/ad-spend/import", "date,campaign,ad id,spend\n2026-12-01,Probe,120200000,10\n", {"platform": "meta", "workspace_id": B["ws"]})
check("an owner imports ad spend into their own workspace only", r.status_code == 200
      and data_sql("select count(*) from profit_ad_spend where ad_id = '120200000' and campaign_id = 'Probe' and workspace_id <> " + f"'{A['ws']}'") == "0", f"{r.status_code} {r.text[:160]}")
r = profit_upload(A, A["ws"], "/v1/profit/ad-spend/import", "date,spend\n2026-12-01,10\n", {"platform": "meta"}, key=False)
check("an ad spend import needs an idempotency key", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = profit_upload(A, A["ws"], "/v1/profit/product-costs/import", "<?php echo 1; ?>", None)
check("a product cost import saves nothing from a file that isn't a costs sheet", (r.status_code == 422 or (r.status_code == 200 and r.json()["data"]["saved"] == 0))
      and data_sql("select count(*) from profit_product_costs where sku like '<?%'") == "0", f"{r.status_code} {r.text[:120]}")

for m, path, body in [("DELETE", f"/v1/profit/product-costs/{P_COST}", None), ("DELETE", f"/v1/profit/ad-accounts/{P_ACCOUNT}", None),
                      ("POST", f"/v1/profit/ad-accounts/{P_ACCOUNT}/sync", {}), ("GET", f"/v1/profit/orders/{A_ORDER}", None)]:
    r = patient(m, path, B["token"], B["ws"], body)
    check(f"IDOR {m} {path.rsplit('/', 1)[0]}/{{A}} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
for path in ["/v1/profit/product-costs", "/v1/profit/ad-spend", "/v1/profit/ad-accounts", "/v1/analytics/profit", "/v1/analytics/ads", "/v1/profit/settings"]:
    r = patient("GET", path, B["token"], A["ws"])
    check(f"cannot read another workspace's {path} with its header", r.status_code in (403, 404), f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/profit/product-costs", B["token"], B["ws"])
check("another workspace's product costs list is empty", r.status_code == 200 and P_COST not in r.text, f"{r.status_code} {r.text[:120]}")

for who, label in [(SUP, "supervisor"), (AGENT, "agent"), (PW_MKT, "marketer"), (MEDIA_RO, "read-only"), (PW_A1, "confirmation agent")]:
    for m, path, body in [("GET", "/v1/analytics/profit", None), ("GET", "/v1/analytics/ads", None), ("GET", "/v1/profit/settings", None),
                          ("PUT", "/v1/profit/settings", {"shipping_cost": 1}), ("GET", f"/v1/profit/orders/{A_ORDER}", None),
                          ("DELETE", f"/v1/profit/product-costs/{P_COST}", None), ("POST", f"/v1/profit/ad-accounts/{P_ACCOUNT}/sync", {})]:
        r = patient(m, path, who["token"], A["ws"], body)
        check(f"a {label} cannot {m} {path.split('/v1/')[1].split('/')[0]}/{path.split('/')[3] if len(path.split('/')) > 3 else ''} (finance data)", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/v1/profit/ad-accounts", PW_MKT["token"], A["ws"], {"platform": "meta", "external_id": "1234567", "name": "x", "currency": "USD", "access_token": "EAAB-xxxxxxxx"}, headers=IDEM())
check("a marketer cannot connect an ad account", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/analytics/profit", admin["token"], A["ws"])
check("an admin sees the profit dashboard", r.status_code == 200, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/profit/product-costs?cursor=eyJpZCI6Im5vcGUifQ", A["token"], A["ws"])
check("a forged product costs cursor is a 400, not a database error", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r = patient("GET", "/v1/analytics/profit?by=key%27%3Bselect", A["token"], A["ws"])
check("the profit dashboard refuses an unknown grouping", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = patient("DELETE", f"/v1/profit/ad-accounts/{P_ACCOUNT}", A["token"], A["ws"])
check("an owner disconnects an ad account", r.status_code == 204 and data_sql(f"select count(*) from profit_ad_accounts where id = '{P_ACCOUNT}'") == "0", f"{r.status_code}")

# ---------------- more channels (WP26): Instagram and Messenger accounts, people, comments, the website chat
# Its own outsider and patient calls (the sections above spent A's and B's per-user budgets). Outside production the
# Meta client is the fake one: nothing reaches Meta.
CH_OUT = signup("channels-outsider")
CH_RO = member(A["ws"], "read_only")
r = call("POST", "/webhooks/meta/messaging", raw=json.dumps({"object": "page", "entry": [{"id": "1", "messaging": []}]}))
check("an unsigned Meta delivery is refused", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = call("POST", "/webhooks/meta/messaging", raw="{}", headers={"X-Hub-Signature-256": "sha256=" + "0" * 64})
check("a Meta delivery with a forged signature is refused", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = requests.get(BASE + "/webhooks/meta/messaging?hub_mode=subscribe&hub_verify_token=guess&hub_challenge=x", timeout=30)
check("the Meta handshake refuses a wrong verify token", r.status_code == 403, r.status_code)

r = pcall("POST", "/v1/channels/meta/connect", AGENT["token"], A["ws"])
check("an agent cannot connect a Facebook Page", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/channels/meta/connect", CH_OUT["token"], A["ws"])
check("a non-member cannot connect a Page in another workspace", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/channels/meta/connect", A["token"], A["ws"], {"workspace_id": CH_OUT["ws"], "status": "done"})
CS = r.json().get("data", {}) if r.status_code == 201 else {"id": str(uuid.uuid4()), "state": "x" * 48}
check("an owner starts connecting a Page (no token in the answer)", r.status_code == 201 and "token" not in json.dumps(CS.get("launch", {})).replace("state", ""), f"{r.status_code} {r.text[:160]}")
r = pcall("POST", f"/v1/channels/meta/connect/{CS['id']}/authorize", A["token"], A["ws"], {"state": "y" * 48, "code": "probe-code"})
check("a forged login state is refused", r.status_code == 403, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/meta/connect/{CS['id']}/authorize", CH_OUT["token"], CH_OUT["ws"], {"state": CS["state"], "code": "probe-code"})
check("another workspace can't use a connection session, even with its state (IDOR)", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
CH_ADM = member(A["ws"], "admin")
r = pcall("POST", f"/v1/channels/meta/connect/{CS['id']}/authorize", CH_ADM["token"], A["ws"], {"state": CS["state"], "code": "probe-code"})
check("another manager of the workspace can't finish someone else's Facebook login, even with its state", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/meta/connect/{CS['id']}/authorize", A["token"], A["ws"], {"state": CS["state"], "code": "probe-code"})
PAGES = r.json().get("data", {}).get("pages", []) if r.status_code == 200 else []
check("the granted Pages are listed without their tokens", r.status_code == 200 and PAGES != [] and "token" not in r.text, f"{r.status_code} {r.text[:160]}")
r = pcall("POST", f"/v1/channels/meta/connect/{CS['id']}/accounts", A["token"], A["ws"], {"state": CS["state"], "page_id": PAGES[0]["id"] if PAGES else "1",
          "channels": ["messenger", "instagram"], "workspace_id": CH_OUT["ws"], "status": "disconnected", "credentials": {"page_token": "forged"}})
CH_ACC = r.json().get("data", []) if r.status_code == 201 else []
check("a Page connects as Messenger and Instagram", r.status_code == 201 and len(CH_ACC) == 2, f"{r.status_code} {r.text[:160]}")
MSG_ACC = CH_ACC[0]["id"] if CH_ACC else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || status || '/' || (credentials like '%forged%') from channels_accounts where id = '{MSG_ACC}'")
check("connecting ignores a forged workspace, status and token; the token is encrypted", row == f"{A['ws']}/active/false", row)
r = pcall("GET", "/v1/channels/accounts", CH_OUT["token"], A["ws"])
check("a non-member cannot list a workspace's channel accounts", r.status_code == 403, r.status_code)
r = pcall("GET", "/v1/channels/accounts", AGENT["token"], A["ws"])
check("an agent cannot see the channel accounts", r.status_code == 403, r.status_code)
r = pcall("DELETE", f"/v1/channels/accounts/{MSG_ACC}", CH_OUT["token"], CH_OUT["ws"])
check("IDOR DELETE /v1/channels/accounts/{A-account} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")

# people: a Messenger customer of A (as the webhook would write them), linked only by A's team to A's customers
IDN = str(uuid.uuid4())
data_sql(f"insert into channels_identities (id, workspace_id, account_id, channel, external_id, name, created_at, updated_at) values ('{IDN}', '{A['ws']}', '{MSG_ACC}', 'messenger', 'probe-psid', 'Probe', now(), now())")
OUT_CONTACT = data_sql(f"select id from contacts_contacts where workspace_id = '{B['ws']}' limit 1") or str(uuid.uuid4())
for method, path, body in [("GET", f"/v1/channels/identities/{IDN}", None), ("PUT", f"/v1/channels/identities/{IDN}/contact", {"contact_id": OUT_CONTACT}), ("DELETE", f"/v1/channels/identities/{IDN}/contact", None)]:
    r = pcall(method, path, CH_OUT["token"], CH_OUT["ws"], body)
    check(f"IDOR {method} {path.replace(IDN, '{A-person}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = pcall("PUT", f"/v1/channels/identities/{IDN}/contact", A["token"], A["ws"], {"contact_id": OUT_CONTACT})
check("a person can't be linked to another workspace's customer", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("PUT", f"/v1/channels/identities/{IDN}/contact", CH_RO["token"], A["ws"], {"contact_id": OUT_CONTACT})
check("read-only members cannot link people to customers", r.status_code == 403, r.status_code)

# comments: workspace-scoped, answered only by people allowed, one private message per comment
CMT = str(uuid.uuid4())
data_sql(f"insert into channels_comments (id, workspace_id, account_id, channel, comment_id, post_id, author_id, author_name, text, commented_at, created_at, updated_at) "
         f"values ('{CMT}', '{A['ws']}', '{MSG_ACC}', 'facebook', 'probe_c1', 'probe_p1', '880', 'Sara', 'Price?', now(), now(), now())")
for method, path, body in [("GET", f"/v1/channels/comments/{CMT}", None), ("PATCH", f"/v1/channels/comments/{CMT}", {"status": "done"}),
                           ("POST", f"/v1/channels/comments/{CMT}/reply", {"text": "x"}), ("POST", f"/v1/channels/comments/{CMT}/private-reply", {"text": "x"}),
                           ("POST", f"/v1/channels/comments/{CMT}/hide", {"hidden": True})]:
    r = pcall(method, path, CH_OUT["token"], CH_OUT["ws"], body, headers=IDEM())
    check(f"IDOR {method} {path.replace(CMT, '{A-comment}')} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/comments/{CMT}/private-reply", CH_RO["token"], A["ws"], {"text": "x"}, headers=IDEM())
check("read-only members cannot answer comments", r.status_code == 403, r.status_code)
r = pcall("POST", f"/v1/channels/comments/{CMT}/private-reply", AGENT["token"], A["ws"], {"text": "Hi Sara"})
check("a private reply needs an idempotency key", r.status_code == 400, f"{r.status_code} {r.text[:120]}")
r1 = pcall("POST", f"/v1/channels/comments/{CMT}/private-reply", AGENT["token"], A["ws"], {"text": "Hi Sara", "private_reply_by": CH_OUT["id"]}, headers=IDEM())
r2 = pcall("POST", f"/v1/channels/comments/{CMT}/private-reply", A["token"], A["ws"], {"text": "Again"}, headers=IDEM())
check("one private message per comment, whoever sends it; a forged sender is ignored",
      r1.status_code == 200 and r1.json()["data"]["private_reply"]["by"] == AGENT["id"] and r2.status_code == 409, f"{r1.status_code} {r2.status_code} {r2.text[:120]}")
# one public reply per comment, even when two people answer at the same moment (#586 follow-up); a forged author is ignored
CMT2 = str(uuid.uuid4())
data_sql(f"insert into channels_comments (id, workspace_id, account_id, channel, comment_id, post_id, author_id, author_name, text, commented_at, created_at, updated_at) "
         f"values ('{CMT2}', '{A['ws']}', '{MSG_ACC}', 'facebook', 'probe_c2', 'probe_p1', '881', 'Ali', 'Price?', now(), now(), now())")
_replies = []
_threads = [threading.Thread(target=lambda who=who: _replies.append(pcall("POST", f"/v1/channels/comments/{CMT2}/reply", who["token"], A["ws"],
            {"text": "We sent you a message", "public_reply_by": CH_OUT["id"]}, headers=IDEM()))) for who in (AGENT, A)]
for t in _threads:
    t.start()
for t in _threads:
    t.join()
_codes = sorted(r.status_code for r in _replies)
_by = data_sql(f"select coalesce(public_reply_by::text, '') from channels_comments where id = '{CMT2}'")
check("two people replying to one comment at once post one public reply; a forged author is ignored",
      _codes == [200, 409] and _by in (AGENT["id"], A["id"]), f"{_codes} {_by}")
r = pcall("POST", "/v1/channels/comment-rules", AGENT["token"], A["ws"], {"name": "x", "private_reply": "x"})
check("an agent cannot create comment rules", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/channels/comment-rules", A["token"], A["ws"], {"name": "Probe rule", "private_reply": "x", "workspace_id": CH_OUT["ws"], "created_by": CH_OUT["id"]})
RULE = r.json().get("data", {}).get("id", str(uuid.uuid4())) if r.status_code == 201 else str(uuid.uuid4())
check("a comment rule ignores a forged workspace and author", r.status_code == 201 and data_sql(f"select workspace_id || '/' || created_by from channels_comment_rules where id = '{RULE}'") == f"{A['ws']}/{A['id']}", f"{r.status_code} {r.text[:120]}")
for method, body in [("PATCH", {"name": "taken"}), ("DELETE", None)]:
    r = pcall(method, f"/v1/channels/comment-rules/{RULE}", CH_OUT["token"], CH_OUT["ws"], body)
    check(f"IDOR {method} /v1/channels/comment-rules/{{A-rule}} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
OUT_ACC = str(uuid.uuid4())
data_sql(f"insert into channels_accounts (id, workspace_id, kind, external_id, name, status, created_at, updated_at) values ('{OUT_ACC}', '{CH_OUT['ws']}', 'messenger', 'probe-out-{OUT_ACC[:8]}', 'Out', 'active', now(), now())")
r = pcall("POST", "/v1/channels/comment-rules", A["token"], A["ws"], {"name": "x", "private_reply": "x", "account_id": OUT_ACC})
check("a comment rule can't use another workspace's account", r.status_code == 422, f"{r.status_code} {r.text[:120]}")

# a public reply's claim left without a reply id (#592 review): held while fresh, taken over after the timeout by one
# person only; forged claim fields are ignored. Facebook commenter links: never written from a request.
CMT3, CMT4 = str(uuid.uuid4()), str(uuid.uuid4())
for _cid, _ext, _age in [(CMT3, "probe_c3", "10 minutes"), (CMT4, "probe_c4", "5 seconds")]:
    data_sql(f"insert into channels_comments (id, workspace_id, account_id, channel, comment_id, post_id, author_id, author_name, text, commented_at, public_reply_at, public_reply_text, created_at, updated_at) "
             f"values ('{_cid}', '{A['ws']}', '{MSG_ACC}', 'facebook', '{_ext}', 'probe_p1', '882', 'Hoda', 'Price?', now(), now() - interval '{_age}', 'lost', now(), now())")
r = pcall("POST", f"/v1/channels/comments/{CMT4}/reply", A["token"], A["ws"], {"text": "too soon", "public_reply_at": None, "public_reply_id": None}, headers=IDEM())
check("a fresh public reply claim holds (forged claim fields ignored)", r.status_code == 409 and r.json().get("code") == "comment-replied", f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/comments/{CMT3}/reply", CH_OUT["token"], CH_OUT["ws"], {"text": "x"}, headers=IDEM())
check("IDOR POST /v1/channels/comments/{A-stale-comment}/reply from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/comments/{CMT3}/reply", CH_RO["token"], A["ws"], {"text": "x"}, headers=IDEM())
check("read-only members cannot take over a stale public reply claim", r.status_code == 403, r.status_code)
_replies = []
_threads = [threading.Thread(target=lambda who=who: _replies.append(pcall("POST", f"/v1/channels/comments/{CMT3}/reply", who["token"], A["ws"],
            {"text": "Sent you a message", "public_reply_by": CH_OUT["id"]}, headers=IDEM()))) for who in (AGENT, A)]
for t in _threads:
    t.start()
for t in _threads:
    t.join()
_codes = sorted(r.status_code for r in _replies)
_row = data_sql(f"select coalesce(public_reply_by::text, '') || '/' || (public_reply_id is not null)::text from channels_comments where id = '{CMT3}'")
check("two people taking over a stale public reply claim at once post one reply; a forged author is ignored",
      _codes == [200, 409] and _row in (f"{AGENT['id']}/true", f"{A['id']}/true"), f"{_codes} {_row}")
r = pcall("POST", f"/v1/channels/comments/{CMT4}/private-reply", A["token"], A["ws"], {"text": "Hi", "recipient_id": "7001", "commenter_id": "882", "workspace_id": CH_OUT["ws"]}, headers=IDEM())
check("a private reply never takes a commenter link from the request",
      r.status_code == 200 and data_sql(f"select count(*) from channels_commenter_links where workspace_id in ('{A['ws']}', '{CH_OUT['ws']}')") == "0", f"{r.status_code} {r.text[:120]}")
# review 2026-12-22: Meta got the reply but no answer came back (the fake's [timeout]): the claim holds, a retry never posts
CMT5, CMT6 = str(uuid.uuid4()), str(uuid.uuid4())
for _cid, _ext in [(CMT5, "probe_c5"), (CMT6, "probe_c6")]:
    data_sql(f"insert into channels_comments (id, workspace_id, account_id, channel, comment_id, post_id, author_id, author_name, text, commented_at, created_at, updated_at) "
             f"values ('{_cid}', '{A['ws']}', '{MSG_ACC}', 'facebook', '{_ext}', 'probe_p1', '883', 'Mai', 'Price?', now(), now(), now())")
r = pcall("POST", f"/v1/channels/comments/{CMT5}/reply", A["token"], A["ws"], {"text": "Thanks [timeout]"}, headers=IDEM())
check("a reply whose outcome is unknown answers 503 meta-no-answer", r.status_code == 503 and r.json().get("code") == "meta-no-answer" and r.headers.get("Retry-After"), f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/comments/{CMT5}/reply", A["token"], A["ws"], {"text": "Again", "public_reply_at": None}, headers=IDEM())
check("a retry after an unknown outcome is refused while the claim holds (forged claim fields ignored)", r.status_code == 409 and r.json().get("code") == "comment-replied", f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/comments/{CMT6}/reply", A["token"], A["ws"], {"text": "Thanks [fail]"}, headers=IDEM())
check("a refusal by Meta gives the claim back", r.status_code == 422 and data_sql(f"select public_reply_at is null from channels_comments where id = '{CMT6}'") == "t", f"{r.status_code} {r.text[:120]}")
r = pcall("POST", f"/v1/channels/comments/{CMT5}/reply", CH_OUT["token"], CH_OUT["ws"], {"text": "x"}, headers=IDEM())
check("IDOR POST /v1/channels/comments/{A-claimed-comment}/reply from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")
# the people search (trigram indexes through a definer function) stays inside the workspace
data_sql(f"insert into channels_identities (id, workspace_id, account_id, channel, external_id, name, username, created_at, updated_at) "
         f"values (gen_random_uuid(), '{CH_OUT['ws']}', '{OUT_ACC}', 'messenger', 'probe-out-person', 'Probeoutsider Zed', 'probeoutsider', now(), now())")
r = pcall("GET", "/v1/inbox/conversations?status=all&q=Probeoutsider", A["token"], A["ws"])
check("the inbox search never finds another workspace's Messenger people", r.status_code == 200 and "Probeoutsider" not in r.text, f"{r.status_code} {r.text[:120]}")

# the website chat: the widget answers its own sites only, visitors are anonymous and kept apart
SITE = "https://probe-shop.example"
r = pcall("POST", "/v1/channels/web-widgets", AGENT["token"], A["ws"], {"name": "x", "allowed_origins": [SITE]})
check("an agent cannot set up a website chat", r.status_code == 403, r.status_code)
for bad in ["*", "http://probe-shop.example", "https://probe-shop.example/path", "javascript:alert(1)", "null"]:
    r = pcall("POST", "/v1/channels/web-widgets", A["token"], A["ws"], {"name": "x", "allowed_origins": [bad]})
    check(f"a website chat refuses the origin {bad}", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("POST", "/v1/channels/web-widgets", A["token"], A["ws"], {"name": "Probe site", "allowed_origins": [SITE], "external_id": "aaaaaaaaaaaaaaaa", "workspace_id": CH_OUT["ws"]})
WIDGET = r.json().get("data", {}) if r.status_code == 201 else {"id": str(uuid.uuid4()), "webchat": {"key": "zzzzzzzzzzzzzzzz"}}
WKEY = WIDGET["webchat"]["key"]
check("a website chat gets its own random key, whatever the request says", r.status_code == 201 and WKEY != "aaaaaaaaaaaaaaaa", f"{r.status_code} {r.text[:120]}")
r = pcall("PATCH", f"/v1/channels/web-widgets/{WIDGET['id']}", CH_OUT["token"], CH_OUT["ws"], {"allowed_origins": ["https://evil.example"]})
check("IDOR PATCH /v1/channels/web-widgets/{A-widget} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")


def visitor(method, path, body=None, token=None, origin=SITE):
    h = {"Accept": "application/json", "Origin": origin}
    if token:
        h["X-Visitor-Token"] = token
    for _ in range(3):
        r = requests.request(method, BASE + path, headers=h, json=body, timeout=30)
        if r.status_code != 429:
            return r
        wait_out(r)
    return r


r = visitor("POST", f"/webchat/{WKEY}/session", origin="https://evil.example")
check("the website chat refuses other sites", r.status_code == 403 and "Access-Control-Allow-Origin" not in r.headers, f"{r.status_code} {dict(r.headers)}")
r = requests.options(BASE + f"/webchat/{WKEY}/messages", headers={"Origin": "https://evil.example", "Access-Control-Request-Method": "POST"}, timeout=30)
check("the website chat's preflight refuses other sites", r.headers.get("Access-Control-Allow-Origin") is None, dict(r.headers))
r = visitor("POST", f"/webchat/{WKEY}/session", {"visitor_token": "wv1.forged.token"})
VT = r.json().get("data", {}).get("visitor_token", "") if r.status_code == 201 else ""
check("the website chat answers its own site, without cookies or credentials",
      r.status_code == 201 and r.headers.get("Access-Control-Allow-Origin") == SITE and "Set-Cookie" not in r.headers and r.headers.get("Access-Control-Allow-Credentials") is None, f"{r.status_code} {dict(r.headers)}")
r = visitor("POST", f"/webchat/{WKEY}/messages", {"text": "probe question", "workspace_id": CH_OUT["ws"], "direction": "out", "sent_by": A["id"]}, VT)
check("a visitor's message ignores forged fields", r.status_code == 201 and r.json()["data"]["from"] == "visitor"
      and data_sql(f"select count(*) from channels_messages where workspace_id = '{A['ws']}' and channel = 'webchat' and direction = 'in' and sent_by is null") == "1", f"{r.status_code} {r.text[:120]}")
OTHER_VT = visitor("POST", f"/webchat/{WKEY}/session").json().get("data", {}).get("visitor_token", "")
r = visitor("GET", f"/webchat/{WKEY}/messages", token=OTHER_VT)
check("a visitor never sees another visitor's messages", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:120]}")
for forged in ["", "wv1.x.y", VT[:-3] + "AAA", "wv1." + "A" * 60 + "." + "B" * 43]:
    r = visitor("GET", f"/webchat/{WKEY}/messages", token=forged)
    check(f"a forged visitor token is refused ({forged[:12]}…)", r.status_code == 401, f"{r.status_code} {r.text[:120]}")
r = visitor("POST", f"/webchat/{WKEY}/messages", {"text": "cheap pills", "website": "http://spam.example"}, VT)
check("a bot that fills the hidden field is dropped quietly", r.status_code == 201 and data_sql(f"select count(*) from channels_messages where body->>'text' = 'cheap pills'") == "0", f"{r.status_code} {r.text[:120]}")
for path in ["/webchat/zzzzzzzzzzzzzzzz/session", "/webchat/' or 1=1 --/session", "/webchat/" + "z" * 64 + "/session"]:
    r = visitor("POST", path)
    check(f"an unknown or forged website chat key leads nowhere ({path[:28]})", r.status_code in (404, 405) and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:120]}")
WC_CONV = data_sql(f"select id from inbox_conversations where workspace_id = '{A['ws']}' and channel = 'webchat' limit 1") or str(uuid.uuid4())
for method, path, body in [("GET", f"/v1/inbox/conversations/{WC_CONV}/messages", None), ("POST", f"/v1/inbox/conversations/{WC_CONV}/messages", {"type": "text", "text": "x"})]:
    r = pcall(method, path, CH_OUT["token"], CH_OUT["ws"], body, headers=IDEM())
    check(f"IDOR {method} a website chat conversation of another workspace", r.status_code == 404, f"{r.status_code} {r.text[:120]}")

# ---------------- the UI refresh's seller APIs (API-SELLER.md): notifications, command bar, account, new order, customers,
# campaign failures, consent summary, automations list, rescues, the payment page
UI_OUT = signup("ui-outsider")
UI_AG, UI_MK = member(A["ws"], "agent"), member(A["ws"], "marketer")
UI_CUSTOM = member(A["ws"], "custom")
# notifications (W64): one of A's owner's, written directly; nobody else reads or marks it
UI_NOTE = str(uuid.uuid4())
data_sql(f"insert into notifications_items (id, workspace_id, user_id, kind, event, data, created_at) values ('{UI_NOTE}', '{A['ws']}', '{A['id']}', 'system', 'campaign_finished', '{{}}', now())")
r = pcall("GET", "/v1/notifications", A["token"], A["ws"])
check("a person reads their own notifications", r.status_code == 200 and UI_NOTE in r.text, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", "/v1/notifications", UI_AG["token"], A["ws"])
check("a teammate never sees another person's notifications", r.status_code == 200 and UI_NOTE not in r.text, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", "/v1/notifications", UI_OUT["token"], A["ws"])
check("a non-member cannot read a workspace's notifications", r.status_code in (403, 404), r.status_code)
for who, ws in [(UI_AG, A["ws"]), (UI_OUT, UI_OUT["ws"])]:
    r = pcall("POST", "/v1/notifications/read", who["token"], ws, {"ids": [UI_NOTE], "user_id": A["id"]})
    st = data_sql(f"select read_at is null from notifications_items where id = '{UI_NOTE}'")
    check("marking someone else's notification read (forged id and user) changes nothing", r.status_code == 200 and r.json()["data"]["marked"] == 0 and st == "t", f"{r.status_code} {st} {r.text[:120]}")
r = pcall("PUT", "/v1/notifications/preferences", UI_AG["token"], A["ws"], {"events": {"mentioned": {"in_app": False}}, "user_id": A["id"], "workspace_id": UI_OUT["ws"]})
row = data_sql(f"select count(*) from notifications_preferences where user_id = '{A['id']}'")
check("notification choices are the caller's own, forged user and workspace ignored", r.status_code in (200, 422) and row == "0", f"{r.status_code} {row} {r.text[:120]}")
# add a customer (W10): permission, phones, forged fields
r = pcall("POST", "/v1/contacts", A["token"], A["ws"], {"phone": "01055500077", "name": "UI probe", "workspace_id": UI_OUT["ws"], "blocked_at": "2020-01-01", "id": str(uuid.uuid4())}, IDEM())
UI_CONTACT = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || (blocked_at is null)::text from contacts_contacts where id = '{UI_CONTACT}'")
check("adding a customer ignores forged workspace, id and block", r.status_code == 201 and row == f"{A['ws']}/true", f"{r.status_code} {row} {r.text[:160]}")
r = pcall("POST", "/v1/contacts", UI_MK["token"], A["ws"], {"phone": "01055500078"}, IDEM())
check("a marketer cannot add customers", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/contacts", UI_OUT["token"], A["ws"], {"phone": "01055500079"}, IDEM())
check("a non-member cannot add customers to another workspace", r.status_code in (403, 404), r.status_code)
r = pcall("POST", "/v1/contacts", UI_OUT["token"], UI_OUT["ws"], {"phone": "01055500077"}, IDEM())
check("another workspace's customer number is new in yours (no cross-workspace oracle)", r.status_code == 201, f"{r.status_code} {r.text[:120]}")
r = pcall("GET", f"/v1/contacts?tag={uuid.uuid4()}", UI_OUT["token"], A["ws"])
check("cannot filter another workspace's customers by tag", r.status_code in (403, 404), r.status_code)
# the command bar (M5): only your workspace, only what you may see
r = pcall("GET", "/v1/search?q=UI%20probe", A["token"], A["ws"])
check("the command bar finds your own customer", r.status_code == 200 and UI_CONTACT in r.text, f"{r.status_code} {r.text[:160]}")
r = pcall("GET", "/v1/search?q=UI%20probe", UI_OUT["token"], UI_OUT["ws"])
check("the command bar never finds another workspace's customers", r.status_code == 200 and UI_CONTACT not in r.text, f"{r.status_code} {r.text[:160]}")
r = pcall("GET", "/v1/search?q=UI%20probe", UI_OUT["token"], A["ws"])
check("a non-member cannot search a workspace", r.status_code in (403, 404), r.status_code)
r = pcall("GET", "/v1/search?q=0105550", UI_MK["token"], A["ws"])
check("someone who sees masked phones cannot search by phone prefix", r.status_code == 200 and UI_CONTACT not in r.text, f"{r.status_code} {r.text[:160]}")
r = pcall("GET", "/v1/search?q=UI%20probe", UI_CUSTOM["token"], A["ws"])
check("the command bar shows nothing a role without permissions may not see", r.status_code == 200 and r.json()["data"] == {"customers": None, "orders": None, "conversations": None}, f"{r.status_code} {r.text[:160]}")
r = pcall("GET", "/v1/search?q=' or 1=1 --", A["token"], A["ws"])
check("the command bar treats input as text", r.status_code == 200 and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:120]}")
# risk estimate (W7), consent summary (W33), campaign failures (W32), automations summary (W41), rescues (W9)
for method, path, body, roles in [
    ("POST", "/v1/risk/estimate", {"phone": "01055500077", "total": 1000}, [(UI_MK, 403), (UI_CUSTOM, 403), (UI_AG, 200)]),
    ("GET", "/v1/contacts/consent/summary", None, [(UI_CUSTOM, 403), (UI_MK, 200)]),
    ("GET", f"/v1/campaigns/{uuid.uuid4()}/failures", None, [(UI_CUSTOM, 403), (UI_AG, 403)]),
    ("GET", "/v1/automations/summary", None, [(UI_AG, 403), (UI_CUSTOM, 403), (UI_MK, 200)]),
    ("GET", "/v1/couriers/rescues", None, [(UI_CUSTOM, 403), (UI_AG, 200)]),
]:
    for who, expected in roles:
        r = pcall(method, path, who["token"], A["ws"], body)
        check(f"{method} {path.split('?')[0][:40]} answers {expected} for a {who is UI_AG and 'agent' or who is UI_MK and 'marketer' or 'role without permissions'}", r.status_code == expected, f"{r.status_code} {r.text[:120]}")
    r = pcall(method, path, UI_OUT["token"], A["ws"], body)
    check(f"a non-member cannot {method} {path[:40]} in another workspace", r.status_code in (403, 404), r.status_code)
sql(f"insert into workspaces_roles (id, workspace_id, name, permissions, created_at, updated_at) values ('{(UI_ROLE := str(uuid.uuid4()))}', '{A['ws']}', 'UI order taker', '[\"orders.orders.create\"]', now(), now())")
sql(f"update workspaces_members set custom_role_id = '{UI_ROLE}' where user_id = '{UI_CUSTOM['id']}' and workspace_id = '{A['ws']}'")
r = pcall("POST", "/v1/risk/estimate", UI_CUSTOM["token"], A["ws"], {"phone": "01055500077", "total": 1000})
check("a role that sees masked phones cannot probe numbers with the risk estimate", r.status_code == 403 and r.json().get("code") == "pii-required", f"{r.status_code} {r.text[:120]}")
r = pcall("GET", "/v1/contacts/consent/summary", A["token"], A["ws"])
check("the consent summary stays inside the workspace", r.status_code == 200 and "UI probe" not in pcall("GET", "/v1/contacts/consent/summary", UI_OUT["token"], UI_OUT["ws"]).text, r.status_code)
# the payment page (A14): the token only, nothing personal
r = pcall("GET", f"/v1/orders/{PY_ORDER}/payment-links", A["token"], A["ws"])
UI_TOKEN = next((l["url"].rsplit("/", 1)[-1] for l in r.json().get("data", []) if l.get("url")), None) if r.status_code == 200 else None
if UI_TOKEN:
    r = requests.get(BASE + f"/v1/pay/{UI_TOKEN}", timeout=60)
    check("the payment page shows a link by its token, with nothing personal", r.status_code == 200 and "1055500031" not in r.text and "street" not in r.text.lower() and "no-store" in r.headers.get("Cache-Control", ""), f"{r.status_code} {r.text[:160]}")
for forged in ["A" * 40, "A" * 39, "A" * 41, "' or 1=1 --" + "A" * 29]:
    r = requests.get(BASE + "/v1/pay/" + requests.utils.quote(forged, safe=""), timeout=60)
    check(f"a made-up payment page token shows nothing ({forged[:10]}…)", r.status_code == 404 and "sqlstate" not in r.text.lower(), r.status_code)
# your own account (S1, S2): a throwaway person
UI_ME, UI_OTHER = signup("ui-account"), signup("ui-account-other")
r = pcall("POST", "/v1/auth/password", UI_ME["token"], body={"current_password": "wrong-pass-1", "password": "Probe-pass-456", "password_confirmation": "Probe-pass-456"})
check("changing the password needs the current one", r.status_code == 422, r.status_code)
r = pcall("POST", "/v1/auth/email/change", UI_ME["token"], body={"current_password": "Probe-pass-123", "email": UI_OTHER["email"]})
r2 = pcall("POST", "/v1/auth/email/change", UI_ME["token"], body={"current_password": "Probe-pass-123", "email": "new-" + UI_ME["email"]})
row = sql(f"select count(*) from users where email = '{UI_OTHER['email']}'")
check("asking for another account's email answers like a free one (no enumeration) and takes nothing", r.status_code == r2.status_code == 202
      and set(r.json()["data"]) == set(r2.json()["data"]) and row == "1", f"{r.status_code} {r2.status_code} {row}")
r = pcall("POST", "/v1/auth/email/change", UI_ME["token"], body={"current_password": "Probe-pass-123", "email": '"[x](https://evil.example)"@probe.test'})
check("an address that would print as a link in an email is refused", r.status_code == 422, r.status_code)
r = pcall("POST", "/v1/auth/email/change", UI_ME["token"], body={"current_password": "wrong-pass-1", "email": "new-" + UI_ME["email"]})
check("changing the email needs the password", r.status_code == 422, r.status_code)
for forged in ["A" * 48, "x", "' or 1=1 --"]:
    r = pcall("POST", "/v1/auth/email/confirm", body={"token": forged})
    check(f"a forged email-change link changes nothing ({forged[:8]}…)", r.status_code == 422, r.status_code)
r = pcall("PATCH", "/v1/auth/me", UI_ME["token"], body={"name": "UI Me", "email": "evil@probe.test", "email_verified_at": None})
row = sql(f"select email from users where id = '{UI_ME['id']}'")
check("PATCH /auth/me changes the name, never the email", r.status_code == 200 and row == UI_ME["email"], f"{r.status_code} {row}")
r = pcall("POST", "/v1/auth/sessions/sign-out-others", UI_ME["token"])
r2 = pcall("GET", "/v1/auth/me", UI_OTHER["token"])
check("signing out other devices never signs out another person", r.status_code == 200 and r2.status_code == 200, f"{r.status_code} {r2.status_code}")
r = pcall("GET", "/v1/auth/me", UI_ME["token"])
check("signing out other devices keeps this one", r.status_code == 200 and "pending_email_token" not in r.text, r.status_code)

# ---------------- API round 2 (ui-refresh API-ROUND2.md): orders in the inbox, side panel counts, order filters and
# exports, the confirmation summary, returns, the website chat's shop
R2_OUT, R2_AG, R2_AD, R2_MK, R2_CU = signup("r2-outsider"), member(A["ws"], "agent"), member(A["ws"], "admin"), member(A["ws"], "marketer"), member(A["ws"], "custom")
sql(f"insert into workspaces_roles (id, workspace_id, name, permissions, created_at, updated_at) values ('{(R2_ROLE := str(uuid.uuid4()))}', '{A['ws']}', 'R2 chat only', '[\"inbox.conversations.view\"]', now(), now())")
sql(f"update workspaces_members set custom_role_id = '{R2_ROLE}' where user_id = '{R2_CU['id']}' and workspace_id = '{A['ws']}'")
r = pcall("POST", "/v1/orders", A["token"], A["ws"], {"customer_phone": "01055500091", "customer_name": "Round Two", "items": [{"title": "r2", "quantity": 1, "unit_price": 40000}], "address": {"raw": "12 street, Dokki, Giza"}, "net_profit": {"amount": 1}}, IDEM())
R2_ORDER = r.json()["data"]["id"]
R2_NUMBER = r.json()["data"]["number"]
# who reaches what: (path, statuses by member of A)
for path, roles in [
    ("/v1/inbox/counts", [(R2_AG, 200), (R2_CU, 200), (R2_MK, 403)]),
    ("/v1/inbox/conversations?order=any", [(R2_AG, 200), (R2_CU, 403), (R2_MK, 403)]),
    ("/v1/inbox/conversations?sort=oldest_waiting", [(R2_AG, 200), (R2_CU, 200)]),
    ("/v1/orders/counts", [(R2_AG, 200), (R2_CU, 403)]),
    ("/v1/orders?profit=loss", [(R2_AG, 403), (R2_CU, 403), (A, 200)]),
    ("/v1/orders/exports", [(R2_AG, 403), (R2_CU, 403), (R2_MK, 403), (R2_AD, 200)]),
    ("/v1/confirmation/summary", [(R2_AG, 200), (R2_CU, 403)]),
    ("/v1/returns?kind=return", [(R2_AG, 200), (R2_CU, 403)]),
]:
    for who, expected in roles:
        r = pcall("GET", path, who["token"], A["ws"])
        check(f"GET {path} answers {expected} for {'an agent' if who is R2_AG else 'a chat-only role' if who is R2_CU else 'a marketer' if who is R2_MK else 'an owner or admin'}", r.status_code == expected, f"{r.status_code} {r.text[:140]}")
    r = pcall("GET", path, R2_OUT["token"], A["ws"])
    check(f"a non-member cannot GET {path} of another workspace", r.status_code in (403, 404), r.status_code)
r = pcall("GET", "/v1/inbox/counts", R2_CU["token"], A["ws"])
check("the side panel says nothing about orders to someone who may not see them", r.status_code == 200 and r.json()["data"]["orders"] is None and r.json()["data"]["comments"] is None, f"{r.status_code} {r.text[:200]}")
r = pcall("GET", "/v1/inbox/conversations", R2_CU["token"], A["ws"])
check("conversation rows carry no order for someone who may not see orders", r.status_code == 200 and r.json()["data"] != [] and all("order" not in c for c in r.json()["data"]), f"{r.status_code} {r.text[:160]}")
r = pcall("GET", f"/v1/inbox/conversations/{CON}/messages", R2_CU["token"], A["ws"])
check("a conversation shows no order events or payments to someone who may not see orders", r.status_code == 200 and "order_events" not in r.json() and "payments" not in r.json(), f"{r.status_code} {r.text[:160]}")
r = pcall("GET", "/v1/orders", R2_AG["token"], A["ws"])
check("an agent never sees an order's profit in the list", r.status_code == 200 and "net_profit" not in r.text, f"{r.status_code} {r.text[:120]}")
# the search and the filters: only your own workspace, input is text
r = pcall("GET", "/v1/orders?q=" + requests.utils.quote(R2_NUMBER), A["token"], A["ws"])
check("the orders search finds your own order by its number", r.status_code == 200 and R2_ORDER in r.text, f"{r.status_code} {r.text[:160]}")
for q in [R2_NUMBER, "Round Two", "01055500091"]:
    r = pcall("GET", "/v1/orders?q=" + requests.utils.quote(q), R2_OUT["token"], R2_OUT["ws"])
    check(f"the orders search never finds another workspace's order ({q[:12]})", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:160]}")
    r = pcall("GET", "/v1/orders/counts?q=" + requests.utils.quote(q), R2_OUT["token"], R2_OUT["ws"])
    check(f"the counts never count another workspace's orders ({q[:12]})", r.status_code == 200 and r.json()["data"]["total"] == 0, f"{r.status_code} {r.text[:160]}")
for bad in ["q=%27%20or%201%3D1%20--", "courier=x%27%20or%201%3D1", "payment=cod%27", "source=shopify)%20or%20(1%3D1", "placed_from=2026-01-01%27", "profit=loss%27", "placed_to=9999999-01-01"]:
    for path in ["/v1/orders", "/v1/orders/counts"]:
        r = pcall("GET", f"{path}?{bad}", A["token"], A["ws"])
        check(f"{path}?{bad[:28]} is text or refused, never SQL", r.status_code in (200, 422) and "sqlstate" not in r.text.lower() and (r.status_code == 422 or R2_ORDER not in r.text), f"{r.status_code} {r.text[:140]}")
for path in ["/v1/orders/board?risk=high%27", "/v1/calls?reason=x%27%20or%201%3D1", "/v1/returns?courier=x%27%20or%201%3D1--", "/v1/returns?reason=x%27", "/v1/inbox/conversations?order=any%27", "/v1/inbox/conversations?sort=id;drop",
             "/v1/inbox/conversations?sort=oldest_waiting&cursor=eyJhd2FpdGluZ19zaW5jZSI6IicgLS0iLCJpZCI6IngiLCJfcG9pbnRzVG9OZXh0SXRlbXMiOnRydWV9"]:
    r = pcall("GET", path, A["token"], A["ws"])
    check(f"GET {path[:52]} is refused or finds nothing", r.status_code in (200, 400, 422) and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:140]}")
# several values in one filter: every value is checked, another workspace's ids find nothing there
for value in ["none,any", "awaiting_deposit,high_risk", "none"]:
    r = pcall("GET", f"/v1/inbox/conversations?order={value}", R2_CU["token"], A["ws"])
    check(f"order={value} is refused to someone who may not see orders", r.status_code == 403 and r.json().get("code") == "orders-not-visible", f"{r.status_code} {r.text[:140]}")
for value in [f"assignee=me,{A['id']}", f"tag={TAG},{uuid.uuid4()}", f"team={uuid.uuid4()},{uuid.uuid4()}", f"number={uuid.uuid4()},{uuid.uuid4()}"]:
    r = pcall("GET", f"/v1/inbox/conversations?status=all&{value}", R2_OUT["token"], R2_OUT["ws"])
    check(f"another workspace's ids in a list find nothing ({value[:12]})", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:140]}")
for path in ["/v1/inbox/conversations?tag=" + ",".join(str(uuid.uuid4()) for _ in range(21)), "/v1/inbox/conversations?assignee=me,%27%20or%201%3D1--", "/v1/inbox/conversations?team=none,)%20or%20(1%3D1", "/v1/inbox/conversations?assignee[]=me",
             "/v1/orders?governorate=C,%27%29%20or%201%3D1--", "/v1/orders/counts?governorate=none,X%27", "/v1/orders/board?governorate=C,%27--", "/v1/orders/board?risk=high,low%27"]:
    r = pcall("GET", path, A["token"], A["ws"])
    check(f"GET {path[:60]} is refused", r.status_code == 422 and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:140]}")
# the numbers under filters say no more than the list does
for query in ["order=any", "order=none,awaiting_deposit", "channel=whatsapp&order=none"]:
    r = pcall("GET", f"/v1/inbox/counts?{query}", R2_CU["token"], A["ws"])
    check(f"the counts refuse {query} to someone who may not see orders", r.status_code == 403 and r.json().get("code") == "orders-not-visible", f"{r.status_code} {r.text[:140]}")
r = pcall("GET", "/v1/inbox/counts?channel=whatsapp&status=all", A["token"], A["ws"])
check("the owner's filtered counts include the orders", r.status_code == 200 and isinstance(r.json()["data"]["orders"], dict) and r.json()["data"]["total"] > 0, f"{r.status_code} {r.text[:200]}")
r = pcall("GET", "/v1/inbox/counts?channel=whatsapp&status=all", R2_CU["token"], A["ws"])
check("the same filtered counts, kept for the team, hide the orders from someone who may not see them", r.status_code == 200 and r.json()["data"]["orders"] is None, f"{r.status_code} {r.text[:200]}")
r = pcall("GET", f"/v1/inbox/counts?status=all&snoozed=include&tag={TAG}&assignee={A['id']},unassigned", R2_OUT["token"], R2_OUT["ws"])
check("filtered counts never count another workspace's conversations", r.status_code == 200 and r.json()["data"]["total"] == 0 and r.json()["data"]["teammates"] == [], f"{r.status_code} {r.text[:200]}")
r = pcall("GET", "/v1/inbox/counts?channel=whatsapp", R2_OUT["token"], A["ws"])
check("a non-member cannot GET another workspace's filtered counts", r.status_code in (403, 404), r.status_code)
for query in ["assignee=me,%27--", "tag=x%27", "sort=id;drop", "order=any%27", "status=open%27%20or%201%3D1"]:
    r = pcall("GET", f"/v1/inbox/counts?{query}", A["token"], A["ws"])
    check(f"the counts refuse {query[:24]}", r.status_code == 422 and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:140]}")
r = pcall("GET", "/v1/orders?governorate=C,GZ,none", R2_OUT["token"], R2_OUT["ws"])
check("the governorate filter never finds another workspace's order", r.status_code == 200 and r.json()["data"] == [], f"{r.status_code} {r.text[:140]}")
# saved views, shared with the team: whose they are, forged fields, another workspace
for base, extra in [("/v1/inbox/views", {}), ("/v1/order-views", {"kind": "orders"}), ("/v1/order-views", {"kind": "board"})]:
    what = f"{base} {extra.get('kind', '')}".strip()
    listed = base + ("?kind=" + extra["kind"] if extra else "")
    r = pcall("POST", base, R2_AG["token"], A["ws"], {"name": f"shared-{uuid.uuid4().hex[:6]}", "filters": {}, "shared": True, "user_id": A["id"], "workspace_id": R2_OUT["ws"], **extra})
    V_SHARED = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
    row = data_sql(f"select user_id || ' ' || workspace_id from {'orders_saved_views' if extra else 'inbox_saved_views'} where id = '{V_SHARED}'")
    check(f"{what}: a view is its maker's, whatever the body says", r.status_code == 201 and row == f"{R2_AG['id']} {A['ws']}", f"{r.status_code} {row}")
    r = pcall("POST", base, R2_AG["token"], A["ws"], {"name": f"private-{uuid.uuid4().hex[:6]}", "filters": {}, **extra})
    V_PRIVATE = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
    r = pcall("GET", listed, A["token"], A["ws"])
    check(f"{what}: the team sees the shared view, never the private one", r.status_code == 200 and V_SHARED in r.text and V_PRIVATE not in r.text, f"{r.status_code} {r.text[:160]}")
    r = pcall("GET", listed, R2_OUT["token"], R2_OUT["ws"])
    check(f"{what}: another workspace sees neither", r.status_code == 200 and V_SHARED not in r.text and V_PRIVATE not in r.text, f"{r.status_code} {r.text[:160]}")
    r = pcall("PATCH", f"{base}/{V_SHARED}", A["token"], A["ws"], {"name": "taken", "shared": False})
    check(f"{what}: PATCH on a teammate's shared view is refused, for the owner too", r.status_code == 403 and r.json().get("code") == "not-your-view", f"{r.status_code} {r.text[:140]}")
    for method, body in [("PATCH", {"name": "taken", "shared": False}), ("DELETE", None)]:
        r = pcall(method, f"{base}/{V_PRIVATE}", A["token"], A["ws"], body)
        check(f"{what}: {method} on a teammate's private view finds nothing, for the owner too", r.status_code == 404, r.status_code)
        for v in (V_SHARED, V_PRIVATE):
            r = pcall(method, f"{base}/{v}", R2_OUT["token"], R2_OUT["ws"], body)
            check(f"{what}: IDOR {method} from another workspace", r.status_code == 404, f"{r.status_code} {r.text[:140]}")
    r = pcall("GET", listed, R2_OUT["token"], A["ws"])
    check(f"{what}: a non-member cannot list them", r.status_code in (403, 404), r.status_code)
    # deleting a shared one: its maker, owners and admins, nobody else; the audit log says whose it was
    r = pcall("POST", base, A["token"], A["ws"], {"name": f"owners-{uuid.uuid4().hex[:6]}", "filters": {}, "shared": True, **extra})
    V_OWNERS = r.json()["data"]["id"] if r.status_code == 201 else str(uuid.uuid4())
    r = pcall("DELETE", f"{base}/{V_OWNERS}", R2_AG["token"], A["ws"])
    check(f"{what}: an agent cannot delete a shared view of somebody else", r.status_code == 403 and r.json().get("code") == "not-your-view", f"{r.status_code} {r.text[:140]}")
    r = pcall("DELETE", f"{base}/{V_SHARED}", R2_OUT["token"], A["ws"])
    check(f"{what}: a non-member cannot delete a shared view", r.status_code in (403, 404), r.status_code)
    r = pcall("DELETE", f"{base}/{V_SHARED}", R2_AD["token"], A["ws"])
    row = sql(f"select count(*) from workspaces_audit_events where workspace_id = '{A['ws']}' and actor_id = '{R2_AD['id']}' and action = '{'orders' if extra else 'inbox'}.view_deleted' and data->>'view_id' = '{V_SHARED}' and data->>'author_id' = '{R2_AG['id']}'")
    check(f"{what}: an admin deletes a teammate's shared view, and the audit log says so", r.status_code == 204 and row == "1", f"{r.status_code} {row}")
for method in ("GET", "POST"):
    r = pcall(method, "/v1/order-views", R2_CU["token"], A["ws"], {"name": "x", "filters": {}})
    check(f"{method} /v1/order-views needs permission to see orders", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/inbox/views", A["token"], A["ws"], {"name": "a search", "filters": {"q": "01000000001"}, "shared": True})
check("a view with a search (a phone) is never shared", r.status_code == 422 and r.json().get("code") == "search-not-shareable", f"{r.status_code} {r.text[:140]}")
for filters in [{"q": "x' or 1=1"}, {"phone": "0100000"}, {"contact_id": str(uuid.uuid4())}, {"status": "new' --"}, {"placed": "today'"}, {"governorate": "C,' or 1=1"}, "x", [1]]:
    r = pcall("POST", "/v1/order-views", A["token"], A["ws"], {"name": "bad", "filters": filters})
    check(f"an orders view refuses {str(filters)[:36]}", r.status_code == 422 and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:140]}")
for path in ["/v1/orders?placed=today%27", "/v1/orders/board?placed=x", "/v1/order-views?kind=board%27--"]:
    r = pcall("GET", path, A["token"], A["ws"])
    check(f"GET {path[:44]} is refused", r.status_code == 422 and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:140]}")
# exports: owners and admins, forged fields, another workspace, the daily limit
r = pcall("POST", "/v1/orders/exports", R2_AG["token"], A["ws"], {"kind": "orders"}, headers=IDEM())
check("an agent cannot export orders", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/orders/exports", R2_OUT["token"], A["ws"], {"kind": "orders"}, headers=IDEM())
check("a non-member cannot export another workspace's orders", r.status_code in (403, 404), r.status_code)
r = pcall("POST", "/v1/orders/exports", R2_AD["token"], A["ws"], {"kind": "orders"})
check("an orders export needs an Idempotency-Key", r.status_code == 400, r.status_code)
r = pcall("POST", "/v1/orders/exports", R2_AD["token"], A["ws"], {"kind": "orders", "status": "new", "workspace_id": R2_OUT["ws"], "requested_by": R2_OUT["id"], "path": "../../.env", "disk": "s3", "filters": {"stages": ["x"]}}, headers=IDEM())
R2_EXP = r.json()["data"]["id"] if r.status_code == 202 else str(uuid.uuid4())
row = data_sql(f"select workspace_id || '/' || requested_by || '/' || disk || '/' || coalesce(path, '') || '/' || filters::text from orders_exports where id = '{R2_EXP}'")
check("an orders export ignores a forged workspace, requester, disk, path and raw filters", r.status_code == 202 and row.startswith(f"{A['ws']}/{R2_AD['id']}/local/") and ".env" not in row and "stages" not in row, f"{r.status_code} {row} {r.text[:140]}")
r = pcall("POST", "/v1/orders/exports", R2_AD["token"], A["ws"], {"kind": "users"}, headers=IDEM())
check("only orders and the board can be exported", r.status_code == 422, r.status_code)
for who, ws, expected in [(R2_OUT, R2_OUT["ws"], (404,)), (R2_OUT, A["ws"], (403, 404)), (R2_AG, A["ws"], (403,)), (R2_AD, A["ws"], (410,))]:
    r = pcall("GET", f"/v1/orders/exports/{R2_EXP}/download", who["token"], ws)
    check(f"an export is downloaded only by its workspace's admins, once ready ({'/'.join(map(str, expected))})", r.status_code in expected, f"{r.status_code} {r.text[:120]}")
# a file with phones in clear isn't for someone who may export but sees phones masked
R2_XR, R2_XM = str(uuid.uuid4()), member(A["ws"], "custom")
sql(f"insert into workspaces_roles (id, workspace_id, name, permissions, created_at, updated_at) values ('{R2_XR}', '{A['ws']}', 'R2 exports masked', '[\"orders.orders.view\", \"orders.orders.export\"]', now(), now())")
sql(f"update workspaces_members set custom_role_id = '{R2_XR}' where user_id = '{R2_XM['id']}' and workspace_id = '{A['ws']}'")
data_sql(f"update orders_exports set status = 'ready', path = 'order-exports/none.csv', with_phones = true, expires_at = now() + interval '1 hour' where id = '{R2_EXP}'")
r = pcall("GET", f"/v1/orders/exports/{R2_EXP}/download", R2_XM["token"], A["ws"])
check("an export with phones in clear is refused to someone who sees them masked", r.status_code == 403 and "export-not-visible" in r.text, f"{r.status_code} {r.text[:140]}")
data_sql(f"update orders_exports set status = 'expired', path = null where id = '{R2_EXP}'")
# bulk "add to call queue": permission, another workspace's order
r = pcall("POST", "/v1/confirmation/bulk", R2_CU["token"], A["ws"], {"action": "call", "order_ids": [R2_ORDER]}, headers=IDEM())
check("a chat-only role cannot put orders in the call queue", r.status_code == 403, r.status_code)
r = pcall("POST", "/v1/confirmation/bulk", R2_OUT["token"], R2_OUT["ws"], {"action": "call", "order_ids": [R2_ORDER]}, headers=IDEM())
check("IDOR bulk call on another workspace's order", (r.status_code == 200 and r.json()["data"][0]["result"] == "not_found") and data_sql(f"select count(*) from confirmation_calls where order_id = '{R2_ORDER}'") == "0", f"{r.status_code} {r.text[:140]}")
# the website chat: the shop's name, a first name only, no logo from anywhere but https
r = visitor("POST", f"/webchat/{WKEY}/session")
check("the website chat names the shop, and nothing else of it", r.status_code == 201 and set(r.json()["data"]["shop"]) == {"name", "logo_url"} and A["ws"] not in r.text, f"{r.status_code} {r.text[:200]}")
R2_WID = data_sql(f"select id from channels_accounts where workspace_id = '{A['ws']}' and external_id = '{WKEY}'")
for bad in ["javascript:alert(1)", "http://shop.example/l.png", "data:image/svg+xml;base64,PHN2Zz4=", "//evil.example/x.png"]:
    r = pcall("PATCH", f"/v1/channels/web-widgets/{R2_WID}", A["token"], A["ws"], {"logo_url": bad})
    check(f"a widget's logo must be an https address ({bad[:16]})", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
r = pcall("PATCH", f"/v1/channels/web-widgets/{R2_WID}", R2_OUT["token"], R2_OUT["ws"], {"logo_url": "https://evil.example/x.png"})
check("IDOR a widget's logo from another workspace", r.status_code == 404, r.status_code)
data_sql(f"insert into channels_messages (id, workspace_id, account_id, identity_id, channel, direction, type, body, status, sent_by, automatic, created_at) select gen_random_uuid(), workspace_id, account_id, identity_id, channel, 'out', 'text', '{{\"text\": \"r2 answer\"}}', 'sent', '{A['id']}', false, now() from channels_messages where workspace_id = '{A['ws']}' and channel = 'webchat' and direction = 'in' limit 1")
sql(f"update users set name = 'Alice Familyname' where id = '{A['id']}'")
r = visitor("GET", f"/webchat/{WKEY}/messages", token=VT)
check("a visitor learns who answered by first name only", r.status_code == 200 and any(m["agent"] == "Alice" for m in r.json()["data"]) and "Familyname" not in r.text and A["id"] not in r.text and "seen_up_to" in r.json()["meta"], f"{r.status_code} {r.text[:240]}")

# ---------------- API round 3 (ui-refresh API-ROUND3.md): the customer export's file, orders by id, one payment, versions,
# reassigning, tracking, the sign-in device
R3_OUT, R3_AG, R3_AG2 = signup("r3-outsider"), member(A["ws"], "agent"), member(A["ws"], "agent")
# a customers' file with phones in clear isn't for someone who may export but sees them masked
R3_XR, R3_XM, R3_EXP = str(uuid.uuid4()), member(A["ws"], "custom"), str(uuid.uuid4())
sql(f"insert into workspaces_roles (id, workspace_id, name, permissions, created_at, updated_at) values ('{R3_XR}', '{A['ws']}', 'R3 contact exports', '[\"contacts.contacts.view\", \"contacts.contacts.export\"]', now(), now())")
sql(f"update workspaces_members set custom_role_id = '{R3_XR}' where user_id = '{R3_XM['id']}' and workspace_id = '{A['ws']}'")
for clear in ("true", "null"):  # null: a file the previous release built
    data_sql(f"insert into contacts_exports (id, workspace_id, requested_by, status, disk, path, with_pii, expires_at, created_at) values ('{R3_EXP}', '{A['ws']}', '{A['id']}', 'ready', 'local', 'contact-exports/none.csv', {clear}, now() + interval '1 hour', now() - interval '2 days') on conflict (id) do update set with_pii = {clear}")
    r = pcall("GET", f"/v1/contacts/exports/{R3_EXP}/download", R3_XM["token"], A["ws"])
    check(f"a customer export with phones in clear is refused to someone who sees them masked ({clear})", r.status_code == 403 and "export-not-visible" in r.text, f"{r.status_code} {r.text[:140]}")
r = pcall("GET", f"/v1/contacts/exports/{R3_EXP}/download", R3_OUT["token"], R3_OUT["ws"])
check("IDOR a customer export of another workspace", r.status_code == 404, r.status_code)
data_sql(f"update contacts_exports set status = 'expired', path = null where id = '{R3_EXP}'")
# many orders by id: only your own workspace's, permission, input is ids
r = pcall("GET", f"/v1/orders/by-ids?ids={R2_ORDER}", A["token"], A["ws"])
check("orders are read by id", r.status_code == 200 and [o["id"] for o in r.json()["data"]] == [R2_ORDER], f"{r.status_code} {r.text[:140]}")
r = pcall("GET", f"/v1/orders/by-ids?ids={R2_ORDER}", R3_OUT["token"], R3_OUT["ws"])
check("IDOR orders by id from another workspace: missing, like an id nobody has", r.status_code == 200 and r.json() == {"data": [], "meta": {"missing": [R2_ORDER]}}, f"{r.status_code} {r.text[:140]}")
for who, ws, expected in [(R3_OUT, A["ws"], (403, 404)), (R2_CU, A["ws"], (403,))]:
    r = pcall("GET", f"/v1/orders/by-ids?ids={R2_ORDER}", who["token"], ws)
    check(f"orders by id need a member who may see orders ({expected[0]})", r.status_code in expected, r.status_code)
for bad in ["", "ids=", "ids=x%27%20or%201%3D1", "ids[]=" + R2_ORDER, "ids=" + ",".join(str(uuid.uuid4()) for _ in range(101))]:
    r = pcall("GET", f"/v1/orders/by-ids?{bad}", A["token"], A["ws"])
    check(f"orders by id refuse what isn't 1 to 100 ids ({bad[:16]})", r.status_code == 422 and "sqlstate" not in r.text.lower(), f"{r.status_code} {r.text[:120]}")
# one payment: whether a checkout was paid; owners and admins of its workspace only, never the checkout's address
R3_PAY = data_sql(f"select id from billing_payments where workspace_id = '{A['ws']}' limit 1")
if R3_PAY == "":
    R3_INV, R3_PAY = data_sql(f"select id from billing_invoices where workspace_id = '{A['ws']}' limit 1"), str(uuid.uuid4())
    data_sql(f"insert into billing_payments (id, workspace_id, invoice_id, gateway, method, status, amount, currency, checkout_url, created_at, updated_at) values ('{R3_PAY}', '{A['ws']}', '{R3_INV}', 'fake', 'checkout', 'pending', 100, 'EGP', 'https://pay.example/secret', now(), now())")
r = pcall("GET", f"/v1/billing/payments/{R3_PAY}?status=paid", A["token"], A["ws"])
truth = data_sql(f"select status from billing_payments where id = '{R3_PAY}'")
check("a payment's state is the gateway's, not the address's", r.status_code == 200 and r.json()["data"]["status"] == truth and "checkout_url" not in r.text and "reference" not in r.text, f"{r.status_code} {truth} {r.text[:160]}")
for who, ws, expected in [(R3_OUT, R3_OUT["ws"], (404,)), (R3_OUT, A["ws"], (403, 404)), (R3_AG, A["ws"], (403,))]:
    r = pcall("GET", f"/v1/billing/payments/{R3_PAY}", who["token"], ws)
    check(f"a payment is read only by its workspace's owners and admins ({'/'.join(map(str, expected))})", r.status_code in expected, r.status_code)
# a change on an old version changes nothing
r = pcall("POST", "/v1/automations", A["token"], A["ws"], {"name": "R3", "revision": "forged"})
R3_AUTO, R3_REV = r.json()["data"]["id"], r.json()["data"]["revision"]
r = pcall("PATCH", f"/v1/automations/{R3_AUTO}", A["token"], A["ws"], {"name": "R3 b", "expected_revision": R3_REV})
r2 = pcall("PATCH", f"/v1/automations/{R3_AUTO}", A["token"], A["ws"], {"name": "R3 c", "expected_revision": R3_REV})
check("an automation is not saved over a newer one", r.status_code == 200 and r2.status_code == 409 and r2.json()["code"] == "automation-changed" and r2.json()["current"]["name"] == "R3 b", f"{r.status_code} {r2.status_code} {r2.text[:160]}")
r = pcall("PATCH", f"/v1/automations/{R3_AUTO}", R3_OUT["token"], R3_OUT["ws"], {"name": "x", "expected_revision": "nope"})
check("the version check never shows another workspace's automation", r.status_code == 404 and "R3 b" not in r.text, f"{r.status_code} {r.text[:120]}")
# reassigning: the check tells who has the chat only to people who may see it
r = pcall("PATCH", f"/v1/inbox/conversations/{CON}", A["token"], A["ws"], {"assignee_id": R3_AG["id"]})
r2 = pcall("PATCH", f"/v1/inbox/conversations/{CON}", R3_AG2["token"], A["ws"], {"assignee_id": R3_AG2["id"], "expected_user_id": None})
check("a chat somebody picked up meanwhile is not taken from them", r.status_code == 200 and r2.status_code == 409 and r2.json()["current"]["assignee_id"] == R3_AG["id"], f"{r.status_code} {r2.status_code} {r2.text[:140]}")
r = pcall("PATCH", f"/v1/inbox/conversations/{CON}", R3_AG2["token"], A["ws"], {"assignee_id": R3_AG2["id"], "expected_user_id": R3_AG["id"]})
check("knowing who has a chat is not the permission to take it", r.status_code == 403, r.status_code)
r = pcall("PATCH", f"/v1/inbox/conversations/{CON}", R3_OUT["token"], R3_OUT["ws"], {"assignee_id": None, "expected_user_id": None})
check("IDOR reassigning another workspace's chat", r.status_code == 404 and R3_AG["id"] not in r.text, r.status_code)
pcall("PATCH", f"/v1/inbox/conversations/{CON}", A["token"], A["ws"], {"assignee_id": None})
# what the shop links to is one of two words, never an address
r = pcall("PUT", "/v1/couriers/settings", A["token"], A["ws"], {"tracking_link": "https://evil.example"})
check("the tracking link is the courier's or Trik's, never an address", r.status_code == 422, f"{r.status_code} {r.text[:120]}")
# the devices an account signed in from: hashes only, never a name or an address
rows = sql(f"select count(*) || '/' || count(*) filter (where device_hash ~ '^[0-9a-f]{{64}}$') from identity_sign_in_devices")
check("sign-in devices are kept as hashes only", rows.split("/")[0] == rows.split("/")[1] and rows != "0/0", rows)

# the marketing site's count (#177): public, totals only, and nothing a caller sends but the event and a clean name
SV = {"User-Agent": "Mozilla/5.0 (Linux; Android 14) Chrome/131.0 Mobile"}
SV_NAME = "probe-" + "".join(chr(ord("g") + int(c, 16)) for c in uuid.uuid4().hex[:8])


def sv_rows(where):
    return sql(f"select coalesce(sum(visits), 0) || '/' || coalesce(sum(pages), 0) || '/' || coalesce(sum(whatsapp), 0) from platform_site_visits where {where}")


r = call("POST", "/v1/site/events", body={"event": "visit", "source": SV_NAME, "visits": 9999, "whatsapp": 9999, "day": "2020-01-01"}, headers=SV)
counted, forged = sv_rows(f"source = '{SV_NAME}'"), sv_rows("day = '2020-01-01'")
check("a site event counts one, whatever else is sent, and sets no cookie", r.status_code == 204 and not r.cookies and counted == "1/1/0" and forged == "0/0/0", f"{r.status_code} {counted} {forged}")
for bad in ("a' or 1=1 --", "<script>alert(1)</script>", "call-01012345678", "*", "x" * 41, ["a"], {"a": 1}):
    r = call("POST", "/v1/site/events", body={"event": "visit", "source": bad}, headers=SV)
    check(f"a site event refuses the name {str(bad)[:24]!r}", r.status_code == 422, r.status_code)
r = requests.post(BASE + "/v1/site/events", data={"event": "visit", "source": SV_NAME}, headers=SV, timeout=60)
counted = sv_rows(f"source = '{SV_NAME}'")
check("a form from another site can't add to the count", r.status_code == 415 and counted == "1/1/0", f"{r.status_code} {counted}")
r = requests.post(BASE + "/v1/site/events", data=f'{{"event":"visit","source":"{SV_NAME}"}}', headers={**SV, "Content-Type": "text/plain; x=/json"}, timeout=60)
counted = sv_rows(f"source = '{SV_NAME}'")
check("nor plain text that calls itself JSON in a parameter (browsers send it without a preflight)", r.status_code == 415 and counted == "1/1/0", f"{r.status_code} {counted}")
r = requests.options(BASE + "/v1/site/events", headers={"Origin": "https://evil.example", "Access-Control-Request-Method": "POST", "Access-Control-Request-Headers": "content-type"})
check("a browser on another site may not send it as JSON", r.headers.get("Access-Control-Allow-Origin") not in ("*", "https://evil.example"), r.headers.get("Access-Control-Allow-Origin"))

# ---------------- transport and browser
r = requests.options(BASE + "/v1/auth/login", headers={"Origin": "https://evil.example", "Access-Control-Request-Method": "POST"})
check("CORS does not allow arbitrary origins", r.headers.get("Access-Control-Allow-Origin") not in ("*", "https://evil.example"), r.headers.get("Access-Control-Allow-Origin"))
r = requests.options(BASE + "/v1/auth/login", headers={"Origin": "http://localhost:3000", "Access-Control-Request-Method": "POST"})
check("CORS allows the web app with credentials", r.headers.get("Access-Control-Allow-Origin") == "http://localhost:3000" and r.headers.get("Access-Control-Allow-Credentials") == "true", dict(r.headers))
r = call("GET", "/healthz")
check("nosniff header set", r.headers.get("X-Content-Type-Options") == "nosniff", r.headers.get("X-Content-Type-Options"))
r = call("GET", "/v1/does-not-exist")
check("errors do not leak internals", "vendor/" not in r.text and "Stack" not in r.text, r.text[:200])

fails = [n for n, ok, _ in results if not ok]
print(f"\n{len(results) - len(fails)} passed, {len(fails)} failed")
sys.exit(len(fails))
