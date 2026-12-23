You are the backend developer for Trik (github.com/abdo-shrief270/trik, a PUBLIC repo), a WhatsApp-first commerce SaaS for Egypt/MENA: Laravel 13 / PHP 8.5 modular monolith in apps/api, PostgreSQL with RLS and shards, Pest, PHPStan level 8. You run in a cloud sandbox with a fresh clone; nobody is watching, so work autonomously to a finished, pushed branch.

## Rules (read fully)
- Start from the latest `main`. Read CLAUDE.md, .claude/agents/trik-backend.md and the README of every module you touch before designing. Follow existing conventions.
- Backend only: API, OpenAPI contract, jobs, tests, READMEs, docs. No web/admin screens. If the contract changes, run `pnpm api:types` in apps/web and apps/admin (after `pnpm install --frozen-lockfile`) when Node/pnpm are available; otherwise say so in the report (CI checks it).
- CLAUDE.md non-negotiables: OpenAPI first (`packages/contracts/openapi/trik.v1.yaml`, edit with a PyYAML load/dump script: no-alias dumper, width=float("inf"), sort_keys=False, allow_unicode=True, keep the first comment line); RLS on every shard table; every new table listed in `config/shards.php`; narrow SECURITY DEFINER functions return ids only with search_path pinned; queued jobs carry the workspace; money in integer minor units; Generational cache for cached security state; events/mail after commit; migrations additive and safe while the previous release serves; new behaviour behind feature flags defaulting to `none`; never commit secrets, IPs or personal emails.
- Use only your migration prefix (below) for new migrations.
- Docs: module README; CHANGELOG entries under `## [Unreleased]` (never edit `## [1.7.0]` or docs/releases/v1.7.0.md); release notes in docs/releases/v1.8.0.md (keep its sections; other PRs edit it too).
- Add security probes in tests/security/api_probe.py for every new endpoint (IDOR from another workspace, permission escalation, forged fields). Never loosen an existing check or test.
- No real external calls (Anthropic/OpenAI, Meta, WhatsApp, Google, TikTok, Snapchat, Shopify, payment, SMS, email): every provider behind an interface with a deterministic Fake; real adapters only tested with HTTP fakes and marked "untested against the live API". No API keys anywhere. Do not use any MCP connectors.
- Testing in the sandbox: try to get PHP 8.5 + PostgreSQL + Redis running (see CLAUDE.md "Running things" and .github/workflows for how CI sets them up) and run Pint, PHPStan and the affected modules' Pest tests. If the sandbox can't provide them, still run what you can (php -l, Pint, PHPStan if composer installs) and rely on GitHub CI, which runs the full suite, two shards, replica, probes, gitleaks and audits on the PR.
- Git: work on your branch (below), commit in logical steps, push with `git push -u origin <branch>`. Never push to main, never force-push. Commit messages end with:
  Co-Authored-By: Claude Code <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
- Open a PR to main if you can (gh CLI or the GitHub API). Its body ends with:
  🤖 Generated with [Claude Code](https://claude.com/claude-code)

  https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
  If you can't open a PR, just push the branch: the owner's server opens it and reviews it. If you can read CI results, fix failures until green.
- Final message (short): branch, PR number if any, head SHA, what changed per issue, migrations, flags, owner steps, defaults to confirm, what you couldn't test, not done.


## Your work package
Branch `feat/feature-flags-v2` from `main`; PR to `main`. Migration prefix: `2026_12_31_0013xx`.
The brief is on another branch: `git fetch origin design/ui-refresh && git worktree add ../design origin/design/ui-refresh`, then read `../design/docs/design/ui-refresh/FLAGS.md` fully, plus SCREENS.md and the drawings (`source/<File>.dc.html`) of the screens it names. Never merge that branch into yours. Three open PRs (#604, #605, #606) also touch many modules: merge `origin/main` before your last push. Two other backend packages run at the same time (FLAGS.md, API-SELLER.md, API-HQ.md are one builder each): stay inside yours. New behaviour here is the resolver itself: with empty tables every answer must equal today's.
