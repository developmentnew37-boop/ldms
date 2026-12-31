<?php

namespace App\Http\Controllers;

use App\Models\CampaignCategory;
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

class CampaignCategoryController extends Controller
{
    private const REASSIGN_CHUNK = 500;

    public function index(Request $request): View
    {
        $user = $this->user($request);

        return view('admin.campaign-categories', [
            'categories' => $this->categoriesFor($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);

        try {
            $category = $user->campaignCategories()->create($this->categoryAttributes($request));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'A category with this name already exists.',
            ]);
        }

        return response()->json([
            'message' => 'Category created.',
            'category' => $this->present($category, $user),
        ], 201);
    }

    public function update(Request $request, CampaignCategory $category): JsonResponse
    {
        if ($category->is_default) {
            return response()->json([
                'message' => 'The default category cannot be edited.',
            ], 422);
        }

        $user = $this->user($request);

        if (! $this->managesEveryCategory($user) && (int) $category->user_id !== (int) $user->id) {
            abort(404);
        }

        try {
            $category->update($this->categoryAttributes($request, $category));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'A category with this name already exists.',
            ]);
        }

        if ($this->managesEveryCategory($user)) {
            $category->load('user:id,name');
        }

        return response()->json([
            'message' => 'Category updated.',
            'category' => $this->present($category, $user),
        ]);
    }

    public function destroy(Request $request, CampaignCategory $category): JsonResponse
    {
        if ($category->is_default) {
            return response()->json([
                'message' => 'The default category cannot be deleted.',
            ], 422);
        }

        $user = $this->user($request);

        if (! $this->managesEveryCategory($user) && (int) $category->user_id !== (int) $user->id) {
            abort(404);
        }

        $request->validate([
            'reassign' => ['sometimes', 'boolean'],
        ]);

        $reassign = $request->boolean('reassign');

        try {
            return DB::transaction(function () use ($category, $reassign): JsonResponse {
                $locked = CampaignCategory::query()->whereKey($category->id)->lockForUpdate()->first();

                if ($locked === null) {
                    abort(404);
                }

                $domainsCount = (int) DB::table('campaign_domains')->where('campaign_category_id', $locked->id)->count();

                if ($domainsCount > 0 && ! $reassign) {
                    return response()->json([
                        'message' => 'This category is in use.',
                        'requires_reassign' => true,
                        'domains_count' => $domainsCount,
                    ], 422);
                }

                $reassigned = 0;

                if ($domainsCount > 0) {
                    $default = CampaignCategory::query()
                        ->where('is_default', true)
                        ->lockForUpdate()
                        ->first();

                    if ($default === null) {
                        return response()->json([
                            'message' => 'The default category is missing.',
                        ], 422);
                    }

                    $reassigned = $this->reassignDomainsToDefault((int) $locked->id, (int) $default->id);

                    if (DB::table('campaign_domains')->where('campaign_category_id', $locked->id)->exists()) {
                        return response()->json([
                            'message' => 'Unable to move all domains to Default. Try again.',
                        ], 422);
                    }
                }

                $locked->delete();

                return response()->json([
                    'message' => 'Category deleted.',
                    'reassigned' => $reassigned,
                ]);
            });
        } catch (QueryException) {
            return response()->json([
                'message' => 'Unable to delete this category. Try again.',
            ], 422);
        }
    }

    /**
     * @return Collection<int, array{id: int, name: string, slug: string, description: string|null, is_default: bool, domains_count: int, owner?: string}>
     */
    private function categoriesFor(User $user): Collection
    {
        $managesEveryCategory = $this->managesEveryCategory($user);
        $query = CampaignCategory::query()->withCount('domains')->orderByDesc('is_default')->orderByDesc('id');

        if ($managesEveryCategory) {
            $query->with('user:id,name');
        } else {
            $query->where(function (Builder $query) use ($user): void {
                $query->where('is_default', true)
                    ->orWhere('user_id', $user->id);
            });
        }

        return $query->get()
            ->map(fn (CampaignCategory $category): array => $this->present($category, $user))
            ->values();
    }

    /**
     * @return array{id: int, name: string, slug: string, description: string|null, is_default: bool, domains_count: int, owner?: string}
     */
    private function present(CampaignCategory $category, User $viewer): array
    {
        $item = [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'is_default' => $category->is_default,
            'domains_count' => (int) ($category->domains_count ?? $category->domains()->count()),
        ];

        if ($this->managesEveryCategory($viewer) && ! $category->is_default) {
            $item['owner'] = $category->user?->name ?? $viewer->name;
        }

        return $item;
    }

    private function reassignDomainsToDefault(int $fromCategoryId, int $defaultCategoryId): int
    {
        $reassigned = 0;

        do {
            $ids = DB::table('campaign_domains')
                ->where('campaign_category_id', $fromCategoryId)
                ->orderBy('id')
                ->limit(self::REASSIGN_CHUNK)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $reassigned += DB::table('campaign_domains')
                ->whereIn('id', $ids)
                ->update(['campaign_category_id' => $defaultCategoryId]);
        } while (true);

        return $reassigned;
    }

    /**
     * @return array{name: string, slug: string, description: string|null}
     */
    private function categoryAttributes(Request $request, ?CampaignCategory $current = null): array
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

        $slugAlreadyUsed = CampaignCategory::query()
            ->where('slug', $slug)
            ->when($current !== null, fn (Builder $query): Builder => $query->whereKeyNot($current->id))
            ->exists();

        if ($slugAlreadyUsed) {
            throw ValidationException::withMessages([
                'name' => 'A category with this name already exists.',
            ]);
        }

        return [
            'name' => $validated['name'],
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
        ];
    }

    private function managesEveryCategory(User $user): bool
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
