# The bot check on sign-up and password reset

Cloudflare Turnstile on four forms of the web app that a script could press all day: **Create an account**, an invitation's form,
**Forgot your password?**, and the same link in **Settings** › **Security** (#364). Usually nobody sees it. A visitor
Cloudflare is unsure about gets a box to tick.

It is off until its keys are set, and it is turned on in two steps, so that the forms have the check before the API asks for it.

| Setting | Where | What it does |
|---|---|---|
| `turnstile_site_key` | `infra/ansible/vars.yml` (public) | The check is on the forms. The edge tells the app the key at `app.trik.chat/bot-check.json` and lets the app load Cloudflare's script. No new build |
| `turnstile_secret_key` | the vault | The API can check a token with Cloudflare |
| `turnstile_enabled` | `infra/ansible/vars.yml` | The API refuses a sign-up or a reset link without a good token |

Ansible refuses `turnstile_enabled: true` without both keys, before it changes anything.

## Turning it on (the owner)

The release with the check must be live first (`docs/releases/`).

1. **Cloudflare** › **Turnstile** › **Add widget**. Name: `Trik sign-up`. Hostname: `app.trik.chat` only.
   Widget mode: **Managed**. Pre-clearance: off. **Create**, then copy the site key and the secret key.
   (**Invisible** also works, but Cloudflare then wants its Turnstile Privacy Addendum named in our privacy policy, and it can't ask a
   visitor it is unsure about: he is refused.)
2. `turnstile_site_key: "<site key>"` in `vars.yml`, `turnstile_secret_key` in the vault, `turnstile_enabled` still `false`. Then, in `infra/ansible`:
   ```bash
   ansible-playbook -i inventory.ini site.yml --ask-vault-pass -e ansible_user=deploy --tags app
   ```
   and on the server, in `/srv/trik/infra/production` (every site on this server is away for a few seconds):
   ```bash
   docker compose up -d --no-deps edge
   curl -s https://app.trik.chat/bot-check.json     # {"siteKey":"<site key>"}
   ```
3. Open `app.trik.chat/sign-up` in a private window, on a phone too. No warning above the button: the script loads. Ask for a reset link for your
   own address: the email comes. Leave it like this for a day; Cloudflare › Turnstile › the widget shows how many visitors pass.
4. At a quiet hour: `turnstile_enabled: true`, Ansible again (step 2's command), then on the server (the API is replaced, about 8 seconds):
   ```bash
   docker compose up -d
   curl -s -X POST https://api.trik.chat/v1/auth/forgot-password -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"email":"nobody@example.com"}'
   ```
   The answer must say `bot-check-failed`: a script without a token gets nothing. Then ask for a reset link in the browser once more: the email comes.

## Turning it off

`turnstile_enabled: false`, Ansible, `docker compose up -d`. The forms keep their check, the API stops asking. In a hurry (sign-ups are refused and nobody knows why) that is
the whole fix. To take the check off the forms too: `turnstile_site_key: ""`, Ansible, `docker compose up -d --no-deps edge`, after `turnstile_enabled: false` and never before it.

## What people see

| They see | Because | What to do |
|---|---|---|
| Nothing | Cloudflare let them pass | |
| A box above the button, "One more step: tick the box…" | Cloudflare is unsure | They tick it |
| "The check that you're not a robot didn't work", with **Try again** | Cloudflare's script or its answer didn't arrive: a weak connection, an ad blocker, a VPN | What the message says. If everybody sees it: the site key, the widget's hostname, or Cloudflare itself (cloudflarestatus.com) |
| "We couldn't check that you're not a robot. Try again." | The API refused the token (422 `bot-check-failed`) | Once: they try again. Everybody: the secret is another widget's. The API logs `Turnstile refused a token.` with Cloudflare's codes |
| "…isn't answering right now. Try again in a minute." | The API can't reach Cloudflare (503 `bot-check-unavailable`). It refuses rather than lets everyone in | Wait, or turn it off |

A page that was open before step 4 gets the check at the first refused press, and works at the second. One that was open since before step 2 (an inbox tab
nobody closed) can't load Cloudflare's script: it says so, and its **Try again** opens the page anew.

Apps that sign up with a token (`device_name`) can't pass the check: there is no mobile app yet, and it will need another way.
Changing the secret: [`secret-rotation.md`](secret-rotation.md).
