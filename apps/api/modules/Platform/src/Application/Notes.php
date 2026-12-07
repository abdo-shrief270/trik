<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Internal notes on a workspace or a user (#429): who called, what was promised. Staff only, never shown to sellers,
 * append-only (a correction is a new note). Each note is audited (its subject, never its text).
 */
final class Notes
{
    public function __construct(private readonly PlatformAudit $audit, private readonly StaffContext $staff) {}

    /** @return list<array<string, mixed>> newest first, at most 200 */
    public function list(string $type, string $id): array
    {
        return array_values(Catalog::table('platform_notes')->where('subject_type', $type)->where('subject_id', $id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()->map(fn (stdClass $n): array => [
                'id' => (string) $n->id, 'body' => (string) $n->body, 'author' => (string) $n->author_email,
                'created_at' => Carbon::parse((string) $n->created_at)->utc()->toIso8601String(),
            ])->all());
    }

    /** @return array<string, mixed> */
    public function add(string $type, string $id, string $body): array
    {
        $table = $type === 'workspace' ? 'workspaces' : 'users';
        if (! DB::table($table)->where('id', $id)->exists()) {
            throw Problem::notFound();
        }
        $noteId = (string) Str::uuid7();
        Catalog::table('platform_notes')->insert([
            'id' => $noteId, 'subject_type' => $type, 'subject_id' => $id, 'body' => trim($body),
            'author_id' => $this->staff->userId(), 'author_email' => (string) $this->staff->email(), 'created_at' => now(),
        ]);
        $this->audit->record('note.added', (string) $this->staff->email(), [$type, $id], $type === 'workspace' ? $id : null, null, null, ['note' => $noteId]);

        return $this->list($type, $id)[0];
    }
}
