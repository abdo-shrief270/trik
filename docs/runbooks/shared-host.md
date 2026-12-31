# Another app on the Trik server (shared host)

Port 443 on this server belongs to Trik's edge (Caddy, `infra/edge`). Another app on the same server is served
**through** that edge: the edge joins the app's Docker network and forwards its domains to it. The app's domains,
certificate and routing live only in the server's settings (`/root/trik-ops`), never in Trik's code.

## How it fits the server's rules
- **DNS on Cloudflare, proxied.** The firewall lets only Cloudflare reach 443, and port 80 is closed: a domain
  pointed straight at the IP does not work, and would publish the server's IP.
- **TLS with a Cloudflare Origin Certificate**, SSL mode "Full (strict)". The edge has automatic certificates off.
- **Its own network**, joined by the edge (and by the app's entry container). Pick a subnet that isn't Trik's
  `172.30.0.0/24`.

## Adding an app
1. **Cloudflare:** add the domain, move its nameservers, create its records as **proxied** A records to the
   server's IP, set SSL to "Full (strict)", and create an **Origin Certificate** for `domain` and `*.domain`.
2. **The vault** (`ansible-vault edit vault.yml` in `/root/trik-ops/infra/ansible`):
   ```yaml
   shared_site_certs:
     myapp:
       pem: |
         -----BEGIN CERTIFICATE----- …
       key: |
         -----BEGIN PRIVATE KEY----- …
   ```
3. **The server's vars** (`/root/trik-ops/infra/ansible/vars.yml`):
   ```yaml
   shared_sites:
     - name: myapp
       network: myapp-edge
       subnet: 172.31.231.0/24
       caddy: |
         myapp.com, www.myapp.com {
           tls /certs/shared/myapp.pem /certs/shared/myapp.key
           request_body {
             max_size 60MB
           }
           reverse_proxy myapp-edge:80
         }
   ```
4. **Apply:** `ansible-playbook … --tags shared_sites`. This creates the network, writes `sites/myapp.caddy`, the
   certificate and `compose.override.yml`, and recreates the edge (a few seconds of downtime for every site on it).
   The edge image must already load site files (`import /etc/caddy/sites/*.caddy`, Trik v1.3.1 and later).
5. **The app** puts its entry container on that network under the name the site block uses (for example
   `myapp-edge`), and stays off port 443.

## A front door of its own
A server can have one small front door that belongs to no app: it takes port 443, and Trik's edge becomes one of the entries behind it. A Trik deploy then
no longer pauses the apps whose sites moved to the door; those still in `shared_sites` pause as before. In the server's vars:
```yaml
front_door:
  network: trik-edge        # the Docker network between the door and Trik's edge. Only these two may join it. Not one of `shared_sites`
  subnet: 172.31.221.0/24   # its range; the door's owner creates the network with it
  address: 172.31.221.250   # the door's fixed address there: from it alone the edge believes CF-Connecting-IP, as it does from Cloudflare
  port: 8443                # where the edge listens then, on the server itself only (8443 without this line)
```
**What the door must do:** pass Trik's names on over TLS with the name kept (`https://trik-edge:443`, SNI and Host = the visitor's host), and write `CF-Connecting-IP` itself: what
Cloudflare said when the request came from Cloudflare's ranges, else the address it came from. Never what a caller wrote: other containers on the server can reach the door.

**Before the switch:** the Trik release that runs, and the one before it, must know `FRONT_DOOR_RANGE` (the first release after v1.15.0). An older edge ignores it, and all visitors share
one address for the rate limits; so after the switch, never go back to an older release.

**The order**, in one sitting, with no Trik deploy in between:
1. The door runs on another port with all its entries. `front_door` goes into the vars.
2. `--tags shared_sites`: the edge joins the door's network. It is made anew for that, a pause of seconds, and keeps port 443.
3. Every name, Trik's too, is asked through the door's other port. If one doesn't answer, stop here: nothing has moved.
   To stop: `front_door: {}`, then `--tags shared_sites`. **Never leave it in the vars:** the next `--tags app` would write the new port, and the next Trik deploy would leave port 443 empty.
4. `--tags app` writes `EDGE_BIND`, `EDGE_PORT` and `FRONT_DOOR_RANGE` into `.env`. Nothing restarts.
5. `docker compose up -d --no-deps edge` in `infra/production`: the edge leaves port 443, **which is empty from here.**
6. The door takes port 443 at once. Now look at the visitor's address in Trik's log: before step 5 the edge doesn't believe the door.

A later change of the address or the port: `--tags shared_sites` (it checks them), `--tags app`, then step 5's command.
**The way back:** `front_door: {}` and `--tags app`, which restarts nothing; the door leaves port 443; at once `--tags shared_sites`, which makes the edge anew on port 443. Do this before the door's network is ever removed.

## Its deploy login (optional)
If the app deploys over SSH from its CI, give it a user of its own, never Trik's `deploy` (which has sudo):
```yaml
app_users:
  - name: myapp
    keys: ["ssh-ed25519 AAAA… myapp-ci"]
    owns: /srv/myapp
```
`--tags ssh` creates the user (keys only, no sudo, in the `docker` group), allows it in SSH, and gives it the app's
folder (except a `documents` folder, which stays with the app's container user). Its CI then uses `DEPLOY_USER=myapp`
and `DEPLOY_KNOWN_HOSTS` from `ssh-keyscan <server>`. Docker access is root-equivalent on any host: only for apps you
trust.

## Removing an app
Remove it from `shared_sites` and apply again: its site file goes, and the override drops its network. Delete the
Docker network after the app's containers are gone.

## Things to keep in mind
- **Every site restarts together:** a Trik deploy recreates the edge, so the other app blips for a few seconds too.
- **Resources:** give the other app's containers CPU and memory limits, so they can't starve Trik's queues.
- **Backups:** Trik's backups (pgBackRest) cover only Trik's database. The other app needs its own.
- **Access:** root on this server can read every app's data. Sensitive data needs its owner's written agreement to
  share a server.
