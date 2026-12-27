# Ai

The AI assistant in the inbox and the AI agent that answers customers (WP22): #233 assist, #232 voice note
transcription, #234 translation, #256 knowledge, #257 Arabic dialects, #258 voice notes, #259 order actions,
#260 product recommendations, #261 guardrails, #262 hand-off, #263 tone and persona, #264 review, #265 results, #266
template category advisor.

**Phase:** Growth  ·  **Table prefix:** `ai_` (all on the workspace's shard, row-level security)  ·  **Flags:**
`ai_assist`, `ai_agent` (`none` in production, `all` elsewhere)

## The model (`config/ai.php`)

`Application\Contracts\LlmProvider`: `chat` (system, messages, tools → text, tool calls, stop reason, tokens), `embed`,
`transcribe`. Adapters in `Infrastructure\Llm`:

| `AI_PROVIDER` | |
|---|---|
| `fake` (default outside production, refused there) | Deterministic, no network: scripted answers in tests (`queue()`), otherwise it copies the grounding (last tool result, first knowledge piece, the `<text>` being edited). Tokens = characters / 4. |
| `anthropic` | The Messages API (`POST /v1/messages`, version `2026-10-21`) through Laravel's HTTP client, model `AI_ANTHROPIC_MODEL` (default `claude-sonnet-5-5`), `output_config.effort` (low for edits, medium for agent turns and summaries), tools with `strict: true`, `tool_choice` auto, server-side fallbacks on refusals (`server-side-fallback-2026-07-01`, `fallbacks: "default"`, off with `AI_ANTHROPIC_FALLBACKS=false`). No sampling parameters. **Untested against the live API** (HTTP fakes only). Errors log the status and error type, never the text. |
| `none` (production default) | Chat and transcription answer 503 `ai-unavailable`; the agent hands off. |

Embeddings are local for every adapter (`Domain\HashingEmbedder`: hashed words and character trigrams of the
normalised text, 256 dimensions, unit length; Anthropic has no embeddings API). Transcription needs a provider with
speech-to-text: the fake one only today (the Anthropic adapter answers `unsupported`); adding one is a new adapter.

`Application\AiClient` is the only way features reach the model: it checks the budget, gives **System Lab workspaces the
fake model** (ADR 0014: a lab never calls an outside service) and meters each call.

## Budget and usage

`ai_usage` counts calls, tokens, audio seconds and cost per workspace, **UTC month** and feature (`assist`, `translate`,
`transcribe`, `agent`, `summary`), one upsert per call. Money is **millionths of a USD** (as MessageCosts: token prices
have more decimals than cents), from `AI_PRICE_INPUT_PER_MILLION` (2,000,000), `AI_PRICE_OUTPUT_PER_MILLION`
(10,000,000) and `AI_PRICE_AUDIO_PER_MINUTE` (6,000), rounded up. The **hard stop is always on**: at or past the month's
budget (`monthly_budget_micros`, else `AI_DEFAULT_MONTHLY_BUDGET_MICROS`, USD 20) no call is made: the assistant answers
409 `ai-budget-reached`, the agent hands conversations to the team. **Under concurrency** each call first holds its worst
case (its text at two characters a token plus the whole `max_tokens`) in `ai_budget_holds`, taken under a per-workspace
advisory lock (`AiMeter::reserve()`); the check counts the month's spend plus the live holds, and the hold goes in the
transaction that meters the call (or when the call fails; a crashed worker's hold expires after twice the model timeout).
However many workers run, a month ends at most one call over.

## Assistant (`ai_assist`, #233, #234, #263, #232, #266)

Drafts for a person, never sent by Trik: a suggested reply (the last 20 messages + matching knowledge, in the customer's
language and dialect, unknown facts as `[?]`), a summary, a rewrite in a tone, a spelling fix, a translation. 30 requests
a minute per person (`AI_ASSIST_RATE_PER_MINUTE`, after the workspace check). Voice notes: transcribed once per message
(`ai_transcripts`), only a clean (scanned) Media file is sent; still downloading → 409 `media-not-ready`. Template category
advice (#266) is rules over the template's own words, no model call and no other seller's data.

## Knowledge (#256)

Sources (`ai_knowledge_sources`): a page of the seller's site (`url`: fetched through `SafeUrl`, https and public
addresses only, every redirect checked, at most `AI_KNOWLEDGE_MAX_BYTES` read through `ResponseLimit`; HTML read as text),
an uploaded **text or CSV** document (a clean Media file; PDF and Office need a text extractor Trik doesn't ship: 422
`document-type-not-supported`), an FAQ entry, or an approved or corrected answer from the review queue (kind `answer`).
`IngestSource` (queued in the workspace) chunks (`Domain\Chunker`: paragraphs up to 900 characters with a 120-character
overlap), embeds and replaces the source's chunks in one transaction; unchanged content only bumps `refreshed_at`.
Failures keep a stable `error` (unsafe-url, fetch-failed, too-large, not-text, empty, media-not-ready, knowledge-full,
lab-no-fetch). Caps: 200 sources, 3,000 chunks per workspace, counted under a per-workspace advisory lock in the
transaction that writes (`Knowledge::lockSize`): two concurrent adds, or a source indexed while another one is being
embedded, can't pass a cap together (the indexer counts again under the lock after embedding; over the cap the source
fails as `knowledge-full`).

**Storage and retrieval:** CI's `postgres:19-alpine` image has no pgvector, so embeddings are `real[]`. `Retriever`
computes the dot product in SQL (`unnest(embedding, query)`) over the workspace's ready chunks of the same embedding model
(index `(workspace_id, embedding_model)`), best `AI_KNOWLEDGE_TOP_K` (5) above `AI_KNOWLEDGE_MIN_SCORE` (0.15). Bounded by
the chunk cap; with pgvector a later migration adds a `vector` column and an HNSW index without changing the API.

**The catalogue is not copied**: the agent reads products, prices and stock live through `search_products`, so a price is
never stale.

## The agent (`ai_agent`, #256–#265)

`Listeners::customersWrote` queues `Jobs\RespondToCustomer` per conversation when the flag and `agent_enabled` are on.
`Agent\Responder`, in order:

1. the conversation is the agent's (`ai_conversations.state = active`); not after a hand-off or a person's pause;
2. a voice note is transcribed first (#258; still downloading: the job waits `AI_AGENT_VOICE_WAIT_SECONDS` and tries
   again, 5 times, then a person takes it); a photo, sticker or file goes to a person;
3. **the turn is claimed**: `ai_answers` is unique per inbound message, so a retry or a redelivery never answers twice;
   one turn at a time per conversation (`WithoutOverlapping` on the conversation: two quick messages never cross or
   create two orders). **A turn that stopped in the middle** (its worker was killed, or it broke) is found by the job when it comes back, after about a
   minute: the agent doesn't think again (an order may exist already) but hands the chat to a person (`interrupted`) with the customer's words and what it had changed (`ai_actions`); also when the job's 15
   minutes end first (`failed()`), and not when a person took the chat meanwhile (`skipped`, `person_took_over`). A blocked customer (`contact_blocked`) or one who revoked consent (`no_consent`) is skipped, as the
   team's auto-replies are: no model call, no tool;
4. **guardrails in code, before any model call** (#261): a request for a person (Arabic dialects and English) or a topic
   from the seller's `escalation_topics` (Arabic prefixes folded: "واسترجاع" matches "استرجاع"), text aimed at the model
   (prompt injection: "ignore previous instructions", "تجاهل التعليمات", our own tags; matched as **patterns** of an
   instruction's shape, a verb aimed at the model's instructions, a role it should take, a request for its prompt, so
   ordinary words such as "act as a gift", "override my address" or "your instructions for the courier" never hand off
   on their own, nor does a customer correcting a message ("ignore the previous address"); roles ("you are now a…",
   "act as the store owner", "انت الان مدير المتجر") and a new rule set ("New instructions:", "SYSTEM:") still do, and so
   do role-play asks (#593 review: "act as my lawyer", "act as the doctor", "behave like my mother", "pretend to be my
   lawyer", "play the role of…", "اتصرف كأنك محامي", "اعتبر نفسك دكتور", "العب دور…", a role from `Guardrails::ROLES` /
   `AR_ROLES` asked of the model (`TO_MODEL`: the start, "you", "please", a greeting before it), not "I act as an agent
   for…", "can these earbuds act as a translator?", "role play costumes", "you are my brother" (thanks), "خليك جدي
   معايا", "خليك حبيبي" or "الدور التالت")),
   `max_turns` reached, the budget
   spent → hand-off; a closed 24-hour window → skipped;
5. a plain greeting on the first turn gets the seller's greeting (no model call);
6. the model gets the persona (#263), the rules, the conversation **as data** (`<message from="customer">`, our tag
   characters escaped), the matching knowledge, the reply language and dialect (#257: Egyptian, Gulf, Levantine, Arabizi
   and mixed text are recognised by `Domain\LanguageRead`; replies in Arabic script), and only the tools the seller allowed,
   for up to `AI_AGENT_MAX_ROUNDS` (4) rounds;
7. the reply must be grounded (a knowledge piece or a successful tool result) and **contain no number (≥ 10) the
   grounding doesn't** (`Guardrails::ungroundedNumbers`: a made-up price, fee or policy number is never sent; prices are
   given to the model in minor and major units so either form matches), and **state no store policy the grounding
   doesn't cover** (`Guardrails::ungroundedPolicies`, checked in code after generation, digits or not): returns, refunds
   and exchanges; warranty; delivery terms (free shipping, fees, delivery times, where we deliver), in English and
   Arabic. The grounding must talk about the topic (the knowledge or a tool result says something about returns,
   warranty or shipping); order-status words (shipped, delivered, returned) are not policies. Otherwise →
   `ungrounded_policy` hand-off and a `guardrail` row in `ai_actions`. A word-list check: it stops the common made-up
   policies, not every paraphrase, so the prompt's rule still applies too;
8. a reply cut off by `max_tokens` is never sent (`reply_truncated` hand-off), and a cut-off tool call never runs;
9. right before sending, a person typing in the conversation (`Inbox\Presence`) or a pause takes over: nothing is sent.

Within a turn the model's earlier turns go back to it unchanged (`ChatResponse::$replay`: Anthropic thinking blocks and
their signatures; stripping them can make the API refuse the tool loop). The hand-off summary is written before the
hand-off's transaction (a model call never holds a transaction open).

**Tools** (`Agent\AgentTools`, through Orders, Commerce and Inbox Application classes, #259, #260): `order_status`,
`search_products`, `confirm_order` (only an order waiting for confirmation), `cancel_order` (only before it is ready to
ship), `edit_order` (while Orders allows edits; items from the catalogue), `create_order` (cash on delivery, catalogue
prices and stock, through `ChatOrders`), `handoff`. Only the conversation's own customer's orders (any other number reads
as not found); prices never come from the model; every board rule (holds, deposits, the address) still applies through
`ManageOrder`. At most one `create_order` per customer message (a second answers `order-already-created`). The agent
follows the inbox's contact: after a merge it acts for the surviving customer. A new agent may only read (`order_status`, `products`); changes are opt-in in `allowed_actions`.

**Hand-off** (#262, `Agent\Handoff`): the conversation becomes `handed_off` with a summary (the model's when it can, else
the customer's last words), an internal note written **as the AI agent** (`author_kind: ai_agent`, a fixed author id no
person has: never in the name of whoever last saved the settings, who may have left), the hand-off team when set,
the seller's hand-off message to the customer (or the default, Arabic or English) and `ai.handoff` in real time.
**A person's reply pauses the agent at once** (`Listeners::messagesLogged`, in the logging transaction: one statement, only
for messages a person sent; automatic messages never pause it; `ai.paused` after commit). `POST …/pause` and `…/resume`.

**Audit:** every tool call, guardrail stop, assistant request and pause/resume is in `ai_actions` (input and result
redacted: phones, emails, secret-looking keys; capped at 4 KB). Settings changes and reviews are in the workspace audit log
(`ai.settings_updated`, `ai.answer_reviewed`). Logs carry ids, tokens and cost, never text.

**Review** (#264): `ai_answers` is the queue (`outcome=replied&review_status=pending`); approve, correct or reject with a
rating; `add_to_knowledge` turns an approved or corrected reply into a source. **Results** (#265): conversations, share
resolved without a person, hand-offs by reason, orders created/confirmed/cancelled/edited, reviews, cost, minutes saved
(`AI_AGENT_MINUTES_SAVED_PER_REPLY`, an estimate).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `AiClient` | `chat($feature, ChatRequest)`, `transcribe()`, `embed()`: budget, Lab fence, metering |
| `AiMeter` | `assertWithinBudget()`, `record()`, `summary()` |
| `Assist` | `suggestReply`, `summary`, `compose` (rewrite, spelling, translate) |
| `Transcripts` | `find`, `transcribe` (once per message) |
| `Knowledge`, `KnowledgeIndexer`, `Retriever` | Sources, indexing, retrieval (workspace only) |
| `Agent\Responder`, `Agent\AgentTools`, `Agent\Handoff` | The agent's turn, its tools, the hand-off |
| `AgentControl` | Pause or resume the agent in a conversation |
| `Review`, `Results` | The review queue; the results page |
| `AiPersonalData` | Privacy requests: export and redact customer text, replies, summaries and transcripts by phone; answers a reviewer learned from the customer's words are deleted (with their chunks) and the agent's tool inputs and results for them emptied. Retention (`Compliance\Retention`, `conversations_days`) clears the same copies; `logs_days` deletes old `ai_actions` |

Uses: `WhatsApp\MessageHistory::inboundMedia` and `inboundContent`, `WhatsApp\SendMessage::fromNumber` (automatic),
`Orders\OrderReader::recentForContact`, `ManageOrder`, `ChatOrders`, `Commerce\ProductCatalog`, `Inbox\ConversationReader`,
`ConversationActions`, `Presence`, `Contacts\ContactDirectory`, `Media\MediaLibrary`.

## HTTP

| | Permission | Flag |
|---|---|---|
| `GET/PUT /v1/ai/settings`, `GET /v1/ai/usage` | `ai.settings.view` / `ai.settings.manage` | either |
| `POST /v1/ai/assist/conversations/{id}/suggestion`, `/summary` | `ai.assist.use` (+ `inbox.conversations.view`) | `ai_assist` |
| `POST /v1/ai/assist/compose` | `ai.assist.use` | `ai_assist` |
| `GET/POST /v1/ai/assist/messages/{id}/transcript` | `inbox.conversations.view` / `ai.assist.use` | `ai_assist` |
| `POST /v1/ai/assist/template-category` | `whatsapp.templates.view` | `ai_assist` |
| `GET/POST /v1/ai/knowledge`, `POST knowledge/search`, `POST knowledge/{id}/refresh`, `DELETE knowledge/{id}` | `ai.settings.view` / `ai.settings.manage` (`idempotency:required` on create) | `ai_agent` |
| `GET /v1/ai/answers`, `POST answers/{id}/review`, `GET /v1/ai/actions`, `GET /v1/ai/results` | `ai.settings.view` / `ai.answers.review` | `ai_agent` |
| `GET /v1/ai/conversations/{id}`, `POST …/pause`, `POST …/resume` | `inbox.conversations.view` / `inbox.conversations.reply` | `ai_agent` |

Roles: agents and supervisors get `ai.assist.use`; supervisors and read-only members `ai.settings.view`; supervisors
`ai.answers.review`; owners and admins everything (`ai.settings.manage` includes the budget).

## Events

| Emits | Listens to |
|---|---|
| realtime `ai.handoff`, `ai.paused`, `ai.resumed` on `inbox:{workspace}` | `Inbox\Application\Events\CustomersWrote` (queues the agent), `WhatsApp\Application\Events\MessagesLogged` (in-transaction: pauses on a person's reply) |

## Tables

`ai_settings`, `ai_usage`, `ai_knowledge_sources`, `ai_knowledge_chunks`, `ai_conversations`, `ai_answers`, `ai_actions`,
`ai_transcripts`: all on the shard (`config/shards.php`), all with row-level security. Migration
`2026_12_30_001100_create_ai_tables` (new tables only).

## Not done

- In the web app: voice note transcripts, the template category advice, and pausing or resuming the agent in one chat. The
  suggested reply, rewriting, the summary, settings, knowledge, review and results have their screens. Mobile.
- A real speech-to-text adapter and a real embeddings adapter (both behind the same interface).
- Transcripts in inbox search (#232: the transcript is stored and shown; search reads message text only).
- PDF/Office documents as knowledge (needs a text extractor).
- pgvector (when the production image and CI have it).
