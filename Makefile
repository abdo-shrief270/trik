# Trik developer commands. Run `make help` for the list.
SHELL := /bin/bash
.DEFAULT_GOAL := help

API := apps/api
WEB := apps/web
LANDING := apps/landing
MOBILE := apps/mobile
SERVICES := webhook-intake message-writer dispatcher

help: ## Show this help
	@grep -hE '^[a-zA-Z0-9_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}'

# ---------------------------------------------------------------- stack
up: ## Start the local stack
	docker compose up -d

down: ## Stop the local stack
	docker compose down

reset: ## Stop the stack and delete all local data
	docker compose down -v

ps: ## Show stack status
	docker compose ps

logs: ## Follow stack logs
	docker compose logs -f --tail=100

# ---------------------------------------------------------------- read replica (ADR 0015)
REPLICA := docker compose -f infra/docker/replica/compose.yml
REPLICA_ENV := DB_HOST=127.0.0.1 DB_PORT=5442 DB_READ_HOST=127.0.0.1 DB_READ_PORT=5443 DB_DATABASE=trik_test DB_USERNAME=trik DB_PASSWORD=trik

replica-up: ## Start a primary (5442) and a synchronous replica (5443)
	$(REPLICA) up -d --wait

replica-down: ## Stop them (their data goes with them)
	$(REPLICA) down -v

replica-test: ## Run the API tests with reads on the replica (make replica-test args="tests/Feature/Database")
	cd $(API) && $(REPLICA_ENV) vendor/bin/pest $(args)

ha-up: ## Start the production database layout locally: Patroni (2 nodes), etcd, HAProxy (writes 5452, reads 5453)
	docker compose -f infra/docker/ha/compose.yml up -d --build
	sh infra/docker/ha/wait.sh

ha-down: ## Stop it (its data goes with it)
	docker compose -f infra/docker/ha/compose.yml down -v

ha-test: ## Run the API tests through HAProxy (writes on the primary, reads on the synchronous replica); needs ha-up
	cd $(API) && DB_HOST=127.0.0.1 DB_PORT=5452 DB_READ_HOST=127.0.0.1 DB_READ_PORT=5453 DB_DATABASE=trik_test \
		DB_USERNAME=trik DB_PASSWORD=trik vendor/bin/pest $(args)

ha-drill: ## Failover drill under load: kill the primary, kill the replica, freeze replay; 0 lost commits, 0 stale reads
	sh infra/docker/ha/drill.sh

shards-test: ## Run the API tests on two shards (shard 2 reads from the replica), as CI does; needs replica-up
	PGPASSWORD=trik psql -h 127.0.0.1 -p 5442 -U trik -d trik_test -tAc "select 1 from pg_database where datname = 'trik_test_shard2'" | grep -q 1 \
		|| PGPASSWORD=trik psql -h 127.0.0.1 -p 5442 -U trik -d trik_test -c "create database trik_test_shard2"
	cd $(API) && DB_HOST=127.0.0.1 DB_PORT=5442 DB_DATABASE=trik_test DB_USERNAME=trik DB_PASSWORD=trik \
		TRIK_SHARDS=1,2 DB_SHARD_2_DATABASE=trik_test_shard2 DB_SHARD_2_READ_HOST=127.0.0.1 DB_SHARD_2_READ_PORT=5443 \
		TRIK_SHARD_PLACEMENT=2 vendor/bin/pest $(args)

# ---------------------------------------------------------------- Redis roles (#361)
redis-pair-up: ## Start production's Redis pair (redis-queue 6391, redis-cache 6392) with test passwords
	sh infra/docker/redis/pair.sh up

redis-pair-down: ## Stop it (its data goes with it)
	sh infra/docker/redis/pair.sh down

redis-drill: ## Restart drill on production's Redis pair: 1,000 queued jobs survive restarts, SIGKILL, a full cache
	sh infra/docker/redis/drill.sh

# ---------------------------------------------------------------- first-time scaffolding
scaffold-api: ## Create the Laravel app in apps/api
	./scripts/scaffold-api.sh

scaffold-web: ## Create the Nuxt app in apps/web
	./scripts/scaffold-web.sh

landing: ## Run the marketing site (trik.chat) on http://localhost:3100
	cd $(LANDING) && pnpm dev

scaffold-mobile: ## Create the Flutter app in apps/mobile
	./scripts/scaffold-mobile.sh

migrate: ## Run API migrations (as the table owner)
	cd $(API) && php artisan trik:migrate

demo: ## Load the demo data (2 workspaces, ~150 orders; logins printed once; local only, sends nothing). args="--fresh --with-hq" recreates it with an HQ login
	cd $(API) && php artisan trik:demo $(args)

module: ## Create a backend module: make module name=Orders
	./scripts/new-module.sh $(name)

# ---------------------------------------------------------------- quality
lint: ## Lint everything that exists
	@if [ -f $(API)/composer.json ]; then cd $(API) && vendor/bin/pint --test && vendor/bin/phpstan analyse; fi
	@if [ -f $(WEB)/package.json ]; then cd $(WEB) && pnpm lint && pnpm typecheck; fi
	@if [ -f $(LANDING)/package.json ]; then cd $(LANDING) && pnpm lint && pnpm typecheck; fi
	@for s in $(SERVICES); do if [ -f services/$$s/go.mod ]; then (cd services/$$s && go vet ./...); fi; done
	@if [ -f $(MOBILE)/pubspec.yaml ]; then cd $(MOBILE) && flutter analyze; fi

test: ## Run all test suites that exist
	@if [ -f $(API)/composer.json ]; then cd $(API) && vendor/bin/pest; fi
	@if [ -f $(WEB)/package.json ]; then cd $(WEB) && pnpm test; fi
	@if [ -f $(LANDING)/package.json ]; then cd $(LANDING) && pnpm test; fi
	@for s in $(SERVICES); do if [ -f services/$$s/go.mod ]; then (cd services/$$s && go test -race ./...); fi; done
	@if [ -f $(MOBILE)/pubspec.yaml ]; then cd $(MOBILE) && flutter test; fi

visual: ## Screenshots of web, admin and landing (ar/en, 1440/390); fails on overflow, unnamed controls, unlabelled fields
	@cd $(WEB) && pnpm visual $(args)

fmt: ## Format code
	@if [ -f $(API)/composer.json ]; then cd $(API) && vendor/bin/pint; fi
	@if [ -f $(WEB)/package.json ]; then cd $(WEB) && pnpm format; fi
	@if [ -f $(LANDING)/package.json ]; then cd $(LANDING) && pnpm format; fi
	@for s in $(SERVICES); do if [ -f services/$$s/go.mod ]; then (cd services/$$s && gofmt -w .); fi; done
	@if [ -f $(MOBILE)/pubspec.yaml ]; then cd $(MOBILE) && dart format .; fi

.PHONY: help up down reset ps logs migrate demo landing scaffold-api scaffold-web scaffold-mobile module lint test visual fmt
