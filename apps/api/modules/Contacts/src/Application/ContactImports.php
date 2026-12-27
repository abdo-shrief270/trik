<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Contacts\Application\Jobs\ApplyContactImport;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Infrastructure\Models\ContactImport;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * Contact import (#55): a dry run answers the report and a preview; up to `contacts.imports.sync_rows` rows are saved in
 * the request, bigger files on the queue (the file waits on a disk, then is deleted). Saving is set-based: one statement
 * per 1,000 contacts creates or updates them and writes their `imported` timeline entries. With `marketing_consent` the
 * numbers also get marketing consent through the consent ledger's own import (ContactConsents::grantPhones: attested,
 * opted-out numbers never granted again).
 */
final class ContactImports
{
    public const int CHUNK = 1000;

    private const string PROGRESS_KEY = 'contacts-import-progress:';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ContactAttributes $attributes,
        private readonly ContactConsents $consents,
        private readonly ContactActivity $activity,
    ) {}

    /**
     * @param  array{overwrite: bool, marketing_consent: bool}  $options
     * @return array{0: int, 1: array<string, mixed>} HTTP status, report
     */
    public function run(string $contents, bool $dryRun, array $options, ?string $actorId): array
    {
        $parsed = $this->parse($contents);

        if ($dryRun) {
            $phones = array_column($parsed['contacts'], 'phone');
            $existing = $phones === [] ? 0 : (int) DB::scalar(
                'select count(*) from contacts_contacts where workspace_id = ?::uuid and phone = any(?::text[])',
                [$this->tenant->require(), '{'.implode(',', $phones).'}'],
            );

            return [200, self::masked(self::report($parsed, null, 'preview', true, count($phones) - $existing, $existing, null, array_slice($parsed['contacts'], 0, ContactImportCsv::PREVIEW)))];
        }

        if (count($parsed['contacts']) <= (int) config('contacts.imports.sync_rows', 2000)) {
            $import = DB::transaction(function () use ($parsed, $options, $actorId): ContactImport {
                $import = ContactImport::query()->create(['id' => (string) Str::uuid7(), 'requested_by' => $actorId, 'status' => 'running', 'options' => $options]);
                $report = $this->apply($import->id, $parsed, $options, $actorId);
                $import->forceFill(['status' => 'done', 'report' => $report, 'finished_at' => now()])->save();

                return $import;
            }, 3); // both numbers of a merged customer in one file: a deadlock is possible, then once more

            return [200, $this->present($import)];
        }

        $disk = (string) config('contacts.imports.disk', 'local');
        $import = DB::transaction(function () use ($contents, $options, $actorId, $disk): ContactImport {
            $id = (string) Str::uuid7();
            $path = 'contact-imports/'.$this->tenant->require()."/{$id}.csv";
            Storage::disk($disk)->put($path, $contents);
            $import = ContactImport::query()->create(['id' => $id, 'requested_by' => $actorId, 'status' => 'queued', 'options' => $options, 'disk' => $disk, 'path' => $path]);
            ApplyContactImport::dispatch($import->id)->afterCommit();

            return $import;
        });

        return [202, $this->present($import)];
    }

    /** The queued import (the job, inside its workspace). */
    public function process(string $importId): void
    {
        $import = ContactImport::query()->find($importId);
        $path = $import?->path;
        if ($import === null || $import->status !== 'queued' || $import->disk === null || $path === null) {
            return;
        }
        $import->forceFill(['status' => 'running'])->save();
        $disk = Storage::disk($import->disk);

        try {
            $parsed = $this->parse((string) $disk->get($path));
            /** @var array{overwrite: bool, marketing_consent: bool} $options */
            $options = ['overwrite' => (bool) ($import->options['overwrite'] ?? false), 'marketing_consent' => (bool) ($import->options['marketing_consent'] ?? false)];
            DB::transaction(function () use ($import, $parsed, $options): void {
                $report = $this->apply($import->id, $parsed, $options, $import->requested_by);
                $import->forceFill(['status' => 'done', 'report' => $report, 'finished_at' => now()])->save();
            }, 3);
        } catch (Throwable $e) {
            $import->forceFill(['status' => 'failed', 'error' => $e instanceof Problem ? $e->problemCode : 'import-failed', 'finished_at' => now()])->save();
            if (! $e instanceof Problem) {
                throw $e;
            }
        } finally {
            $disk->delete($path);
            $import->forceFill(['path' => null])->save();
        }
    }

    /** @return array<string, mixed> */
    public function present(ContactImport $import): array
    {
        $report = self::masked($import->report ?? []);

        $columns = $report['columns'] ?? ['phone' => null, 'name' => null, 'email' => null, 'language' => null, 'attributes' => [], 'ignored' => []];

        return [
            'id' => $import->id,
            'status' => $import->status,
            'dry_run' => false,
            'rows' => (int) ($report['rows'] ?? 0),
            'valid' => (int) ($report['valid'] ?? 0),
            'created' => (int) ($report['created'] ?? 0),
            'updated' => (int) ($report['updated'] ?? 0),
            'duplicates' => (int) ($report['duplicates'] ?? 0),
            'rejected' => (int) ($report['rejected'] ?? 0),
            'errors' => $report['errors'] ?? [],
            'columns' => [...$columns, 'attributes' => (object) ($columns['attributes'] ?? [])], // {} also when it was read back from the saved report
            'preview' => [],
            'consent' => $report['consent'] ?? null,
            'progress' => self::progressOf($import, (int) ($report['valid'] ?? 0)),
            'error' => $import->status === 'failed' ? $import->error : null,
            'created_at' => $import->created_at?->utc()->toIso8601String(),
            'finished_at' => $import->finished_at?->utc()->toIso8601String(),
        ];
    }

    /**
     * How far a queued import has got (#555): its rows are saved in one transaction (all or nothing), so the count of
     * contacts saved so far is kept in the cache (not a security state; a lost entry only shows 0) per 1,000.
     */
    private static function progress(string $importId, int $processed, int $total): void
    {
        rescue(fn () => Cache::put(self::PROGRESS_KEY.$importId, ['processed' => $processed, 'total' => $total], 7200), report: false);
    }

    /** @return array{processed: int, total: int|null} */
    private static function progressOf(ContactImport $import, int $valid): array
    {
        if ($import->status === 'done') {
            return ['processed' => $valid, 'total' => $valid];
        }
        $p = $import->status === 'running' ? rescue(fn (): mixed => Cache::get(self::PROGRESS_KEY.$import->id), null, false) : null;

        return is_array($p) ? ['processed' => (int) ($p['processed'] ?? 0), 'total' => isset($p['total']) ? (int) $p['total'] : null] : ['processed' => 0, 'total' => null];
    }

    /** @return array{contacts: list<array{phone: string, name: string|null, email: string|null, language: string|null, attributes: array<string, string|int|float>}>, rows: int, duplicates: int, rejected: int, errors: list<array<string, mixed>>, columns: array<string, mixed>} */
    private function parse(string $contents): array
    {
        try {
            $parsed = ContactImportCsv::read($contents, WorkspaceLocale::localCallingCode(), $this->attributes->byKey(), (int) config('contacts.imports.max_rows', 50_000));
        } catch (InvalidArgumentException $e) {
            throw Problem::unprocessable('import-too-large', $e->getMessage(), ['max_rows' => (int) config('contacts.imports.max_rows', 50_000)]);
        }
        if ($parsed['rows'] > 0 && $parsed['contacts'] === [] && $parsed['columns']['phone'] === null && $parsed['columns']['ignored'] !== []) {
            throw Problem::unprocessable('import-no-phone-column', 'No column of the file holds phone numbers: name it phone, mobile, whatsapp, رقم or موبايل.');
        }

        return $parsed;
    }

    /**
     * Saves the contacts (inside the caller's transaction).
     *
     * @param  array{contacts: list<array{phone: string, name: string|null, email: string|null, language: string|null, attributes: array<string, string|int|float>}>, rows: int, duplicates: int, rejected: int, errors: list<array<string, mixed>>, columns: array<string, mixed>}  $parsed
     * @param  array{overwrite: bool, marketing_consent: bool}  $options
     * @return array<string, mixed>
     */
    private function apply(string $importId, array $parsed, array $options, ?string $actorId): array
    {
        $workspace = $this->tenant->require();
        $contacts = $parsed['contacts'];
        usort($contacts, fn (array $a, array $b): int => $a['phone'] <=> $b['phone']); // the lock order of every writer: as numbers, not as text
        $pick = fn (string $col): string => $options['overwrite'] ? "coalesce(excluded.{$col}, c.{$col})" : "coalesce(c.{$col}, excluded.{$col})";
        $attributes = $options['overwrite'] ? 'c.attributes || excluded.attributes' : 'excluded.attributes || c.attributes';
        $created = 0;
        $updated = 0;
        $done = 0;

        foreach (array_chunk($contacts, self::CHUNK) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $c) {
                $values[] = '(?, ?, ?, ?, ?::jsonb)';
                array_push($bindings, $c['phone'], $c['name'], $c['email'], $c['language'], json_encode((object) $c['attributes'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            }
            $row = DB::selectOne(
                'with input (phone, name, email, language, attributes) as (values '.implode(', ', $values).'),'
                .' up as (insert into contacts_contacts as c (id, workspace_id, phone, name, email, language, attributes, created_at, updated_at)'
                .' select uuidv7(), ?::uuid, phone, name, email, language, attributes, now(), now() from input'
                ." on conflict (workspace_id, phone) do update set name = {$pick('name')}, email = {$pick('email')}, language = {$pick('language')},"
                ." attributes = {$attributes}, updated_at = now()"
                // a merged contact's phone (#273) is left alone: the customer it was merged into keeps the profile
                ." where c.merged_into_id is null and ({$pick('name')}, {$pick('email')}, {$pick('language')}, {$attributes}) is distinct from (c.name, c.email, c.language, c.attributes)"
                .' returning c.id, c.workspace_id, c.phone, (xmax = 0) as inserted),'
                .' events as (insert into contacts_events (id, workspace_id, contact_id, type, actor_id, data)'
                ." select uuidv7(), workspace_id, id, 'imported', ?::uuid, jsonb_build_object('import_id', ?::text, 'created', inserted) from up returning 1)"
                .' select count(*) filter (where inserted) as created, count(*) filter (where not inserted) as updated,'
                ." coalesce(json_agg(phone) filter (where inserted), '[]') as created_phones from up",
                [...$bindings, $workspace, $actorId, $importId],
            );
            $created += (int) ($row->created ?? 0);
            // a number of an erased customer who opted out comes back opted out (owner decision 2026-12-18)
            $this->consents->reapplyTombstones(array_values(array_map('strval', (array) json_decode((string) ($row->created_phones ?? '[]'), true))));
            $updated += (int) ($row->updated ?? 0);
            $done += count($chunk);
            self::progress($importId, $done, count($contacts));
        }

        $consent = null;
        if ($options['marketing_consent'] && $contacts !== []) {
            $result = $this->consents->grantPhones(array_column($contacts, 'phone'), ConsentPurpose::Marketing, ConsentSource::CsvImport, $actorId, true);
            $consent = ['granted' => $result->granted, 'already_granted' => $result->alreadyGranted, 'opted_out' => $result->optedOut];
        }

        $report = self::report($parsed, $importId, 'done', false, $created, $updated, $consent, []);
        $this->activity->audit('contacts.import_applied', $actorId, ['import_id' => $importId, 'created' => $created, 'updated' => $updated, 'marketing_consent' => $options['marketing_consent']]);

        return $report;
    }

    /**
     * The report as the reader may see it (#85): without contacts.pii.view, the phones and emails of the preview and of
     * the row errors are masked. Applied when answering, never when saving (the stored report keeps the values).
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private static function masked(array $report): array
    {
        if (PersonalDataMask::reveals()) {
            return $report;
        }
        if (is_array($report['preview'] ?? null)) {
            $report['preview'] = array_map(fn (array $c): array => [...$c,
                'phone' => PersonalDataMask::phone(is_string($c['phone'] ?? null) ? $c['phone'] : null, false),
                'email' => PersonalDataMask::email(is_string($c['email'] ?? null) ? $c['email'] : null, false)], $report['preview']);
        }
        if (is_array($report['errors'] ?? null)) {
            $report['errors'] = array_map(function (array $e): array {
                $value = is_string($e['value'] ?? null) ? $e['value'] : '';
                $e['value'] = match ($e['reason'] ?? null) {
                    'invalid-phone', 'missing-phone' => (string) PersonalDataMask::phone($value, false),
                    'invalid-email' => (string) PersonalDataMask::email($value, false),
                    default => $value,
                };

                return $e;
            }, $report['errors']);
        }

        return $report;
    }

    /**
     * @param  array{contacts: list<array<string, mixed>>, rows: int, duplicates: int, rejected: int, errors: list<array<string, mixed>>, columns: array<string, mixed>}  $parsed
     * @param  array<string, int>|null  $consent
     * @param  list<array<string, mixed>>  $preview
     * @return array<string, mixed>
     */
    private static function report(array $parsed, ?string $id, string $status, bool $dryRun, int $created, int $updated, ?array $consent, array $preview): array
    {
        $columns = $parsed['columns'];
        $columns['attributes'] = (object) $columns['attributes'];

        return [
            'id' => $id,
            'status' => $status,
            'dry_run' => $dryRun,
            'rows' => $parsed['rows'],
            'valid' => count($parsed['contacts']),
            'created' => $created,
            'updated' => $updated,
            'duplicates' => $parsed['duplicates'],
            'rejected' => $parsed['rejected'],
            'errors' => $parsed['errors'],
            'columns' => $columns,
            'preview' => array_map(fn (array $c): array => [...$c, 'attributes' => (object) $c['attributes']], $preview),
            'consent' => $consent,
        ];
    }
}
