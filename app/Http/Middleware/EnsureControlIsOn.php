<?php

namespace App\Http\Middleware;

use App\Services\AppControls;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureControlIsOn
{
    private const array MESSAGES = [
        'registration_enabled' => 'New accounts can’t be created right now. Please try again later.',
        'ai_enabled' => 'The AI assistant is turned off right now. Please try again later.',
        'import_enabled' => 'Uploading receipts and files is turned off right now. You can still add transactions yourself.',
    ];

    public function __construct(private readonly AppControls $controls) {}

    public function handle(Request $request, Closure $next, string $control): Response
    {
        abort_unless($this->controls->isOn($control), 403, self::MESSAGES[$control]);

        return $next($request);
    }
}
