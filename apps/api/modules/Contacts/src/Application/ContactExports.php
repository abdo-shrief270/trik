<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Csv\CsvWriter;
use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Contacts\Application\Jobs\BuildContactExport;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Contacts\Infrastructure\Models\ContactExport;
use Modules\Contacts\Infrastructure\Notifications\ContactExportReady;
use Modules\Workspaces\Application\WorkspaceLocale;
use RuntimeException;
use Throwable;

/**
 * Contact export (#78): a CSV of the workspace's contacts (filtered like the list), built in the queue in id order
 * (chunks of 1,000, flat memory), kept `contacts.exports.ttl_hours`; the requester is emailed a link to the contacts page,
 * where they download it signed in. Cells a spreadsheet would run as a formula are quoted (CsvWriter, SpreadsheetCell). At most
 * `contacts.exports.per_day` a day per workspace. Requests and downloads are audited. Phones and emails are in clear only
 * while the requester still holds contacts.pii.view when the file is built (#85), masked otherwise; a file with them in
 * clear is downloaded only by people who may see them (`authorizeDownload`).
 */
final class ContactExports
{
    private const string FOLDER = 'contact-exports';

    public const array COLUMNS = ['phone', 'name', 'email', 'language', 'created_at', 'blocked', 'blocked_reason', 'flag_reason'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ContactAttributes $attributes,
        private readonly ContactActivity $activity,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
    ) {}

    /**
     * @param  array{phone?: string, blocked?: bool, q?: string, ids?: list<string>, tier?: string, flag?: string, consent?: array<string, string>}  $filters
     *
     * @throws Problem 429 export-limit
     */
    public function request(string $userId, array $filters): ContactExport
    {
        $perDay = max(1, (int) config('contacts.exports.per_day', 5));

        return DB::transaction(function () use ($userId, $filters, $perDay): ContactExport {
            // one request at a time per workspace: two at once can't pass the daily count
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['contacts-export:'.$this->tenant->require()]);
            if (ContactExport::query()->where('created_at', '>=', now()->subDay())->count() >= $perDay) {
                throw Problem::make(429, 'export-limit', "At most {$perDay} contact exports a day.");
            }
            $export = ContactExport::query()->create([
                'id' => (string) Str::uuid7(),
                'requested_by' => $userId,
                'status' => 'queued',
                'filters' => (object) $filters,
                'disk' => (string) config('contacts.exports.disk', 'local'),
            ]);
            BuildContactExport::dispatch($export->id)->afterCommit();
            $this->activity->audit('contacts.export_requested', $userId, ['export_id' => $export->id,
                'filters' => array_diff_key($filters, ['ids' => true]) + (isset($filters['ids']) ? ['q_matches' => count($filters['ids'])] : [])]);

            return $export;
        });
    }

    /** Builds the CSV (the job), then emails the requester. */
    public function build(string $exportId): ?ContactExport
    {
        $export = ContactExport::query()->find($exportId);
        if ($export === null || $export->status !== 'queued') {
            return $export;
        }
        $export->forceFill(['status' => 'running'])->save();
        $workspaceId = $this->tenant->require();
        $path = self::path($export);
        $tmp = tempnam(sys_get_temp_dir(), 'trik-contacts-');
        $out = $tmp !== false ? fopen($tmp, 'w+') : false;
        if ($tmp !== false) {
            @unlink($tmp); // only the open handle keeps it: customers' data never stays behind, even when the worker is killed
        }

        try {
            if ($out === false) {
                throw new RuntimeException('No temporary file.');
            }
            // owners and admins hold contacts.pii.view, but the requester's role may have changed since (#85): checked now
            $access = $this->permissions->access($workspaceId, $export->requested_by);
            $may = fn (string $permission): bool => $access !== null && $this->registry->allows($access->grants, $permission);
            if (! $may('contacts.contacts.export')) {
                throw new RuntimeException('The requester may no longer export contacts.');
            }
            $reveal = $may(PersonalDataMask::PERMISSION);
            $keys = array_keys($this->attributes->byKey());
            fwrite($out, CsvWriter::BOM); // Excel reads Arabic as UTF-8 with the byte-order mark
            CsvWriter::row($out, [...self::COLUMNS, ...$keys]); // custom field keys are the seller's text too
            $rows = 0;
            $filters = $export->filters;
            // the list's filters (#555): blocked, phone, the name search's matches, tier, flag, consent
            app(ContactListFilters::class)->apply(Contact::query()->toBase(), $filters)
                ->select(['id', 'phone', 'name', 'email', 'language', 'attributes', 'created_at', 'blocked_at', 'blocked_reason', 'flag_reason'])
                ->chunkById(1000, function ($chunk) use ($out, $keys, $reveal, &$rows): void {
                    foreach ($chunk as $row) {
                        $r = (array) $row;
                        $attributes = is_string($r['attributes']) ? (array) json_decode($r['attributes'], true) : [];
                        $line = [
                            (string) PersonalDataMask::phone((string) $r['phone'], $reveal), (string) ($r['name'] ?? ''),
                            (string) PersonalDataMask::email((string) ($r['email'] ?? ''), $reveal), (string) ($r['language'] ?? ''),
                            isset($r['created_at']) ? Carbon::parse((string) $r['created_at'])->utc()->toIso8601String() : '',
                            $r['blocked_at'] !== null ? 'yes' : 'no', (string) ($r['blocked_reason'] ?? ''), (string) ($r['flag_reason'] ?? ''),
                        ];
                        foreach ($keys as $key) {
                            $value = $attributes[$key] ?? '';
                            $line[] = is_scalar($value) ? (string) $value : '';
                        }
                        CsvWriter::row($out, $line);
                        $rows++;
                    }
                });
            fflush($out);
            $size = (int) (fstat($out)['size'] ?? 0);
            rewind($out);
            if (Storage::disk($export->disk)->put($path, $out) === false) {
                throw new RuntimeException('The file could not be stored.');
            }
            // still wanted: a customer erased while it was built takes it back (forgetFiles)
            $kept = ContactExport::query()->whereKey($export->id)->where('status', 'running')->update(['status' => 'ready', 'path' => $path, 'with_pii' => $reveal,
                'size' => $size, 'rows' => $rows, 'ready_at' => now(), 'expires_at' => now()->addHours(max(1, (int) config('contacts.exports.ttl_hours', 72)))]);
            $export->refresh();
            if ($kept === 0) {
                Storage::disk($export->disk)->delete($path);

                return $export;
            }
        } catch (Throwable $e) {
            $this->failed($export->id, $e->getMessage());
            throw $e;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
        }

        $this->notify($export);

        return $export;
    }

    /** It could not be built (also when the queue gave up on it: a worker killed or past its time): nothing of it stays. */
    public function failed(string $exportId, string $error): void
    {
        $export = ContactExport::query()->whereIn('status', ['queued', 'running'])->find($exportId);
        if ($export === null) {
            return;
        }
        $export->forceFill(['status' => 'failed', 'path' => null, 'error' => mb_substr($error, 0, 255), 'filters' => (object) []])->save();
        Storage::disk($export->disk)->delete(self::path($export));
    }

    /**
     * May the current person download this file? It holds what its requester could see: phones and emails in clear need
     * contacts.pii.view, for whoever downloads it, today. A file the previous release built doesn't say: taken as clear.
     *
     * @throws Problem 403 export-not-visible
     */
    public function authorizeDownload(ContactExport $export): void
    {
        if ($export->with_pii !== false && ! PersonalDataMask::reveals()) {
            throw Problem::forbidden('export-not-visible', 'This file holds phones and emails you may not see. Make your own export.');
        }
    }

    /**
     * Deletes the files of this workspace's exports past their time, and closes the ones a lost worker left unfinished
     * for a day (the hourly command, inside the workspace).
     */
    public function expire(): int
    {
        foreach (ContactExport::query()->whereIn('status', ['queued', 'running'])->where('created_at', '<', now()->subDay())->limit(100)->pluck('id') as $id) {
            $this->failed((string) $id, 'Never finished.');
        }

        return $this->remove(ContactExport::query()->where('status', 'ready')->where('expires_at', '<=', now())->limit(100));
    }

    /**
     * A customer was erased or redacted: the files made before may still name them. Every export of the workspace goes
     * (they can be made again; the ones waiting are built without the customer).
     */
    public function forgetFiles(): int
    {
        return $this->remove(ContactExport::query()->whereIn('status', ['running', 'ready']));
    }

    /**
     * Files no row leads to any more (their workspace was deleted, and its rows with it): every file older than an export
     * may be, on the exports' disk. Called once an hour, outside any workspace.
     */
    public static function sweep(): int
    {
        $disk = Storage::disk((string) config('contacts.exports.disk', 'local'));
        $before = now()->subHours(max(1, (int) config('contacts.exports.ttl_hours', 72)) + 24)->getTimestamp();
        $old = array_values(array_filter($disk->allFiles(self::FOLDER), fn (string $path): bool => $disk->lastModified($path) < $before));
        if ($old !== []) {
            $disk->delete($old);
        }

        return count($old);
    }

    /** @return array<string, mixed> */
    public function present(ContactExport $e): array
    {
        return [
            'id' => $e->id,
            'status' => $e->status,
            'rows' => $e->rows,
            'size' => $e->size,
            // a name search shows as its text; what a colleague searched for may be a phone or an email
            'filters' => (object) array_diff_key($e->filters, ['ids' => true, ...self::hiddenFilters($e->filters)]),
            'error' => $e->status === 'failed' ? 'export-failed' : null,
            'created_at' => $e->created_at?->utc()->toIso8601String(),
            'ready_at' => $e->ready_at?->utc()->toIso8601String(),
            'expires_at' => $e->expires_at?->utc()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, true> the searches a person who sees phones and emails masked doesn't see either
     */
    private static function hiddenFilters(array $filters): array
    {
        return PersonalDataMask::reveals() ? [] : ['phone' => true, ...(preg_match('/\p{Nd}{4}|@/u', (string) ($filters['q'] ?? '')) === 1 ? ['q' => true] : [])];
    }

    private static function path(ContactExport $export): string
    {
        return self::FOLDER."/{$export->workspace_id}/{$export->id}.csv";
    }

    /** @param Builder<ContactExport> $exports */
    private function remove(Builder $exports): int
    {
        $n = 0;
        foreach ($exports->get() as $export) {
            $export->forceFill(['status' => 'expired', 'path' => null, 'filters' => (object) []])->save(); // a search may be a name or a phone
            Storage::disk($export->disk)->delete(self::path($export)); // by its name: a build finishing meanwhile wrote it after the row was read
            $n++;
        }

        return $n;
    }

    private function notify(ContactExport $export): void
    {
        $user = Catalog::table('users')->where('id', $export->requested_by)->first(['email', 'name', 'locale']);
        if ($user === null || (string) $user->email === '') {
            return;
        }
        $name = (string) Catalog::table('workspaces')->where('id', $export->workspace_id)->value('name');
        $url = rtrim((string) config('app.frontend_url'), '/').'/contacts?export='.$export->id;
        $notice = new ContactExportReady($name, $url, (string) $export->expires_at?->utc()->toIso8601String(), (int) $export->rows);
        $notice->askedAt = (string) $export->created_at?->utc()->toIso8601String();
        $notice->timezone = app(WorkspaceLocale::class)->timezone($export->workspace_id);
        Notification::route('mail', (string) $user->email)->notify($notice->to((string) $user->name, (string) $user->locale));
    }
}
