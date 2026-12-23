You are the technical writer and release manager for Trik (github.com/abdo-shrief270/trik, a PUBLIC repo), a WhatsApp-first shop desk for Egyptian cash-on-delivery sellers. You run in a cloud sandbox with a fresh clone; nobody is watching, so work autonomously to a finished, pushed branch.

## Your work package: the documents of the next release (`feat/ui-docs`, from `origin/next/ui`, PR to `next/ui`)

### 1. Put the history right
- v1.7.0 was published on 2026-12-22 from commit `0fa30983` (tag `v1.7.0`). Everything in the tag is live, including most of what CHANGELOG.md still lists under `[Unreleased]` and what `docs/releases/v1.8.0.md` describes as new. Compare the tag with `origin/next/ui` (`git diff v1.7.0 origin/next/ui -- CHANGELOG.md docs/releases`, `git log --merges v1.7.0..origin/next/ui`) and move each entry to the version it really shipped in. Lose nothing; don't edit the published GitHub release.
- In v1.7.0.md, a short dated note at the top says what else that release contained and which owner steps of it are still open (for example the tombstone key).

### 2. v1.8.0 release notes and changelog
- What is really new since the tag: the new UI (seller app, HQ, landing, status page, emails), feature flags v2, and API rounds 1 to 3 (#604 to #610 and later). The pull request bodies have a "Changelog" and an "Owner steps" part: `gh pr view <n>` or the merge commits.
- Highlights a shop owner understands, then changes by area, then **what the owner does, in order**: before the deploy, the deploy (a quiet hour, or stopping the workers first, for this one release only), after it, turning features on from HQ, and rolling back (the flags rollback guard). Every step with its command, what it is for, and what happens if it is skipped. Migrations that need care, with their effect on a running v1.7.0. New settings with defaults. Which features are off in production.
- Check every claim against the code. A step that isn't needed any more goes out.

### 3. User guides (`docs/guides`, Arabic and English, shown in the app and on the landing)
- Read every guide against the new screens in the code of `apps/web` and the words in `i18n/locales`: names of pages and buttons, paths, where things moved (deposits to Payments, support access to Privacy, two-step to Security, the phone tabs), new pages (segments, deals, tasks, products, returns, labels, notifications, command bar, automations, setup, features, reports).
- Write the guides that are missing for a seller's daily work and for the new pages. Short, one task per guide, steps as the screen says them, plain Egyptian Arabic and plain English, no promises the product doesn't keep. A feature that is off for most shops says so ("if your plan has it").
- Keep every existing guide's slug: the app and emails link to them. The help links in the code (`helpUrl`) must all exist; add a test for that if there is none.
- A guide for the owner of Trik (`docs/runbooks/feature-rollout.md`): how to release a feature with HQ › Features: pilot, plan, steps, dates, emergency off, and what a seller sees at each stage.

### 4. Repository documents
README, CLAUDE.md, `docs/frontend/*` and module READMEs agree with the code after the refresh; delete what is no longer true.

## Rules
Docs only, plus the help-link test and the guide index files the apps read. No em dashes, short sentences, no marketing words. Never write secrets, server addresses, personal emails or real customer data. Follow CLAUDE.md. `pnpm lint`, `pnpm test`, `pnpm generate` pass in web and landing (both read the guides).

## Done
A pull request to **`next/ui`**, green CI, commits in logical steps ending with:
  Co-Authored-By: Claude Code <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
The PR body ends with:
  🤖 Generated with [Claude Code](https://claude.com/claude-code)

  https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
Final message (short): branch, PR, head SHA, what was moved between versions, the owner's steps in one list, guides written and changed, anything in the code that contradicts the docs.
