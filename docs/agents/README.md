# Trik's agent team

Trik is built with a team of Claude Code subagents, one per role. Their definitions live in `.claude/agents/` (so every
cloud session has them), and they all read the root `CLAUDE.md` first.

**Subagents can't spawn subagents.** The main session is the orchestrator: it reads the ClickUp board, spawns the right
agent for each task (several at once when tasks don't depend on each other), passes hand-offs along, and asks Abdo
about anything marked 🔒 in `CLAUDE.md`.

> **Work in progress:** see [`HANDOFF.md`](HANDOFF.md) for the open PRs, `wip/` branches, planned tracks and the prompt to
> continue. Run at most 4 heavy agents (test suites, installs, builds) at once per machine; reviews and planners are light.

## Roster

| Agent | Stage | Model | Tools | Changes code? |
|---|---|---|---|---|
| `trik-planner` | PLANNING | sonnet | Read, Grep, Glob, Bash (`gh`, read-only), ClickUp (+ create subtasks, dependencies) | no |
| `trik-ui-designer` | UI | sonnet | Read, Grep, Glob, Figma, ClickUp | no (Figma only) |
| `trik-architect` | ARCHITECTURE | opus | Read, Grep, Glob, Bash (read-only, `gh` reads), Write/Edit (`docs/architecture/` only), ClickUp | ADRs and notes only |
| `trik-system-designer` | SYSTEM DESIGN | opus | Read, Grep, Glob, Write/Edit (docs + contracts), Bash (read-only), ClickUp | contracts and docs |
| `trik-backend` | IMPLEMENT | inherit | Read, Write, Edit, Grep, Glob, Bash, ClickUp | yes (`apps/api`) |
| `trik-frontend` | IMPLEMENT | inherit | Read, Write, Edit, Grep, Glob, Bash, Figma (read), ClickUp | yes (`apps/web`, `apps/admin`, `apps/landing`) |
| `trik-mobile` | IMPLEMENT | inherit | Read, Write, Edit, Grep, Glob, Bash, Figma (read), ClickUp | yes (`apps/mobile`) |
| `trik-integrations` | SYSTEM DESIGN / IMPLEMENT | inherit | Read, Write, Edit, Grep, Glob, Bash, WebSearch, WebFetch, Shopify docs, ClickUp | yes (`Commerce`, connectors) |
| `trik-whatsapp-specialist` | SYSTEM DESIGN / IMPLEMENT | opus | Read, Write, Edit, Grep, Glob, Bash, WebSearch, WebFetch, ClickUp | yes (`WhatsApp`, sending path) |
| `trik-i18n` | UI / any time | sonnet | Read, Write, Edit, Grep, Glob, Bash, ClickUp | locale files, glossary |
| `trik-security` | SECURITY | opus | Read, Write, Edit, Grep, Glob, Bash, ClickUp | tests and small fixes |
| `trik-code-reviewer` | CODE REVIEW | opus | Read, Grep, Glob, Bash (tests, linters, `gh` reviews), ClickUp | never |
| `trik-qa` | TESTING | sonnet | Read, Write, Edit, Grep, Glob, Bash, ClickUp | tests only |
| `trik-performance` | TESTING (sending/queue path) | sonnet | Read, Write, Edit, Grep, Glob, Bash, ClickUp | perf fixes, reports |
| `trik-devops` | any time, DONE | opus | Read, Write, Edit, Grep, Glob, Bash, Hostinger (read-only), ClickUp | `infra/`, CI, runbooks |
| `trik-docs` | DONE | sonnet | Read, Write, Edit, Grep, Glob, ClickUp | docs only |

"ClickUp" for every agent means: read the task and its comments, post the hand-off comment, add or remove tags, and
tick its own subtasks. Only `trik-planner` creates tasks. No agent changes a parent task's status.

## Dispatch table

| ClickUp column | Agent(s) the orchestrator spawns |
|---|---|
| PLANNING | `trik-planner` |
| UI | `trik-ui-designer` (+ `trik-i18n` for the copy in every language) |
| ARCHITECTURE | `trik-architect` |
| SYSTEM DESIGN | `trik-system-designer` (+ `trik-whatsapp-specialist` or `trik-integrations` when the task touches them) |
| IMPLEMENT | `trik-backend`, `trik-frontend`, `trik-mobile`, `trik-integrations`, `trik-whatsapp-specialist`: one per subtask, in parallel, each in its own git worktree |
| SECURITY | `trik-security` |
| CODE REVIEW | `trik-code-reviewer` (never the agent that wrote the code) |
| TESTING | `trik-qa` (+ `trik-performance` for anything on the sending or queue path) |
| DONE | `trik-docs` (docs, changelog), `trik-devops` (release-notes draft) |
| Any time | `trik-devops` for infra tasks; `trik-i18n` for translation passes |
| BLOCKED | nobody: the orchestrator tells Abdo what is blocking and what is needed |

A stage can be skipped when the planner marked it "not needed" for that task (for example UI for a pure API change).

## How the orchestrator runs a task

1. Read the task in ClickUp (column, subtasks, the last hand-off comment, tags).
2. Spawn the agent(s) for the column. The prompt names the task and what's expected, for example:

   ```
   ClickUp task <id or link>, column IMPLEMENT, subtask "<name>".
   Branch: <branch> (from main | stacked on #<PR>). Work in your worktree.
   Earlier hand-offs: <paste or link>. Constraints from Abdo: <none | list>.
   ```

   Agents without Bash (`trik-ui-designer`, `trik-docs`) can't read GitHub: paste the issue and PR text into their prompt.
   Implementers working at the same time each get an isolated worktree (`isolation: "worktree"`), so they never write
   to the same checkout.
3. Read the hand-off. `ready-for-next` with no open questions → move the task to the next column (the orchestrator, or
   Abdo if he prefers to move cards himself). `needs-rework` → send it back to the stage named in the comment.
   Open questions → ask Abdo, and wait on 🔒 items.
   An agent may hand back before CI finishes on its last push: the orchestrator checks CI on that head before moving
   the task on (`gh api repos/abdo-shrief270/trik/commits/<sha>/check-runs`).
4. CODE REVIEW is always a fresh `trik-code-reviewer`, never the session or agent that wrote the PR.
5. PRs are merged by Abdo (or by the orchestrator only when he has said so for those PRs). Releases are always his.

## Hand-off comment (every agent, on the ClickUp task)

```
✅ <Stage> done by <agent>
What I did: <2–5 bullets>
Links: <PR / Figma / ADR / doc / preview>
Subtasks done: <list>
Open questions for Abdo: <none | list>
Risks / notes for the next stage: <list>
```

Tags: `ready-for-next` when the stage is complete; `needs-rework` (+ a comment saying what and why) when an earlier
stage must fix something. Agents never move tasks between columns.

## Tool names

ClickUp, Figma, Shopify and Hostinger tools come from claude.ai connectors and are listed by their full names
(`mcp__claude_ai_ClickUp__clickup_get_task`, …). If a session exposes a connector under another name, update the
`tools:` lines (a tool missing from that line is simply not available to the agent). Agents that have no `gh` (no Bash)
hand files to the orchestrator to commit.

## Adding an agent later

1. Write `.claude/agents/trik-<role>.md`: YAML front matter (`name`, `description` saying *when* to use it, `tools` with
   the fewest tools that do the job, `model`), then the system prompt. Start it with "Read CLAUDE.md first, then the
   ClickUp task, its subtasks and the linked GitHub issue." and keep the sections Inputs / Rules / Output / Never /
   Hand-off, ending with the hand-off block and the "can't spawn other agents, stop on 🔒" line.
2. Add it to the roster and the dispatch table above.
3. Dry-run it on one small real task and fix the prompt from what went wrong.
4. Open a PR; Abdo approves new agents.

Model choice: `opus` where a wrong decision is expensive (architecture, system design, security, review, WhatsApp,
infra), `sonnet` for well-scoped work, `inherit` for implementers (they run on the orchestrator's model).
