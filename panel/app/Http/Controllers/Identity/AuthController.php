<?php

namespace App\Http\Controllers\Identity;

use App\Domains\Identity\Models\User;
use App\Domains\Identity\Services\TotpService;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    /**
     * Show the login screen.
     */
    public function create(): Response
    {
        return Inertia::render('Identity/Auth/Login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');
        $throttleKey = 'login:'.Str::lower($credentials['username']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'username' => __('Too many login attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]),
            ]);
        }

        // Allow logging in via username OR email
        $field = filter_var($credentials['username'], FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        if (! Auth::attempt([$field => $credentials['username'], 'password' => $credentials['password']], $remember)) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'username' => __('The provided credentials do not match our records.'),
            ]);
        }

        RateLimiter::clear($throttleKey);

        $request->session()->regenerate();

        if (! Auth::user()->isEffectivelyActive()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'username' => __('This account has been suspended. Please contact server administration.'),
            ]);
        }

        $user = Auth::user();

        if ($user->hasTwoFactorEnabled()) {
            Auth::logout();
            $request->session()->put([
                'two_factor.login.id' => $user->id,
                'two_factor.login.remember' => $remember,
                'two_factor.login.expires_at' => now()->addMinutes(10)->timestamp,
            ]);

            return redirect()->route('two-factor.login');
        }

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Show the two-factor authentication challenge screen.
     */
    public function twoFactorChallenge(Request $request): Response|RedirectResponse
    {
        if (! $this->hasValidTwoFactorSession($request)) {
            $this->clearTwoFactorSession($request);

            return redirect()->route('login');
        }

        return Inertia::render('Identity/Auth/TwoFactorChallenge');
    }

    /**
     * Verify the two-factor authentication code or recovery code.
     */
    public function verifyTwoFactorChallenge(Request $request, TotpService $totp): RedirectResponse
    {
        if (! $this->hasValidTwoFactorSession($request)) {
            $this->clearTwoFactorSession($request);

            return redirect()->route('login')->withErrors([
                'username' => __('Your two-factor authentication session expired. Please log in again.'),
            ]);
        }

        $data = $request->validate([
            'code' => ['nullable', 'string'],
            'recovery_code' => ['nullable', 'string'],
        ]);

        $user = User::find($request->session()->get('two_factor.login.id'));

        if (! $user || ! $user->hasTwoFactorEnabled()) {
            $this->clearTwoFactorSession($request);

            return redirect()->route('login');
        }

        if (! $user->isEffectivelyActive()) {
            $this->clearTwoFactorSession($request);
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors([
                'username' => __('This account has been suspended. Please contact server administration.'),
            ]);
        }

        $verified = false;

        if (! empty($data['code'])) {
            $secret = $this->decryptValue($user->two_factor_secret);
            $verified = $totp->verify($secret, $data['code']);
        } elseif (! empty($data['recovery_code'])) {
            $verified = $this->consumeRecoveryCode($user, $data['recovery_code']);
        }

        if (! $verified) {
            $attempts = (int) $request->session()->get('two_factor.login.attempts', 0) + 1;
            if ($attempts >= 5) {
                $this->clearTwoFactorSession($request);

                return redirect()->route('login')->withErrors([
                    'username' => __('Too many invalid two-factor authentication attempts. Please log in again.'),
                ]);
            }
            $request->session()->put('two_factor.login.attempts', $attempts);

            throw ValidationException::withMessages([
                'code' => __('The provided two-factor authentication code was invalid.'),
            ]);
        }

        $remember = (bool) $request->session()->get('two_factor.login.remember', false);
        $this->clearTwoFactorSession($request);

        Auth::login($user, $remember);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    private function hasValidTwoFactorSession(Request $request): bool
    {
        $userId = $request->session()->get('two_factor.login.id');
        $expiresAt = $request->session()->get('two_factor.login.expires_at');

        return ! empty($userId) && ! empty($expiresAt) && now()->timestamp <= (int) $expiresAt;
    }

    private function clearTwoFactorSession(Request $request): void
    {
        $request->session()->forget([
            'two_factor.login.id',
            'two_factor.login.remember',
            'two_factor.login.expires_at',
        ]);
    }

    private function decryptValue(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    private function consumeRecoveryCode(User $user, string $inputCode): bool
    {
        if (empty($user->two_factor_recovery_codes)) {
            return false;
        }

        $codes = json_decode($this->decryptValue($user->two_factor_recovery_codes), true);
        if (! is_array($codes)) {
            return false;
        }

        $normalized = strtoupper(trim($inputCode));
        $matchedIndex = null;

        foreach ($codes as $index => $code) {
            if (hash_equals(strtoupper((string) $code), $normalized)) {
                $matchedIndex = $index;
                break;
            }
        }

        if ($matchedIndex === null) {
            return false;
        }

        unset($codes[$matchedIndex]);
        $user->update([
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($codes))),
        ]);

        return true;
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->withoutCookie('SignonSession', '/phpmyadmin')
            ->withoutCookie('SignonSession', '/')
            ->withoutCookie('lc_pma_sso_token', '/phpmyadmin');
    }
}
