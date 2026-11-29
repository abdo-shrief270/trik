# Trik HQ and platform plans

Five hardened plans. Each covers:
- features by phase;
- UI samples (HTML mockups in Trik's design tokens);
- UX rules;
- security hardening (threat → control → test);
- load and performance targets;
- acceptance criteria.

The HTML files are the sources, and `pdf/` holds the rendered PDFs.

| # | Plan | Source | PDF |
|---|---|---|---|
| 1 | The admin panel (trikhq.cloud) | [01-admin-panel.html](01-admin-panel.html) | [pdf](pdf/01-admin-panel.pdf) |
| 2 | The customer service panel (Trik's help desk, trikhq.cloud/desk) | [02-customer-service-panel.html](02-customer-service-panel.html) | [pdf](pdf/02-customer-service-panel.pdf) |
| 3 | The status page (status.trikhq.cloud, the only public page on trikhq.cloud) | [03-status-page.html](03-status-page.html) | [pdf](pdf/03-status-page.pdf) |
| 4 | The System Lab | [04-trik-lab.html](04-trik-lab.html) | [pdf](pdf/04-trik-lab.pdf) |
| 5 | Platform services: hardening, SLOs, load and capacity | [05-platform-services.html](05-platform-services.html) | [pdf](pdf/05-platform-services.pdf) |

**Every interface is a Vue single-page app:**
- the seller app and HQ are Nuxt 4;
- the status page is Vue 3 with Vite.

Laravel serves only the API: no Blade, Livewire, Filament, Nova or Pulse.

**Decisions they build on:**
- ADR 0013 (platform administration);
- ADR 0014 (System Lab and status page). Plan 3 amends ADR 0014 §5: the status page is a Vue SPA, its history is kept in D1 rather than KV, and it lives at status.trikhq.cloud.

**Rebuild the PDFs** after editing a source:

```bash
docs/plan/hq/build.sh                       # all
docs/plan/hq/build.sh 03-status-page.html   # one
```

It needs Chrome or Playwright's `chrome-headless-shell` (set `CHROME=` to point at it), and network access for the web fonts.
