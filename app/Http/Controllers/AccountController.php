<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAccountRequest;
use App\Http\Requests\UpdateAccountRequest;
use App\Models\User;
use App\Support\AccountAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function index(Request $request): View
    {
        $actor = $this->manager($request);

        $users = User::query()
            ->orderByRaw("case role when 'super_admin' then 0 when 'admin' then 1 when 'moderator' then 2 else 3 end")
            ->orderBy('name')
            ->get();

        return view('admin.accounts', [
            'users' => $users,
            'actor' => $actor,
            'assignableRoles' => AccountAccess::assignableRoles($actor),
        ]);
    }

    public function create(Request $request): View
    {
        $actor = $this->manager($request);

        return view('admin.account-form', [
            'mode' => 'create',
            'account' => new User(['role' => 'admin']),
            'actor' => $actor,
            'assignableRoles' => AccountAccess::assignableRoles($actor),
        ]);
    }

    public function store(StoreAccountRequest $request): RedirectResponse
    {
        $actor = $this->manager($request);
        $validated = $request->validated();

        $user = User::query()->create([
            'name' => trim((string) $validated['name']),
            'email' => strtolower(trim((string) $validated['email'])),
            'role' => $validated['role'],
            'password' => $validated['password'],
            'email_verified_at' => null,
        ]);

        $user->sendEmailVerificationNotification();

        AccountAccess::audit($actor, $user, 'created', [
            'role' => $user->role,
            'email' => $user->email,
        ]);

        return redirect()
            ->route('admin.accounts.index')
            ->with('toast', [
                'type' => 'success',
                'message' => 'Account created. A verification email was sent.',
            ]);
    }

    public function edit(Request $request, User $user): View
    {
        $actor = $this->manager($request);

        if ((int) $actor->id === (int) $user->id) {
            return redirect()->route('admin.profile.edit');
        }

        return view('admin.account-form', [
            'mode' => 'edit',
            'account' => $user,
            'actor' => $actor,
            'assignableRoles' => AccountAccess::assignableRoles($actor),
        ]);
    }

    public function update(UpdateAccountRequest $request, User $user): RedirectResponse
    {
        $actor = $this->manager($request);

        if ((int) $actor->id === (int) $user->id) {
            return redirect()->route('admin.profile.edit');
        }

        $validated = $request->validated();
        $oldRole = (string) $user->role;
        $newRole = (string) $validated['role'];

        $user->name = trim((string) $validated['name']);
        $user->role = $newRole;

        $passwordChanged = filled($validated['password'] ?? null);

        if ($passwordChanged) {
            $user->password = (string) $validated['password'];
        }

        $user->save();

        AccountAccess::audit($actor, $user, 'updated', [
            'old_role' => $oldRole,
            'new_role' => $newRole,
            'password_changed' => $passwordChanged,
        ]);

        return redirect()
            ->route('admin.accounts.index')
            ->with('toast', [
                'type' => 'success',
                'message' => 'Account updated.',
            ]);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $actor = $this->manager($request);

        if (! AccountAccess::canDelete($actor, $user)) {
            $message = AccountAccess::isSuperAdmin($user)
                ? 'Super admin accounts cannot be deleted.'
                : (AccountAccess::hasOwnedResources($user)
                    ? 'This account still owns workspace data. Deactivate it instead.'
                    : 'You cannot delete this account.');

            throw ValidationException::withMessages(['account' => $message]);
        }

        AccountAccess::audit($actor, $user, 'deleted', [
            'email' => $user->email,
            'role' => $user->role,
        ]);

        $user->delete();

        return redirect()
            ->route('admin.accounts.index')
            ->with('toast', [
                'type' => 'success',
                'message' => 'Account deleted.',
            ]);
    }

    public function deactivate(Request $request, User $user): RedirectResponse
    {
        $actor = $this->manager($request);

        if (! AccountAccess::canDeactivate($actor, $user)) {
            throw ValidationException::withMessages([
                'account' => AccountAccess::isSuperAdmin($user) && AccountAccess::superAdminCount() <= 1
                    ? 'You cannot deactivate the last super admin.'
                    : 'You cannot deactivate this account.',
            ]);
        }

        $user->forceFill(['disabled_at' => now()])->save();

        AccountAccess::audit($actor, $user, 'deactivated');

        return redirect()
            ->route('admin.accounts.index')
            ->with('toast', [
                'type' => 'success',
                'message' => 'Account deactivated. Sign-in is blocked.',
            ]);
    }

    public function reactivate(Request $request, User $user): RedirectResponse
    {
        $actor = $this->manager($request);

        if (! AccountAccess::canReactivate($actor, $user)) {
            throw ValidationException::withMessages([
                'account' => 'You cannot reactivate this account.',
            ]);
        }

        $user->forceFill(['disabled_at' => null])->save();

        AccountAccess::audit($actor, $user, 'reactivated');

        return redirect()
            ->route('admin.accounts.index')
            ->with('toast', [
                'type' => 'success',
                'message' => 'Account reactivated.',
            ]);
    }

    private function manager(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User || ! AccountAccess::managesAccounts($user)) {
            abort(403);
        }

        return $user;
    }
}
