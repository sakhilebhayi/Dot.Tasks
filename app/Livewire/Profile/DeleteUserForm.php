<?php

namespace App\Livewire\Profile;

use App\Models\User;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Laravel\Jetstream\Http\Livewire\DeleteUserForm as JetstreamDeleteUserForm;

/**
 * Self-deletion that works for accounts that sign in through InfoDot (EA-1, S-06). Such an account was given a random
 * password it never saw, so it confirms by typing its own email address instead; an account with a local password
 * still confirms with that password. Five wrong tries a minute at most.
 */
class DeleteUserForm extends JetstreamDeleteUserForm
{
    /** The email address typed to confirm, for accounts that sign in through InfoDot. */
    public string $confirmEmail = '';

    /** Accounts linked to InfoDot sign in there; their local password is random and unknown to them. */
    public static function confirmsWithEmail(User $user): bool
    {
        return filled($user->infodot_user_uuid);
    }

    public function confirmUserDeletion()
    {
        $this->confirmEmail = '';

        return parent::confirmUserDeletion();
    }

    public function deleteUser(Request $request, DeletesUsers $deleter, StatefulGuard $auth)
    {
        $this->resetErrorBag();

        /** @var User $user */
        $user = Auth::user();
        $key = 'delete-account:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([$this->field($user) => [__('Too many attempts. Please wait a minute and try again.')]]);
        }

        $confirmed = self::confirmsWithEmail($user)
            ? hash_equals(mb_strtolower(trim((string) $user->email)), mb_strtolower(trim($this->confirmEmail)))
            : Hash::check($this->password, $user->password);

        if (! $confirmed) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([
                $this->field($user) => [self::confirmsWithEmail($user) ? __('That is not the email address of this account.') : __('This password does not match our records.')],
            ]);
        }

        $deleter->delete($user->fresh());

        $auth->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect(config('fortify.redirects.logout') ?? '/');
    }

    private function field(User $user): string
    {
        return self::confirmsWithEmail($user) ? 'confirmEmail' : 'password';
    }
}
