<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Mail\UserWelcome;
use App\Models\SupportSession;
use App\Models\User;
use App\Services\Security\RevokeCredentials;
use App\Services\SupportAccess\SupportActivityRecorder;
use App\Services\SupportAccess\SupportSensitiveActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        // RügerTek support accounts are not the client's users: never listed, counted or editable here.
        $query = User::query()->clientAccounts()->latest();

        if ($request->filled('search')) {
            $search = $request->input('search');

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return view('admin.users.index', [
            'users' => $query->paginate(15)->withQueryString(),
            'totalCount' => User::query()->clientAccounts()->count(),
        ]);
    }

    public function create(): View
    {
        return view('admin.users.create', [
            'roles' => config('cms.roles', []),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $support = $request->attributes->get('support_session');
        $bySupport = $request->user()->isSupport();
        // Created during support: a random password nobody sees, and the user chooses theirs through a reset link
        // (docs/operations/support-access.md#users). Otherwise the administrator's password goes in the welcome email.
        $plainPassword = $bySupport ? null : $data['password'];
        if ($bySupport) {
            $data['password'] = Str::password(64);
        }

        $user = User::create($data);
        $user->forceFill(['email_verified_at' => now()])->save();
        if ($bySupport) {
            $user->forceFill([
                'created_by_support_operator' => $support instanceof SupportSession ? $support->operator_email : $request->user()->email,
                'created_by_support_session_id' => $support instanceof SupportSession ? $support->id : null,
            ])->save();
            // RecordSupportActivity names the created user in the support activity. On the request the middleware holds:
            // the FormRequest is a copy.
            request()->attributes->set(SupportActivityRecorder::SUBJECT_ATTRIBUTE, $user);
            $this->reportUserGrants($user, false, false, created: true);
        }

        $mailSent = true;
        try {
            $setPasswordUrl = $bySupport
                ? route('admin.password.reset', ['token' => Password::broker()->createToken($user), 'email' => $user->email])
                : null;
            Mail::to($user->email)->send(new UserWelcome($user, $plainPassword, $setPasswordUrl));
        } catch (Throwable $e) {
            $mailSent = false;
            Log::warning('Welcome email failed for user '.$user->id.': '.$e->getMessage());
        }

        return redirect()
            ->route('admin.users.edit', $user)
            ->with('success', $mailSent ? __('admin.user_created_with_email') : __('admin.user_created_email_failed'));
    }

    public function edit(User $user): View
    {
        abort_if($user->isSupport(), 404);

        return view('admin.users.edit', [
            'user' => $user,
            'roles' => config('cms.roles', []),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        abort_if($user->isSupport(), 404);
        $data = $request->validated();
        if ($request->user()->isSupport()) {
            // UpdateUserRequest only lets the same address through (any case): it is stored exactly as it was.
            $data['email'] = $user->email;
        }

        if ($request->user()->is($user) && ($data['role'] ?? null) !== 'admin') {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', __('admin.cannot_demote_self'));
        }

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        if ($request->user()->is($user) && ((isset($data['email']) && $data['email'] !== $user->email) || isset($data['password']))) {
            throw ValidationException::withMessages(['email' => __('security.use_profile')]);
        }
        $revoke = isset($data['password']) || ($data['email'] ?? $user->email) !== $user->email
            || ($data['role'] ?? $user->role) !== $user->role;
        if (($data['role'] ?? $user->role) !== 'admin') {
            $data['can_manage_custom_code'] = false;
        }
        [$wasAdmin, $hadCustomCode] = [$user->isAdmin(), (bool) $user->can_manage_custom_code];
        $user->fill($data);
        if ($revoke) {
            app(RevokeCredentials::class)->all($user);
        } else {
            $user->save();
        }
        $this->reportUserGrants($user, $wasAdmin, $hadCustomCode);

        return redirect()
            ->route('admin.users.edit', $user)
            ->with('success', __('admin.user_updated'));
    }

    /**
     * «Enviar enlace para cambiar la contraseña»: the standard reset link, to the user's current email. The way a
     * support account helps someone who lost access without ever knowing their password; any administrator can use
     * it (docs/operations/support-access.md#users).
     */
    public function sendPasswordReset(User $user): RedirectResponse
    {
        abort_if($user->isSupport(), 404);
        $status = Password::sendResetLink(['email' => $user->email, fn ($query) => $query->where('is_support', false)]);
        if ($status === Password::ResetLinkSent) {
            app(SupportSensitiveActions::class)->report(SupportSensitiveActions::RESET_LINK_SENT, ['name' => $user->name, 'email' => $user->email]);
        }

        return redirect()
            ->route('admin.users.edit', $user)
            ->with($status === Password::ResetLinkSent ? 'success' : 'error', $status === Password::ResetLinkSent
                ? __('support.users.reset_sent', ['email' => $user->email])
                : __($status));
    }

    /**
     * In support mode, a user created or given the administrator role or custom code goes to the client notice and to
     * RügerTek (SupportSensitiveActions); outside support it does nothing.
     */
    private function reportUserGrants(User $user, bool $wasAdmin, bool $hadCustomCode, bool $created = false): void
    {
        $actions = app(SupportSensitiveActions::class);
        $who = ['name' => $user->name, 'email' => $user->email];
        if ($created) {
            $actions->report(SupportSensitiveActions::USER_CREATED, $who + ['admin' => $user->isAdmin()]);
        } elseif (! $wasAdmin && $user->isAdmin()) {
            $actions->report(SupportSensitiveActions::ADMIN_GRANTED, $who);
        }
        if (! $hadCustomCode && $user->can_manage_custom_code) {
            $actions->report(SupportSensitiveActions::CUSTOM_CODE_GRANTED, $who);
        }
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_if($user->isSupport(), 404);
        if ($request->user()->is($user)) {
            return redirect()
                ->route('admin.users.index')
                ->with('error', __('admin.cannot_delete_self'));
        }

        $user->delete();

        return redirect()
            ->route('admin.users.index')
            ->with('success', __('admin.user_deleted'));
    }
}
