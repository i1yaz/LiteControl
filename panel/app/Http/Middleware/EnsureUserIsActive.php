<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($request->hasSession() && $request->session()->has('impersonator_id')) {
            $impersonator = User::find($request->session()->get('impersonator_id'));

            if (! $impersonator instanceof User || ! $impersonator->isEffectivelyActive()) {
                $message = __('The impersonating account has been suspended. Please contact server administration.');

                if ($request->is('api/*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                    return response()->json(['message' => $message], 403);
                }

                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->withErrors([
                    'username' => $message,
                ]);
            }
        }

        if (! $user instanceof User || $user->isEffectivelyActive()) {
            return $next($request);
        }

        $message = __('This account has been suspended. Please contact server administration.');

        if ($request->is('api/*') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
            return response()->json(['message' => $message], 403);
        }

        if ($request->hasSession() && $request->session()->has('impersonator_id')) {
            $impersonatorId = $request->session()->pull('impersonator_id');
            $impersonator = User::find($impersonatorId);

            if ($impersonator instanceof User && $impersonator->isActive()) {
                Auth::login($impersonator);

                return redirect()->route('users.index')->with(
                    'error',
                    "Impersonated account '{$user->username}' has been suspended. Returned to administrator account."
                );
            }
        }

        Auth::logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('login')->withErrors([
            'username' => $message,
        ]);
    }
}
