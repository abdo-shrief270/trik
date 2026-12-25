# Edge and proxy setup

> **The live configuration is [`infra/edge/Caddyfile`](../../infra/edge/Caddyfile)** (the `trik-edge` image,
> see [deploy.md](deploy.md)). There the edge is its own container on a fixed address and the API trusts only
> it: `TRUSTED_PROXIES=172.30.0.250` (`172.30.0.10` until v1.9.2; Ansible writes the same address for both). The principles below still apply; the snippets are the original sketch.

**No site answers after a deploy or a restart of the server or Docker, and `docker compose ps -a` shows the edge as created or exited ("Address already in use")?** Another container got
the edge's address first; the edge doesn't try again by itself. It happened with the deploy of v1.9.2 (2026-12-25, five minutes without Trik): the API sat on `172.30.0.10`, and this
repaired it. In `/srv/trik/infra/production`:

```bash
docker compose stop api                  # after a deploy it is the API; if the next line still fails: docker compose stop (Trik only)
docker compose up -d --no-deps edge      # the edge first
docker compose up -d
```

Then look at `cat .live_tag`: it must name the release that runs (`docker compose ps`), because a deploy that fails goes back to that one. v1.9.2's deploy stopped before it wrote it.

v1.11.0's Ansible files (`--tags app`) end it for good: the edge moves to `172.30.0.250`, which Docker gives to nobody else (CI shows both after a restart of Docker).

Traffic path: **Cloudflare → Caddy (same host as the app, TLS) → Octane on 127.0.0.1:8080**.

The app trusts `X-Forwarded-*` only from `TRUSTED_PROXIES` (default `127.0.0.1,::1`). This matters:

- If the proxy isn't trusted, every user shares the proxy's IP, so rate limits and lockouts hit everyone at once.
- If everyone is trusted, clients can fake their IP.

## Caddy

```caddyfile
{
    servers {
        # real client IP from Cloudflare, only when the request comes from Cloudflare
        trusted_proxies static 173.245.48.0/20 103.21.244.0/22 103.22.200.0/22 103.31.4.0/22 141.101.64.0/18 108.162.192.0/18 190.93.240.0/20 188.114.96.0/20 197.234.240.0/22 198.41.128.0/17 162.158.0.0/15 104.16.0.0/13 104.24.0.0/14 172.64.0.0/13 131.0.72.0/22
        client_ip_headers CF-Connecting-IP
    }
}

api.trik.chat {
    request_body {
        max_size 2MB
    }
    @webhooks path /webhooks/*
    request_body @webhooks {
        max_size 1MB
    }
    reverse_proxy 127.0.0.1:8080   # sets X-Forwarded-For/Proto/Host from the client IP Caddy resolved
    header Strict-Transport-Security "max-age=31536000; includeSubDomains"
}
```

- Re-check the Cloudflare ranges against https://www.cloudflare.com/ips/ when setting up (they change rarely).
- The app port (8080) listens on 127.0.0.1 only, so nothing reaches it without Caddy.
- Firewall: 443 open; everything else on the WireGuard network (#360).
