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
no longer pauses the other apps. In the server's vars:
```yaml
front_door:
  network: trik-edge        # the Docker network between the door and Trik's edge; the door's owner creates it
  subnet: 172.31.221.0/24   # its range: from there the edge believes CF-Connecting-IP, as it does from Cloudflare
```
`--tags app` writes `EDGE_BIND`, `EDGE_PORT` and `FRONT_DOOR_RANGE` into `.env`, `--tags shared_sites` puts the edge on that network. The door must pass
Trik's names on over TLS with the name kept (`https://trik-edge:443`, SNI = the visitor's host), leave `CF-Connecting-IP` as Cloudflare sent it, and be reachable by Cloudflare
only: whoever reaches the door can name any address. Without `front_door` nothing changes: the edge has port 443 itself.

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
