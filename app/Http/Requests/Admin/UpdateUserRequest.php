<?php

namespace App\Http\Requests\Admin;

use App\Support\Username;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('can_manage_custom_code')) {
            $this->merge(['can_manage_custom_code' => $this->input('role') === 'admin' && $this->boolean('can_manage_custom_code')]);
        }
        if ($this->has('username')) {
            $this->merge(['username' => Username::normalize($this->input('username'))]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        $user = $this->route('user');

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['sometimes', ...Username::rules($user?->id)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user?->id)],
            'can_manage_custom_code' => ['sometimes', 'boolean'],
            'role' => ['required', 'string', 'in:'.implode(',', config('cms.roles', []))],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ];
        if ($this->user()?->isSupport()) {
            // A RügerTek support account cannot set a password it would know, nor move the email that receives the
            // password reset links; it can send that link to the current email (docs/operations/support-access.md#users).
            $current = (string) $user?->email;
            $rules['email'][] = function (string $attribute, mixed $value, \Closure $fail) use ($current): void {
                if (mb_strtolower(trim((string) $value)) !== mb_strtolower($current)) {
                    $fail(__('support.users.email_locked'));
                }
            };
            $rules['password'] = ['prohibited'];
            $rules['password_confirmation'] = ['prohibited'];
            if (! $this->user()->canManageCustomCode()) {
                // Custom code is for a `desarrollo` session only: Operación and Gerencia cannot grant it either.
                $rules['can_manage_custom_code'] = ['prohibited'];
            }
        }

        return $rules;
    }
}
