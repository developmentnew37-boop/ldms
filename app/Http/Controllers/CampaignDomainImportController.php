<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessCampaignDomainImport;
use App\Models\CampaignImport;
use App\Models\User;
use App\Support\CoalesceCampaignDomainImportUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\HeadingRowImport;

class CampaignDomainImportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json([
            'imports' => $this->importsFor($user),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
        ], [
            'file.required' => 'Choose an Excel file.',
            'file.mimes' => 'Upload an .xlsx Excel file.',
            'file.max' => 'The Excel file must be 10 MB or smaller.',
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];
        $this->assertRequiredHeaders($file);

        $import = DB::transaction(function () use ($user, $file): CampaignImport {
            $import = $user->campaignImports()->create([
                'filename' => $file->getClientOriginalName(),
                'stored_path' => null,
                'total_rows' => 0,
                'rows_imported' => 0,
                'rows_skipped' => 0,
                'status' => CampaignImport::STATUS_IMPORTING,
            ]);

            $path = $file->storeAs(
                'campaign-imports/'.$user->id,
                $import->id.'-'.Str::uuid()->toString().'.xlsx',
                'local',
            );

            $import->forceFill([
                'stored_path' => $path,
            ])->save();

            ProcessCampaignDomainImport::dispatch($import->id)->afterCommit();

            return $import;
        });

        if ($this->managesEveryImport($user)) {
            $import->load('user:id,name');
        }

        app(CoalesceCampaignDomainImportUpdates::class)->push((int) $import->id);

        return response()->json([
            'message' => 'Import queued.',
            'import' => $this->present($import, $user),
        ], 201);
    }

    public function show(Request $request, CampaignImport $import): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeImport($user, $import);

        if ($this->managesEveryImport($user)) {
            $import->load('user:id,name');
        }

        return response()->json([
            'import' => $this->present($import, $user),
        ]);
    }

    public function destroy(Request $request, CampaignImport $import): JsonResponse
    {
        $user = $this->user($request);
        $this->authorizeImport($user, $import);

        DB::transaction(function () use ($import): void {
            $import->deleteStoredFile();
            $import->delete();
        });

        return response()->json([
            'message' => 'Import deleted.',
        ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function importsFor(User $user): Collection
    {
        $query = CampaignImport::query()->orderByDesc('id');

        if ($this->managesEveryImport($user)) {
            $query->with('user:id,name');
        } else {
            $query->where('user_id', $user->id);
        }

        return $query->get()
            ->map(fn (CampaignImport $import): array => $this->present($import, $user))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CampaignImport $import, User $viewer): array
    {
        $item = [
            'id' => $import->id,
            'filename' => $import->filename,
            'status' => $import->status,
            'total_rows' => (int) $import->total_rows,
            'rows_imported' => (int) $import->rows_imported,
            'rows_skipped' => (int) $import->rows_skipped,
            'created_at' => $import->created_at?->clone()->utc()->toIso8601String(),
            'updated_at' => $import->updated_at?->clone()->utc()->toIso8601String(),
        ];

        if ($this->managesEveryImport($viewer)) {
            $item['owner'] = $import->user?->name ?? $viewer->name;
        }

        return $item;
    }

    private function assertRequiredHeaders(UploadedFile $file): void
    {
        try {
            $headings = (new HeadingRowImport)->toArray($file);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'file' => 'Unable to read this Excel file.',
            ]);
        }

        $row = $headings[0][0] ?? [];
        $normalized = array_map(
            fn (mixed $header): string => str_replace(' ', '_', strtolower(trim((string) $header))),
            $row,
        );

        foreach (['domain', 'api_url', 'api_key'] as $required) {
            if (! in_array($required, $normalized, true)) {
                throw ValidationException::withMessages([
                    'file' => 'The Excel file must include domain, api_url, and api_key columns.',
                ]);
            }
        }
    }

    private function authorizeImport(User $user, CampaignImport $import): void
    {
        if (! $this->managesEveryImport($user) && (int) $import->user_id !== (int) $user->id) {
            abort(404);
        }
    }

    private function managesEveryImport(User $user): bool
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
