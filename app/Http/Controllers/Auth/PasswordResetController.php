<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SendPasswordResetLink;
use App\Models\User;
use Closure;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

class PasswordResetController extends Controller
{
    public function requestForm(): View
    {
        return view('auth.forgot-password');
    }

    public function send(Request $request, string $locale): RedirectResponse
    {
        $form = route('password.request', compact('locale'), false);
        $validator = Validator::make($request->only('email'), [
            'email' => ['required', 'string', 'email', 'max:255'],
        ], [], ['email' => __('passwords.email')]);

        if ($validator->fails()) {
            return redirect()->to($form)->withErrors($validator)->withInput($request->only('email'));
        }

        try {
            SendPasswordResetLink::dispatch($validator->validated()['email'], $locale);
        } catch (Throwable) {
            report(new RuntimeException('Password reset queue submission failed.'));
        }

        return redirect()->to($form)->with('status', __('passwords.sent'));
    }

    public function resetForm(string $locale, #[\SensitiveParameter] string $token): Response
    {
        return response()->view('auth.reset-password', compact('token'), 200, [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function reset(Request $request, string $locale): RedirectResponse
    {
        $token = $request->input('token');
        if (! is_string($token) || ! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            return redirect()->to(route('password.request', compact('locale'), false))->withErrors(['email' => __('passwords.token')]);
        }

        $form = route('password.reset', compact('locale', 'token'), false);
        $validator = Validator::make($request->only('email', 'password', 'password_confirmation'), [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['bail', 'required', 'string', 'confirmed', 'min:8', function (string $attribute, #[\SensitiveParameter] string $value, Closure $fail): void {
                if (config('hashing.driver') === 'bcrypt' && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail('passwords.password_bytes')->translate();
                }
            }],
        ], [], ['email' => __('passwords.email'), 'password' => __('passwords.new_password')]);

        if ($validator->fails()) {
            return redirect()->to($form)->withErrors($validator)->withInput($request->only('email'));
        }

        $resetUser = null;
        $status = DB::transaction(function () use ($validator, $token, &$resetUser): string {
            return Password::reset(
                [...$validator->safe()->only(['email', 'password']), 'token' => $token, fn ($query) => $query->lockForUpdate()],
                function (User $user, #[\SensitiveParameter] string $password) use (&$resetUser): void {
                    $user->password = Hash::make($password);
                    $user->setRememberToken(Str::random(60));
                    $user->saveOrFail();

                    if (config('session.driver') === 'database') {
                        DB::connection(config('session.connection'))->table(config('session.table'))
                            ->where('user_id', $user->getAuthIdentifier())->delete();
                    }

                    $resetUser = $user;
                },
            );
        });

        if ($status !== Password::PASSWORD_RESET) {
            return redirect()->to($form)->withErrors(['email' => __('passwords.token')])->withInput($request->only('email'));
        }

        event(new PasswordReset($resetUser));
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to(route('login.localized', compact('locale'), false))->with('status', __('passwords.reset'));
    }
}
