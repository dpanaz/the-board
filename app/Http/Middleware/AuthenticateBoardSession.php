<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Session\Middleware\AuthenticateSession;

class AuthenticateBoardSession extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        $user = $request->user();
        if ($request->hasSession() && $user) {
            $sessionKey = 'password_hash_'.$this->auth->getDefaultDriver();
            $userKey = $sessionKey.'_user';
            if ($request->session()->get($userKey) !== $user->getAuthIdentifier()) {
                $request->session()->forget($sessionKey);
                $request->session()->put($userKey, $user->getAuthIdentifier());
            }
        }

        return parent::handle($request, $next);
    }
}
