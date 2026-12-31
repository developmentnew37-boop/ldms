<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\Campaign;
use App\Models\User;
use App\Models\WpBatch;
use App\Support\PresentBatchProgress;
use App\Support\PresentBatchRemoteDelete;
use App\Support\PresentCampaignProgress;
use App\Support\PresentCampaignRemoteDelete;
use App\Support\PresentWpBatchProgress;
use App\Support\PresentWpBatchRemoteDelete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class LiveStateController extends Controller
{
    private const MAX_IDS = 50;

    private const MAX_DOMAIN_IDS = 100;

    public function batches(Request $request): JsonResponse
    {
        return $this->respond(
            $request,
            Batch::class,
            PresentBatchProgress::class,
            PresentBatchRemoteDelete::class,
        );
    }

    public function campaigns(Request $request): JsonResponse
    {
        return $this->respond(
            $request,
            Campaign::class,
            PresentCampaignProgress::class,
            PresentCampaignRemoteDelete::class,
        );
    }

    public function wpBatches(Request $request): JsonResponse
    {
        return $this->respond(
            $request,
            WpBatch::class,
            PresentWpBatchProgress::class,
            PresentWpBatchRemoteDelete::class,
        );
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  class-string  $progressPresenter
     * @param  class-string  $remoteDeletePresenter
     */
    private function respond(
        Request $request,
        string $modelClass,
        string $progressPresenter,
        string $remoteDeletePresenter,
    ): JsonResponse {
        $user = $this->user($request);
        $ids = $this->parseIds($request, 'ids', true);
        $domainIds = $this->parseIds($request, 'domain_ids', false);
        $includeOwner = $this->managesEveryDomain($user);

        $query = $modelClass::query()->whereIn('id', $ids);

        if ($includeOwner) {
            $query->with('user:id,name');
        }

        $models = $query->get()->keyBy(fn (Model $model): int => (int) $model->getKey());

        $progress = [];
        $remoteDelete = [];

        foreach ($ids as $id) {
            $model = $models->get($id);

            if (! $model instanceof Model) {
                $remoteDelete[] = $remoteDeletePresenter::removed($id);

                continue;
            }

            if (! $this->canView($user, $model)) {
                continue;
            }

            $progress[] = $progressPresenter::from($model, $includeOwner);
            $remoteDelete[] = $remoteDeletePresenter::broadcastFrom($model, $includeOwner, $domainIds);
        }

        return response()->json([
            'progress' => $progress,
            'remote_delete' => $remoteDelete,
        ]);
    }

    /**
     * @return list<int>
     */
    private function parseIds(Request $request, string $key, bool $required): array
    {
        if (! $request->exists($key) || $request->input($key) === null || $request->input($key) === '') {
            if ($required) {
                throw ValidationException::withMessages([
                    $key => 'The '.$key.' field is required.',
                ]);
            }

            return [];
        }

        $raw = $request->input($key);

        if (is_string($raw) || is_numeric($raw)) {
            $parts = preg_split('/\s*,\s*/', trim((string) $raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } elseif (is_array($raw)) {
            $parts = $raw;
        } else {
            throw ValidationException::withMessages([
                $key => 'The '.$key.' field must be a comma-separated string or an array.',
            ]);
        }

        $ids = [];

        foreach ($parts as $part) {
            if (is_array($part) || is_bool($part) || $part === null || $part === '') {
                throw ValidationException::withMessages([
                    $key => 'Each '.$key.' value must be a positive integer.',
                ]);
            }

            if (! is_numeric($part) || (int) $part != $part || (int) $part < 1) {
                throw ValidationException::withMessages([
                    $key => 'Each '.$key.' value must be a positive integer.',
                ]);
            }

            $id = (int) $part;

            if (! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        if ($required && $ids === []) {
            throw ValidationException::withMessages([
                $key => 'The '.$key.' field is required.',
            ]);
        }

        $limit = $key === 'ids' ? self::MAX_IDS : self::MAX_DOMAIN_IDS;

        if (count($ids) > $limit) {
            throw ValidationException::withMessages([
                $key => 'The '.$key.' field may not have more than '.$limit.' items.',
            ]);
        }

        return $ids;
    }

    private function canView(User $user, Model $model): bool
    {
        if ($this->managesEveryDomain($user)) {
            return true;
        }

        return (int) $model->getAttribute('user_id') === (int) $user->id;
    }

    private function managesEveryDomain(User $user): bool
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
