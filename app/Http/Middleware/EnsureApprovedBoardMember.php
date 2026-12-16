<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureApprovedBoardMember
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user('board')?->isApproved()) {
            return $next($request);
        }

        Auth::guard('board')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() || $request->is('api/*')) {
            abort(403, 'Board membership requires administrator approval.');
        }

        return redirect()->route('board.login')->withErrors([
            'email' => 'Your Board account is awaiting approval or is inactive.',
        ]);
    }
}
