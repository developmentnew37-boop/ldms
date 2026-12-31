<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\User;
use App\Services\PresentDashboardBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    private const LOOKBACK_DAYS = 180;

    public function index(Request $request, PresentDashboardBatch $presenter): View
    {
        $user = $this->user($request);
        $payload = $this->dashboardPayload($user, $presenter);

        return view('admin.dashboard', [
            'batches' => $payload['batches'],
            'endDate' => $payload['endDate'],
            'batchesUrl' => route('admin.dashboard.batches'),
        ]);
    }

    public function batches(Request $request, PresentDashboardBatch $presenter): JsonResponse
    {
        $user = $this->user($request);

        return response()->json($this->dashboardPayload($user, $presenter));
    }

    /**
     * @return array{batches: list<array<string, mixed>>, endDate: string}
     */
    private function dashboardPayload(User $user, PresentDashboardBatch $presenter): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $endDate = Carbon::now($timezone)->toDateString();

        $batches = $this->batchesFor($user)
            ->map(fn (Batch $batch): array => $presenter->present($batch, $user))
            ->values()
            ->all();

        return [
            'batches' => $batches,
            'endDate' => $endDate,
        ];
    }

    /**
     * @return Collection<int, Batch>
     */
    private function batchesFor(User $user): Collection
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $since = Carbon::now($timezone)->subDays(self::LOOKBACK_DAYS)->startOfDay();

        $query = Batch::query()
            ->where('created_at', '>=', $since)
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($this->managesEveryDomain($user)) {
            $query->with('user:id,name');
        } else {
            $query->where('user_id', $user->id);
        }

        return $query->get();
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
