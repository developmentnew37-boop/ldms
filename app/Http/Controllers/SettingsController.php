<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSettingsRequest;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(Request $request): View
    {
        $this->ensureAdmin($request);

        return view('admin.settings', [
            'settings' => AppSettings::formValues(),
        ]);
    }

    public function update(UpdateSettingsRequest $request): RedirectResponse
    {
        $written = AppSettings::persist($request->settingsPayload(), $request->user());
        $restartWorkers = array_diff(
            array_keys($written),
            [...AppSettings::autoRetryKeys(), ...AppSettings::webhookKeys()],
        ) !== [];

        if ($restartWorkers) {
            Artisan::call('queue:restart');
        }

        return redirect()
            ->route('admin.settings.edit')
            ->with('toast', [
                'type' => 'success',
                'message' => $restartWorkers
                    ? 'Settings saved. Queue workers will restart to pick up the new values.'
                    : 'Settings saved.',
            ]);
    }

    private function ensureAdmin(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User || ! in_array($user->role, ['super_admin', 'admin'], true)) {
            abort(403);
        }

        return $user;
    }
}
