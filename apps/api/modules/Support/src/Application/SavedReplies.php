<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use stdClass;

/**
 * The desk's saved replies (ui-refresh H8, H9): Trik's own texts that staff insert into a reply, in Arabic or English.
 * Anyone who answers tickets may add or change one; removing one is for leads (`platform.desk.assign`). Each change is
 * in the platform audit log with the title, never the text. At most MAX of them.
 */
final class SavedReplies
{
    public const int MAX = 500;

    public function __construct(private readonly StaffContext $staff, private readonly PlatformAudit $audit) {}

    /** @return list<array<string, mixed>> */
    public function list(?string $language): array
    {
        return array_values(Catalog::table('support_saved_replies')
            ->when($language !== null, fn ($q) => $q->where(fn ($w) => $w->where('language', $language)->orWhereNull('language')))
            ->orderBy('title')->limit(self::MAX)->get()->map(self::present(...))->all());
    }

    /**
     * @param  array{title: string, body: string, language?: string|null}  $in
     * @return array<string, mixed>
     */
    public function create(array $in): array
    {
        if (Catalog::table('support_saved_replies')->count() >= self::MAX) {
            throw Problem::make(409, 'saved-replies-full', 'There are '.self::MAX.' saved replies already: remove one first.');
        }
        $id = (string) Str::uuid7();
        $this->write(function () use ($id, $in): void {
            Catalog::table('support_saved_replies')->insert([
                'id' => $id, 'title' => trim($in['title']), 'body' => trim($in['body']), 'language' => $in['language'] ?? null,
                'created_by' => $this->staff->userId(), 'updated_by' => $this->staff->userId(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('desk.saved_reply_created', (string) $this->staff->email(), ['support_saved_reply', $id], data: ['title' => trim($in['title'])]);
        });

        return $this->find($id);
    }

    /**
     * @param  array{title?: string, body?: string, language?: string|null}  $in
     * @return array<string, mixed>
     */
    public function update(string $id, array $in): array
    {
        $this->find($id);
        $changes = ['updated_by' => $this->staff->userId(), 'updated_at' => now()];
        foreach (['title', 'body'] as $k) {
            if (isset($in[$k])) {
                $changes[$k] = trim($in[$k]);
            }
        }
        if (array_key_exists('language', $in)) {
            $changes['language'] = $in['language'];
        }
        $this->write(function () use ($id, $changes): void {
            Catalog::table('support_saved_replies')->where('id', $id)->update($changes);
            $this->audit->record('desk.saved_reply_updated', (string) $this->staff->email(), ['support_saved_reply', $id], data: ['title' => $changes['title'] ?? null]);
        });

        return $this->find($id);
    }

    public function delete(string $id): void
    {
        $reply = $this->find($id);
        Catalog::transaction(function () use ($id, $reply): void {
            Catalog::table('support_saved_replies')->where('id', $id)->delete();
            $this->audit->record('desk.saved_reply_deleted', (string) $this->staff->email(), ['support_saved_reply', $id], data: ['title' => $reply['title']]);
        });
    }

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        $r = Str::isUuid($id) ? Catalog::table('support_saved_replies')->where('id', $id)->first() : null;

        return $r !== null ? self::present($r) : throw Problem::notFound();
    }

    /** @param Closure(): void $fn */
    private function write(Closure $fn): void
    {
        try {
            Catalog::transaction($fn);
        } catch (UniqueConstraintViolationException) {
            throw Problem::invalid(['title' => ['A saved reply with this title exists already.']]);
        }
    }

    /** @return array<string, mixed> */
    private static function present(stdClass $r): array
    {
        return [
            'id' => (string) $r->id, 'title' => (string) $r->title, 'body' => (string) $r->body,
            'language' => $r->language !== null ? (string) $r->language : null,
            'updated_at' => TicketPresenter::iso($r->updated_at),
        ];
    }
}
