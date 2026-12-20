<?php

namespace App\Http\Middleware;

use App\Services\AppControls;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAppIsAvailable
{
    public function __construct(private readonly AppControls $controls) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_if($user->isBlocked(), 401, 'This account is blocked. Contact Sansom support.');

        if (! $user->isAdmin()) {
            $controls = $this->controls->all();
            abort_if($controls['maintenance_enabled'], 503, $controls['maintenance_message']);
        }

        return $next($request);
    }
}
