<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    /** Marks a request that may use the records of every person. */
    public const string SEES_EVERYONE = 'sees_everyone';

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isAdmin() === true, 403, 'Only an admin can do this.');
        $request->attributes->set(self::SEES_EVERYONE, true);

        return $next($request);
    }
}
