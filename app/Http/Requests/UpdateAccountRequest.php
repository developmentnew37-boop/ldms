<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\AccountAccess;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UpdateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && AccountAccess::managesAccounts($user);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var User $actor */
        $actor = $this->user();

        return [
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', 'string', Rule::in(AccountAccess::assignableRoles($actor))],
            'password' => ['nullable', 'string', 'confirmed', Password::min(8)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'role.in' => 'You cannot assign that role.',
            'password.confirmed' => 'Password confirmation does not match.',
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $actor = $this->user();
                $target = $this->route('user');

                if (! $actor instanceof User || ! $target instanceof User) {
                    return;
                }

                if ((int) $actor->id === (int) $target->id) {
                    $validator->errors()->add('role', 'Change your own name or password from My profile.');

                    return;
                }

                $newRole = (string) $this->input('role');

                if (! AccountAccess::canChangeRole($actor, $target, $newRole)) {
                    if (AccountAccess::isSuperAdmin($target) && $newRole !== 'super_admin') {
                        $validator->errors()->add('role', 'You cannot demote the last super admin.');
                    } else {
                        $validator->errors()->add('role', 'You cannot assign that role to this account.');
                    }
                }
            },
        ];
    }
}
