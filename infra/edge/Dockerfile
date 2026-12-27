# syntax=docker/dockerfile:1.7
# Trik edge: Caddy serving the static landing site (apps/landing), the web app (apps/web, a single-page app) and the
# script of the pages inside Shopify (apps/shopify), and proxying the API. Build from the repo root:
#   docker build -f infra/edge/Dockerfile --build-arg WHATSAPP_NUMBER=2010xxxxxxxx \
#     --build-arg API_DOMAIN=api.trik.chat -t trik-edge .

FROM node:26-alpine AS landing
ARG WHATSAPP_NUMBER=""
# The site counts its visits at its own address (daily totals, no cookie): the Caddyfile passes that one path to the API.
ENV NUXT_PUBLIC_WHATSAPP_NUMBER=$WHATSAPP_NUMBER \
    NUXT_PUBLIC_SITE_EVENTS_URL=/v1/site/events \
    NUXT_TELEMETRY_DISABLED=1
RUN npm install -g pnpm@12.23.0
WORKDIR /repo
# Design tokens are imported by the landing CSS.
COPY packages/design-tokens packages/design-tokens
# The seller guides become the Help Center's pages (/help) at build time.
COPY docs/guides docs/guides
COPY apps/landing/package.json apps/landing/pnpm-lock.yaml apps/landing/pnpm-workspace.yaml apps/landing/
WORKDIR /repo/apps/landing
RUN pnpm install --frozen-lockfile --ignore-scripts
COPY apps/landing .
RUN pnpm exec nuxt prepare && pnpm generate

# The web app is static (ssr: false): it talks to the API from the browser, with the session cookie.
FROM node:26-alpine AS web
ARG API_DOMAIN=api.trik.chat
ENV NUXT_PUBLIC_API_BASE=https://${API_DOMAIN}/v1 \
    NUXT_PUBLIC_CENTRIFUGO_URL=wss://${API_DOMAIN}/connection/websocket \
    NUXT_TELEMETRY_DISABLED=1
RUN npm install -g pnpm@12.23.0
WORKDIR /repo
COPY packages/design-tokens packages/design-tokens
COPY packages/contracts packages/contracts
COPY apps/web/package.json apps/web/pnpm-lock.yaml apps/web/pnpm-workspace.yaml apps/web/
WORKDIR /repo/apps/web
RUN pnpm install --frozen-lockfile --ignore-scripts
# The WordPress plugin: its zip is made with the app and served at /downloads/trik-woocommerce.zip.
COPY integrations/woocommerce /repo/integrations/woocommerce
COPY apps/web .
RUN pnpm exec nuxt prepare && pnpm generate

# The admin app (apps/admin, ADR 0013): static too, for staff only, behind Cloudflare Access. It extends the web app's
# UI layer and imports its stylesheet, so those are copied as well.
FROM node:26-alpine AS admin
ARG ADMIN_DOMAIN=trikhq.cloud
# the admin API is on the admin domain itself (same origin, one Cloudflare Access application)
ENV NUXT_PUBLIC_API_BASE=https://${ADMIN_DOMAIN}/v1 \
    NUXT_PUBLIC_CENTRIFUGO_URL=wss://${ADMIN_DOMAIN}/connection/websocket \
    NUXT_TELEMETRY_DISABLED=1
RUN npm install -g pnpm@12.23.0
WORKDIR /repo
COPY packages/design-tokens packages/design-tokens
COPY packages/contracts packages/contracts
# The layer's own imports (three) resolve from apps/web/node_modules, as in .github/workflows/admin.yml.
COPY apps/web/package.json apps/web/pnpm-lock.yaml apps/web/pnpm-workspace.yaml apps/web/
RUN cd apps/web && pnpm install --frozen-lockfile --ignore-scripts
COPY apps/web/layers/ui apps/web/layers/ui
COPY apps/web/app/assets/css apps/web/app/assets/css
# The seller guides' addresses, for the links staff send to a shop (a workspace › Start).
COPY apps/web/app/utils/help.ts apps/web/app/utils/help.ts
COPY apps/admin/package.json apps/admin/pnpm-lock.yaml apps/admin/pnpm-workspace.yaml apps/admin/
WORKDIR /repo/apps/admin
RUN pnpm install --frozen-lockfile --ignore-scripts
COPY apps/admin .
RUN pnpm exec nuxt prepare && pnpm generate

# Trik's pages inside the Shopify admin (apps/shopify): one script and one style, on a host of their own. The extensions
# beside them (extensions/) are not built here: Shopify CLI uploads them to Shopify.
FROM node:26-alpine AS embed
RUN npm install -g pnpm@12.23.0
WORKDIR /repo/apps/shopify
COPY apps/shopify/package.json apps/shopify/pnpm-lock.yaml apps/shopify/pnpm-workspace.yaml ./
RUN pnpm install --frozen-lockfile --ignore-scripts
COPY apps/shopify .
RUN pnpm build

FROM caddy:2-alpine
COPY infra/edge/Caddyfile /etc/caddy/Caddyfile
COPY infra/edge/cloudflare-ips.caddy /etc/caddy/cloudflare-ips.caddy
COPY --from=landing /repo/apps/landing/.output/public /srv/landing
COPY --from=web /repo/apps/web/.output/public /srv/app
COPY --from=admin /repo/apps/admin/.output/public /srv/admin
COPY --from=embed /repo/apps/shopify/dist /srv/embed
EXPOSE 443
