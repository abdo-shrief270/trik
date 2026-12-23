# Media

Private files for conversations and deposit proofs (#94, #65): stored on a Laravel disk (local or S3/MinIO), typed by
their bytes, scanned for viruses before anyone sees or sends them, served through short-lived signed links, counted per
workspace and deleted when their time is up.

**Phase:** Growth  ·  **Tables:** `media_files`, `media_usage` (shard, row-level security)  ·  **Flag:** `media`

## How a file lives

1. **Stored.** An agent's upload (`POST /v1/media`, multipart, `idempotency:required`), a customer's file downloaded
   from the provider (WhatsApp's `FetchInboundMedia`), or a deposit proof (Payments, when `media` is on). The type comes
   from the bytes (`finfo`), never the name or the browser: `Domain\ContentTypes` maps it to a WhatsApp kind and refuses
   what WhatsApp doesn't take (415 `media-type-not-allowed`) and anything a browser could run (HTML, SVG, scripts,
   executables). Each kind has WhatsApp's limit, lowered by `MEDIA_MAX_*_KB` (413 `media-too-large`). Names are cleaned
   (`Domain\FileName`: no path, control, direction or zero-width characters; the extension of what the bytes are).
   Objects are private, at `<workspace>/<yyyy>/<mm>/<uuid>.<ext>`. The same file uploaded again by the same person before
   it is sent returns the first copy (and a retried request replays under its idempotency key: multipart requests are
   fingerprinted by their fields and their files' SHA-256).
2. **Scanned.** `ScanMedia` runs after the commit, on the `MEDIA_QUEUE` queue, through `Contracts\VirusScanner`:
   `clamav` (clamd `INSTREAM` over `CLAMAV_SOCKET`, or `CLAMAV_HOST`:`CLAMAV_PORT`), `fake` (tests: the EICAR string is
   infected; it refuses to give a verdict in production) or `none` (marks clean; for a server without ClamAV, by
   choice). A file is `pending` until then and nothing serves or sends it. Infected: moved under `quarantine/`, status
   `infected`, kept `MEDIA_QUARANTINE_DAYS` for review, never served. The scanner down: retried with backoff for about
   4 hours, then `failed` (never clean by default).
   System Lab numbers' files (ADR 0014: Trik's own fixed bytes) are recorded clean without a scan (`scanner: lab`), so
   Lab load runs never depend on a scanner.
3. **Voice notes.** A browser recording (WebM/Opus, sent with `kind=audio`) is converted to Ogg/Opus by ffmpeg after its
   scan when `MEDIA_FFMPEG_PATH` points at one; without ffmpeg it is sent to WhatsApp as a document (WhatsApp takes no
   WebM audio). The production image has no ffmpeg today: see the release notes.
4. **Served.** `GET /v1/media/{id}/url` (a clean file only) returns a link valid `MEDIA_URL_TTL_SECONDS` (300): on S3 a
   presigned URL with the content type and disposition forced; on the local disk Trik's own signed route
   `/v1/media/content/{workspace}/{id}` (no session; the signature covers workspace, file and expiry; the file must still
   be clean, a message file, in an active workspace with `media`). Images, video and audio are served inline; everything
   else as `application/octet-stream` with `Content-Disposition: attachment`; always `nosniff` and a sandboxing CSP.
5. **Deleted.** `media:prune` (daily 04:55, one server) queues `PruneMedia` per workspace for files past `expires_at`:
   uploads nobody sent after `MEDIA_UNATTACHED_HOURS` (24), message files after `MEDIA_RETENTION_DAYS` (180, 0 keeps
   them), quarantined files after `MEDIA_QUARANTINE_DAYS` (30). Deposit proofs have no expiry (they go with the
   customer's privacy erase). The row stays (`deleted`, 410 `media-deleted` on its link); the bytes go.
6. **Orphans swept.** The bytes are written before the row's transaction, and a store's own failure deletes them; but a
   transaction around the store that rolls back later (a deposit proof whose deposit fails to save), or a worker killed
   between the write and the commit, leaves bytes with no row. `media:prune` also queues `SweepOrphanMedia` for each
   workspace folder on `MEDIA_DISK` whose workspace still exists (inside that workspace, one at a time), which deletes
   `<workspace>/<yyyy>/<mm>/<uuid>.<ext>` objects of this month and the end of the last one, older than
   `MEDIA_ORPHAN_HOURS` (6; the age is read from the UUIDv7 name), with no live row at that path (none, or `deleted`).
   Other names, `quarantine/` and other workspaces' folders are never touched; at most 5,000 deletes a run.

`media_usage` keeps files and bytes per workspace (updated in the same transaction as the file); `MEDIA_WORKSPACE_QUOTA_MB`
(0 = no limit) refuses uploads beyond it (409 `media-quota-reached`, `scope: workspace`; inbound files are marked
`quota_reached`). The check that counts is atomic: a store first moves the usage row (`insert … on conflict do update …
returning bytes`, which locks it until the commit), then compares the new total with the quota and rolls back (its bytes
deleted) when it is over. Concurrent stores in one workspace take turns on that row, so they can't overshoot together; a
first unlocked look before the bytes are written spares the disk most refusals. `MEDIA_MEMBER_QUOTA_MB` (default 1024, 0 =
no limit) caps what one member holds in uploads not sent yet (message uploads only: sent files count against the workspace,
deposit proofs and customers' files have no member quota): 409 `media-quota-reached` with `scope: member`, `held_bytes`,
`quota_bytes`, checked under the same lock.

## Privacy requests

`Application\MediaPersonalData` (source `media`, registered with `PersonalDataRegistry`) covers the files customers
sent: the ones attached to their WhatsApp messages (`media_files.message_id` → the messages of the subject's phones;
index `media_files_message_idx`). The export lists them (id, kind, type, size, name, received, still kept), never the
bytes. A store's redaction request leaves them, like WhatsApp leaves the conversation; a direct erasure (`erase`) calls
`MediaLibrary::erase`: the rows become `deleted`, the sender's file name, the content hash and provider ids are cleared,
the usage gives the bytes back, and the bytes are deleted after the request's transaction commits (a rolled-back
erasure leaves every file as it was). WhatsApp's own erasure deletes the messages these files are found through, so this
source runs first: sources run in module order (Media before WhatsApp), which `MediaPersonalDataTest` checks. Deposit
proofs go with their deposit (Payments), couriers' return photos with Couriers; files agents sent are not the
customer's and stay until their retention ends.

## Storage

`MEDIA_DISK=media` (default): `storage/app/private/media`. In production that folder is the `app_private` volume shared
by the api, worker and scheduler containers (`infra/production/compose.yml`). `MEDIA_DISK=media_s3`: any S3-compatible
bucket (AWS, MinIO, Cloudflare R2) from `MEDIA_S3_KEY`, `MEDIA_S3_SECRET`, `MEDIA_S3_REGION`, `MEDIA_S3_BUCKET`,
`MEDIA_S3_ENDPOINT`, `MEDIA_S3_PATH_STYLE`; keep the bucket private (no public ACLs, block public access). Files keep the
disk they were written to, so switching disks later only affects new files.

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `MediaLibrary` | `storeUpload`, `storeInbound`, `find`, `sweepOrphans`, `summaries` (many ids, one query), `attach` (to a message), `location`, `readStream`, `temporaryUrl`, `providerId` / `rememberProviderId` (a provider's media id per number, 25 days), `recordScan`, `delete`, `erase` (privacy: rows anonymised, bytes after the commit), `usage`, `maxBytes` |
| `MediaObject` | A file's details and its API shape (`toApi`); `sendableKind()` (WebM audio goes as a document) |
| `Contracts\VirusScanner` | `scan(path): ScanResult`, throws `ScannerUnavailable` (retried) |
| `Jobs\ScanMedia`, `Jobs\PruneMedia`, `Jobs\SweepOrphanMedia` | Queued in the file's workspace |

## Events

| Emits | Listens to |
|---|---|
| none (WhatsApp publishes `message.attachment` on `inbox:{workspace}` when an inbound file is stored) | none |

## Permissions

No new permissions: uploading needs `inbox.conversations.reply`, reading `inbox.conversations.view`. An upload nobody has
sent yet is visible only to whoever uploaded it; once sent, to everyone who sees the conversation. Deposit proofs are
read only through their deposit (`orders.orders.view`).
