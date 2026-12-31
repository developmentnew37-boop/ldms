<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateProfileRequest;
use App\Models\User;
use App\Support\AccountAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('admin.profile', [
            'user' => $user,
            'roleLabel' => AccountAccess::roleLabel((string) $user->role),
        ]);
    }

    public function update(UpdateProfileRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        $user->name = trim((string) $validated['name']);

        $passwordChanged = filled($validated['password'] ?? null);

        if ($passwordChanged) {
            $user->password = (string) $validated['password'];
        }

        $user->save();

        AccountAccess::audit($user, $user, 'profile_updated', [
            'password_changed' => $passwordChanged,
        ]);

        if ($passwordChanged) {
            Auth::logoutOtherDevices((string) $validated['password']);
        }

        return redirect()
            ->route('admin.profile.edit')
            ->with('toast', [
                'type' => 'success',
                'message' => $passwordChanged
                    ? 'Profile updated. Other sessions were signed out.'
                    : 'Profile updated.',
            ]);
    }
}
