<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use App\Support\Views\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Saved views, theirs alone or shared with the workspace (the inbox's and the orders'):
 *  - everybody who sees the list sees the shared ones; a private one of somebody else doesn't exist for you (404);
 *  - only its author changes or stops sharing a view; its author deletes it, and so may whoever manages the members (owners
 *    and admins) while it is shared: a bad name or clutter in everybody's menu must be removable. That is audited;
 *  - once the author has left the workspace, a shared view stays for the team, and whoever manages the members may take it
 *    over: changing it makes it theirs. If the author comes back before that, it is still theirs;
 *  - at most MAX_PER_PERSON of their own per list, shared ones included, and MAX_SHARED shared in the workspace.
 */
final class TeamViews
{
    public const int MAX_PER_PERSON = 20;

    public const int MAX_SHARED = 50;

    private const string MANAGES = 'workspace.members.manage';

    /**
     * What a view's name may be: teammates read it in their own menu, so one line, without the characters that turn the text around it.
     */
    public const array NAME = ['string', 'max:60', 'regex:/\S/u', 'not_regex:/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'];

    /** @var array<string, mixed>|null the workspace's members, read once and only when somebody else's view is there */
    private ?array $members = null;

    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceMembers $directory, private readonly AuditLog $audit) {}

    /**
     * What this person sees: their own by name, then the team's.
     *
     * @template T of View
     *
     * @param  Builder<T>  $views  one list's views
     * @return list<T>
     */
    public function visible(Builder $views, string $userId): array
    {
        $all = $views->where(fn ($q) => $q->where('user_id', $userId)->orWhere('shared', true))->orderByRaw('user_id <> ?::uuid, lower(name), id', [$userId])->get();

        return array_values($all->all());
    }

    /**
     * The API's shape for this person: whose it is and whether they may change or delete it.
     *
     * @param  bool  $usable  may this person use every filter in it?
     * @return array<string, mixed>
     */
    public function present(View $view, string $userId, bool $usable): array
    {
        $mine = $view->user_id === $userId;
        $left = $this->authorLeft($view, $userId);
        $manages = ! $mine && Gate::allows(self::MANAGES);

        return [...$view->toApi(), 'mine' => $mine, 'can_change' => $mine || ($left && $manages), 'can_delete' => $mine || $manages, 'author_left' => $left, 'usable' => $usable];
    }

    /**
     * Saves a new view.
     *
     * @param  Builder<covariant View>  $views  one list's views
     */
    public function add(View $view, Builder $views): void
    {
        if ((clone $views)->where('user_id', $view->user_id)->count() >= self::MAX_PER_PERSON) {
            throw Problem::unprocessable('too-many-views', 'You have '.self::MAX_PER_PERSON.' saved views already. Delete one first.');
        }
        $this->save($view, $views);
    }

    /**
     * Saves a view (new or changed), if it may be shared as it is.
     *
     * @param  Builder<covariant View>  $views  one list's views
     */
    public function save(View $view, Builder $views): void
    {
        if ($view->shared) {
            // a search is a customer's name or phone, and who sees phones differs from person to person (#85)
            if (isset($view->filters['q'])) {
                throw Problem::unprocessable('search-not-shareable', 'A view with a search can\'t be shared: it may hold a customer\'s name or phone.');
            }
            if ((! $view->exists || $view->isDirty('shared')) && (clone $views)->where('shared', true)->count() >= self::MAX_SHARED) {
                throw Problem::unprocessable('too-many-shared-views', 'This workspace shares '.self::MAX_SHARED.' views already. Delete one first.');
            }
        }
        try {
            DB::transaction(fn () => $view->save());
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('view-exists', 'You already have a view with that name.');
        }
    }

    /**
     * The view, if this person may change it: their own, or one whose author has left, which becomes theirs.
     *
     * @template T of View
     *
     * @param  Builder<T>  $views  one list's views
     * @return T
     */
    public function toChange(Builder $views, string $id, string $userId): View
    {
        $view = $this->find($views, $id, $userId);
        if ($view->user_id !== $userId) {
            if (! $this->authorLeft($view, $userId) || ! Gate::allows(self::MANAGES)) {
                throw Problem::forbidden('not-your-view', 'Only the person who saved this view can change it.');
            }
            $view->user_id = $userId;
        }

        return $view;
    }

    /**
     * Deletes a view: their own, or a shared one of anybody for whoever manages the members, written to the audit log.
     *
     * @template T of View
     *
     * @param  Builder<T>  $views  one list's views
     * @param  string  $action  the audit log's name for deleting somebody else's
     */
    public function delete(Builder $views, string $id, string $userId, string $action): void
    {
        $view = $this->find($views, $id, $userId);
        $mine = $view->user_id === $userId;
        if (! $mine && ! Gate::allows(self::MANAGES)) {
            throw Problem::forbidden('not-your-view', 'Only the person who saved this view, or an owner or admin, can delete it.');
        }
        $view->delete();
        if (! $mine) {
            $this->audit->workspace($view->workspace_id, $action, $userId, null, ['view_id' => $view->id, 'name' => $view->name, 'author_id' => $view->user_id]);
        }
    }

    /**
     * A view this person sees: their own or a shared one. Anything else doesn't exist (404).
     *
     * @template T of View
     *
     * @param  Builder<T>  $views
     * @return T
     */
    private function find(Builder $views, string $id, string $userId): View
    {
        return $views->where(fn ($q) => $q->where('user_id', $userId)->orWhere('shared', true))->findOrFail($id);
    }

    private function authorLeft(View $view, string $userId): bool
    {
        if ($view->user_id === $userId) {
            return false;
        }
        $this->members ??= $this->directory->all($this->tenant->require());

        return ! array_key_exists($view->user_id, $this->members);
    }
}
