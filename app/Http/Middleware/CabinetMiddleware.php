<?php

namespace App\Http\Middleware;

use App\Services\Security\SecurityQuestionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CabinetMiddleware
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {

        if (!Auth::check()) {
            return redirect()->route('index');
        }

        $user = Auth::user();

        $verifiedUserId = $request->session()->get(
            'security_verified_user_id'
        );

        $configured = app(
            SecurityQuestionService::class
        )->isConfigured($user);

        if (
            !$configured
            || (int) $verifiedUserId !== (int) $user->id
        ) {
            Auth::logout();

            $request->session()->invalidate();

            $request->session()->regenerateToken();

            return redirect()->route('index');
        }

        return $next($request);
    }
}
