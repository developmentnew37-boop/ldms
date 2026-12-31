<?php

namespace App\Http\Controllers;

use App\Models\CampaignDomain;
use App\Models\CampaignGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CampaignGroupController extends Controller
{
    private const REASSIGN_CHUNK = 500;

    public function index(Request $request): View
    {
        $user = $this->user($request);

        return view('admin.campaign-groups', [
            'groups' => $this->groupsFor($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);

        try {
            $group = $user->campaignGroups()->create($this->groupAttributes($request));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'A group with this name already exists.',
            ]);
        }

        return response()->json([
            'message' => 'Group created.',
            'group' => $this->present($group, $user),
        ], 201);
    }

    public function update(Request $request, CampaignGroup $group): JsonResponse
    {
        if ($group->is_default) {
            return response()->json([
                'message' => 'The default group cannot be edited.',
            ], 422);
        }

        $user = $this->user($request);

        if (! $this->managesEveryGroup($user) && (int) $group->user_id !== (int) $user->id) {
            abort(404);
        }

        try {
            $group->update($this->groupAttributes($request, $group));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'A group with this name already exists.',
            ]);
        }

        if ($this->managesEveryGroup($user)) {
            $group->load('user:id,name');
        }

        return response()->json([
            'message' => 'Group updated.',
            'group' => $this->present($group, $user),
        ]);
    }

    public function destroy(Request $request, CampaignGroup $group): JsonResponse
    {
        if ($group->is_default) {
            return response()->json([
                'message' => 'The default group cannot be deleted.',
            ], 422);
        }

        $user = $this->user($request);

        if (! $this->managesEveryGroup($user) && (int) $group->user_id !== (int) $user->id) {
            abort(404);
        }

        $request->validate([
            'reassign' => ['sometimes', 'boolean'],
        ]);

        $reassign = $request->boolean('reassign');

        try {
            return DB::transaction(function () use ($group, $reassign): JsonResponse {
                $locked = CampaignGroup::query()->whereKey($group->id)->lockForUpdate()->first();

                if ($locked === null) {
                    abort(404);
                }

                $domainsCount = (int) DB::table('campaign_domains')->where('campaign_group_id', $locked->id)->count();

                if ($domainsCount > 0 && ! $reassign) {
                    return response()->json([
                        'message' => 'This group is in use.',
                        'requires_reassign' => true,
                        'domains_count' => $domainsCount,
                    ], 422);
                }

                $reassigned = 0;

                if ($domainsCount > 0) {
                    $default = CampaignGroup::query()
                        ->where('is_default', true)
                        ->lockForUpdate()
                        ->first();

                    if ($default === null) {
                        return response()->json([
                            'message' => 'The default group is missing.',
                        ], 422);
                    }

                    $reassigned = $this->reassignDomainsToDefault((int) $locked->id, (int) $default->id);

                    if (DB::table('campaign_domains')->where('campaign_group_id', $locked->id)->exists()) {
                        return response()->json([
                            'message' => 'Unable to move all domains to Default. Try again.',
                        ], 422);
                    }

                    CampaignGroup::query()->whereKey($default->id)->update([
                        'total_domains' => CampaignDomain::query()->where('campaign_group_id', $default->id)->count(),
                    ]);
                }

                $locked->delete();

                return response()->json([
                    'message' => 'Group deleted.',
                    'reassigned' => $reassigned,
                ]);
            });
        } catch (QueryException) {
            return response()->json([
                'message' => 'Unable to delete this group. Try again.',
            ], 422);
        }
    }

    /**
     * @return Collection<int, array{id: int, name: string, slug: string, description: string|null, is_default: bool, domains_count: int, owner?: string}>
     */
    private function groupsFor(User $user): Collection
    {
        $managesEveryGroup = $this->managesEveryGroup($user);
        $query = CampaignGroup::query()->withCount('domains')->orderByDesc('is_default')->orderByDesc('id');

        if ($managesEveryGroup) {
            $query->with('user:id,name');
        } else {
            $query->where(function (Builder $query) use ($user): void {
                $query->where('is_default', true)
                    ->orWhere('user_id', $user->id);
            });
        }

        return $query->get()
            ->map(fn (CampaignGroup $group): array => $this->present($group, $user))
            ->values();
    }

    /**
     * @return array{id: int, name: string, slug: string, description: string|null, is_default: bool, domains_count: int, owner?: string}
     */
    private function present(CampaignGroup $group, User $viewer): array
    {
        $item = [
            'id' => $group->id,
            'name' => $group->name,
            'slug' => $group->slug,
            'description' => $group->description,
            'is_default' => (bool) $group->is_default,
            'domains_count' => (int) ($group->domains_count ?? $group->domains()->count()),
        ];

        if ($this->managesEveryGroup($viewer) && ! $group->is_default) {
            $item['owner'] = $group->user?->name ?? $viewer->name;
        }

        return $item;
    }

    private function reassignDomainsToDefault(int $fromGroupId, int $defaultGroupId): int
    {
        $reassigned = 0;

        do {
            $ids = DB::table('campaign_domains')
                ->where('campaign_group_id', $fromGroupId)
                ->orderBy('id')
                ->limit(self::REASSIGN_CHUNK)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $reassigned += DB::table('campaign_domains')
                ->whereIn('id', $ids)
                ->update(['campaign_group_id' => $defaultGroupId]);
        } while (true);

        return $reassigned;
    }

    /**
     * @return array{name: string, slug: string, description: string|null}
     */
    private function groupAttributes(Request $request, ?CampaignGroup $current = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Enter a name.',
            'name.max' => 'Name must be 255 characters or fewer.',
            'description.max' => 'Description must be 500 characters or fewer.',
        ]);

        $slug = Str::slug($validated['name']);

        if ($slug === '') {
            throw ValidationException::withMessages([
                'name' => 'Enter a name that contains letters or numbers.',
            ]);
        }

        $slugAlreadyUsed = CampaignGroup::query()
            ->where('slug', $slug)
            ->when($current !== null, fn (Builder $query): Builder => $query->whereKeyNot($current->id))
            ->exists();

        if ($slugAlreadyUsed) {
            throw ValidationException::withMessages([
                'name' => 'A group with this name already exists.',
            ]);
        }

        return [
            'name' => $validated['name'],
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
        ];
    }

    private function managesEveryGroup(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        return $user;
    }
}
