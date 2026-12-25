"""Meta, for test-go-services.sh: customers who write 1, 2, 3… to one number, one message after the other, through the edge.

    test-go-services.py <port> <file> <number id> <app secret> [--retry]

Runs until <file>.stop exists, then writes <file>: how many messages each customer got a 200 for, how many calls failed (other
answers, broken connections), and the same for a second site behind the same edge. A message that failed is sent again until
it is taken, as Meta does; a customer's next message waits for it, so the order to expect is known.
"""
import hashlib, hmac, http.client, json, os, socket, ssl, sys, threading, time

port, out, number, secret = int(sys.argv[1]), sys.argv[2], sys.argv[3], sys.argv[4].encode()
CUSTOMERS = 6
tls = ssl._create_unverified_context()
lock = threading.Lock()
taken, failed, other, slow = {}, [], {"ok": 0, "failed": 0}, []


def connect(host):
    c = http.client.HTTPSConnection(host, port, timeout=30, context=tls)
    c.auto_open = 0  # never by itself: it would look the name up and leave this machine
    c.sock = tls.wrap_socket(socket.create_connection(("127.0.0.1", port), 30), server_hostname=host)
    return c


def call(state, host, method, path, body=None, headers={}):
    """One call on a kept connection. 0: no answer."""
    began = time.time()
    try:
        state["c"] = state.get("c") or connect(host)
        state["c"].request(method, path, body, headers)
        r = state["c"].getresponse()
        r.read()
        with lock:
            slow.append(time.time() - began)
        return r.status
    except (OSError, http.client.HTTPException):
        state.pop("c", None)
        return 0


def customer(i):
    phone, state, n = f"2010{number[-5:]}{i:03d}", {}, 0
    while not os.path.exists(out + ".stop"):
        n += 1
        body = json.dumps({"object": "whatsapp_business_account", "entry": [{"id": "1", "changes": [{"field": "messages", "value": {
            "messaging_product": "whatsapp", "metadata": {"phone_number_id": number}, "contacts": [{"profile": {"name": f"C{i}"}, "wa_id": phone}],
            "messages": [{"from": phone, "id": f"wamid.{number}.{i}.{n}", "timestamp": str(int(time.time())), "type": "text", "text": {"body": str(n)}}]}}]}]}).encode()
        headers = {"Content-Type": "application/json", "X-Hub-Signature-256": "sha256=" + hmac.new(secret, body, hashlib.sha256).hexdigest()}
        while (status := call(state, "api.go.test", "POST", "/webhooks/whatsapp/meta_cloud", body, headers)) != 200:
            with lock:
                failed.append(status)
            time.sleep(0.5)
        with lock:
            taken[phone] = n
        time.sleep(0.1)


def neighbour():
    state = {}
    while not os.path.exists(out + ".stop"):
        status = call(state, "neighbour.test", "GET", "/")
        with lock:
            other["ok" if status == 200 else "failed"] += 1
        time.sleep(0.05)


threads = [threading.Thread(target=customer, args=(i,)) for i in range(CUSTOMERS)] + [threading.Thread(target=neighbour)]
for t in threads:
    t.start()
for t in threads:
    t.join()
with open(out, "w") as f:
    json.dump({"taken": taken, "failed": failed, "neighbour": other, "slowest": round(max(slow, default=0), 2), "slow": sum(t > 1 for t in slow)}, f)
